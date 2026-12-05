<?php
namespace App\Admin;

use App\Http\Controllers\Admin\CatalogPhotoQueueController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Read-only, product-based overview. Candidates never count as assigned media. */
class CatalogImportPhotoOverview
{
    public function data(Request $request, array $ids, ?string $uploadId=null): array
    {
        return DB::transaction(fn()=>$this->readData($request,$ids,$uploadId));
    }

    private function readData(Request $request, array $ids, ?string $uploadId): array
    {
        $input=$request->validate(['category_id'=>'nullable|integer|min:0','assignment'=>'nullable|in:assigned,unassigned','status'=>'nullable|in:'.implode(',',CatalogPhotoQueueController::STATES),'search'=>'nullable|string|max:200','offset'=>'nullable|integer|min:0','limit'=>'nullable|integer|min:1|max:12']);
        $products=DB::table('products as p')->leftJoin('product_categories as c','c.id','=','p.catalog_category_id')->whereIn('p.id',$ids)->select('p.id','p.name','p.sku','p.brand','p.photos','p.catalog_category_id','c.name as category_name')->orderBy('p.id')->get();
        $tasks=\App\Support\CatalogPhotoProgress::representatives(DB::table('catalog_photo_tasks')->whereIn('product_id',$ids)->when($uploadId!==null,fn($q)=>\App\Support\CatalogPhotoSession::scope($q,$uploadId))->get(['id','product_id','status']));
        ['media'=>$media,'existingMedia'=>$existingMedia]=\App\Support\CatalogPhotoMedia::snapshot($products,$uploadId);
        $categories=[];$counts=[];
        foreach($products as $product){
            $images=$media[$product->id];
            $key=(int)($product->catalog_category_id??0);$state=$tasks->get($product->id)?->status??'not_started';
            $categories[$key]??=['id'=>$key,'name'=>$product->category_name??'Без категории','total'=>0,'assigned'=>0,'existing'=>0,'pending'=>0,'notStarted'=>0,'review'=>0,'failed'=>0];
            $categories[$key]['total']++;$categories[$key]['assigned']+=(int)(count($images)>0);
            $categories[$key]['existing']+=(int)(count($existingMedia[$product->id])>0);
            $categories[$key]['pending']+=(int)in_array($state,['queued','processing','retry'],true);
            $categories[$key]['notStarted']+=(int)($state==='not_started');
            $categories[$key]['review']+=(int)($state==='review');$categories[$key]['failed']+=(int)in_array($state,['failed','restricted'],true);
            $counts[$state]=($counts[$state]??0)+1;
        }
        $filtered=$products->filter(function($product)use($input,$media,$tasks){
            if(isset($input['category_id'])&&(int)($product->catalog_category_id??0)!==(int)$input['category_id'])return false;
            $assigned=count($media[$product->id])>0;
            if(($input['assignment']??'')==='assigned'&&!$assigned||($input['assignment']??'')==='unassigned'&&$assigned)return false;
            $state=$tasks->get($product->id)?->status??'not_started';
            $filter=$input['status']??'';
            if($filter && ($filter==='failed' ? !in_array($state,['failed','restricted'],true) : $state!==$filter))return false;
            $search=mb_strtolower(trim($input['search']??''));
            return $search===''||str_contains(mb_strtolower($product->name.' '.$product->sku.' '.$product->brand),$search);
        })->values();
        $offset=(int)($input['offset']??0);$limit=(int)($input['limit']??3);
        // The overview intentionally returns no product rows until a category is opened.
        $page=isset($input['category_id'])?$filtered->slice($offset,$limit):collect();
        $taskIds=$page->map(fn($p)=>$tasks->get($p->id)?->id)->filter()->values()->all();
        $detailRequest=$request->duplicate(['page'=>1]);
        $details=app(CatalogPhotoQueueController::class)->data($detailRequest,$page->pluck('id')->all(),false,12,$taskIds,$uploadId)['tasks']->getCollection()->keyBy('productId');
        $rows=$page->map(function($product)use($details,$media,$existingMedia){
            $task=$details->get($product->id)??['id'=>-$product->id,'productId'=>$product->id,'name'=>$product->name,'sku'=>$product->sku,'status'=>'not_started','images'=>[]];
            return [...$task,'name'=>$product->name,'sku'=>$product->sku,'assigned'=>count($media[$product->id])>0,'assignedImages'=>$media[$product->id],'existingImages'=>$existingMedia[$product->id],'hasExistingPhotos'=>count($existingMedia[$product->id])>0];
        })->values();
        return ['uploadId'=>$uploadId,'unit'=>'products','categories'=>array_values($categories),'assigned'=>array_sum(array_column($categories,'assigned')),
            'existing'=>count(array_filter($existingMedia,fn($images)=>count($images)>0)),
            'assignedImageCount'=>array_sum(array_map('count',$media)),
            'counts'=>$counts,...\App\Support\CatalogPhotoProgress::totals($counts),
            'tasks'=>['data'=>$rows,'total'=>$filtered->count(),'current_page'=>(int)floor($offset/3)+1,'last_page'=>max(1,(int)ceil($filtered->count()/3))]];
    }
}
