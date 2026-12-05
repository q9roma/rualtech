<?php
namespace App\Admin\Ai;
use App\Models\Product;
use App\Support\{CatalogWebImage,ApprovedProductMedia};
use Illuminate\Support\Facades\DB;
class CatalogWebPhotoSearch {
    public function run(Product $product):array {
        $response=app(CatalogResearch::class)->searchImages($product);$candidates=[];$sources=[];
        foreach($response['results']??[] as $row){
            $url=$row['url']??'';$text=($row['title']??'').' '.($row['content']??'').' '.($row['raw_content']??'');
            if(!CatalogSupplierContext::safeUrl($url)||!$this->matches($product,$text))continue;
            $official=app(CatalogManufacturer::class)->official($product,$url);
            $exact=$official && $this->matches($product,($row['title']??'')) && !CatalogIdentity::hasOtherVariants($product->sku,$text);
            $sources[]=['url'=>$url,'title'=>$row['title']??'','official'=>$official];
            // Only images explicitly embedded in the exact product page qualify for automatic assignment.
            preg_match_all('~!\[([^\]]*)\]\((https://[^\s)]+)\)~u',$row['raw_content']??'',$embedded);
            foreach($embedded[2]??[] as $index=>$image){$caption=$embedded[1][$index];$identified=CatalogIdentity::matches($product->sku,$caption) && !CatalogIdentity::hasOtherVariants($product->sku,$caption);if(!$identified)continue;$candidates[$image]=['url'=>$image,'source'=>$url,'identity'=>$exact?'confirmed':'review'];}
            foreach($row['images']??[] as $image){$image=is_string($image)?$image:($image['url']??'');if($image&&!isset($candidates[$image]))$candidates[$image]=['url'=>$image,'source'=>$url,'identity'=>'review'];}
        }
        foreach($response['images']??[] as $image){
            if(!is_array($image))continue;
            $description=$image['description']??'';
            if(!$this->matches($product,$description) && !(($response['provider']??'')==='yandex' && $this->matchesImageUrl($product,$description)))continue;
            $url=$image['url']??'';$source=$image['source']??'';
            if(!isset($candidates[$url]))$candidates[$url]=['url'=>$url,'source'=>CatalogSupplierContext::safeUrl($source)?$source:'Веб-поиск — требуется проверка модели','identity'=>'review'];
        }
        $images=[];$errors=[];
        foreach(array_slice(array_values($candidates),0,3) as $candidate){
            try {
                $image=[...app(CatalogWebImage::class)->fetch($candidate['url']),...$candidate];
                $shared=DB::table('catalog_approved_media')->where('product_id','!=',$product->id)->where('images','like','%'.$image['file'].'%')->exists();
                if($shared){$image['flags'][]='shared_across_models';$image['identity']='review';}
                if(!empty($image['flags']))$image['identity']='review';
                $images[]=$image;
            }catch(\Throwable){$errors[]='Не удалось безопасно загрузить изображение.';}
        }
        $confirmed=array_values(array_filter($images,fn($image)=>$image['identity']==='confirmed' && ApprovedProductMedia::valid($image)));
        return ['status'=>$confirmed?'ready':($images?'review':($errors?'failed':'not_found')),'images'=>$confirmed?:$images,'sources'=>$sources,'errors'=>$errors,'usage'=>$response['usage']??[],'review_reason'=>$images&&!$confirmed?'Проверьте точную модель и качество перед назначением.':null];
    }
    private function matches(Product $p,string $text):bool {return trim((string)$p->sku)!=='' && trim((string)$p->brand)!=='' && CatalogIdentity::matches($p->sku,$text) && mb_stripos($text,$p->brand)!==false;}
    private function matchesImageUrl(Product $p,string $text):bool {
        if(trim((string)$p->sku)===''||trim((string)$p->brand)===''||mb_stripos($text,$p->brand)===false)return false;
        // URL slugs replace SKU separators; keep every model/capacity token.
        // This only admits candidates for manual review, never auto-assignment.
        $parts=preg_split('~[\s_/-]+~u',trim($p->sku));
        return (bool)preg_match('~(?<![\pL\pN])'.implode('[\s_/-]+',array_map(fn($v)=>preg_quote($v,'~'),$parts)).'(?![\pL\pN])~iu',$text);
    }
}
