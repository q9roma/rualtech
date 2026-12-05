<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\{ShouldQueue,ShouldBeEncrypted};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\{Auth,Cache,DB,Gate};
use App\Models\{Product,User,CatalogConversation};
use App\Admin\Ai\{CatalogWebPhotos,CatalogWebPhotoSearch};
use App\Support\{ApprovedProductMedia,CatalogPhotoAssignment};
final class FindCatalogWebPhoto implements ShouldQueue,ShouldBeEncrypted {
    use Queueable;
    public int $tries=1;
    public int $timeout=240;
    public function __construct(public int $taskId){}
    public function handle():void {
        $task=DB::table('catalog_photo_tasks')->find($this->taskId);if(!$task || !str_starts_with($task->upload_id,'web:') || $task->status!=='queued')return;
        $payload=json_decode($task->payload,true);$lock=Cache::lock('catalog-web-photo-product:'.$task->product_id,270);
        if(!$lock->get()){$this->finish('failed',['error'=>'Поиск этого товара уже выполняется. Повторный запрос не отправлен.']);return;}
        $previous=Auth::user();
        try {
            if(!DB::table('catalog_photo_tasks')->where('id',$task->id)->where('status','queued')->update(['status'=>'processing','attempts'=>1,'updated_at'=>now()]))return;
            $user=User::findOrFail($payload['web_user_id']);Auth::setUser($user);
            CatalogConversation::where('user_id',$user->id)->findOrFail($payload['web_conversation_id']);
            $product=Product::findOrFail($task->product_id);Gate::authorize('update',$product);
            foreach(CatalogWebPhotos::identity($product) as $key=>$value)if(($payload[$key]??null)!==$value)throw new \RuntimeException('Данные товара изменились. Подготовьте новый поиск.');
            if($product->photos!==null || ApprovedProductMedia::files($product)){$this->finish('preserved',[]);return;}
            $result=app(CatalogWebPhotoSearch::class)->run($product);
            CatalogConversation::where('user_id',$user->id)->findOrFail($payload['web_conversation_id']);
            $product->refresh();Gate::authorize('update',$product);
            foreach(['name','brand','sku'] as $key)if((string)$product->$key!==$payload[$key])throw new \RuntimeException('Данные товара изменились во время поиска.');
            if($product->photos!==null || ApprovedProductMedia::files($product)){$this->finish('preserved',$result);return;}
            $this->finish($result['status'],$result);
            if($result['status']==='ready'){
                if(app(CatalogPhotoAssignment::class)->assign($task->id)){$result['web_added']=true;DB::table('catalog_photo_tasks')->where('id',$task->id)->update(['result'=>json_encode($result,JSON_UNESCAPED_UNICODE)]);}
                elseif(DB::table('catalog_photo_tasks')->where('id',$task->id)->value('status')==='ready')$this->finish('review',$result);
            }
        }catch(\Throwable $error){$this->finish('failed',['error'=>'Поиск не завершён. '.$error->getMessage()]);}
        finally {if($previous)Auth::setUser($previous);else Auth::forgetUser();$lock->release();}
    }
    private function finish(string $status,array $result):void {DB::table('catalog_photo_tasks')->where('id',$this->taskId)->update(['status'=>$status,'result'=>json_encode($result,JSON_UNESCAPED_UNICODE),'error'=>$result['error']??null,'available_at'=>null,'updated_at'=>now()]);}
    public function failed(?\Throwable $error):void {$this->finish('failed',['error'=>'Поиск остановился до завершения. Автоматического платного повтора нет.']);}
}
