<?php

namespace App\Services\Images;

use App\Exceptions\Images\ImageFetchException;
use Closure;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Downloads a remote page or image on behalf of an admin, with SSRF guards.
 *
 * The URL ultimately comes from an AI model or a pasted link, so it is treated
 * as untrusted: only public http(s) hosts on ports 80/443 are allowed, every
 * redirect hop is re-validated, the connection is pinned to the IP that was
 * validated (no DNS rebinding between check and connect), and size/time/content
 * type are capped. Images are accepted only after PHP itself decodes the header.
 */
class SafeFetcher
{
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public const MAX_PAGE_BYTES = 2 * 1024 * 1024;

    /** Smaller than this is almost certainly an icon/logo/tracking pixel. */
    public const MIN_IMAGE_SIDE = 150;

    protected const MAX_REDIRECTS = 3;

    /** SVG is deliberately excluded: it can carry scripts. */
    protected const IMAGE_TYPES = [
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
        IMAGETYPE_GIF => ['image/gif', 'gif'],
    ];

    /**
     * @param  Closure(string): list<string>|null  $resolver  Hostname → IPs. Injectable for tests.
     */
    public function __construct(protected ?Closure $resolver = null) {}

    public function fetchImage(string $url, int $minSide = self::MIN_IMAGE_SIDE): FetchedImage
    {
        $result = $this->get($url, self::MAX_IMAGE_BYTES, 'image/*');

        $info = @getimagesizefromstring($result['body']);
        if ($info === false || ! isset(self::IMAGE_TYPES[$info[2]])) {
            throw new ImageFetchException('File bukan gambar yang didukung (JPG, PNG, WebP, GIF).');
        }

        [$width, $height] = $info;
        if (min($width, $height) < $minSide) {
            throw new ImageFetchException("Resolusi gambar terlalu kecil (minimal {$minSide} px).");
        }

        [$mime, $extension] = self::IMAGE_TYPES[$info[2]];

        return new FetchedImage($result['body'], $mime, $extension, $width, $height, $result['final_url']);
    }

    /**
     * @return array{body: string, final_url: string}
     */
    public function fetchPage(string $url): array
    {
        $result = $this->get($url, self::MAX_PAGE_BYTES, 'text/html,application/xhtml+xml');

        if (! preg_match('#(text/html|application/xhtml\+xml)#i', $result['content_type'])) {
            throw new ImageFetchException('URL bukan halaman web.');
        }

        return ['body' => $result['body'], 'final_url' => $result['final_url']];
    }

    /**
     * Resolve a possibly-relative reference (redirect Location, <meta> value)
     * against the URL it was found on.
     */
    public static function absolutize(string $base, string $reference): ?string
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $reference)) {
            return $reference;
        }

        $parts = parse_url($base);
        if (! $parts || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($reference, '//')) {
            return $parts['scheme'].':'.$reference;
        }

        if (str_starts_with($reference, '/')) {
            return $origin.$reference;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $reference)) {
            return null; // data:, javascript:, ftp: … never followed
        }

        $dir = rtrim(dirname($parts['path'] ?? '/'), '/');

        return $origin.$dir.'/'.$reference;
    }

    /**
     * @return array{body: string, final_url: string, content_type: string}
     */
    protected function get(string $url, int $maxBytes, string $accept): array
    {
        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $ips] = $this->assertPublicUrl($current);

            $options = [
                'allow_redirects' => false,
                'on_headers' => function (ResponseInterface $response) use ($maxBytes) {
                    if ((int) $response->getHeaderLine('Content-Length') > $maxBytes) {
                        throw new ImageFetchException('File terlalu besar.');
                    }
                },
                'progress' => function ($downloadTotal, $downloaded) use ($maxBytes) {
                    if ($downloaded > $maxBytes) {
                        throw new ImageFetchException('File terlalu besar.');
                    }
                },
            ];

            $curl = [];
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP')) {
                $curl[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            // Pin the connection to the IP we just validated.
            if (! filter_var($host, FILTER_VALIDATE_IP) && defined('CURLOPT_RESOLVE')) {
                $ip = $ips[0];
                $curl[CURLOPT_RESOLVE] = ["{$host}:{$port}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)];
            }
            if ($curl) {
                $options['curl'] = $curl;
            }

            try {
                $response = Http::withOptions($options)
                    ->withHeaders(['Accept' => $accept, 'User-Agent' => 'MrTwinCatalogBot/1.0'])
                    ->connectTimeout(5)
                    ->timeout(12)
                    ->get($current);
            } catch (Throwable $e) {
                $inner = $e instanceof ImageFetchException ? $e : $e->getPrevious();
                if ($inner instanceof ImageFetchException) {
                    throw $inner;
                }

                throw new ImageFetchException('Server sumber tidak dapat dijangkau.', 0, $e);
            }

            if ($response->redirect()) {
                $next = self::absolutize($current, (string) $response->header('Location'));
                if ($next === null) {
                    throw new ImageFetchException('Redirect dari server sumber tidak valid.');
                }
                $current = $next;

                continue;
            }

            if (! $response->successful()) {
                throw new ImageFetchException("Server sumber membalas status {$response->status()}.");
            }

            $body = $response->body();
            if (strlen($body) > $maxBytes) {
                throw new ImageFetchException('File terlalu besar.');
            }

            return [
                'body' => $body,
                'final_url' => $current,
                'content_type' => (string) $response->header('Content-Type'),
            ];
        }

        throw new ImageFetchException('Terlalu banyak redirect.');
    }

    /**
     * @return array{0: string, 1: int, 2: list<string>} host, port, validated IPs
     */
    protected function assertPublicUrl(string $url): array
    {
        $parts = parse_url($url);

        if (! $parts || ! isset($parts['scheme'], $parts['host'])) {
            throw new ImageFetchException('URL tidak valid.');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new ImageFetchException('Hanya URL http/https yang diizinkan.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ImageFetchException('URL dengan kredensial tidak diizinkan.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! in_array($port, [80, 443], true)) {
            throw new ImageFetchException('Port URL tidak diizinkan.');
        }

        $host = trim($parts['host'], '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);

        if ($ips === []) {
            throw new ImageFetchException('Domain tidak dapat ditemukan.');
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                throw new ImageFetchException('URL mengarah ke alamat jaringan internal dan ditolak.');
            }
        }

        return [$host, $port, $ips];
    }

    /**
     * @return list<string>
     */
    protected function resolve(string $host): array
    {
        if ($this->resolver) {
            return array_values(($this->resolver)($host));
        }

        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($ip) {
                $ips[] = $ip;
            }
        }

        return $ips ?: (@gethostbynamel($host) ?: []);
    }

    protected function isPublicIp(string $ip): bool
    {
        // ::ffff:127.0.0.1 and friends: judge the embedded IPv4 address.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Carrier-grade NAT (100.64.0.0/10) isn't covered by the flags above.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255')) {
                return false;
            }
        }

        return true;
    }
}
