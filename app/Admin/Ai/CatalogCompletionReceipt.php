<?php
namespace App\Admin\Ai;

use App\Models\CatalogKnowledgeGeneration;

/** Completed model messages are artifacts, never independent source evidence. */
final class CatalogCompletionReceipt
{
    public static function fingerprint(array $payload):string
    {
        return hash('sha256',json_encode([CatalogAiProvider::cacheIdentity(),config('catalog-knowledge.verifier_version'),$payload],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }

    private static function current():?CatalogKnowledgeGeneration
    {
        $id=request()->attributes->get('catalog_knowledge_generation');
        if(!$id || !auth()->id())return null;
        return CatalogKnowledgeGeneration::where('user_id',auth()->id())->find($id);
    }

    public static function reuse(string $key):?array
    {
        if(request()->attributes->get('catalog_description_refresh_sources') || request()->attributes->get('catalog_force_new_completion'))return null;
        $current=self::current();if(!$current)return null;
        foreach(CatalogKnowledgeGeneration::where('user_id',$current->user_id)->where('product_id',$current->product_id)
            ->where('created_at','>',now()->subMinutes(30))->latest()->limit(30)->get() as $record){
            if(($record->payload['identity']??null)!==($current->payload['identity']??null))continue;
            $receipt=$record->payload['completions'][$key]??null;
            if(!$receipt || ($receipt['expires_at']??0)<=time())continue;
            request()->attributes->set('catalog_completion_reused_from',$record->id);
            if($record->id!==$current->id){$payload=$current->payload;$payload['reused_completions'][$key]=['generation_id'=>$record->id,'received_at'=>$receipt['received_at'],'new_requests'=>0];$current->update(['payload'=>$payload]);}
            return $receipt['message'];
        }
        return null;
    }

    public static function remember(string $key,array $message):void
    {
        $record=self::current();if(!$record)return;
        $payload=$record->payload;
        $payload['completions'][$key]=['message'=>$message,'expires_at'=>time()+1800,
            'received_at'=>now()->toIso8601String(),'purpose'=>request()->attributes->get('catalog_reg_purpose','generation'),
            'verification'=>'unverified_model_output','api_usage'=>CatalogApiUsage::snapshot()];
        $record->update(['payload'=>$payload]);
    }

    public static function attempt(string $key,array $details):void
    {
        $record=self::current();if(!$record)return;
        $payload=$record->payload;
        $payload['completion_attempts'][]=['request_fingerprint'=>$key,...$details,'at'=>now()->toIso8601String(),'api_usage'=>CatalogApiUsage::snapshot()];
        $record->update(['payload'=>$payload,'sent_at'=>$record->sent_at??now()]);
    }
}
