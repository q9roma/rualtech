<?php

namespace Tests\Feature;

use App\Admin\Ai\{CatalogApiUsage, CatalogExecution, CatalogYandexSearch, RegChatClient};
use App\Jobs\RunCatalogChat;
use App\Models\{CatalogConversation, Product, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{Cache, Gate, Http, Queue, Storage};
use Tests\TestCase;

class CatalogApiUsageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['inertia.ssr.enabled'=>false, 'ai.description_provider'=>'reg', 'ai.reg.api_key'=>'private-api-key',
            'ai.reg.model'=>'deepseek-v4.1-flash', 'catalog-research.yandex_folder'=>'private-folder', 'catalog-research.yandex_key'=>'private-search-key',
            'catalog-api-pricing.reg.models'=>['deepseek-v4.1-flash'=>['input_per_million_rub'=>100, 'output_per_million_rub'=>200]]]);
    }

    private function answer(): array
    {
        return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Готово']]],
            'usage'=>['prompt_tokens'=>1000,'completion_tokens'=>500]];
    }

    private function admin(): User
    {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);return $user;
    }

    public function test_actual_model_calls_are_priced_persisted_and_isolated_between_turns(): void
    {
        $this->admin();Http::fake(['ai.reg.cloud/*'=>Http::response($this->answer())]);
        $first=$this->postJson('/admin/assistant/messages',['message'=>'Привет, помощник'])->assertOk();
        $usage=$first->json('turns.0.api_usage');
        $this->assertSame(1,$usage['requests']);$this->assertEquals(0.2,$usage['estimated_cost_rub']);
        $this->assertEquals(1000,$usage['rows'][0]['input_tokens']);
        $this->assertSame('ai.reg.cloud',$usage['rows'][0]['destination']);
        $this->assertStringNotContainsString('private-',json_encode($usage));
        $conversation=$first->json('conversationId');
        $this->getJson('/admin/assistant?conversation_id='.$conversation.'&read_only=1')->assertOk()->assertJsonPath('turns.0.api_usage.requests',1);
        $this->postJson('/admin/assistant/messages',['message'=>'Спасибо, помощник','conversation_id'=>$conversation])
            ->assertOk()->assertJsonPath('turns.1.api_usage.requests',1);
        $this->assertFalse(request()->attributes->has('catalog_api_usage'));
        Http::assertSentCount(2);
        $requests=Http::recorded();
        $this->assertStringNotContainsString('api_usage',json_encode($requests[1][0]['messages']));
    }

    public function test_yandex_retry_counts_every_attempt_and_cache_does_not_add_calls(): void
    {
        $this->travelTo(now()->setTimezone('Europe/Moscow')->setTime(12,0));
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::sequence()->push([],429)->push(['rawData'=>base64_encode('<yandexsearch><response/></yandexsearch>')])]);
        CatalogApiUsage::begin();$search=app(CatalogYandexSearch::class);
        $search->post('search',['query'=>'test usage']);$search->post('search',['query'=>'test usage']);
        $usage=CatalogApiUsage::snapshot();
        $this->assertSame(2,$usage['requests']);$this->assertSame(1,$usage['failed_requests']);
        $this->assertSame(1,$usage['unpriced_requests']);$this->assertNull($usage['estimated_cost_rub']);
        $this->assertEquals(0.488,$usage['known_cost_rub']);Http::assertSentCount(2);
        CatalogApiUsage::begin();$search->post('search',['query'=>'test usage']);
        $this->assertSame(0,CatalogApiUsage::snapshot()['requests']);
        CatalogApiUsage::end();$this->travelBack();
    }

    public function test_yandex_night_images_and_generative_have_distinct_rates(): void
    {
        $this->travelTo(now()->setTimezone('Europe/Moscow')->setTime(2,0));
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(['rawData'=>base64_encode('<yandexsearch><response/></yandexsearch>')])]);
        CatalogApiUsage::begin();
        app(CatalogYandexSearch::class)->post('search',['query'=>'night']);
        app(CatalogYandexSearch::class)->post('search',['query'=>'images','include_images'=>true]);
        CatalogApiUsage::send('yandex','gen.search','https://searchapi.api.cloud.yandex.net',fn()=>Http::post('https://searchapi.api.cloud.yandex.net/v2/gen/search'));
        $rows=CatalogApiUsage::snapshot()['rows'];
        $this->assertEquals([0.366,0.915,5.08],array_column($rows,'estimated_cost_rub'));
        CatalogApiUsage::end();$this->travelBack();
    }

    public function test_unknown_model_missing_usage_and_negative_tariff_never_become_zero(): void
    {
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->answer())->push($this->answer())->push(['choices'=>$this->answer()['choices']])]);CatalogApiUsage::begin();
        config(['ai.reg.model'=>'another-model']);app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]);
        $this->assertNull(CatalogApiUsage::snapshot()['estimated_cost_rub']);
        config(['ai.reg.model'=>'deepseek-v4.1-flash','catalog-api-pricing.reg.models'=>['deepseek-v4.1-flash'=>['input_per_million_rub'=>-1,'output_per_million_rub'=>200]]]);
        app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]);
        $this->assertSame(2,CatalogApiUsage::snapshot()['unpriced_requests']);
        config(['catalog-api-pricing.reg.models'=>['deepseek-v4.1-flash'=>['input_per_million_rub'=>100,'output_per_million_rub'=>200]]]);
        app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]);
        $this->assertSame(3,CatalogApiUsage::snapshot()['unpriced_requests']);
        CatalogApiUsage::end();
    }

    public function test_response_model_selects_its_own_tariff_and_unknown_alias_is_not_priced(): void
    {
        config(['catalog-api-pricing.reg.models.resolved-model'=>['input_per_million_rub'=>300,'output_per_million_rub'=>400]]);
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()
            ->push(['model'=>'resolved-model', ...$this->answer()])
            ->push(['model'=>'unknown-model', ...$this->answer()])]);
        CatalogApiUsage::begin();
        app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]);
        app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]);
        $usage=CatalogApiUsage::snapshot();
        $this->assertSame('resolved-model',$usage['rows'][0]['model']);
        $this->assertEquals(0.5,$usage['known_cost_rub']);
        $this->assertNull($usage['estimated_cost_rub']);
        $this->assertSame(['missing_model_tariff'],$usage['rows'][1]['unpriced_reasons']);
        Http::assertSentCount(2);CatalogApiUsage::end();
    }

    public function test_reg_and_search_total_includes_every_call_once_and_does_not_double_count_cached_or_reasoning_tokens(): void
    {
        config(['catalog-api-pricing.reg.models'=>['deepseek-v4.1-flash'=>['input_per_million_rub'=>48,'output_per_million_rub'=>156,'source'=>'user_provided_2026-11-16']]]);
        $this->travelTo(now()->setTimezone('Europe/Moscow')->setTime(12,0));
        $answer=$this->answer();
        $answer['usage']['prompt_tokens_details']=['cached_tokens'=>900];
        $answer['usage']['completion_tokens_details']=['reasoning_tokens'=>400];
        Http::fake(['ai.reg.cloud/*'=>Http::response($answer),'searchapi.api.cloud.yandex.net/*'=>Http::response([])]);
        CatalogApiUsage::begin();
        for($i=0;$i<2;$i++) app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]);
        CatalogApiUsage::send('yandex','web.search','https://searchapi.api.cloud.yandex.net',fn()=>Http::post('https://searchapi.api.cloud.yandex.net/search'));
        $usage=CatalogApiUsage::snapshot();
        $this->assertSame(3,$usage['requests']);
        $this->assertEquals(0.74,$usage['estimated_cost_rub']);
        $this->assertSame('user_provided_2026-11-16',$usage['rows'][0]['pricing'][0]['source']);
        $this->assertSame('base_input_rate',$usage['rows'][0]['pricing'][0]['cached_input_policy']);
        $this->assertEquals(2000,$usage['rows'][0]['input_tokens']);
        $this->assertEquals(1000,$usage['rows'][0]['output_tokens']);
        $this->assertSame($usage,CatalogApiUsage::snapshot());
        Http::assertSentCount(3);CatalogApiUsage::end();$this->travelBack();
    }

    public function test_missing_rates_and_usage_explain_incomplete_total(): void
    {
        config(['catalog-api-pricing.reg.models'=>[]]);
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push(['choices'=>$this->answer()['choices']])->push($this->answer())]);
        CatalogApiUsage::begin();
        app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]);
        config(['catalog-api-pricing.reg.models'=>['deepseek-v4.1-flash'=>['input_per_million_rub'=>100,'output_per_million_rub'=>200]]]);
        app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]);
        $usage=CatalogApiUsage::snapshot();
        $this->assertSame(['missing_model_tariff','missing_tokens'],$usage['rows'][0]['unpriced_reasons']);
        $this->assertSame(1,$usage['unpriced_requests']);
        $this->assertEquals(0.2,$usage['known_cost_rub']);
        $this->assertNull($usage['estimated_cost_rub']);CatalogApiUsage::end();
    }

    public function test_local_history_reestimate_preserves_unknown_coverage_and_is_idempotent(): void
    {
        config(['catalog-api-pricing.reg.models'=>['deepseek-v4.1-flash'=>['input_per_million_rub'=>48,'output_per_million_rub'=>156,'source'=>'user_provided_2026-11-16']]]);
        $usage=['rows'=>[
            ['service'=>'reg','model'=>'deepseek-v4.1-flash','requests'=>3,'failed_requests'=>1,'unpriced_requests'=>3,'known_cost_rub'=>0,'estimated_cost_rub'=>null,'input_tokens'=>10829,'output_tokens'=>4213],
            ['service'=>'yandex','requests'=>7,'failed_requests'=>0,'unpriced_requests'=>0,'known_cost_rub'=>3.416,'estimated_cost_rub'=>3.416],
        ],'requests'=>10,'unpriced_requests'=>3,'known_cost_rub'=>3.416,'estimated_cost_rub'=>null];
        $turn=['api_usage'=>$usage];
        $c=CatalogConversation::create(['user_id'=>$this->admin()->id,'title'=>'Usage','history'=>[$turn],'state'=>['turns'=>[$turn]],'drafts'=>[]]);
        $this->artisan('catalog:api-usage-reestimate',['conversation'=>$c->id])->assertSuccessful();
        $this->assertEquals($usage,$c->fresh()->history[0]['api_usage']);
        $this->artisan('catalog:api-usage-reestimate',['conversation'=>$c->id,'--apply'=>true])->assertSuccessful();
        $saved=$c->fresh()->history[0]['api_usage'];
        $this->assertEquals(4.59302,$saved['known_cost_rub']);
        $this->assertEquals(1.17702,$saved['rows'][0]['known_cost_rub']);
        $this->assertNull($saved['estimated_cost_rub']);
        $this->assertSame(3,$saved['unpriced_requests']);
        $this->assertSame(['historical_token_coverage_unknown','request_failed'],$saved['rows'][0]['unpriced_reasons']);
        $this->assertSame('user_provided_2026-11-16',$saved['rows'][0]['historical_token_estimate']['pricing']['source']);
        $this->assertEquals($saved,$c->fresh()->state['turns'][0]['api_usage']);
        $this->artisan('catalog:api-usage-reestimate',['conversation'=>$c->id,'--apply'=>true])->assertSuccessful();
        $this->assertSame($saved,$c->fresh()->history[0]['api_usage']);
        Http::assertNothingSent();
    }

    public function test_history_reestimate_does_not_add_cost_to_already_partly_priced_or_missing_token_rows(): void
    {
        $row=['service'=>'reg','model'=>'deepseek-v4.1-flash','requests'=>2,'failed_requests'=>0,'unpriced_requests'=>1,'known_cost_rub'=>0.2,'estimated_cost_rub'=>null,'input_tokens'=>1000,'output_tokens'=>500];
        $usage=['rows'=>[$row],'unpriced_requests'=>1,'known_cost_rub'=>0.2,'estimated_cost_rub'=>null];
        $this->assertSame($usage,CatalogApiUsage::reestimateHistoricalTokens($usage));
        $usage['rows'][0]=[...$row,'unpriced_requests'=>2,'known_cost_rub'=>0.0,'input_tokens'=>0,'output_tokens'=>0];
        $usage['known_cost_rub']=0.0;$usage['unpriced_requests']=2;
        $this->assertSame($usage,CatalogApiUsage::reestimateHistoricalTokens($usage));
    }

    public function test_reg_failed_attempt_and_successful_retry_are_counted_once_each(): void
    {
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push([],429)->push($this->answer())]);
        CatalogApiUsage::begin();
        for($i=0;$i<2;$i++) {
            try { app(RegChatClient::class)->complete([['role'=>'user','content'=>'test']]); }
            catch (\App\Admin\Descriptions\DescriptionProviderException $error) { $this->assertSame(0,$i); }
        }
        $usage=CatalogApiUsage::snapshot();
        $this->assertSame(2,$usage['requests']);
        $this->assertSame(1,$usage['failed_requests']);
        $this->assertSame(1,$usage['unpriced_requests']);
        $this->assertSame(['request_failed'],$usage['rows'][0]['unpriced_reasons']);
        $this->assertEquals(0.2,$usage['known_cost_rub']);
        $this->assertNull($usage['estimated_cost_rub']);
        Http::assertSentCount(2);CatalogApiUsage::end();
    }

    public function test_tavily_reported_credits_are_priced_only_with_explicit_rate(): void
    {
        Http::fake(['api.tavily.com/*'=>Http::response(['usage'=>['credits'=>2]])]);CatalogApiUsage::begin();
        config(['catalog-api-pricing.tavily.credit_rub'=>null]);
        CatalogApiUsage::send('tavily','search','https://api.tavily.com',fn()=>Http::post('https://api.tavily.com/search'));
        config(['catalog-api-pricing.tavily.credit_rub'=>0.75]);
        CatalogApiUsage::send('tavily','extract','https://api.tavily.com',fn()=>Http::post('https://api.tavily.com/extract'));
        $usage=CatalogApiUsage::snapshot();$this->assertEquals(1.5,$usage['known_cost_rub']);
        $this->assertSame(1,$usage['unpriced_requests']);$this->assertNull($usage['estimated_cost_rub']);
        CatalogApiUsage::end();
    }

    public function test_timeout_is_counted_and_survives_failed_response_history(): void
    {
        $this->admin();Http::fake(fn()=>throw new ConnectionException('private connection details'));
        $this->postJson('/admin/assistant/messages',['message'=>'Помоги с товаром'])->assertStatus(503)
            ->assertJsonPath('api_usage.requests',1)->assertJsonPath('api_usage.failed_requests',1)->assertJsonPath('api_usage.estimated_cost_rub',null);
        $this->getJson('/admin/assistant')->assertOk()->assertJsonPath('turns.0.api_usage.requests',1);
        $this->assertFalse(request()->attributes->has('catalog_api_usage'));
    }

    public function test_cancelled_response_keeps_cost_of_already_completed_call(): void
    {
        $user=$this->admin();
        $c=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Usage','state'=>[],'history'=>[],'drafts'=>[]]);
        $id=(string)\Illuminate\Support\Str::uuid();CatalogExecution::register($id,$c);
        Http::fake(['ai.reg.cloud/*'=>function()use($id,$c){CatalogExecution::cancel($id,$c);return Http::response($this->answer());}]);
        $this->postJson('/admin/assistant/messages',['message'=>'Помоги с товаром','conversation_id'=>$c->id,'execution_id'=>$id])->assertOk()
            ->assertJsonPath('execution.status','cancelled')->assertJsonPath('turns.0.api_usage.requests',1)->assertJsonPath('turns.0.api_usage.estimated_cost_rub',0.2);
    }

    public function test_queue_worker_uses_same_accounting_and_restores_request_scope(): void
    {
        Queue::fake();$user=$this->admin();$c=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Usage','state'=>[],'history'=>[],'drafts'=>[]]);
        $id=(string)\Illuminate\Support\Str::uuid();CatalogExecution::register($id,$c);$input=['message'=>'Помоги с товаром'];
        CatalogExecution::enqueue($id,$c,$input);Http::fake(['ai.reg.cloud/*'=>Http::response($this->answer())]);
        (new RunCatalogChat($user->id,$c->id,$id,$input))->handle();
        $this->assertSame(1,$c->fresh()->history[0]['api_usage']['requests']);
        $this->assertSame('completed',CatalogExecution::owned($id,$c)['status']);
        $this->assertFalse(request()->attributes->has('catalog_api_usage'));
    }

    public function test_non_admin_panel_staff_cannot_receive_current_or_historical_statistics(): void
    {
        $user=$this->admin();Http::fake(['ai.reg.cloud/*'=>Http::response($this->answer())]);
        $this->postJson('/admin/assistant/messages',['message'=>'Привет'])->assertOk()->assertJsonPath('turns.0.api_usage.requests',1);
        $user->forceFill(['is_admin'=>false])->save();$this->actingAs($user);
        // Simulate future staff permissions: panel and product access granted, administrator role absent.
        $this->withoutMiddleware(\App\Http\Middleware\RequireAdmin::class);Gate::before(fn()=>true);
        $this->getJson('/admin/assistant')->assertOk()->assertJsonMissingPath('turns.0.api_usage');
        $this->postJson('/admin/assistant/messages',['message'=>'Ещё ответ'])->assertOk()->assertJsonMissingPath('turns.1.api_usage');
        $this->assertFalse(CatalogApiUsage::canView($user));
        $this->assertSame(['cards'=>[['kind'=>'sources']]],CatalogApiUsage::redact(['api_usage'=>['requests'=>1],'cards'=>[['kind'=>'sources','usage'=>['credits'=>2],'estimated_cost_rub'=>5]]]));
        $this->postJson('/admin/products/description-draft',['mode'=>'demo','name'=>'Кабель','specifications'=>[]])->assertOk()->assertJsonMissingPath('api_usage');
    }

    public function test_local_only_answer_and_standalone_form_show_zero_real_calls(): void
    {
        $this->admin();Http::fake();$p=Product::create(['name'=>'Local item']);
        $this->postJson('/admin/assistant/messages',['message'=>'Покажи товар №'.$p->id])->assertOk()
            ->assertJsonPath('turns.0.api_usage.requests',0)->assertJsonPath('turns.0.api_usage.estimated_cost_rub',0);
        $this->postJson('/admin/products/description-draft',['mode'=>'demo','name'=>'Кабель','specifications'=>[]])->assertOk()->assertJsonPath('api_usage.requests',0);
        Http::assertNothingSent();
    }
}
