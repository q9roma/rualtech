<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\Admin\Ai\{CatalogApiUsage,CatalogConversationApiUsage};
use Illuminate\Support\Facades\Http;
class CatalogDeepSeekPricingTest extends TestCase {
    protected function setUp():void {parent::setUp();Http::preventStrayRequests();$this->travelTo(\Carbon\Carbon::parse('2026-11-22T12:00:00Z'));CatalogApiUsage::begin();}
    private function recordCall(string $tool,array $body,int $status=200):array {
        CatalogApiUsage::send('deepseek',$tool,'https://api.deepseek.com',fn()=>new \Illuminate\Http\Client\Response(new \GuzzleHttp\Psr7\Response($status,[],json_encode($body))),'deepseek-flash');return CatalogApiUsage::snapshot();
    }
    private function body():array {return ['model'=>'deepseek-flash','usage'=>['prompt_tokens'=>1000,'prompt_cache_hit_tokens'=>800,'prompt_cache_miss_tokens'=>200,'completion_tokens'=>100]];}
    public function test_cache_rates_actual_model_and_frozen_history():void {
        $usage=$this->recordCall('chat.completions',$this->body());$this->assertEqualsWithDelta(0.0000924,$usage['known_cost_usd'],1e-10);$this->assertSame(0,$usage['unpriced_requests']);$this->assertNull($usage['estimated_cost_rub']);
        config(['catalog-api-pricing.deepseek.models.deepseek-flash'=>[99,99,99]]);
        $total=CatalogConversationApiUsage::aggregate([['execution_id'=>'one','api_usage'=>$usage],['execution_id'=>'one','api_usage'=>$usage]]);
        $this->assertSame(1,$total['requests']);$this->assertEquals($usage['known_cost_usd'],$total['known_cost_usd']);$this->assertEquals(0.003,$total['rows'][0]['pricing'][0]['cache_hit_per_million_usd']);
        CatalogApiUsage::begin();$body=$this->body();$body['model']='unpriced-model';$this->assertSame(1,$this->recordCall('chat.completions',$body)['unpriced_requests']);
    }
    public function test_partial_usage_is_unknown_and_mixed_currencies_are_not_added():void {
        $known=$this->recordCall('chat.completions',$this->body());$body=$this->body();unset($body['usage']['prompt_cache_hit_tokens'],$body['usage']['prompt_cache_miss_tokens']);$usage=$this->recordCall('chat.completions',$body);
        $this->assertSame(1,$usage['unpriced_requests']);$this->assertEquals($known['known_cost_usd'],$usage['known_cost_usd']);$this->assertSame(1,$usage['rows'][0]['missing_usage_requests']);
        CatalogApiUsage::send('yandex','image.search','https://example.test',fn()=>new \Illuminate\Http\Client\Response(new \GuzzleHttp\Psr7\Response(200,[],'{}')));$usage=CatalogApiUsage::snapshot();
        $total=CatalogConversationApiUsage::aggregate([['api_usage'=>$usage],[]]);$this->assertEquals(0.915,$total['known_cost_rub']);$this->assertEquals($known['known_cost_usd'],$total['known_cost_usd']);$this->assertSame(1,$total['unrecorded_turns']);
    }
    public function test_standalone_billing_empty_errors_and_malformed_response():void {
        $this->recordCall('web.search',['results'=>[['url'=>'https://example.test']]]);
        $this->recordCall('web.search',['results'=>[]]);$this->recordCall('web.search',['error'=>[]],429);
        $this->recordCall('web.fetch',['content'=>'Page']);$this->recordCall('web.fetch',['content'=>'']);$this->recordCall('web.fetch',[],404);
        $usage=CatalogApiUsage::snapshot();$this->assertEquals(0.0015,$usage['known_cost_usd']);$this->assertSame(0,$usage['unpriced_requests']);$this->assertSame(2,$usage['failed_requests']);
        $this->assertSame(1,$this->recordCall('web.fetch',['unexpected'=>true])['unpriced_requests']);
    }
    public function test_peak_boundaries_weekends_and_unknown_transport():void {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-23T01:00:00Z'));$usage=$this->recordCall('chat.completions',$this->body());$this->assertEqualsWithDelta(0.0001848,$usage['known_cost_usd'],1e-10);$this->assertSame('peak_upper_bound',$usage['rows'][0]['pricing'][0]['band']);
        CatalogApiUsage::begin();$this->travelTo(\Carbon\Carbon::parse('2026-11-23T04:00:00Z'));$this->assertEqualsWithDelta(0.0000924,$this->recordCall('chat.completions',$this->body())['known_cost_usd'],1e-10);
        try {CatalogApiUsage::send('deepseek','web.search','https://api.deepseek.com',fn()=>throw new \Illuminate\Http\Client\ConnectionException('timeout'));}catch(\Illuminate\Http\Client\ConnectionException){}
        $this->assertSame(1,CatalogApiUsage::snapshot()['unpriced_requests']);
    }
}

