<?php
namespace App\Admin\Ai;
use Illuminate\Support\Facades\Cache;
use App\Models\CatalogConversation;

/** Short control locks never span external HTTP calls. */
final class CatalogExecution {
    /** Running TTL must outlive RunCatalogChat::TIMEOUT_SECONDS so control does not expire mid-job. */
    public const RUNNING_SECONDS=700;
    private static function key(string $id):string{return 'catalog-execution:v1:'.$id;}
    private static function currentKey(string $conversation):string{return 'catalog-execution-current:'.$conversation;}
    public static function current(CatalogConversation $c):?array {
        $id=Cache::get(self::currentKey($c->id));$run=$id?Cache::get(self::key($id)):null;
        if(!$run||$run['conversation_id']!==$c->id||$run['user_id']!==$c->user_id)return null;
        return [...self::publicState($run),'message'=>$run['message']??'Запрос из другой вкладки'];
    }
    /** Two cache reads for the whole owned list, instead of two per conversation. */
    public static function currentMany(iterable $conversations):array {
        $owned=[];foreach($conversations as $c)$owned[$c->id]=$c;
        if(!$owned)return [];
        $ids=Cache::many(array_map(fn($id)=>self::currentKey($id),array_keys($owned)));
        $keys=array_values(array_unique(array_map(fn($id)=>self::key($id),array_filter($ids,'is_string'))));
        $runs=$keys?Cache::many($keys):[];$result=[];
        foreach($owned as $id=>$c){
            $execution=$ids[self::currentKey($id)]??null;
            $run=is_string($execution)?($runs[self::key($execution)]??null):null;
            $result[$id]=$run && ($run['conversation_id']??null)===$id && ($run['user_id']??null)===$c->user_id
                ? [...self::publicState($run),'message'=>$run['message']??'Запрос из другой вкладки'] : null;
        }
        return $result;
    }
    public static function whileIdle(CatalogConversation $c,callable $action):mixed {
        return Cache::lock(self::currentKey($c->id).':control',10)->block(3,function()use($c,$action){
            $run=self::current($c);
            abort_if($run&&!$run['terminal'],409,'Дождитесь ответа помощника, затем удалите диалог.');
            return $action();
        });
    }
    public static function register(string $id,CatalogConversation $c):array {
        return Cache::lock(self::key($id).':control',10)->block(3,function()use($id,$c){
            $old=Cache::get(self::key($id));
            if($old){abort_unless($old['user_id']===$c->user_id && $old['conversation_id']===$c->id,404);return $old;}
            $run=['id'=>$id,'user_id'=>$c->user_id,'conversation_id'=>$c->id,'status'=>'reserved','created_at'=>now()->toIso8601String(),'expires_at'=>time()+300];
            self::put($run);return $run;
        });
    }
    private static function put(array $run):void {Cache::put(self::key($run['id']),$run,now()->addDay());}
    public static function owned(string $id,CatalogConversation $c):array {
        $run=Cache::get(self::key($id));abort_unless($run && $run['user_id']===$c->user_id && $run['conversation_id']===$c->id,404);return $run;
    }
    public static function start(string $id,CatalogConversation $c,string $fingerprint):array {
        return Cache::lock(self::key($id).':control',10)->block(3,function()use($id,$c,$fingerprint){
            $run=self::owned($id,$c);
            abort_unless(in_array($run['status'],['reserved','queued'],true) && $run['expires_at']>=time(),409,'Выполнение уже начато, остановлено или истекло. Создайте новое выполнение.');
            $run['status']='running';$run['started_at']=now()->toIso8601String();$run['request_hash']=$run['request_hash']??$fingerprint;$run['expires_at']=time()+self::RUNNING_SECONDS;self::put($run);return $run;
        });
    }
    public static function enqueue(string $id,CatalogConversation $c,array $input):array {
        return Cache::lock(self::currentKey($c->id).':control',10)->block(3,fn()=>Cache::lock(self::key($id).':control',10)->block(3,function()use($id,$c,$input){
            abort_unless(CatalogConversation::whereKey($c->id)->exists(),404);
            $run=self::owned($id,$c);$hash=hash('sha256',json_encode($input));
            if(isset($run['request_hash'])){abort_unless(hash_equals($run['request_hash'],$hash),409);return $run;}
            $current=self::current($c);
            abort_if($current&&!$current['terminal']&&$current['id']!==$id,409,'В этом диалоге уже готовится ответ. Дождитесь его завершения.');
            abort_unless($run['status']==='reserved' && $run['expires_at']>=time(),409);
            $run['status']='queued';$run['queued_at']=now()->toIso8601String();$run['request_hash']=$hash;$run['message']=$input['message'];self::put($run);
            Cache::put(self::currentKey($c->id),$id,now()->addDay());
            try{\App\Jobs\RunCatalogChat::dispatch($c->user_id,$c->id,$id,$input)->onConnection('database')->onQueue('catalog-ai');}
            catch(\Throwable $e){$run['status']='failed';self::put($run);throw $e;}
            return $run;
        }));
    }
    public static function cancel(string $id,CatalogConversation $c):array {
        return Cache::lock(self::key($id).':control',10)->block(3,function()use($id,$c){
            $run=self::owned($id,$c);
            if(in_array($run['status'],['reserved','queued','running','cancel_requested'],true)){
                $run['status']=in_array($run['status'],['reserved','queued'],true)?'cancelled':'cancel_requested';
                $run['cancel_requested_at']=now()->toIso8601String();self::put($run);
            }
            return $run;
        });
    }
    public static function checkpoint():void {
        $id=request()->attributes->get('catalog_execution_id');if(!$id)return;
        $run=Cache::get(self::key($id));
        if(!$run || $run['status']!=='running' || $run['expires_at']<time())throw new CatalogExecutionCancelled('Выполнение остановлено.');
    }
    public static function providerProgress(string $phase,array $details=[]):void {
        $id=request()->attributes->get('catalog_execution_id');if(!$id)return;
        if(!in_array($phase,['connecting','waiting_response','receiving','completed','failed'],true))return;
        try {
            Cache::lock(self::key($id).':control',10)->block(1,function()use($id,$phase,$details){
                $run=Cache::get(self::key($id));if(!$run||$run['status']!=='running')return;
                $previous=$run['provider_progress']??[];
                $run['provider_progress']=['provider'=>CatalogAiProvider::name(),'phase'=>$phase,'changed_at'=>now()->toIso8601String(),
                    'request_number'=>(int)($previous['request_number']??0)+($phase==='connecting'?1:0),
                    ...array_intersect_key($details,array_flip(['purpose','http_status','error_category','transport_errno','timeout_seconds','max_tokens']))];
                self::put($run);
            });
        }catch(\Throwable){request()->attributes->set('catalog_provider_progress_unavailable',true);}
    }
    public static function finish(string $id,string $status,?callable $save=null):array {
        return Cache::lock(self::key($id).':control',10)->block(3,function()use($id,$status,$save){
            $run=Cache::get(self::key($id));
            if(!$run)throw new CatalogExecutionCancelled('Срок выполнения истёк.');
            if($status==='completed' && ($run['status']!=='running'||$run['expires_at']<time()))throw new CatalogExecutionCancelled('Выполнение остановлено.');
            if($status==='failed' && $run['status']==='cancel_requested')$status='cancelled';
            if($save)$save();
            $run['status']=$status;$run['finished_at']=now()->toIso8601String();self::put($run);return $run;
        });
    }
    public static function publicState(array $run):array {
        $status=$run['status'];
        if(in_array($status,['reserved','queued','running','cancel_requested'],true)&&$run['expires_at']<time())$status=$status==='cancel_requested'?'cancelled':'expired';
        return ['id'=>$run['id'],'conversation_id'=>$run['conversation_id'],'status'=>$status,
            'created_at'=>$run['created_at']??null,'queued_at'=>$run['queued_at']??null,'started_at'=>$run['started_at']??null,
            'finished_at'=>$run['finished_at']??null,'expires_at'=>$run['expires_at']??null,'server_now'=>now()->toIso8601String(),
            'provider_progress'=>$run['provider_progress']??null,
            'terminal'=>in_array($status,['completed','cancelled','failed','expired'],true)];
    }
}
