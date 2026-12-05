<?php

namespace App\Admin\Search;

use App\Models\Product;

final class CatalogProductFinder
{
    public function __construct(private CatalogQueryInterpreter $interpreter) {}

    public function search(string $query, array $filters = []): array
    {
        $plan = $this->interpreter->interpret($query);
        if ($plan['needs_refinement']) return [...$plan, 'results' => [], 'limited' => false];
        // Even a future AI interpreter supplies terms only, never SQL or invented products.
        $terms = array_values(array_filter(array_slice($plan['terms'], 0, 12), fn ($term) => is_string($term) && trim($term) !== '' && mb_strlen($term) <= 200));
        if (!$terms) return [...$plan, 'results' => [], 'limited' => false];
        $service=app(CatalogProductQuery::class);
        $filters=$service->normalize($filters);
        $candidates = $service->base($filters)->where(function ($q) use ($terms) {
            foreach ($terms as $term) {
                foreach (array_unique([$term, mb_strtoupper($term), mb_convert_case($term, MB_CASE_TITLE)]) as $variant) {
                    $escape = fn ($text) => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%';
                    foreach (['name','sku','brand','category','specifications'] as $field) $q->orWhereRaw("$field LIKE ? ESCAPE '!'", [$escape($variant)]);
                    // SQLite Eloquent JSON may escape Cyrillic; MySQL JSON stores Unicode.
                    $encoded = substr(json_encode($variant), 1, -1);
                    if ($encoded !== $variant) $q->orWhereRaw("specifications LIKE ? ESCAPE '!'", [$escape($encoded)]);
                }
            }
        })->orderBy('id')->cursor()->filter(fn($p)=>$service->matches($p,$filters))->take(251)->collect();
        $results = [];
        foreach ($candidates->take(250) as $product) {
            $fields = [['label'=>'Название','value'=>$product->name], ['label'=>'Артикул','value'=>$product->sku], ['label'=>'Бренд','value'=>$product->brand], ['label'=>'Категория','value'=>$product->category]];
            foreach ($product->specifications ?? [] as $row) if (is_array($row) && isset($row['name'],$row['value'])) $fields[] = ['label'=>(string)$row['name'], 'value'=>(string)$row['value']];
            $evidence = []; $matched = [];
            foreach ($terms as $term) foreach ($fields as $field) {
                $text = $field['label'].': '.($field['value'] ?? '');
                $found = ctype_digit($term) ? preg_match('/(?<![\p{L}\p{N}])'.preg_quote($term,'/').'(?![\p{L}\p{N}])/u', $text) : mb_stripos($text, $term) !== false;
                if ($found && filled($field['value'])) { $matched[] = $term; $evidence[] = ['term'=>$term, ...$field]; break; }
            }
            if (!$matched) continue;
            $results[] = ['id'=>$product->id, 'url'=>'/admin/products/'.$product->id.'/edit', 'name'=>$product->name, 'sku'=>$product->sku,
                'price'=>$product->price, 'currency'=>$product->currency, 'availability'=>$product->availability,
                'stock_free'=>$product->stock_free, 'stock_transit'=>$product->stock_transit, 'is_active'=>$product->is_active,
                'matched'=>$matched, 'missing'=>array_values(array_diff($terms,$matched)), 'evidence'=>$evidence];
        }
        usort($results, fn ($a,$b) => count($b['matched']) <=> count($a['matched']) ?: $a['id'] <=> $b['id']);
        return [...$plan, 'terms'=>$terms, 'applied_filters'=>$filters, 'results'=>array_slice($results,0,20), 'limited'=>$candidates->count()>250 || count($results)>20];
    }
}
