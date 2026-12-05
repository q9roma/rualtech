<?php
namespace App\Admin\Ai;

use App\Models\Product;

/** One admission/normalization boundary after every extraction path. No network calls. */
final class CatalogSpecificationContract
{
    public const VERSION = 'fact-contract-2026-11-16-v2';

    /** Keep the model's reviewed meaning for the SAME source assertion, not the fallback's raw label. */
    public function mergeReviewed(array $rows,array $fallback):array
    {
        $label=fn($v)=>mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$v)));
        $mapped=[];
        foreach($rows as $row)if(($row['method']??null)==='model_reviewed')foreach($row['evidence'] as $proof)
            if(isset($proof['original_name'],$proof['original_value']))$mapped[$proof['source_id'].'|'.$label($proof['original_name']).'|'.$label($proof['original_value'])]=true;
        foreach($fallback as $row){
            $remaining=array_filter($row['evidence'],fn($proof)=>!isset($mapped[$proof['source_id'].'|'.$label($proof['original_name']??'').'|'.$label($proof['original_value']??'')]));
            if($remaining){$row['evidence']=array_values($remaining);$rows[]=$row;}
        }
        return $rows;
    }

    public function rejection(Product $product, array $row, array $sources): ?string
    {
        if (CatalogSpecificationCandidates::nonSpecification($row['name'], $row['value'])) return 'non_property';
        if (CatalogSpecificationCandidates::commercial($row['name'], $row['value'])) return 'commercial';
        if (app(CatalogSpecificationSchema::class)->isCoreField($product, $row['name'], $row['value'])) return 'core_field';
        if (($row['method'] ?? '') === 'manual') return null;
        if (empty($row['evidence'])) return 'missing_evidence';
        foreach ($row['evidence'] as $proof) {
            $source = collect($sources)->firstWhere('knowledge_id', $proof['source_id']);
            if (!$source || empty($proof['quote']) || !str_contains($source['text'], $proof['quote'])) return 'changed_evidence';
            if (CatalogIdentity::hasOtherVariants((string)$product->sku, $proof['quote'])) return 'ambiguous_product';
            // A multi-product page needs a local product anchor; document identity is insufficient.
            if (CatalogIdentity::hasOtherVariants((string)$product->sku, $source['text'])
                && !CatalogIdentity::matches((string)$product->sku, $proof['quote'])) return 'ambiguous_product';
        }
        return null;
    }

    public function finalize(Product $product, array $rows, array $sources, array $rejected = []): array
    {
        $parser = app(CatalogSpecificationSchema::class); $schema = $parser->forProduct($product); $merged = [];
        foreach ($rows as $row) {
            if ($reason = $this->rejection($product, $row, $sources)) { $rejected[] = ['name'=>$row['name'], 'reason'=>$reason]; continue; }
            if(preg_match('/^Микрофон$/iu',$row['name']) && preg_match('/шумоподавлен/iu',$row['value']))$row['name']='Шумоподавление микрофона';
            $rule = $parser->rule($row['name'], $schema);
            $value = $parser->normalize($row['value'], $rule, $row['name']);
            if ($value === null) { $rejected[] = ['name'=>$row['name'], 'reason'=>'ambiguous_or_invalid_value']; continue; }
            $row['normalization'] = ['original_value'=>$row['normalization']['original_value']??$row['evidence'][0]['original_value']??$row['value'], 'canonical_value'=>$value];
            $row['value'] = $value;
            if(preg_match('/^-?\d+(?:[.,]\d+)?\s+(г|кг|мм|см|ГБ|МБ|ТБ|Вт|В|Гц|МГц|ГГц|дБ|DPI|IPS|G|%)$/u',$value,$unit))$row['unit']=$unit[1];
            $row['key'] = $parser->key($row['name'], $schema);
            $row['condition'] = $row['condition'] ?? null;
            if(!$row['condition'] && preg_match('/(?:optional|опцион\w*|up to|до\s+\d|более\s+\d|^[<>])/iu',$value))$row['condition']=$value;
            $row['validation_version'] = self::VERSION;
            $row['product_id'] = $product->id; $row['sku'] = $product->sku;
            $row['value_status'] = 'candidate';
            $row['doubt'] = ($row['method'] ?? '') === 'model_reviewed'
                ? 'Интерпретация проверена моделью; правильность значения требует вашего выбора.'
                : 'Извлечено из исходного текста; проверьте смысл и условия по цитате.';
            $id = $row['key'].'|'.$value.'|'.($row['condition'] ?? '');
            $row['id'] = substr(hash('sha256', $id), 0, 24);
            if (isset($merged[$id])) $merged[$id]['evidence'] = array_values(array_unique([...$merged[$id]['evidence'], ...$row['evidence']], SORT_REGULAR));
            else $merged[$id] = $row;
        }
        $groups = []; foreach ($merged as $row) $groups[$row['key']][$row['value'].'|'.($row['condition'] ?? '')] = true;
        foreach ($merged as &$row) {
            $current = []; $names = [];
            foreach ($product->specifications ?? [] as $spec) if ($parser->key($spec['name'], $schema) === $row['key']) { $current[]=$spec['value']; $names[]=$spec['name']; }
            $same = $current && !array_filter($current, fn($v)=>$parser->normalize($v, $parser->rule($row['name'], $schema), $row['name']) !== $row['value']);
            $row['current_values']=$current; $row['matched_names']=$names;
            $row['status']=count($groups[$row['key']])>1?'source_conflict':($same?'unchanged':($current?'conflict':'add'));
        } unset($row);
        if (count($merged)>40) $rejected[]=['name'=>'Часть кандидатов не показана: лимит 40 строк', 'reason'=>'truncated'];
        return ['rows'=>array_slice(array_values($merged),0,40), 'rejected'=>$rejected];
    }
}
