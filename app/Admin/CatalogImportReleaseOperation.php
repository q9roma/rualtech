<?php
namespace App\Admin;
use App\Models\CatalogPriceUpload;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
final class CatalogImportReleaseOperation {
    public static function key(string $id):string{return 'catalog-release-operation:'.$id;}
    public static function latest(string $upload):?array {$id=Cache::get('catalog-release-latest:'.$upload);return $id?Cache::get(self::key($id)):null;}
    public static function register(CatalogPriceUpload $upload,string $action,array $input):array {
        return Cache::lock('catalog-release-enqueue:'.$upload->id,10)->block(3,function()use($upload,$action,$input){
            $fingerprint=hash('sha256',json_encode([$action,$input]));$previous=self::latest($upload->id);
            if($previous&&(($previous['fingerprint']===$fingerprint&&$previous['status']==='completed')||$previous['status']==='running'))return $previous;
            $id=(string)Str::uuid();$state=['id'=>$id,'upload_id'=>$upload->id,'user_id'=>$upload->user_id,'action'=>$action,'fingerprint'=>$fingerprint,'status'=>'running'];
            Cache::put(self::key($id),$state,now()->addDay());Cache::put('catalog-release-latest:'.$upload->id,$id,now()->addDay());
            try{\App\Jobs\RunCatalogImportRelease::dispatch($id,$upload->user_id,$upload->conversation_id,$upload->id,$action,$input)->onConnection('database')->onQueue('catalog-release');}
            catch(\Throwable $error){self::finish($id,null,'Не удалось запустить действие.');throw $error;}
            return $state;
        });
    }
    public static function finish(string $id,?array $result,?string $error=null):void {
        if($state=Cache::get(self::key($id)))Cache::put(self::key($id),[...$state,'status'=>$error?'failed':'completed','result'=>$result,'error'=>$error],now()->addDay());
    }
    public static function publicState(?array $state):?array {if(!$state)return null;unset($state['fingerprint'],$state['user_id']);return $state;}
}
