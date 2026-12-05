<?php

namespace Tests\Feature;

use App\Admin\Descriptions\{DescriptionGenerator, DemoDescriptionGenerator, RegDescriptionGenerator};
use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RegDescriptionGeneratorTest extends TestCase
{
    use RefreshDatabase;
    private const URL='/admin/products/description-draft';
    protected function setUp(): void
    {
        parent::setUp();Http::preventStrayRequests();
        config(['inertia.ssr.enabled'=>false,'ai.description_provider'=>'reg','ai.reg.api_key'=>'test-key-not-real','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions','ai.reg.model'=>'deepseek-v4.1-flash']);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
    }
    private function facts():array {return ['name'=>'Кабель','brand'=>'Example','specifications'=>[['name'=>'Длина','value'=>'1 м']]];}
    private function response(string $content='Кабель Example длиной 1 м.',int $confidence=88,array $uncertain=[]):array
    {
        return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode([
            'description'=>$content,'confidence'=>$confidence,'uncertain'=>$uncertain,
        ],JSON_UNESCAPED_UNICODE)]]]];
    }

    public function test_unverified_title_url_and_summary_metadata_cannot_leak_specs_to_generation():void
    {
        Http::fake(['ai.reg.cloud/*'=>Http::response($this->response('Example AB123: 16 ГБ памяти.'))]);
        app(RegDescriptionGenerator::class)->generate(['name'=>'Example AB123 WiFi 9000 MHz 128TB backlit', 'brand'=>'Example','specifications'=>[],
            'identity'=>['sku'=>'AB123','category'=>'Компьютеры'],
            'verified_context'=>[['url'=>'https://shop.example/AB123-9000mhz-128tb','title'=>'128TB','official'=>false,'excerpt'=>'RAM capacity: 16 GB']],
            'search_summary'=>['claims'=>[['text'=>'RAM capacity: 16 GB','source_urls'=>['https://shop.example/128tb']]],'sources'=>[['title'=>'WiFi 9000 MHz','url'=>'https://shop.example/128tb']]]]);
        Http::assertSent(function($request){$input=json_decode($request['messages'][1]['content'],true);$json=json_encode($input);
            return ($input['name']??null)==='Example AB123 Компьютеры' && str_contains($json,'16 GB')
                && !preg_match('/9000|128[Tt][Bb]|backlit|shop\.example/',$json)
                && isset($input['verified_context'][0]['source_id'],$input['search_summary']['claims'][0]['source_ids']);});
    }

    public function test_real_provider_contract_sends_only_allowed_facts_and_does_not_save():void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Http::fake(['ai.reg.cloud/*'=>Http::response($this->response(),200)]);
        $product=Product::create(['name'=>'Старый товар','description'=>'Старое описание']);$before=$product->refresh()->getAttributes();
        $this->postJson(self::URL,[...$this->facts(),'product_id'=>$product->id,'description'=>'PRIVATE DESCRIPTION','api_key'=>'CLIENT OVERRIDE'])
            ->assertOk()->assertJsonPath('mode','ai')->assertJsonPath('draft','Кабель Example длиной 1 м.')->assertJsonPath('confidence',null)->assertJsonPath('assessment.state','current');
        Http::assertSent(function($request) {
            $payload=$request->data();$input=json_decode($payload['messages'][1]['content'],true);
            return $request->url()==='https://ai.reg.cloud/v1/chat/completions' && $request->hasHeader('Authorization','Bearer test-key-not-real')
                && str_contains($payload['messages'][0]['content'],'Без набивки ключевых слов') && str_contains($payload['messages'][0]['content'],'Не выдумывай личный опыт') && str_contains($payload['messages'][0]['content'],'Не обещай SEO-позиции')
                && str_contains($payload['messages'][0]['content'],'После основного описания отдельными короткими органичными абзацами') && str_contains($payload['messages'][0]['content'],'Не обещай повышение FPS')
                && str_contains($payload['messages'][0]['content'],'извлеки факты')
                && $payload['model']==='deepseek-v4.1-flash' && $payload['max_tokens']===1024 && $payload['stream']===false
                && array_keys($input)===['name','brand','specifications'] && !str_contains(json_encode($payload),'PRIVATE DESCRIPTION') && !str_contains(json_encode($payload),'CLIENT OVERRIDE');
        });
        Http::assertSentCount(2);$this->assertSame($before,$product->fresh()->getAttributes());
        $this->withoutVite()->get('/admin/products/'.$product->id.'/edit')->assertOk()->assertInertia(fn(Assert $page)=>$page->where('descriptionAssistantMode','ai')->missing('ai')->missing('api_key'));
    }

    public function test_insufficient_facts_and_explicit_demo_never_call_provider():void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Http::fake();
        $this->postJson(self::URL,['name'=>'','specifications'=>[]])->assertOk()->assertJsonPath('status','insufficient_data');
        $this->postJson(self::URL,[...$this->facts(),'mode'=>'demo'])->assertOk()->assertJsonPath('mode','demo');
        Http::assertNothingSent();
    }

    public function test_missing_key_uses_honest_demo_and_configured_binding_selects_provider():void
    {
        $this->assertInstanceOf(RegDescriptionGenerator::class,app(DescriptionGenerator::class));
        config(['ai.reg.api_key'=>'']);
        $this->assertInstanceOf(DemoDescriptionGenerator::class,app(DescriptionGenerator::class));
        $this->postJson(self::URL,$this->facts())->assertOk()->assertJsonPath('mode','demo');
        Http::assertNothingSent();
    }

    public function test_provider_failures_do_not_leak_upstream_bodies_or_silently_return_demo():void
    {
        foreach([401,403,429,500,302] as $status) {
            Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Http::fake(['ai.reg.cloud/*'=>Http::response(['error'=>'PRIVATE UPSTREAM BODY'],$status)]);
            $this->postJson(self::URL,$this->facts())->assertStatus(503)->assertDontSee('PRIVATE UPSTREAM BODY')->assertDontSee('test-key-not-real')->assertJsonMissingPath('draft');
            Http::assertSentCount(1);
        }
    }

    public function test_timeout_and_truncated_or_malformed_answers_are_safe():void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Http::fake(fn()=>throw new ConnectionException('PRIVATE TRANSPORT DETAILS'));
        $this->postJson(self::URL,$this->facts())->assertStatus(503)->assertDontSee('PRIVATE TRANSPORT DETAILS');
        foreach([['choices'=>[['finish_reason'=>'length','message'=>['content'=>'Incomplete']]]],$this->response(''),['unexpected'=>'payload']] as $body) {
            Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Http::fake(['ai.reg.cloud/*'=>Http::response($body,200)]);
            $this->postJson(self::URL,$this->facts())->assertStatus(503)->assertJsonMissingPath('draft');
        }
    }

    public function test_credentials_cannot_be_sent_to_a_different_host():void
    {
        config(['ai.reg.endpoint'=>'https://example.test/v1/chat/completions']);
        $this->postJson(self::URL,$this->facts())->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_length_recovery_is_one_bounded_restart_with_same_evidence():void {
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push(['choices'=>[['finish_reason'=>'length','message'=>['content'=>'UNFINISHED']]]])->push($this->response('Готовый текст по проверенным данным.'))->push($this->response())]);
        $facts=$this->facts();
        $result=app(RegDescriptionGenerator::class)->generate($facts);$this->assertSame('ready',$result->status);$this->assertStringNotContainsString('UNFINISHED',$result->draft);Http::assertSentCount(3);$requests=Http::recorded();$this->assertSame(1024,$requests[0][0]['max_tokens']);$this->assertSame(2048,$requests[1][0]['max_tokens']);$this->assertSame($requests[0][0]['messages'],$requests[1][0]['messages']);
    }
    public function test_second_length_failure_is_not_retried_or_published():void {
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'length','message'=>['content'=>'UNFINISHED']]]])]);
        $facts=$this->facts();
        try{app(RegDescriptionGenerator::class)->generate($facts);$this->fail('Must reject partial draft');}catch(\App\Admin\Descriptions\DescriptionProviderException $e){$this->assertSame(1001,$e->getCode());}Http::assertSentCount(2);
    }
    public function test_contextual_generation_starts_with_reasoning_allowance_and_does_not_repeat_at_ceiling():void {
        Http::fake(['ai.reg.cloud/*'=>Http::response(['usage'=>['completion_tokens_details'=>['reasoning_tokens'=>16384]],'choices'=>[['finish_reason'=>'length','message'=>['content'=>'']]]])]);
        $facts=$this->facts();$facts['verified_context']=[['scope'=>'exact_product','official'=>true,'excerpt'=>'Exact product evidence.','url'=>'https://manufacturer.example/item']];
        try{app(RegDescriptionGenerator::class)->generate($facts);$this->fail('Empty reasoning is not a description');}
        catch(\App\Admin\Descriptions\DescriptionProviderException $error){$this->assertSame(1001,$error->getCode());}
        $requests=Http::recorded();$this->assertCount(1,$requests);$this->assertSame(16384,$requests[0][0]['max_tokens']);
        $this->assertStringContainsString('Exact product evidence.',$requests[0][0]['messages'][1]['content']);
    }
    public function test_short_card_only_draft_can_recover_from_length_limit():void {
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push(['choices'=>[['finish_reason'=>'length','message'=>['content'=>'UNFINISHED']]]])->push($this->response('Краткое описание.'))->push($this->response())]);
        $facts=$this->facts();$facts['specifications']=[];
        $result=app(RegDescriptionGenerator::class)->generate($facts);
        $this->assertSame('Краткое описание.',$result->draft);Http::assertSentCount(3);
        $requests=Http::recorded();$this->assertSame(1024,$requests[0][0]['max_tokens']);$this->assertSame(2048,$requests[1][0]['max_tokens']);
        $this->assertSame($requests[0][0]['messages'],$requests[1][0]['messages']);
    }
    public function test_ambiguous_package_marker_is_not_sent_as_confirmed_equipment():void {
        Http::fake(['ai.reg.cloud/*'=>Http::response($this->response())]);
        $facts=$this->facts();$facts['verified_context']=[['excerpt'=>"Rear fan: 1 x 120 mm or\n1 x 80 mm (included)\nCPU cooler: 165 mm"]];
        app(RegDescriptionGenerator::class)->generate($facts);
        Http::assertSent(function($request){$input=json_decode($request['messages'][1]['content'],true);$text=$input['verified_context'][0]['excerpt']??'';return !str_contains($text,'included') && str_contains($text,'165 mm') && str_contains($text,'120 mm');});
    }

    public function test_review_failure_keeps_draft_and_restores_outer_deadline():void {
        $generated=$this->response('Готовый черновик.');
        $generated['choices'][0]['message']['content']=json_encode(['description'=>'Готовый черновик.','confidence_rating'=>['score'=>95,'reason'=>'Совпадает с материалом.','source_ids'=>['spec-0']]],JSON_UNESCAPED_UNICODE);
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push($generated)->push([],503)]);
        $deadline=microtime(true)+60;request()->attributes->set('catalog_ai_deadline',$deadline);
        $result=app(RegDescriptionGenerator::class)->generate($this->facts());
        $this->assertSame('Готовый черновик.',$result->draft);
        $this->assertNull($result->assessment['confidence_rating']['score']);
        $this->assertStringContainsString('Проверка не завершена',$result->assessment['confidence_rating']['reason']);
        $this->assertSame('needs_review',$result->assessment['claims'][0]['status']);
        $this->assertSame($deadline,request()->attributes->get('catalog_ai_deadline'));
        Http::assertSentCount(2);
    }
    public function test_unexpected_optional_review_error_does_not_lose_generated_text():void {
        $calls=0;
        Http::fake(function()use(&$calls){
            if(++$calls===2)throw new \RuntimeException('Internal review failure');
            return Http::response($this->response('Готовый черновик.'));
        });
        $result=app(RegDescriptionGenerator::class)->generate($this->facts());
        $this->assertSame('Готовый черновик.',$result->draft);
        $this->assertSame('needs_review',$result->assessment['claims'][0]['status']);
        $this->assertSame(\RuntimeException::class,request()->attributes->get('catalog_description_review_error'));
        $this->assertSame(2,$calls);
    }
    public function test_explained_rating_survives_generation_cache_chat_storage_and_manual_revision():void {
        config(['ai.description_cache.enabled'=>true,'cache.default'=>'array']);
        $text='Кабель длиной 1 м.';
        $content=['description'=>$text,'confidence_rating'=>['score'=>84,'reason'=>'Длина совпадает с характеристикой выбранного товара.','source_ids'=>['spec-0']]];
        $review=['claims'=>[['text'=>$text,'status'=>'confirmed','reason'=>'Длина совпадает.','evidence'=>[['source_id'=>'spec-0','quote'=>'Длина: 1 м']]]]];
        $response=fn($value)=>['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($value,JSON_UNESCAPED_UNICODE)]]]];
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push($response($content))->push($response($review))]);
        $p=Product::create([...$this->facts(),'description'=>'Прежнее описание']);
        $state=['known_ids'=>[$p->id]];$drafts=[];
        $card=app(\App\Admin\Ai\CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame(84,$card['assessment']['confidence_rating']['score']);
        $again=app(\App\Admin\Ai\CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame($card['assessment'],$again['assessment']);Http::assertSentCount(2);
        $token=array_key_last($drafts);
        $turns=[['user'=>'Создай описание','answer'=>'Готово','cards'=>[$again]]];
        $conversation=\App\Models\CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Rating test','state'=>['turns'=>$turns],'history'=>$turns,'drafts'=>$drafts]);
        $this->assertSame(84,$conversation->fresh()->history[0]['cards'][0]['assessment']['confidence_rating']['score']);
        $this->patchJson('/admin/assistant/conversations/'.$conversation->id.'/drafts/'.$token,['product_id'=>$p->id,'original'=>$text,'draft'=>$text.' Исправлено.'])->assertOk();
        $saved=$conversation->fresh();$this->assertSame('stale',$saved->drafts[$token]['assessment']['state']);
        $this->assertSame('stale',$saved->history[0]['cards'][0]['assessment']['state']);
        $this->assertSame('Прежнее описание',$p->fresh()->description);Http::assertSentCount(2);
    }
}
