<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogAiProvider,CatalogChatClient,CatalogCompletionReceipt,CatalogDeepSeekSearch,CatalogEvidencePolicy,CatalogKnowledge,CatalogResearch,CatalogSearchPolicy,CatalogApiUsage};
use App\Admin\Descriptions\{DescriptionGenerator,DescriptionProviderException};
use App\Models\{Product,User,CatalogKnowledgeGeneration};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,Http,Storage};
use Tests\Support\CatalogYandexFixtures as Yandex;
use Tests\TestCase;

class CatalogDeepSeekMigrationTest extends TestCase
{
    use RefreshDatabase;
    private const PAGE='https://www.razer.com/ABC-100';
    private const TEXT="Razer ABC-100\nColor: Black\nInterface: USB\nA wired keyboard designed for everyday typing with a comfortable layout for work.";
    protected function setUp():void {
        parent::setUp();Http::preventStrayRequests();Storage::fake('local');Cache::flush();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        config(['ai.description_provider'=>'deepseek','ai.deepseek.api_key'=>'fixture-deepseek-key',
            'catalog-research.deepseek_key'=>'fixture-search-key','catalog-research.mode'=>'priority',
            'catalog-research.priority'=>['deepseek','yandex'],'catalog-research.yandex_key'=>'fixture-yandex-key',
            'catalog-research.yandex_folder'=>'fixture-folder','catalog-research.adaptive'=>false,
            'catalog-research.manufacturer_check'=>false,'catalog-research.official_html_fallback'=>false,
            'catalog-research.official_domains'=>['razer'=>['razer.com']],'catalog-research.result_cache_enabled'=>false,
            'catalog-knowledge.enabled'=>false]);
    }
    private function product():Product {return Product::create(['name'=>'Razer ABC-100 keyboard','brand'=>'Razer','sku'=>'ABC-100','description'=>'Original','specifications'=>[]]);}
    public function test_legal_brand_suffix_does_not_discard_exact_product_search_results():void {
        $p=Product::create(['name'=>'Выходной лоток Konica Minolta OT-511','brand'=>'KONICA MINOLTA, INC.','sku'=>'A043WY1','specifications'=>[]]);
        $url='https://retailer.example/A043WY1-Konica-Minolta-OT-511';
        Http::fake([
            'www.wikidata.org/*'=>Http::response(['search'=>[]]),
            'api.deepseek.com/v1/tools/search'=>Http::response(['results'=>[
                ['url'=>$url,'title'=>'Konica Minolta A043WY1 OT-511','snippet'=>'Output tray'],
                ['url'=>'https://other.example/A043WY1','title'=>'Different brand A043WY1']]]),
            'api.deepseek.com/v1/tools/fetch'=>Http::response(['title'=>'Konica Minolta A043WY1','content'=>'Konica Minolta A043WY1 OT-511 output tray. Capacity: 150 sheets. Designed for collecting printed sheets from compatible printing equipment.']),
            'searchapi.api.cloud.yandex.net/v2/web/search'=>Http::response(Yandex::payload([])),
        ]);
        $state=[];$result=(new CatalogResearch)->search($p,$state);
        Http::assertSent(fn($r)=>$r->url()==='https://api.deepseek.com/v1/tools/fetch'&&$r['url']===$url);
        $this->assertContains($url,array_column($result['sources'],'url'));
        $this->assertSame('insufficient_evidence',$result['provider_attempts'][0]['reason']);
        $this->assertSame(2,$result['counts']['found_pages']);
        $this->assertGreaterThan(0,$result['counts']['read_pages']);
        $this->assertStringContainsString('артикул/модель или бренд не совпали',$result['note']);
        $this->assertStringStartsWith('Поиск завершён.',$result['note']);
        $this->assertSame(0,$result['counts']['usable_sources']); // One retailer is not corroboration.
        $this->assertSame($result['counts'],$state['research_results'][$p->id]['counts']);
    }
    public function test_rejected_search_hits_produce_a_terminal_report_instead_of_empty_results():void {
        config(['catalog-research.official_domains'=>[]]);
        [$result,$state,$p]=$this->research(['results'=>[['url'=>'https://other.example/XYZ-900','title'=>'Different product XYZ-900']]]);
        $this->assertSame('insufficient_evidence',$result['provider_attempts'][0]['reason']);
        $this->assertContains('identity_not_matched',array_column($result['rejected_sources'],'rejection'));
        $this->assertGreaterThanOrEqual(1,$result['counts']['found_pages']);
        $this->assertStringContainsString('артикул/модель или бренд не совпали',$result['evidence_summary']);
        $this->assertNotEmpty($state['research_results'][$p->id]);
        Http::assertNotSent(fn($r)=>$r->url()==='https://api.deepseek.com/v1/tools/fetch');
    }
    public function test_product_search_precedes_optional_manufacturer_discovery_and_preserves_fallback():void {
        config(['catalog-research.adaptive'=>true,'catalog-research.manufacturer_check'=>true]);
        $p=Product::create(['name'=>'Ethernet DEFENDER RJ45-20 Cat 5E UTP AWG24 PVC 20 м','brand'=>'Defender','sku'=>'87403','specifications'=>[]]);
        $correct='https://shop.example/defender-rj45-20-87403';
        $other='https://shop.example/defender-rj45-10-87393';
        $queries=[];
        Http::fake([
            'www.wikidata.org/*'=>Http::response(['search'=>[]]),
            'api.deepseek.com/v1/tools/search'=>function($r)use(&$queries,$correct,$other){
                $queries[]=$r['query'];return Http::response(['results'=>[
                    ['url'=>$other,'title'=>'Defender RJ45-10 AWG24 10 м'],
                    ['url'=>$correct,'title'=>'Defender RJ45-20 87403 20 м']]]);
            },
            'api.deepseek.com/v1/tools/fetch'=>function(){
                request()->attributes->set('catalog_ai_deadline',microtime(true)-1);
                return Http::response([],503);
            },
            'searchapi.api.cloud.yandex.net/v2/web/search'=>Http::response(Yandex::payload([])),
        ]);
        $state=[];$result=(new CatalogResearch)->search($p,$state);
        $this->assertCount(1,$queries);
        $this->assertStringContainsString('RJ45-20',$queries[0]);
        $this->assertStringNotContainsString('AWG24',$queries[0]);
        $this->assertSame(['deepseek','yandex'],array_column($result['provider_attempts'],'provider'));
        $this->assertSame(1,$result['provider_attempts'][0]['search_requests']);
        $this->assertEmpty($result['diagnostics']??[],json_encode($result['diagnostics']??[],JSON_UNESCAPED_UNICODE));
        Http::assertNotSent(fn($r)=>$r->url()==='https://api.deepseek.com/v1/tools/fetch'&&$r['url']===$other);
        $this->assertNotContains($other,array_column($state['research_candidates']??[],'url'));
    }
    private function completion(string $text):array {return ['model'=>'deepseek-flash','choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant','content'=>$text]]],'usage'=>['prompt_tokens'=>20,'completion_tokens'=>10]];}
    private function research(array $search,int $status=200,string $text=self::TEXT):array {
        Http::fake([
            'api.deepseek.com/v1/tools/search'=>Http::response($search,$status),
            'api.deepseek.com/v1/tools/fetch'=>Http::response(['title'=>'Razer ABC-100 keyboard','content'=>$text]),
            'searchapi.api.cloud.yandex.net/v2/web/search'=>Http::response(Yandex::payload([['url'=>self::PAGE,'title'=>'Razer ABC-100 keyboard']])),
        ]);
        Yandex::reader([self::PAGE=>self::TEXT]);$p=$this->product();$state=[];
        return [(new CatalogResearch)->search($p,$state),$state,$p];
    }
    public function test_direct_generation_preserves_draft_boundary_and_audits_actual_provider():void {
        config(['catalog-knowledge.enabled'=>true]);$p=$this->product();
        request()->attributes->set('catalog_product_id',$p->id);
        Http::fake(['api.deepseek.com/chat/completions'=>Http::sequence()
            ->push($this->completion(json_encode(['description'=>'Клавиатура Razer ABC-100 для работы.'])))
            ->push($this->completion('{"claims":[]}'))]);
        CatalogApiUsage::begin();
        $draft=app(DescriptionGenerator::class)->generate(['name'=>$p->name,'brand'=>$p->brand,'specifications'=>[]]);
        $this->assertSame('ready',$draft->status);$this->assertSame('Original',$p->fresh()->description);
        $record=CatalogKnowledgeGeneration::latest('created_at')->firstOrFail();
        $this->assertSame('succeeded',$record->status);$this->assertNotNull($record->sent_at);
        $this->assertSame('deepseek',$record->payload['provider']);
        $this->assertSame('deepseek',$record->payload['transmissions'][0]['provider']);
        $usage=CatalogApiUsage::snapshot();$this->assertSame(2,$usage['requests']);
        $this->assertSame('deepseek',$usage['rows'][0]['service']);$this->assertSame(40.0,$usage['rows'][0]['input_tokens']);
        $this->assertNull($usage['estimated_cost_rub']); // Never pretend an unconfigured tariff is free.
        Http::assertSent(fn($r)=>$r->url()==='https://api.deepseek.com/chat/completions'&&$r->hasHeader('Authorization','Bearer fixture-deepseek-key')&&$r['thinking']['type']==='disabled');
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'reg.cloud'));
    }
    public function test_description_review_receives_customer_text_without_editorial_caveats():void {
        $p=$this->product();request()->attributes->set('catalog_product_id',$p->id);
        Http::fake(['api.deepseek.com/chat/completions'=>Http::sequence()
            ->push($this->completion(json_encode(['description'=>'Клавиатура Razer ABC-100. В непроверенных источниках для похожих моделей указан USB; уточняйте разъём по упаковке.'],JSON_UNESCAPED_UNICODE)))
            ->push($this->completion('{"claims":[]}'))]);
        $draft=app(DescriptionGenerator::class)->generate(['name'=>$p->name,'brand'=>$p->brand,'specifications'=>[]]);
        $this->assertSame('Клавиатура Razer ABC-100.',$draft->draft);
        $this->assertStringContainsString('Служебные комментарии исключены',$draft->notice);
        $this->assertSame('Original',$p->fresh()->description);
        $requests=Http::recorded();$review=$requests[1][0]['messages'];
        $this->assertStringNotContainsString('уточняйте разъём',json_encode($review,JSON_UNESCAPED_UNICODE));
        Http::assertSentCount(2);
    }
    public function test_function_calls_and_reg_rollback_use_the_selected_provider():void {
        $call=['id'=>'call_1','type'=>'function','function'=>['name'=>'read_product','arguments'=>'{"product_id":1}']];
        Http::fake(['api.deepseek.com/chat/completions'=>Http::response(['choices'=>[['finish_reason'=>'tool_calls','message'=>['content'=>null,'tool_calls'=>[$call]]]]]),
            'ai.reg.cloud/*'=>Http::response($this->completion('REG rollback'))]);
        $answer=app(CatalogChatClient::class)->complete([['role'=>'user','content'=>'Read']], [['type'=>'function','function'=>['name'=>'read_product']]]);
        $this->assertSame([$call],$answer['tool_calls']);
        $before=CatalogCompletionReceipt::fingerprint(['model'=>'same']);
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fixture-reg-key']);
        $this->assertNotSame($before,CatalogCompletionReceipt::fingerprint(['model'=>'same']));
        $this->assertSame('REG rollback',app(CatalogChatClient::class)->complete([['role'=>'user','content'=>'Read']])['content']);
        Http::assertSentCount(2);
    }
    public function test_unapproved_endpoint_cannot_receive_credentials():void {
        config(['ai.deepseek.endpoint'=>'https://other.example/chat/completions']);
        try {app(CatalogChatClient::class)->complete([]);$this->fail('Unsafe endpoint accepted');}
        catch(DescriptionProviderException){Http::assertNothingSent();}
    }
    public function test_successful_search_fetch_admits_evidence_without_calling_yandex():void {
        config(['catalog-knowledge.enabled'=>true]);
        [$result,$state,$p]=$this->research(['results'=>[['url'=>self::PAGE,'title'=>'Razer ABC-100 keyboard','snippet'=>'A keyboard']]]);
        $this->assertSame('matched',$result['status']);$this->assertSame('sufficient_evidence',$result['provider_attempts'][0]['reason']);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'yandex'));
        $sources=app(CatalogKnowledge::class)->sources($p);$this->assertCount(1,$sources);
        $source=array_values($sources)[0];$this->assertSame('deepseek_fetch',$source['retrieval']['method']);
        $this->assertTrue(app(CatalogEvidencePolicy::class)->sealed($source));
        $source['retrieval']['method']='fabricated';$this->assertFalse(app(CatalogEvidencePolicy::class)->sealed($source));
    }
    public function test_empty_result_uses_yandex_and_explains_why():void {
        [$result]=$this->research(['results'=>[]]);
        $this->assertSame('matched',$result['status']);
        $this->assertSame(['deepseek','yandex'],array_column($result['provider_attempts'],'provider'));
        $this->assertSame('empty_results',$result['provider_attempts'][0]['reason']);
    }
    public function test_draft_source_projection_preserves_discovery_in_card_and_saved_draft():void {
        [$result,$state,$p]=$this->research(['results'=>[['url'=>self::PAGE,'title'=>'Razer ABC-100 keyboard']]]);
        $this->app->instance(DescriptionGenerator::class,new class implements DescriptionGenerator {
            public function generate(array $facts):\App\Admin\Descriptions\DescriptionDraft {return new \App\Admin\Descriptions\DescriptionDraft('ready','Локальный черновик','test','');}
        });
        $state['known_ids']=[$p->id];$drafts=[];$requests=count(Http::recorded());
        $card=app(\App\Admin\Ai\CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('draft',$card['kind']);
        $this->assertSame('deepseek',$result['sources'][0]['search_provider']);
        $this->assertSame('deepseek',$card['sources'][0]['search_provider']);
        $this->assertSame('deepseek',array_values($drafts)[0]['sources'][0]['search_provider']);
        $this->assertCount($requests,Http::recorded());
        $this->assertSame('Original',$p->fresh()->description);
    }
    public function test_unverified_draft_sources_keep_saved_provider_and_do_not_infer_reader_or_model():void {
        $p=$this->product();$p->update(['specifications'=>[['name'=>'Цвет','value'=>'Чёрный']]]);
        $this->app->instance(DescriptionGenerator::class,new class implements DescriptionGenerator {
            public function generate(array $facts):\App\Admin\Descriptions\DescriptionDraft {return new \App\Admin\Descriptions\DescriptionDraft('ready','Локальный черновик','test','');}
        });
        foreach(['yandex',null] as $provider){
            $source=['product_id'=>$p->id,'sku'=>$p->sku,'url'=>'https://example.org/ABC-100','title'=>'Candidate','text'=>self::TEXT,'retrieval'=>['provider'=>'deepseek']];
            if($provider)$source['search_provider']=$provider;
            $state=['known_ids'=>[$p->id],'research_candidates'=>['candidate'=>$source]];$drafts=[];
            $card=app(\App\Admin\Ai\CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
            $this->assertSame('unverified',$card['sources'][0]['verification']);
            if($provider)$this->assertSame($provider,$card['sources'][0]['search_provider']);
            else $this->assertArrayNotHasKey('search_provider',$card['sources'][0]);
        }
        Http::assertNothingSent();
    }
    public function test_auth_failure_falls_back_without_retrying_or_leaking_upstream_body():void {
        [$result]=$this->research(['error'=>'PRIVATE ERROR'],401);
        $this->assertSame('matched',$result['status']);
        $this->assertSame('provider_error',$result['provider_attempts'][0]['reason']);
        $this->assertStringNotContainsString('PRIVATE ERROR',json_encode($result));
        Http::assertSentCount(2);
    }
    public function test_wrong_variant_even_with_http_success_uses_evidence_fallback():void {
        [$result,$state]=$this->research(['results'=>[['url'=>self::PAGE,'title'=>'Razer ABC-100 keyboard']]],200,'Razer ABC-101 Color: White.');
        $this->assertSame('matched',$result['status']);
        $this->assertSame('insufficient_evidence',$result['provider_attempts'][0]['reason']);
        $this->assertStringNotContainsString('ABC-101',json_encode($state['research_sources']));
    }
    public function test_single_provider_never_calls_reserve_even_on_failure():void {
        config(['catalog-research.mode'=>'single','catalog-research.single'=>'deepseek']);
        [$result]=$this->research([],429);
        $this->assertSame('candidates',$result['status']);Http::assertSentCount(1);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'yandex'));
    }
    public function test_priority_can_be_reversed_without_code_changes():void {
        config(['catalog-research.priority'=>['yandex','deepseek']]);
        [$result]=$this->research(['results'=>[]]);
        $this->assertSame('matched',$result['status']);$this->assertSame('yandex',$result['provider_attempts'][0]['provider']);
        Http::assertSentCount(1);Http::assertNotSent(fn($r)=>str_contains($r->url(),'deepseek'));
    }
    public function test_missing_primary_key_is_visible_and_does_not_disable_reserve():void {
        config(['catalog-research.deepseek_key'=>'']);[$result]=$this->research(['results'=>[]]);
        $this->assertSame('not_configured',$result['provider_attempts'][0]['reason']);$this->assertSame('matched',$result['status']);
        Http::assertSentCount(1);
    }
    public function test_search_summary_is_not_used_as_a_fetch_receipt():void {
        Http::fake(['api.deepseek.com/v1/tools/search'=>Http::response(['results'=>[['url'=>self::PAGE,'title'=>'Razer ABC-100','snippet'=>'Color Black','summary'=>self::TEXT,'content'=>self::TEXT]]]),
            'api.deepseek.com/v1/tools/fetch'=>Http::response(['title'=>'Razer ABC-100','content'=>''])]);
        $client=new CatalogDeepSeekSearch;$found=$client->post('search',['query'=>'ABC-100']);
        $this->assertSame('Color Black',$found['results'][0]['content']);
        $read=$client->post('extract',['urls'=>[self::PAGE]]);$this->assertSame([],$read['results']);$this->assertCount(1,$read['failed_results']);
    }
    public function test_fetch_cache_keeps_original_read_timestamp_and_budget_stops_network():void {
        Http::fake(['api.deepseek.com/v1/tools/fetch'=>Http::response(['content'=>self::TEXT])]);$client=new CatalogDeepSeekSearch;
        $first=$client->post('extract',['urls'=>[self::PAGE]]);$this->travel(1)->minutes();
        $second=$client->post('extract',['urls'=>[self::PAGE]]);$this->assertSame($first['results'][0]['fetched_at'],$second['results'][0]['fetched_at']);
        $this->assertTrue($second['cached']);Http::assertSentCount(1);
        request()->attributes->set('catalog_ai_deadline',microtime(true)-1);
        try {$client->post('search',['query'=>'new uncached']);$this->fail('Deadline ignored');}catch(DescriptionProviderException){Http::assertSentCount(1);}
    }
    public function test_invalid_policy_fails_closed_without_reactivating_legacy():void {
        config(['catalog-research.priority'=>['deepseek','typo']]);
        $this->assertFalse(CatalogResearch::configured());
        try {CatalogSearchPolicy::post('search',['query'=>'ABC-100']);$this->fail('Policy accepted');}catch(DescriptionProviderException){Http::assertNothingSent();}
    }
    public function test_deepseek_specification_extraction_keeps_numeric_gates_and_explicit_apply():void {
        config(['catalog-knowledge.enabled'=>true]);$p=$this->product();
        $text="Razer ABC-100\nThe panel is 10 mm thick.";
        $source=['product_id'=>$p->id,'sku'=>$p->sku,'verified_identifier'=>$p->sku,'url'=>self::PAGE,'title'=>$p->name,
            'text'=>$text,'official'=>true,'scope'=>'exact_product','fetched_at'=>now()->toIso8601String()];
        app(CatalogKnowledge::class)->remember($p,['research_sources'=>[substr(hash('sha256',self::PAGE),0,16)=>$source]],['sources'=>[['url'=>self::PAGE,'title'=>$p->name,'read_status'=>'read']]]);
        $sources=app(CatalogKnowledge::class)->sources($p);$source=reset($sources);
        $candidate=['product_id'=>$p->id,'sku'=>$p->sku,'source_id'=>$source['knowledge_id'],'quote'=>'The panel is 10 mm thick.',
            'original_name'=>'panel thickness','original_value'=>'10 mm','name'=>'Толщина панели','value'=>'10 мм','unit'=>'мм','existing_names'=>[]];
        Http::fake(['api.deepseek.com/chat/completions'=>Http::sequence()
            ->push($this->completion(json_encode(['candidates'=>[$candidate,[...$candidate,'value'=>'100 мм'],[...$candidate,'sku'=>'ABC-101']]],JSON_UNESCAPED_UNICODE)))
            ->push($this->completion('{"accepted":[0]}'))]);
        request()->attributes->set('catalog_user_instruction','Подготовь характеристики');$state=['known_ids'=>[$p->id]];
        $card=app(\App\Admin\Ai\CatalogSpecificationTools::class)->execute(['product_id'=>$p->id],$state,[]);
        $this->assertCount(1,$card['rows']);$this->assertSame('10 мм',$card['rows'][0]['value']);
        $this->assertEmpty($p->fresh()->specifications);Http::assertSentCount(2);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$card['rows'][0]['id'],'action'=>'add']]])->assertOk();
        $this->assertSame([['name'=>'Толщина панели','value'=>'10 мм']],$p->fresh()->specifications);
    }
    public function test_deepseek_chat_routes_a_read_only_catalogue_tool():void {
        $this->withoutVite();$p=$this->product();
        $call=['id'=>'find_1','type'=>'function','function'=>['name'=>'search_products','arguments'=>json_encode(['query'=>'ABC-100'])]];
        Http::fake(['api.deepseek.com/chat/completions'=>Http::sequence()
            ->push(['choices'=>[['finish_reason'=>'tool_calls','message'=>['content'=>null,'tool_calls'=>[$call]]]]])
            ->push($this->completion('Товар найден.'))]);
        $this->postJson('/admin/assistant/messages',['message'=>'Найди ABC-100'])->assertOk()
            ->assertJsonPath('turns.0.cards.0.products.0.id',$p->id)
            ->assertJsonPath('aiProvider.name','DeepSeek напрямую')->assertJsonPath('aiProvider.search_order',['DeepSeek','Яндекс'])
            ->assertDontSee('fixture-deepseek-key')->assertDontSee('fixture-search-key');
        $this->assertSame('Original',$p->fresh()->description);Http::assertSentCount(2);
        Http::assertSent(function($request) {
            $body=json_decode($request->body());
            $this->assertIsArray($body->tools);
            $names=[];
            foreach($body->tools as $tool) {
                $names[]=$tool->function->name;
                $this->assertInstanceOf(\stdClass::class,$tool->function->parameters->properties,$tool->function->name.' properties must serialize as a JSON object');
            }
            $this->assertContains('list_capabilities',$names);
            return true;
        });
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'reg.cloud'));
    }
    public function test_execution_progress_records_selected_provider():void {
        $conversation=\App\Models\CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Fixture','state'=>[],'history'=>[],'drafts'=>[]]);
        $id=(string)\Illuminate\Support\Str::uuid();
        \App\Admin\Ai\CatalogExecution::register($id,$conversation);
        \App\Admin\Ai\CatalogExecution::start($id,$conversation,'fixture');
        request()->attributes->set('catalog_execution_id',$id);
        foreach(['deepseek','reg'] as $provider) {
            config(['ai.description_provider'=>$provider]);
            \App\Admin\Ai\CatalogExecution::providerProgress('connecting',['purpose'=>'routing']);
            $run=\App\Admin\Ai\CatalogExecution::owned($id,$conversation);
            $this->assertSame($provider,$run['provider_progress']['provider']);
        }
    }
    public function test_adaptive_primary_pass_reserves_search_budget_for_yandex():void {
        config(['catalog-research.adaptive'=>true,'catalog-research.manufacturer_check'=>true,'catalog-research.max_search_requests'=>3]);
        [$result]=$this->research(['results'=>[]]);
        $this->assertSame('matched',$result['status']);
        $this->assertSame(['deepseek','yandex'],array_column($result['provider_attempts'],'provider'));
        $this->assertLessThanOrEqual(3,Http::recorded()->count());
        Http::assertSent(fn($r)=>str_contains($r->url(),'yandex'));
    }
    public function test_image_availability_does_not_depend_on_text_search_key():void {
        config(['catalog-research.yandex_key'=>'']);
        $this->assertTrue(CatalogResearch::configured());$this->assertFalse(CatalogResearch::imagesConfigured());
        try {(new CatalogResearch)->searchImages($this->product());$this->fail('Image lookup used a text-only provider');}
        catch(DescriptionProviderException){Http::assertNothingSent();}
    }
}
