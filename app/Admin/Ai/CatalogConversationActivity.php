<?php
namespace App\Admin\Ai;
use Illuminate\Support\Facades\Cache;
final class CatalogConversationActivity {
    public static function start(string $id,int $seconds=110):void {Cache::put('catalog-conversation-activity:'.$id,['kind'=>'specifications','status'=>'running','expires_at'=>time()+$seconds],now()->addDay());}
    public static function finish(string $id,bool $success,?string $message=null):void {Cache::put('catalog-conversation-activity:'.$id,['kind'=>'specifications','status'=>$success?'completed':'failed','message'=>$message,'expires_at'=>time()+86400],now()->addDay());}
    public static function state(string $id):?array {
        $state=Cache::get('catalog-conversation-activity:'.$id);
        if($state && $state['status']==='running' && $state['expires_at']<time())$state['status']='expired';
        return $state;
    }
    public static function states(array $ids):array {
        if(!$ids)return [];
        $cached=Cache::many(array_map(fn($id)=>'catalog-conversation-activity:'.$id,$ids));$result=[];
        foreach($ids as $id){
            $state=$cached['catalog-conversation-activity:'.$id]??null;
            if($state && $state['status']==='running' && $state['expires_at']<time())$state['status']='expired';
            $result[$id]=$state;
        }
        return $result;
    }
}
