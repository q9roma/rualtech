<?php

namespace App\Support;

class CatalogBrandLinks
{
    /** Missing capability or destination must produce plain logos, never fake links. */
    public static function make(iterable $availableBrands, ?string $catalogUrl, bool $supportsBrandFilter): array
    {
        if (!$supportsBrandFilter || !is_string($catalogUrl) || trim($catalogUrl) === '') return [];
        $links = [];
        foreach ($availableBrands as $name) {
            $key = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $name)));
            if ($key === '') continue;
            $links[$key] ??= $catalogUrl.(str_contains($catalogUrl, '?') ? '&' : '?').http_build_query(['brands' => [$name]], '', '&', PHP_QUERY_RFC3986);
        }
        return $links;
    }
}
