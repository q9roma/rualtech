<?php
namespace Tests\Feature;
use App\Admin\Ai\CatalogResearch;
use App\Admin\Descriptions\DescriptionProviderException;
use App\Models\Product;
use Illuminate\Support\Facades\{Cache,Http,Storage};
use Tests\Support\CatalogYandexFixtures as Yandex;
use Tests\TestCase;
class CatalogResearchTest extends TestCase {
    protected function setUp():void {parent::setUp();$this->actingAs((new \App\Models\User)->forceFill(['id'=>1,'is_admin'=>true]));Yandex::configure();Storage::fake('local');config(['catalog-research.official_html_fallback'=>false,'catalog-research.manufacturer_check'=>false,'catalog-research.adaptive'=>false,'catalog-research.official_domains'=>['razer'=>['razer.com']]]);Http::preventStrayRequests();}
    private function product():Product {$p=new Product(['name'=>'Razer keyboard','brand'=>'Razer','sku'=>'RZ03-05000100-R3M1']);$p->id=822;return $p;}
    private function search(array $rows):void {Http::fake(['searchapi.api.cloud.yandex.net/v2/web/search'=>Http::response(Yandex::payload($rows))]);}
    public function test_exact_official_sku_is_read_before_other_models_exhaust_host_quota():void {
        config(['catalog-research.official_domains'=>['samsung'=>['samsung.com']]]);
        $p=new Product(['name'=>'Samsung S25HG400EI','brand'=>'Samsung','sku'=>'LS25HG400EIXCI']);$p->id=224;
        $wrong='https://www.samsung.com/uk/ls27hg402euxxu';$regional='https://www.samsung.com/au/ls25hg400eexxy';$exact='https://www.samsung.com/kz_ru/ls25hg400eixci';
        $this->search([['url'=>$regional,'title'=>'Samsung regional model'],['url'=>$wrong,'title'=>'Samsung 27 inch LS27HG402EUXXU'],['url'=>$exact,'title'=>'Samsung 25 inch LS25HG400EIXCI']]);
        $reader=Yandex::reader([$exact=>'Samsung LS25HG400EIXCI. IPS panel, 300 Hz, 25 inch.',$regional=>null]);
        $state=[];$result=(new CatalogResearch)->search($p,$state);
        $this->assertSame($exact,$reader->read[0]);$this->assertNotContains($wrong,$reader->read);$this->assertSame('matched',$result['status']);$this->assertCount(1,$state['research_sources']);
        $this->assertSame($exact,array_values($state['research_sources'])[0]['url']);$this->assertNotContains($wrong,array_column($result['sources'],'url'));$this->assertContains($exact,array_column($result['sources'],'url'));
    }
    public function test_missing_key_makes_no_request():void {
        config(['catalog-research.yandex_key'=>'']);$state=[];$this->assertSame('not_configured',(new CatalogResearch)->search($this->product(),$state)['status']);Http::assertNothingSent();
    }
    public function test_exact_official_source_and_evidence_are_required():void {
        $url='https://www.razer.com/test';$text='Razer RZ03-05000100-R3M1 Color: Black.';$this->search([['url'=>$url,'title'=>'Keyboard']]);$reader=Yandex::reader([$url=>$text]);
        $state=[];$client=new CatalogResearch;$result=$client->search($this->product(),$state);$this->assertSame('matched',$result['status']);$this->assertSame('exact_sku',$result['sources'][0]['match']);
        $rows=[['name'=>'Color','value'=>'Black','source_id'=>$result['sources'][0]['id'],'quote'=>$text]];$this->assertSame('Black',$client->facts($rows,822,$state)['facts'][0]['value']);$this->assertSame([$url],$reader->read);
        Http::assertSentCount(1);Http::assertSent(fn($r)=>$r->url()==='https://searchapi.api.cloud.yandex.net/v2/web/search'&&$r['groupSpec']['groupsOnPage']==='5'&&$r['query']['fixTypoMode']==='FIX_TYPO_MODE_OFF'&&str_contains($r['query']['queryText'],'site:razer.com'));
        $this->expectException(\InvalidArgumentException::class);$client->facts($rows,823,$state);
    }
    public function test_regional_mismatch_and_unofficial_or_private_urls_never_become_verified():void {
        $url='https://www.razer.com/test';$this->search([['url'=>$url],['url'=>'https://razer.com.evil.example/product'],['url'=>'https://127.0.0.1/private']]);$reader=Yandex::reader([$url=>'Razer RZ03-05000100-R3M2 Color Black']);
        $state=[];$result=(new CatalogResearch)->search($this->product(),$state);$this->assertSame('candidates',$result['status']);$this->assertCount(0,$result['sources']);$this->assertSame([],$state['research_sources']);$this->assertSame([$url],$reader->read);
    }
    public function test_unsubstantiated_fact_rejected_and_provider_failure_is_safe():void {
        $state=['research_sources'=>['id'=>['product_id'=>822,'sku'=>'ABC','text'=>'ABC Color Black','url'=>'https://www.razer.com/test','title'=>'Test']]];
        try{(new CatalogResearch)->facts([['source_id'=>'id','name'=>'Color','value'=>'White','quote'=>'ABC Color Black']],822,$state);$this->fail('Must reject');}catch(\InvalidArgumentException){$this->assertTrue(true);}
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(['secret'=>'private'],401)]);
        try{(new CatalogResearch)->search($this->product(),$state);$this->fail('Must fail');}catch(DescriptionProviderException $e){$this->assertStringNotContainsString('private',$e->getMessage());$this->assertSame(401,$e->getCode());}Http::assertSentCount(1);
    }
    public function test_wrong_model_is_not_read_and_page_failure_is_retained_in_source_and_cache():void {
        $url='https://www.razer.com/right';$wrong='https://www.razer.com/wrong';$this->search([['url'=>$wrong,'title'=>'RZ03-03080'],['url'=>$url,'title'=>'Comparison']]);$reader=Yandex::reader([$url=>null]);
        $state=[];$result=(new CatalogResearch)->search($this->product(),$state);$this->assertSame('different_model_in_title',$result['rejected_sources'][0]['rejection']);$this->assertSame('extract_failed',$result['sources'][0]['rejection']);$this->assertSame([$url],$reader->read);
        $failure=Cache::get('catalog-yandex:extract:v7:'.hash('sha256',$url))['failure'];$this->assertSame($url,$failure['url']);$this->assertSame('fixture_access_denied',$failure['reason']);
    }
    public function test_fact_quote_can_omit_sku_only_with_unambiguous_verified_identity():void {
        $url='https://www.razer.com/test';$this->search([['url'=>$url]]);Yandex::reader([$url=>'Razer RZ03-05000100-R3M1. Color: Black.']);$state=[];$client=new CatalogResearch;$result=$client->search($this->product(),$state);
        $facts=$client->facts([['source_id'=>$result['sources'][0]['id'],'name'=>'Color','value'=>'Black','quote'=>'Color: Black.']],822,$state);$this->assertSame('Black',$facts['facts'][0]['value']);
    }
    public function test_discovery_continues_until_claims_not_just_two_identifiers_are_confirmed():void {
        config(['catalog-research.adaptive'=>true,'catalog-research.official_domains.example'=>['manufacturer.example']]);$p=new Product(['brand'=>'Example','name'=>'Example ZX-120','sku'=>'ZX-120']);$p->id=900;
        $urls=['https://one.example/ZX-120','https://two.example/ZX-120','https://three.example/ZX-120'];$rows=array_map(fn($url)=>['url'=>$url,'title'=>'Example ZX-120'],$urls);
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::sequence()->push(Yandex::payload(array_slice($rows,0,2)))->push(Yandex::payload([$rows[2]]))]);
        $reader=Yandex::reader([$urls[0]=>"Example ZX-120\nColor: Red\nInterface: USB\n".str_repeat('Unique first page ',30),$urls[1]=>"Example ZX-120\nColor: Blue\n".str_repeat('Unique second page ',30),$urls[2]=>"Example ZX-120\nColor: Red\nInterface: USB"]);
        $state=[];$result=(new CatalogResearch)->search($p,$state);$this->assertSame('matched',$result['status']);$this->assertSame(2,$result['counts']['usable_sources']);Http::assertSentCount(2);$this->assertSame($urls,$reader->read);
    }
    public function test_multiple_variant_window_cannot_supply_facts():void {
        $url='https://www.razer.com/test';$this->search([['url'=>$url]]);Yandex::reader([$url=>'Razer RZ03-05000100-R3M1 Black. RZ03-05000100-R3M2 White.']);$state=[];$result=(new CatalogResearch)->search($this->product(),$state);
        $this->assertSame(1,$result['counts']['identity_only_sources']);$source=array_values($state['research_sources'])[0];$this->assertSame($this->product()->sku,$source['text']);$this->expectException(\InvalidArgumentException::class);
        (new CatalogResearch)->facts([['source_id'=>$result['sources'][0]['id'],'name'=>'Color','value'=>'Black','quote'=>'Black']],822,$state);
    }
    public function test_evidence_accumulates_between_queries_and_repeat_uses_cache():void {
        config(['catalog-research.adaptive'=>true,'catalog-research.official_domains.kingston'=>['kingston.com']]);$p=new Product(['name'=>'Canvas SDCS3/64GB','brand'=>'Kingston','sku'=>'SDCS3/64GB']);$p->id=507;
        $a='https://seller-one.example/product/SDCS3/64GB';$b='https://seller-two.example/product/SDCS3/64GB';$official='https://www.kingston.com/canvas-sdcs3';
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::sequence()->push(Yandex::payload([['url'=>$a,'title'=>'Kingston SDCS3/64GB']]))->push(Yandex::payload([['url'=>$b,'title'=>'Kingston SDCS3/64GB'],['url'=>$official,'title'=>'Kingston Canvas']]))]);
        $reader=Yandex::reader([$a=>"Kingston SDCS3/64GB\nCapacity: 64 GB",$b=>"Kingston SDCS3/64GB\nCapacity: 64 GB",$official=>"Kingston Canvas SDCS3/64GB\nCapacity: 64 GB\nRead speed: 100 MB/s"]);
        $state=[];$client=new CatalogResearch;$first=$client->search($p,$state);$this->assertSame('matched',$first['status']);$this->assertCount(3,$state['research_sources']);$this->assertSame(2,$first['usage']['search_requests']);
        $second=$client->search($p,$state);$this->assertSame('matched',$second['status']);$this->assertSame(0,$second['usage']['search_requests'],json_encode(['usage'=>$second['usage'],'http'=>Http::recorded()->count()]));$this->assertSame(0,$second['usage']['extract_requests']);Http::assertSentCount(2);$this->assertCount(3,$reader->read);$this->assertEqualsCanonicalizing([$a,$b,$official],$reader->read);
    }
    public function test_manufacturer_description_is_read_after_retail_identity_matches():void {
        config(['catalog-research.manufacturer_check'=>true,'catalog-research.official_domains.kingston'=>['kingston.com']]);$p=new Product(['name'=>'Canvas SDCS3/64GB','brand'=>'Kingston','sku'=>'SDCS3/64GB']);$p->id=507;
        $a='https://a.example/SDCS3/64GB';$b='https://b.example/SDCS3/64GB';$official='https://www.kingston.com/SDCS3/64GB';
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::sequence()->push(Yandex::payload([['url'=>$a,'title'=>'Kingston SDCS3/64GB'],['url'=>$b,'title'=>'Kingston SDCS3/64GB']]))->push(Yandex::payload([['url'=>$official,'title'=>'Kingston SDCS3/64GB']]))]);
        $reader=Yandex::reader([$a=>'Kingston SDCS3/64GB',$b=>'Kingston SDCS3/64GB',$official=>'Kingston SDCS3/64GB. A memory card designed for everyday storage of photos and files on compatible devices, with a compact form that fits supported mobile devices.']);
        $state=[];$result=(new CatalogResearch)->search($p,$state);$this->assertSame('description_read',$result['manufacturer']['status']);Http::assertSent(fn($r)=>str_contains($r['query']['queryText'],'site:kingston.com'));Http::assertSentCount(2);$this->assertSame([$a,$b,$official],$reader->read);
    }
    public function test_partial_read_cache_reads_only_missing_url_and_preserves_read_date():void {
        $p=$this->product();$cached='https://www.razer.com/cached-partial';$missing='https://www.razer.com/missing-partial';$date=now()->subHour()->toIso8601String();
        Cache::put('catalog-yandex:extract:v7:'.hash('sha256',$cached),['result'=>['url'=>$cached,'raw_content'=>'Razer '.$p->sku.' Color: Black.','fetched_at'=>$date]],now()->addHour());
        $this->search([['url'=>$cached,'title'=>$p->sku],['url'=>$missing,'title'=>$p->sku]]);$reader=Yandex::reader([$missing=>null]);$state=[];$result=(new CatalogResearch)->search($p,$state);
        $this->assertSame('matched',$result['status']);$this->assertSame(1,$result['usage']['requested_pages']);$this->assertSame($date,array_values($state['research_sources'])[0]['fetched_at']);$this->assertSame([$missing],$reader->read);Http::assertSentCount(1);
    }
}
