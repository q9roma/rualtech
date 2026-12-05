<?php
namespace App\Admin;

use App\Models\Product;

/** Brands are product text fields, not independently created catalog entities. */
class CatalogImportBrands
{
    private function normalize(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u',' ',$value)));
    }

    public function compare(array $brands): array
    {
        $catalog=Product::whereNotNull('brand')->distinct()->pluck('brand')->all();
        $known=[];foreach($catalog as $name)$known[$this->normalize($name)][]=$name;
        $families=[...config('catalog-research.brand_aliases',[]),'Microsoft'=>['микрософт','майкрософт']];
        return array_map(function($brand)use($known,$families){
            $key=$this->normalize($brand);$matches=$known[$key]??[];$status=$matches?'existing':'not_found';
            if(!$matches)foreach($families as $canonical=>$aliases){
                $family=array_map(fn($v)=>$this->normalize($v),[$canonical,...$aliases]);
                if(in_array($key,$family,true))foreach($family as $alias)$matches=[...$matches,...($known[$alias]??[])];
            }
            if(!$matches){
                $loose=fn($s)=>preg_replace('/[\s\pP\pS]+/u','',$s);
                foreach($known as $candidate=>$names)if($loose($candidate)===$loose($key))$matches=[...$matches,...$names];
            }
            if($status==='not_found'&&$matches)$status='ambiguous';
            return ['name'=>$brand,'catalog_status'=>$status,'catalog_matches'=>array_values(array_unique($matches)),
                'entity_created'=>false,'reason'=>$status==='ambiguous'?'alias_requires_confirmation':($status==='not_found'?'not_found_in_product_brands':'normalized_exact')];
        },array_values(array_unique($brands)));
    }

    public function preview(array $rows,array $details,array $comparison): array
    {
        $byRow=array_column($rows,null,'row');$created=[];
        foreach($details as $detail)if($detail['operation']==='created_drafts'){
            $brand=$byRow[$detail['row']]['brand']??'';$created[$brand]=($created[$brand]??0)+1;
        }
        return array_map(fn($b)=>[...$b,'planned_new_products'=>$created[$b['name']]??0,
            'will_appear_in_catalog'=>$b['catalog_status']==='not_found'&&($created[$b['name']]??0)>0],$comparison);
    }
}
