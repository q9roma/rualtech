<?php
namespace Tests\Feature;

use App\Admin\Ai\RegChatClient;
use App\Admin\Ai\CatalogExecution;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RegCompletionBudgetTest extends TestCase
{
    public function test_provider_phases_require_transport_evidence_and_survive_reload():void
    {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
        $id='provider-progress-test';
        Cache::put('catalog-execution:v1:'.$id,['id'=>$id,'conversation_id'=>'conversation','user_id'=>1,'status'=>'running','expires_at'=>time()+300]);
        request()->attributes->set('catalog_execution_id',$id);
        $state=fn()=>CatalogExecution::publicState(Cache::get('catalog-execution:v1:'.$id))['provider_progress'];
        Http::preventStrayRequests();
        Http::fake(function($request,$options)use($state){
            $this->assertSame('connecting',$state()['phase']);
            ($options['progress'])(0,0,100,0);
            $this->assertSame('connecting',$state()['phase']);
            ($options['progress'])(0,0,100,100);
            $this->assertSame('waiting_response',$state()['phase']);
            ($options['on_headers'])(new \GuzzleHttp\Psr7\Response(200));
            $this->assertSame('receiving',$state()['phase']);
            return Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Ответ']]]]);
        });
        (new RegChatClient)->complete([['role'=>'user','content'=>'Тест']]);
        $this->assertSame('completed',$state()['phase']);
        $this->assertSame(1,$state()['request_number']);
        $this->assertSame(200,$state()['http_status']);
        request()->attributes->remove('catalog_execution_id');
        Cache::forget('catalog-execution:v1:'.$id);
    }
    public function test_large_completion_has_time_for_full_response_but_never_exceeds_outer_deadline():void
    {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','ai.reg.generation_timeout_seconds'=>90]);
        Http::preventStrayRequests();$options=[];
        Http::fake(function($request,$requestOptions)use(&$options){$options[]=$requestOptions;
            return Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Полный ответ.']]]]);});
        $client=new RegChatClient;$messages=[['role'=>'user','content'=>'Описание']];
        $client->complete($messages,[],16384);
        $this->assertGreaterThan(89,$options[0]['timeout']);$this->assertLessThanOrEqual(90,$options[0]['timeout']);
        $this->assertSame(10,$options[0]['connect_timeout']);
        request()->attributes->set('catalog_ai_deadline',microtime(true)+7);
        $client->complete($messages,[],16384);
        $this->assertLessThanOrEqual(7,$options[1]['timeout']);$this->assertGreaterThan(6,$options[1]['timeout']);
        request()->attributes->remove('catalog_ai_deadline');
        $client->complete($messages,[['type'=>'function']],1024);
        $this->assertLessThanOrEqual(60,$options[2]['timeout']);$this->assertGreaterThan(59,$options[2]['timeout']);
        Http::assertSentCount(3);
    }
}
