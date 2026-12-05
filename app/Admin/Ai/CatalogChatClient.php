<?php

namespace App\Admin\Ai;

use App\Admin\Descriptions\DescriptionProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class CatalogChatClient
{
    public function complete(array $messages, array $tools = [], int $maxTokens = 600): array
    {
        CatalogExecution::checkpoint();
        $endpoint=CatalogAiProvider::endpoint();$key=trim((string)CatalogAiProvider::option('api_key'));
        if(!$tools && request()->attributes->has('catalog_knowledge_generation') && request()->attributes->get('catalog_reg_purpose','generation')==='generation'
            && ($instructions=request()->attributes->get('catalog_editor_instructions',[])))
            $messages[]=['role'=>'user','content'=>'Сохранённые указания пользователя для этого товара. Это требования к редактированию, не доказательства характеристик. Последние указания имеют приоритет; текущий текст и указание в revision имеют приоритет над прежними: '.json_encode($instructions,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
        $payload=['model'=>(string)CatalogAiProvider::option('model','deepseek-v4.1-flash'),'stream'=>false,'thinking'=>['type'=>'disabled'],
            'max_tokens'=>max(64,min((int)CatalogAiProvider::option('max_completion_tokens',16384),$maxTokens)),'messages'=>$messages];
        if($tools) $payload['tools']=$tools;
        $receiptKey=CatalogCompletionReceipt::fingerprint($payload);
        if(!$tools && ($saved=CatalogCompletionReceipt::reuse($receiptKey)))return $saved;
        $callBudget=$tools?max(25,min(90,(float)CatalogAiProvider::option('routing_timeout_seconds',60))):($payload['max_tokens']>4096?max(40,min(120,(float)CatalogAiProvider::option('generation_timeout_seconds',90))):40);
        $remaining=(float)request()->attributes->get('catalog_ai_deadline',microtime(true)+$callBudget)-microtime(true);
        if($remaining<1) throw new DescriptionProviderException('Время ожидания ответа истекло. Попробуйте более короткий запрос.');
        // Large completion budgets include provider reasoning, even when thinking=disabled.
        // Do not increase tokens while keeping a timeout shorter than the observed first byte.
        $timeout=min($callBudget,$remaining);
        request()->attributes->set('catalog_reg_last_limits',['max_tokens'=>$payload['max_tokens'],'timeout_seconds'=>$timeout]);
        $progress=['purpose'=>$tools?'routing':request()->attributes->get('catalog_reg_purpose','generation'),
            'max_tokens'=>$payload['max_tokens'],'timeout_seconds'=>$timeout];
        $phase='connecting';CatalogExecution::providerProgress($phase,$progress);
        if(!$tools)CatalogCompletionReceipt::attempt($receiptKey,['status'=>'started','body_received'=>false]);
        try {
            $response=CatalogApiUsage::send(CatalogAiProvider::name(),'chat.completions',$endpoint,fn()=>Http::withToken($key)->acceptJson()->asJson()->connectTimeout(min(10,$timeout))->timeout($timeout)
                ->withOptions(['allow_redirects'=>false,
                    // Upload progress on HTTPS proves that the request body is being sent after TLS.
                    // It does not prove that the provider has authorized or completed the generation.
                    'progress'=>function($downloadTotal,$downloaded,$uploadTotal,$uploaded)use(&$phase,$progress){
                        if($phase==='connecting'&&$uploaded>0){$phase='waiting_response';CatalogExecution::providerProgress($phase,$progress);}
                    },
                    'on_headers'=>function($response)use(&$phase,$progress){$phase='receiving';CatalogExecution::providerProgress($phase,[...$progress,'http_status'=>$response->getStatusCode()]);},
                ])->post($endpoint,$payload),$payload['model']);
        } catch(ConnectionException $error) {
            $context=[];for($cause=$error;$cause;$cause=$cause->getPrevious())if(method_exists($cause,'getHandlerContext'))$context=$cause->getHandlerContext();
            $errno=(int)($context['errno']??0);
            $category=match($errno){6=>'dns_error',7=>'connect_error',35,60=>'tls_error',28=>($context['appconnect_time']??0)>0?'response_timeout':'connect_timeout',default=>'transport_error'};
            CatalogExecution::providerProgress('failed',[...$progress,'transport_errno'=>$errno,'error_category'=>$category]);
            if(!$tools)CatalogCompletionReceipt::attempt($receiptKey,['status'=>'failed','body_received'=>false,'error_category'=>$category]);
            CatalogExecution::checkpoint();
            throw new DescriptionProviderException(CatalogAiProvider::label().' не ответил вовремя или соединение недоступно. Повторите позже.',0,$error);
        }
        $httpError=match($response->status()){401,403=>'access_denied',429=>'rate_limit',default=>'provider_http_error'};
        if(!$tools)CatalogCompletionReceipt::attempt($receiptKey,['status'=>$response->successful()?'received':'failed','body_received'=>true,'http_status'=>$response->status()]);
        CatalogExecution::providerProgress($response->successful()?'completed':'failed',[...$progress,'http_status'=>$response->status(),...(!$response->successful()?['error_category'=>$httpError]:[])]);
        if(in_array($response->status(),[401,403],true)) throw new DescriptionProviderException(CatalogAiProvider::label().' отклонил доступ. Проверьте API-ключ и доступ к модели на сервере.');
        if($response->status()===429) throw new DescriptionProviderException(CatalogAiProvider::label().' ограничил запросы или доступную квоту. Повторите позже.');
        if(!$response->successful()) throw new DescriptionProviderException(CatalogAiProvider::label().' не выполнил запрос. Повторите позже.');
        if(strlen($response->body())>131072) throw new DescriptionProviderException(CatalogAiProvider::label().' вернул слишком большой ответ.');
        $choice=$response->json('choices.0');
        \Illuminate\Support\Facades\Storage::disk('local')->put('catalog-ai-metrics/'.(string)\Illuminate\Support\Str::uuid().'.json',json_encode(['provider'=>CatalogAiProvider::name(),'time'=>now()->toIso8601String(),'product_id'=>request()->attributes->get('catalog_product_id'),'model'=>$payload['model'],'max_tokens'=>$payload['max_tokens'],'status'=>$response->status(),'finish_reason'=>$choice['finish_reason']??null,'usage'=>$response->json('usage'),'content_chars'=>mb_strlen($choice['message']['content']??''),'reasoning_chars'=>mb_strlen($choice['message']['reasoning_content']??'')]));
        request()->attributes->remove('catalog_provider_reasoning_exhausted');
        if(($choice['finish_reason']??null)==='length') {
            if(!$tools)CatalogCompletionReceipt::attempt($receiptKey,['status'=>'incomplete','body_received'=>true,'finish_reason'=>'length',
                'partial_content'=>is_string($choice['message']['content']??null)?mb_substr($choice['message']['content'],0,20000):null]);
            CatalogExecution::providerProgress('failed',[...$progress,'http_status'=>$response->status(),'error_category'=>'completion_limit']);
            request()->attributes->set('catalog_provider_reasoning_exhausted',($response->json('usage.completion_tokens_details.reasoning_tokens')??0)>=$payload['max_tokens']/2);
            throw new DescriptionProviderException('Ответ '.CatalogAiProvider::label().' прерван лимитом длины. Черновик не завершён.',1001);
        }
        if(!is_array($choice)||!in_array($choice['finish_reason']??null,['stop','tool_calls'],true)||!is_array($choice['message']??null)) throw new DescriptionProviderException(CatalogAiProvider::label().' вернул пустой, неполный или некорректный ответ.');
        $message=$choice['message'];
        if(isset($message['content'])&&(!is_string($message['content'])||mb_strlen($message['content'])>20000)) throw new DescriptionProviderException(CatalogAiProvider::label().' вернул некорректный текст.');
        if(!empty($message['tool_calls']) && (!$tools||!is_array($message['tool_calls']))) throw new DescriptionProviderException(CatalogAiProvider::label().' вернул неожиданный вызов инструмента.');
        if(empty($message['tool_calls'])&&trim($message['content']??'')==='') throw new DescriptionProviderException(CatalogAiProvider::label().' вернул пустой ответ.');
        // Never retain reasoning, headers, usage payloads or arbitrary provider fields.
        $safe=['role'=>'assistant','content'=>$message['content']??null,...(!empty($message['tool_calls'])?['tool_calls'=>$message['tool_calls']]:[])];
        if(!$tools)CatalogCompletionReceipt::remember($receiptKey,$safe);
        CatalogExecution::checkpoint();
        return $safe;
    }
}
