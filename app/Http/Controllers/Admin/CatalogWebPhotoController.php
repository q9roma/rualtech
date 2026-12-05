<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{CatalogConversation,Product};
use App\Admin\Ai\CatalogWebPhotos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache,DB,Gate};
final class CatalogWebPhotoController extends Controller {
    private function conversation(Request $r,string $id):CatalogConversation {Gate::authorize('viewAny',Product::class);return CatalogConversation::where('user_id',$r->user()->id)->findOrFail($id);}
    public function prepare(Request $r,string $conversation,CatalogWebPhotos $photos){
        $c=$this->conversation($r,$conversation);$data=$r->validate(['import_id'=>'nullable|uuid','product_ids'=>'required|array|min:1','product_ids.*'=>'required|integer|min:1','all'=>'prohibited','category'=>'prohibited']);
        if(!empty($data['import_id'])){
            $upload=\App\Models\CatalogPriceUpload::where('conversation_id',$c->id)->where('user_id',$r->user()->id)->where('status','completed')->findOrFail($data['import_id']);
            abort_if(array_diff($data['product_ids'],app(\App\Admin\CatalogRelease::class)->photoScope($upload)),422,'Товары не входят в этот импорт.');
        }
        $known=$c->state['known_ids']??[];
        foreach($c->history??[] as $turn){foreach($turn['attachments']??[] as $p)$known[]=$p['id'];foreach($turn['cards']??[] as $card){foreach($card['products']??[] as $p)$known[]=$p['id'];if(isset($card['product']['id']))$known[]=$card['product']['id'];}}
        if(array_diff($data['product_ids'],$known))foreach(\App\Models\CatalogPriceUpload::where('conversation_id',$c->id)->where('user_id',$r->user()->id)->where('status','completed')->get() as $upload)$known=[...$known,...app(\App\Admin\CatalogRelease::class)->photoScope($upload)];
        abort_if(array_diff($data['product_ids'],$known),422,'Сначала найдите товары в этом чате.');
        return Cache::lock('catalog-conversation-'.$c->id,100)->block(1,function()use($photos,$c,$data){
            $c->refresh();$card=$photos->prepare($c,$data['product_ids'],$data['import_id']??null);$turn=\App\Admin\Ai\CatalogChat::answered(['user'=>'Найти фотографии для этих товаров','answer'=>$card['note'],'cards'=>[$card]]);
            $state=$c->state;$state['turns'][]=$turn;$history=$c->history??[];$history[]=\App\Admin\Ai\CatalogChat::visible(['turns'=>[$turn]])[0];$c->update(['state'=>$state,'history'=>$history]);
            return response()->json(['card'=>$card,'turn'=>$turn]);
        });
    }
    public function show(Request $r,string $conversation,string $id,CatalogWebPhotos $photos){
        $c=$this->conversation($r,$conversation);$entry=$photos->owned($id,$c);
        $r->validate(['page'=>'nullable|integer|min:1','search'=>'nullable|string|max:200','category'=>'nullable|integer|min:0']);
        if($entry['status']==='selection'){
            $query=Product::whereIn('id',array_keys($entry['identities']));
            $categories=\App\Models\ProductCategory::whereIn('id',(clone $query)->pluck('catalog_category_id')->filter())->orderBy('name')->get(['id','name']);
            if($r->filled('category'))$query->where('catalog_category_id',$r->integer('category'));
            if($search=trim($r->string('search')->value())){$pattern='%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%';$query->where(fn($q)=>$q->whereRaw("name LIKE ? ESCAPE '!'",[$pattern])->orWhereRaw("sku LIKE ? ESCAPE '!'",[$pattern]));}
            $rows=$query->orderBy('id')->paginate(20)->through(function($p){Gate::authorize('update',$p);return ['id'=>$p->id,'name'=>$p->name,'sku'=>$p->sku,'brand'=>$p->brand,'category_id'=>$p->catalog_category_id,'has_photos'=>$p->photos!==null || (bool)\App\Support\ApprovedProductMedia::files($p)];});
            return response()->json(['status'=>'selection','available'=>\App\Admin\Ai\CatalogResearch::imagesConfigured(),'unavailable_reason'=>\App\Admin\Ai\CatalogResearch::imagesConfigured()?null:'Интернет-поиск фотографий временно недоступен. Серверный ключ Tavily не настроен.','total'=>count($entry['identities']),'products'=>$rows,'categories'=>$categories,'selected_ids'=>[]])->header('Cache-Control','no-store');
        }
        $tasks=DB::table('catalog_photo_tasks')->whereIn('id',$entry['task_ids'])->get();
        $pending=$tasks->whereIn('status',['queued','processing'])->count();$found=0;$added=0;
        foreach($tasks as $task){$result=json_decode($task->result??'{}',true);if(!empty($result['images']))$found++;if($task->status==='preserved' && DB::table('catalog_approved_media')->where('product_id',$task->product_id)->where('task_id',$task->id)->exists())$added++;}
        $data=app(CatalogPhotoQueueController::class)->data($r,null,false,3,$entry['task_ids']);
        return response()->json([...$data,'status'=>$pending?'running':'completed','selected_ids'=>$entry['selected_ids'],'found'=>$found,'added'=>$added,'not_found'=>$tasks->where('status','not_found')->count(),'errors'=>$tasks->where('status','failed')->count(),'preserved'=>$tasks->where('status','preserved')->count()-$added])->header('Cache-Control','no-store');
    }
    public function start(Request $r,string $conversation,string $id,CatalogWebPhotos $photos){
        $c=$this->conversation($r,$conversation);$data=$r->validate(['confirmed'=>'required|accepted','product_ids'=>'required|array|min:1','product_ids.*'=>'required|integer|min:1','all'=>'prohibited','selection'=>'prohibited','category'=>'prohibited']);
        $entry=$photos->start($c,$id,$data['product_ids']);return response()->json(['status'=>$entry['status'],'selected_ids'=>$entry['selected_ids']],202);
    }
}
