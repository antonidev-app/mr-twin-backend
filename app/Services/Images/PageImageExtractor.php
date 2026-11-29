<?php

namespace App\Services\Images;

use DOMDocument;
use DOMXPath;

/**
 * Pulls the main product image URLs out of a product page's markup:
 * Open Graph / Twitter card meta tags and schema.org JSON-LD `image`.
 */
class PageImageExtractor
{
    /**
     * @return list<string> absolute, de-duplicated image URLs (best candidates first)
     */
    public static function extract(string $html, string $pageUrl, int $limit = 4): array
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($dom);
        $found = [];

        foreach (['og:image:secure_url', 'og:image', 'twitter:image', 'twitter:image:src'] as $name) {
            $nodes = $xpath->query("//meta[@property='{$name}' or @name='{$name}']/@content");
            foreach ($nodes ?: [] as $node) {
                $found[] = $node->nodeValue;
            }
        }

        foreach ($xpath->query("//link[@rel='image_src']/@href") ?: [] as $node) {
            $found[] = $node->nodeValue;
        }

        foreach ($xpath->query("//script[@type='application/ld+json']") ?: [] as $script) {
            $decoded = json_decode($script->textContent, true);
            if (is_array($decoded)) {
                array_push($found, ...self::imagesFromJsonLd($decoded));
            }
        }

        $urls = [];
        foreach ($found as $reference) {
            $absolute = SafeFetcher::absolutize($pageUrl, (string) $reference);
            if ($absolute !== null) {
                $urls[$absolute] = true;
            }
        }

        return array_slice(array_keys($urls), 0, $limit);
    }

    /**
     * @param  array<mixed>  $node
     * @return list<string>
     */
    protected static function imagesFromJsonLd(array $node): array
    {
        $images = [];

        foreach ($node as $key => $value) {
            if ($key === 'image') {
                foreach ((array) $value as $image) {
                    if (is_string($image)) {
                        $images[] = $image;
                    } elseif (is_array($image) && isset($image['url']) && is_string($image['url'])) {
                        $images[] = $image['url'];
                    }
                }
            } elseif (is_array($value)) {
                array_push($images, ...self::imagesFromJsonLd($value));
            }
        }

        return $images;
    }
}
