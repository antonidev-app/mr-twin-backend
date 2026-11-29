<?php

namespace App\Services\Images;

use App\Exceptions\Images\ImageFetchException;
use App\Models\SyncedItem;
use App\Services\Ai\OpenAiClient;
use Illuminate\Support\Facades\Log;

/**
 * Turns the AI's *claimed* product pages into *verified* image suggestions.
 *
 * Nothing the model returns is trusted: every image URL (whether the model
 * gave it directly or we scraped it from the page) is downloaded through
 * SafeFetcher and must decode as a real image before it is suggested.
 * Hallucinated or dead links simply drop out.
 */
class ImageSuggester
{
    protected const MAX_CANDIDATES = 6;

    public function __construct(
        protected OpenAiClient $ai,
        protected SafeFetcher $fetcher,
    ) {}

    /**
     * @return list<array{image_url: string, page_url: string, title: string, host: string, width: int, height: int, bytes: int}>
     */
    public function suggest(SyncedItem $item): array
    {
        $suggestions = [];
        $seen = [];

        foreach (array_slice($this->ai->findImageCandidates($item), 0, self::MAX_CANDIDATES) as $candidate) {
            $image = $this->verify($candidate);

            if ($image === null || isset($seen[$image->finalUrl])) {
                continue;
            }

            $seen[$image->finalUrl] = true;
            $suggestions[] = [
                'image_url' => $image->finalUrl,
                'page_url' => $candidate['page_url'],
                'title' => $candidate['title'],
                'host' => (string) parse_url($candidate['page_url'], PHP_URL_HOST),
                'width' => $image->width,
                'height' => $image->height,
                'bytes' => $image->bytes(),
            ];
        }

        // Local (Indonesian) sources first; array_multisort-style stable order
        // keeps the model's own ranking within each group.
        $order = array_keys($suggestions);
        usort($order, fn ($a, $b) => [! $this->isLocalHost($suggestions[$a]['host']), $a]
            <=> [! $this->isLocalHost($suggestions[$b]['host']), $b]);

        return array_map(fn ($i) => $suggestions[$i], $order);
    }

    /**
     * Indonesian ccTLD or a major Indonesian marketplace.
     */
    protected function isLocalHost(string $host): bool
    {
        $host = strtolower($host);

        if (str_ends_with($host, '.id')) {
            return true;
        }

        foreach (['tokopedia.com', 'shopee.co.id', 'blibli.com', 'bhinneka.com', 'lazada.co.id'] as $local) {
            if ($host === $local || str_ends_with($host, '.'.$local)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{page_url: string, image_url: ?string, title: string}  $candidate
     */
    protected function verify(array $candidate): ?FetchedImage
    {
        if ($candidate['image_url'] !== null) {
            $image = $this->tryFetchImage($candidate['image_url']);
            if ($image !== null) {
                return $image;
            }
        }

        // The model's direct image link was missing or dead — fall back to the
        // page's own Open Graph / JSON-LD image, which is the real product shot.
        try {
            $page = $this->fetcher->fetchPage($candidate['page_url']);
        } catch (ImageFetchException $e) {
            Log::info('product.image_suggestion.page_rejected', [
                'url' => $candidate['page_url'],
                'reason' => $e->getMessage(),
            ]);

            return null;
        }

        foreach (PageImageExtractor::extract($page['body'], $page['final_url']) as $imageUrl) {
            $image = $this->tryFetchImage($imageUrl);
            if ($image !== null) {
                return $image;
            }
        }

        return null;
    }

    protected function tryFetchImage(string $url): ?FetchedImage
    {
        try {
            return $this->fetcher->fetchImage($url);
        } catch (ImageFetchException $e) {
            Log::info('product.image_suggestion.image_rejected', ['url' => $url, 'reason' => $e->getMessage()]);

            return null;
        }
    }
}
