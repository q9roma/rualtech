<?php
namespace App\Admin\Descriptions;

use Illuminate\Support\Facades\Cache;

/** Only validated completions are reusable. Provider errors get a short cooldown, not retries. */
final class DescriptionCompletionCache
{
    /**
     * @param  callable():array{draft:string,confidence:?int,uncertain:list<string>}  $generate
     * @return array{draft:string,confidence:?int,uncertain:list<string>}
     */
    public function run(array $messages,int $budget,callable $generate):array
    {
        request()->attributes->remove('catalog_description_cache_hit');
        if(request()->attributes->get('catalog_force_new_completion') || !config('ai.description_cache.enabled',true))return $generate();
        $key='catalog-description:v3:'.hash('sha256',json_encode([
            auth()->id(),request()->attributes->get('catalog_product_id'),
            \App\Admin\Ai\CatalogAiProvider::cacheIdentity(),
            config('catalog-knowledge.verifier_version'),$budget,$messages,
        ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $read=function()use($key):?array {
            $entry=Cache::get($key);
            if(!$entry)return null;
            if(isset($entry['error']))throw new DescriptionProviderException(
                $entry['error'].' Повтор того же запроса временно отложен, чтобы не расходовать запросы повторно.',$entry['code']);
            request()->attributes->set('catalog_description_cache_hit',true);
            $payload=json_decode(decrypt($entry['draft']),true);
            if(!is_array($payload) || !isset($payload['draft']) || !is_string($payload['draft']))return null;
            return [
                'draft'=>$payload['draft'],
                'assessment'=>$payload['assessment']??null,
                'confidence'=>isset($payload['confidence']) && is_int($payload['confidence'])?$payload['confidence']:null,
                'uncertain'=>is_array($payload['uncertain']??null)?array_values(array_filter($payload['uncertain'],'is_string')):[],
            ];
        };
        if(($draft=$read())!==null)return $draft;
        $lock=Cache::lock($key.':lock',100);
        if(!$lock->get())throw new DescriptionProviderException('Черновик по этим данным уже готовится. Дождитесь результата; повторный запрос не отправлен.');
        try {
            if(($draft=$read())!==null)return $draft;
            try {$draft=$generate();}
            catch(DescriptionProviderException $error){
                Cache::put($key,['error'=>$error->getMessage(),'code'=>$error->getCode()],now()->addSeconds(20));
                throw $error;
            }
            Cache::put($key,['draft'=>encrypt(json_encode($draft,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))],now()->addMinutes(10));
            return $draft;
        } finally {$lock->release();}
    }
}
