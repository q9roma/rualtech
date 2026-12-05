<?php
namespace App\Admin\Ai;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
final class CatalogSupplierContext {
    private const FIELDS=['Описание','description','Description','Характеристики','Спецификация','specifications','Specifications','Ссылка на товар','product_url','url'];
    private static function decode(string $v):string {return html_entity_decode(str_replace(['\\/','\\n','\\r','\\t'],['/',"\n","\r","\t"],$v),ENT_QUOTES|ENT_HTML5,'UTF-8');}
    private static function text(string $v):string {
        $v=preg_replace('~<(script|style|iframe|object)\b[^>]*>.*?</\1\s*>~is','',self::decode($v));
        $v=preg_replace('~</?(?:p|div|br|tr|li)\b[^>]*>~i',"\n",$v);
        return mb_substr(trim(preg_replace('/[ \t]+/u',' ',strip_tags($v))),0,6000);
    }
    public static function safeUrl(string $url):bool {
        $p=parse_url($url);$h=strtolower($p['host']??'');
        return ($p['scheme']??'')==='https' && !isset($p['user']) && !isset($p['pass']) && (!isset($p['port'])||$p['port']===443)
            && strlen($url)<=2048 && str_contains($h,'.') && !filter_var($h,FILTER_VALIDATE_IP) && !preg_match('/(?:^|\.)(?:localhost|local|internal|test|invalid)$/i',$h);
    }
    private static function mixedVariant(string $text,string $sku):bool {
        $text=preg_replace('~https?://[^\s<>]+~iu','',$text);
        $canonical=preg_replace('/[\s_]+/u','-',trim($sku));
        if(!preg_match('/^([^\d]+)\d/u',$canonical,$prefix))return false;
        $parts=preg_split('/[-]+/u',rtrim($prefix[1],'-'));
        $start=implode('[\\s_-]*',array_map(fn($v)=>preg_quote($v,'/'),$parts));
        preg_match_all('/(?<![\pL\pN])'.$start.'[\\s_-]*\d[\pL\pN.\/_-]*/iu',$text,$codes);
        $norm=fn($v)=>mb_strtolower(preg_replace('/[\s_]+/u','-',rtrim($v,'.')));
        return (bool)array_filter($codes[0],fn($v)=>$norm($v)!==$norm($canonical));
    }
    public function forProduct(Product $p):array {
        if(!$p->exists || trim((string)$p->sku)==='' || trim((string)$p->brand)==='')return [];
        $norm=fn($v)=>mb_strtolower(trim(preg_replace('/[\s_\-]+/u',' ',(string)$v)));
        $brands=array_map($norm,[$p->brand,...config('catalog-research.brand_aliases.'.mb_strtolower($p->brand),[])]);
        $result=[];$used=0;$profiles=[];
        foreach(DB::table('catalog_source_products')->where('product_id',$p->id)->whereNotNull('supplier_data')->orderByDesc('updated_at')->orderByDesc('id')->limit(20)->get() as $row){
            if(isset($profiles[$row->source]))continue;$profiles[$row->source]=true;
            if($row->missing_since!==null)continue;
            $d=json_decode($row->supplier_data,true);if(!is_array($d))continue;
            $sku=$d['Артикул']??$d['sku']??null;$brand=$d['Бренд']??$d['brand']??null;
            if(!is_string($sku)||!is_string($brand)||$norm($sku)!==$norm($p->sku)||!in_array($norm($brand),$brands,true))continue;
            $materials=[];$links=[];
            foreach(self::FIELDS as $field){
                $v=$d[$field]??null;
                if(is_array($v)){$parts=[];foreach(array_slice($v,0,30,true) as $name=>$item){
                    if(is_array($item)&&isset($item['name'],$item['value'])&&is_scalar($item['name'])&&is_scalar($item['value']))$parts[]=$item['name'].': '.$item['value'];
                    elseif(is_string($name)&&is_scalar($item))$parts[]=$name.': '.$item;
                }$v=implode("\n",$parts);}
                if(!is_string($v)||trim($v)==='')continue;
                $raw=self::decode(mb_substr($v,0,12000));if(self::mixedVariant(self::text($v),(string)$p->sku))continue;
                $raw=preg_replace('~<(script|style|iframe|object)\b[^>]*>.*?</\1\s*>~is','',$raw);preg_match_all('~https://[^\s<>"\'\)]+~iu',$raw,$m);
                foreach($m[0] as $url){$url=rtrim($url,',.;');if(self::safeUrl($url))$links[$url]=['url'=>$url,'field'=>$field,'status'=>'candidate'];if(count($links)>=5)break;}
                $text=trim(preg_replace('~https?://[^\s<>]+~iu','',self::text($v)));
                $text=implode("\n",array_filter(preg_split('/\R/u',$text),fn($line)=>!preg_match('/(?:цена|price|остаток|остатки|stock|supplier[_ ]?id|внутренний\s+id|стоимость|склад|предоплат|скидк)/iu',$line)));
                if($text!=='')$materials[]=['field'=>$field,'text'=>$text];
            }
            if(!$materials&&!$links)continue;
            $length=mb_strlen(json_encode($materials,JSON_UNESCAPED_UNICODE));if($used+$length>8000)continue;$used+=$length;
            $result[]=['kind'=>'supplier_material','verification'=>'identity_matched_facts_unverified','product_id'=>$p->id,'sku'=>$p->sku,
                'provenance'=>['table'=>'catalog_source_products','row_id'=>$row->id,'source'=>$row->source,'supplier_id'=>$row->supplier_id,'updated_at'=>$row->updated_at,
                    'identity_fields'=>['Артикул/sku','Бренд/brand'],'content_hash'=>hash('sha256',json_encode([$materials,$links],JSON_UNESCAPED_UNICODE))],
                'materials'=>$materials,'links'=>array_values($links)];
            if(count($result)>=3)break;
        }return $result;
    }
    public function officialCandidates(Product $p,array $materials):array {
        if(!array_filter($materials,fn($m)=>!empty($m['links'])))return [];
        $domains=app(CatalogManufacturer::class)->domains($p);$result=[];
        foreach($materials as $material)foreach($material['links'] as $link){$host=strtolower(parse_url($link['url'],PHP_URL_HOST)??'');
            if(!array_filter($domains,fn($d)=>$host===$d||str_ends_with($host,'.'.$d)))continue;
            $result[$link['url']]=['url'=>$link['url'],'title'=>'Ссылка из материала поставщика','provenance'=>['kind'=>'supplier_link','supplier'=>$material['provenance'],'field'=>$link['field'],'discovery_only'=>true]];
        }return array_slice(array_values($result),0,2);
    }
    public function forGeneration(array $materials):array {
        // Supplier text may reach generation as unverified context for draft writing.
        // It is never treated as manufacturer-verified evidence.
        $out=[];
        foreach($materials as $material){
            foreach($material['materials']??[] as $row){
                $text=trim((string)($row['text']??''));
                if($text==='')continue;
                $out[]=['field'=>$row['field']??'supplier','text'=>mb_substr($text,0,4000),
                    'verification'=>$material['verification']??'identity_matched_facts_unverified',
                    'source'=>$material['provenance']['source']??null];
                if(count($out)>=6)return $out;
            }
        }
        return $out;
    }
}
