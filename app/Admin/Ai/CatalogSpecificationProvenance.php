<?php
namespace App\Admin\Ai;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

/** Keep manually accepted candidates out of the description generator's trusted facts. */
final class CatalogSpecificationProvenance
{
    public function separate(Product $product,array $specifications):array
    {
        $schema=app(CatalogSpecificationSchema::class);$rules=$schema->forProduct($product);$decisions=[];
        foreach(DB::table('catalog_product_events')->where('product_id',$product->id)->whereIn('kind',['specifications_proposal_applied','edited'])->orderByDesc('id')->cursor() as $event){
            $rows=json_decode($event->context,true)['rows']??[];
            if($event->kind==='edited'){
                $change=json_decode($event->changes,true)['specifications']??null;
                if(!$change)continue;
                $decode=fn($value)=>is_array($value)?$value:(json_decode($value??'[]',true)??[]);
                $before=$decode($change['before']);
                $rows=array_map(fn($row)=>[...$row,'acceptance'=>'manual'],array_values(array_filter($decode($change['after']),fn($row)=>!in_array($row,$before,true))));
            }
            foreach($rows as $row){
                $key=$schema->key($row['name'],$rules);
                if(!isset($decisions[$key]))$decisions[$key]=$row;
            }
        }
        $trusted=[];$unverified=[];
        foreach($specifications as $spec){
            $row=$decisions[$schema->key($spec['name'],$rules)]??null;
            if(($row['acceptance']??null)!=='manual'){$trusted[]=$spec;continue;}
            $proof=$row['evidence'][0]??[];
            // A later value must not inherit a quote attached to an earlier value.
            if(($row['value']??null)!==$spec['value'])$proof=[];
            $unverified[]=['scope'=>'manual_catalogue','official'=>false,'url'=>$proof['url']??null,
                'excerpt'=>'Выбрано пользователем, независимо не подтверждено: '.$spec['name'].': '.$spec['value'].'.'.(!empty($proof['quote'])?"\nИсходная цитата: ".$proof['quote']:'')];
        }
        return ['specifications'=>$trusted,'unverified_context'=>$unverified];
    }
}
