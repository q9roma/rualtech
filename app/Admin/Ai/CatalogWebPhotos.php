<?php
namespace App\Admin\Ai;
use App\Models\{Product,CatalogConversation};
use Illuminate\Support\Facades\{Cache,DB,Gate};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
final class CatalogWebPhotos {
    private function key(string $id):string{return 'catalog-web-photos:v1:'.$id;}
    public function save(array $entry):void {Cache::put($this->key($entry['id']),$entry,now()->addDays(30));}
    public function owned(string $id,CatalogConversation $conversation):array {
        $entry=Cache::get($this->key($id));abort_unless($entry && (int)$entry['user_id']===(int)$conversation->user_id && $entry['conversation_id']===$conversation->id,404);return $entry;
    }
    public static function identity(Product $p):array {return ['id'=>$p->id,'name'=>(string)$p->name,'brand'=>(string)$p->brand,'sku'=>(string)$p->sku,'ean'=>'','ean_conflict'=>false];}
    private function assertAvailable():void {
        if(!CatalogResearch::imagesConfigured())throw ValidationException::withMessages(['search'=>'Интернет-поиск фотографий недоступен: серверный ключ поиска не настроен. Запросы не отправлены.'])->status(503);
    }
    public function prepare(CatalogConversation $conversation,array $ids,?string $importId=null):array {
        Gate::authorize('viewAny',Product::class);$this->assertAvailable();$ids=array_values(array_unique(array_map('intval',$ids)));
        if(!$ids)throw ValidationException::withMessages(['product_ids'=>'Сначала выберите конкретные товары.']);
        $products=Product::whereIn('id',$ids)->get();abort_unless($products->count()===count($ids),422);
        $identities=[];foreach($products as $p){Gate::authorize('update',$p);$identities[$p->id]=self::identity($p);}
        $entry=['id'=>(string)Str::uuid(),'user_id'=>$conversation->user_id,'conversation_id'=>$conversation->id,'import_id'=>$importId,'identities'=>$identities,'status'=>'selection','task_ids'=>[]];$this->save($entry);
        return ['kind'=>'web_photo_request','request_id'=>$entry['id'],'count'=>count($ids),'url'=>'/admin/assistant/conversations/'.$conversation->id.'/web-photos/'.$entry['id'],'note'=>'Отметьте товары вручную и подтвердите поиск. Уже назначенные фотографии сохранятся.'];
    }
    public function start(CatalogConversation $conversation,string $id,array $ids):array {
        return Cache::lock($this->key($id).':start',30)->block(3,function()use($conversation,$id,$ids){
            $entry=$this->owned($id,$conversation);$ids=array_values(array_unique(array_map('intval',$ids)));sort($ids);
            if(!$ids || array_diff($ids,array_keys($entry['identities'])))throw ValidationException::withMessages(['product_ids'=>'Отметьте конкретные товары из этого списка.']);
            if($entry['status']!=='selection'){abort_unless(($entry['selected_ids']??[])===$ids,409);return $entry;}
            $this->assertAvailable();
            $tasks=DB::transaction(function()use($entry,$ids){
                $tasks=[];foreach(Product::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get() as $p){
                    Gate::authorize('update',$p);abort_unless(self::identity($p)===$entry['identities'][$p->id],409,'Данные товара изменились. Подготовьте новый поиск.');
                    $payload=self::identity($p);$payload['web_user_id']=$entry['user_id'];$payload['web_conversation_id']=$entry['conversation_id'];
                    if(!empty($entry['import_id']))$payload['web_import_id']=$entry['import_id'];
                    $hash=hash('sha256','web:'.$entry['id'].':'.$p->id);
                    $preserved=$p->photos!==null || \App\Support\ApprovedProductMedia::files($p);
                    DB::table('catalog_photo_tasks')->insertOrIgnore(['product_id'=>$p->id,'identity_hash'=>$hash,'upload_id'=>'web:'.$entry['id'],'payload'=>json_encode($payload,JSON_UNESCAPED_UNICODE),'status'=>$preserved?'preserved':'queued','attempts'=>0,'created_at'=>now(),'updated_at'=>now()]);
                    $tasks[]=DB::table('catalog_photo_tasks')->where('identity_hash',$hash)->value('id');
                }
                abort_unless(count($tasks)===count($ids),409);
                foreach($tasks as $task)\App\Jobs\FindCatalogWebPhoto::dispatch($task)->onConnection('database')->onQueue('catalog-web-photos');
                return $tasks;
            });
            abort_unless(count($tasks)===count($ids),409);
            $entry['selected_ids']=$ids;$entry['task_ids']=$tasks;$entry['status']='running';$this->save($entry);
            return $entry;
        });
    }
}
