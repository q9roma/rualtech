<?php
namespace App\Admin\Search;

use App\Models\Product;
use App\Support\Storefront;

final class CatalogText
{
    public static function normalize(?string $text): string
    {
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/isu','',$text??'');
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\s\p{Z}\x{200B}\x{FEFF}]+/u', ' ', $text));
    }

    public static function forProduct(Product $product): array
    {
        $own = self::normalize($product->description);
        $supplier = self::normalize(Storefront::supplierDescription($product));
        return ['own' => $own, 'supplier' => $supplier, 'effective' => $own ?: $supplier,
            'origin' => $own !== '' ? 'own' : ($supplier !== '' ? 'supplier' : 'none')];
    }
}
