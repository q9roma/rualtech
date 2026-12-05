<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\Admin\Ai\{CatalogExchangeRate,CatalogApiUsage,CatalogConversationApiUsage};
use Illuminate\Support\Facades\{Cache,Http};
class CatalogExchangeRateTest extends TestCase {
    protected function setUp():void {parent::setUp();Cache::flush();Http::preventStrayRequests();$this->travelTo(\Carbon\Carbon::parse('2026-11-22T12:00:00+03:00'));}
    private function xml(string $rate='930,5000',string $date='21.11.2026'):string {return '<?xml version="1.0" encoding="windows-1251"?><ValCurs Date="'.$date.'" name="Foreign Currency Market"><Valute ID="R01235"><NumCode>840</NumCode><CharCode>USD</CharCode><Nominal>10</Nominal><Name>US Dollar</Name><Value>'.$rate.'</Value><VunitRate>93,05</VunitRate></Valute></ValCurs>';}
    private function usage():array {
        CatalogApiUsage::begin();CatalogApiUsage::send('deepseek','web.search','https://api.deepseek.com',fn()=>new \Illuminate\Http\Client\Response(new \GuzzleHttp\Psr7\Response(200,[],json_encode(['results'=>[['url'=>'https://example.test']]]))));return CatalogApiUsage::snapshot();
    }
    public function test_daily_rate_nominal_conversion_and_frozen_history():void {
        Http::fake(['www.cbr.ru/*'=>Http::response($this->xml())]);
        $first=$this->usage();$this->assertEquals(0.00075,$first['known_cost_usd']);$this->assertEqualsWithDelta(0.069788,$first['known_cost_rub'],1e-6);$this->assertSame(0,$first['unconverted_usd_requests']);$this->assertNotNull($first['estimated_cost_rub']);
        $rate=$first['rows'][0]['pricing'][0]['exchange_rate'];$this->assertEquals(93.05,$rate['rate']);$this->assertSame('2026-11-21',$rate['effective_date']);
        $this->usage();Http::assertSentCount(1);Http::assertSent(fn($r)=>$r['date_req']==='22/11/2026'&&!$r->hasHeader('Authorization'));
        $this->travelTo(\Carbon\Carbon::parse('2026-11-23T12:00:00+03:00'));Http::fake(['www.cbr.ru/*'=>Http::response($this->xml('1000,0000','23.11.2026'))]);$next=$this->usage();
        $history=CatalogConversationApiUsage::aggregate([['execution_id'=>'a','api_usage'=>$first],['execution_id'=>'b','api_usage'=>$next],['execution_id'=>'b','api_usage'=>$next]]);
        $this->assertSame(2,$history['requests']);$this->assertEqualsWithDelta($first['known_cost_rub']+$next['known_cost_rub'],$history['known_cost_rub'],1e-8);$this->assertSame(0,$history['unconverted_usd_requests']);
        $this->assertEquals(93.05,$first['rows'][0]['pricing'][0]['exchange_rate']['rate']);
    }
    public function test_unavailable_rate_is_cached_without_blocking_or_zeroing_expense():void {
        Http::fake(['www.cbr.ru/*'=>Http::response([],503),'open.er-api.com/*'=>Http::response([],503)]);$usage=$this->usage();$this->usage();Http::assertSentCount(2);
        $this->assertSame(0,$usage['unpriced_requests']);$this->assertNull($usage['estimated_cost_rub']);$this->assertEquals(0.00075,$usage['unconverted_cost_usd']);$this->assertSame(1,$usage['unconverted_usd_requests']);
    }
    public function test_invalid_future_old_and_entity_xml_is_rejected():void {
        foreach(['garbage',$this->xml('-1'),$this->xml('100','23.11.2026'),$this->xml('100','01.10.2026'),str_replace('<Nominal>10','<Nominal>0',$this->xml()),'<!DOCTYPE ValCurs [<!ENTITY x SYSTEM "file:///not-allowed">]>'.$this->xml()] as $xml)$this->assertNull(CatalogExchangeRate::parse($xml,now('Europe/Moscow')));
    }
    public function test_legacy_usd_is_not_reconverted_when_aggregating_with_new_rub():void {
        Http::fake(['www.cbr.ru/*'=>Http::response($this->xml())]);$new=$this->usage();$old=$new;unset($old['rows'][0]['unconverted_cost_usd'],$old['rows'][0]['unconverted_usd_requests']);$old['rows'][0]['known_cost_rub']=0;$old['rows'][0]['estimated_cost_rub']=null;$old['rows'][0]['pricing']=[];
        $total=CatalogConversationApiUsage::aggregate([['api_usage'=>$old],['api_usage'=>$new]]);$this->assertEquals(0.00075,$total['unconverted_cost_usd']);$this->assertEquals($new['known_cost_rub'],$total['known_cost_rub']);$this->assertNull($total['estimated_cost_rub']);Http::assertSentCount(1);
    }
    private function reserve():array {return ['result'=>'success','base_code'=>'USD','time_last_update_unix'=>now()->timestamp-3600,'rates'=>['USD'=>1,'RUB'=>82.062616]];}
    public function test_independent_reserve_is_cached_and_preserves_its_identity():void {
        Http::fake(['www.cbr.ru/*'=>Http::failedConnection(),'open.er-api.com/*'=>Http::response($this->reserve())]);
        $first=$this->usage();$this->usage();Http::assertSentCount(2);
        $rate=$first['rows'][0]['pricing'][0]['exchange_rate'];$this->assertSame('exchangerate_api_reference_rate',$rate['basis']);$this->assertSame(CatalogExchangeRate::RESERVE,$rate['source']);$this->assertSame('Rates By Exchange Rate API',$rate['attribution']);
        $this->assertEqualsWithDelta(0.00075*82.062616,$first['known_cost_rub'],1e-12);$this->assertSame(0,$first['unconverted_usd_requests']);
        Http::assertSent(fn($r)=>$r->url()===CatalogExchangeRate::RESERVE&&!$r->hasHeader('Authorization'));
    }
    public function test_reserve_rejects_wrong_direction_missing_rub_bad_date_and_invalid_rates():void {
        $good=$this->reserve();$this->assertNotNull(CatalogExchangeRate::parseReserve(json_encode($good),now()));
        foreach([['result'=>'error'],['base_code'=>'RUB'],['time_last_update_unix'=>now()->timestamp+1],['time_last_update_unix'=>now()->timestamp-73*3600],['rates'=>['USD'=>1]],['rates'=>['USD'=>2,'RUB'=>82]],['rates'=>['USD'=>1,'RUB'=>0]],['rates'=>['USD'=>1,'RUB'=>-82]]] as $patch)$this->assertNull(CatalogExchangeRate::parseReserve(json_encode(array_replace($good,$patch)),now()));
        $this->assertNull(CatalogExchangeRate::parseReserve('not json',now()));
    }
}
