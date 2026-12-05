<?php
namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB,Storage};

/** Current valid galleries, attributed only through explicit task provenance. */
final class CatalogPhotoMedia
{
    public static function snapshot(Collection $products, ?string $uploadId): array
    {
        $approved=DB::table('catalog_approved_media')->whereIn('product_id',$products->pluck('id'))->get()->keyBy('product_id');
        $assignmentTasks=DB::table('catalog_photo_tasks')->whereIn('id',$approved->pluck('task_id'))->get(['id','product_id','upload_id','payload'])->keyBy('id');
        $media=[];$existingMedia=[];
        foreach($products as $product){
            $images=[];
            if($product->photos!==null){
                foreach(json_decode($product->photos,true)??[] as $index=>$path)if(is_string($path)&&str_starts_with($path,'product-photos/')&&Storage::disk('local')->exists($path))$images[]=['url'=>route('products.photo',[$product->id,$index]),'source'=>'Загружено в карточке','width'=>0,'height'=>0,'flags'=>[]];
            }elseif($record=$approved->get($product->id)){
                $identity=json_decode($record->identity,true)??[];
                if(collect(['name','brand','sku'])->every(fn($key)=>($identity[$key]??'')===(string)$product->$key)){
                    $valid=array_values(array_filter(json_decode($record->images,true)??[],fn($image)=>ApprovedProductMedia::valid($image)));
                    foreach($valid as $index=>$image)$images[]=['url'=>url('/admin/products/'.$product->id.'/assigned-photo/'.$index),'source'=>$image['source']??'','width'=>$image['width']??0,'height'=>$image['height']??0,'flags'=>[]];
                }
            }
            $record=$approved->get($product->id);
            $origin=$record?$assignmentTasks->get($record->task_id):null;
            $belongs=$uploadId===null || ($product->photos===null && $origin && (int)$origin->product_id===(int)$product->id && \App\Support\CatalogPhotoSession::owns($origin,$uploadId));
            $existingMedia[$product->id]=$belongs?[]:$images;
            $images=$belongs?$images:[];
            $media[$product->id]=$images;
        }
        return ['media'=>$media,'existingMedia'=>$existingMedia,'metrics'=>[
            'assigned'=>count(array_filter($media,fn($images)=>count($images)>0)),
            'existing'=>count(array_filter($existingMedia,fn($images)=>count($images)>0)),
            'assignedImageCount'=>array_sum(array_map('count',$media)),
        ]];
    }
}
