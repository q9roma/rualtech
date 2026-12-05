<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogKnowledge,CatalogResearch};
use App\Admin\Descriptions\{DescriptionCompletionCache,DescriptionProviderException,RegDescriptionGenerator};
use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,Http,Storage};
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;

class CatalogDescriptionEfficiencyTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp():void {
        parent::setUp();Yandex::configure();$this->actingAs(User::factory()->create(['is_admin'=>true]));
        Storage::fake('local');Cache::flush();Http::preventStrayRequests();
        config(['ai.description_cache.enabled'=>true,'ai.description_provider'=>'reg','ai.reg.api_key'=>'fake',
            'catalog-research.result_cache_enabled'=>true,'catalog-research.yandex_key'=>'fake',
            'catalog-research.adaptive'=>false,'catalog-research.manufacturer_check'=>false]);
    }
    private function facts():array {return ['name'=>'Кабель Example','brand'=>'Example','specifications'=>[['name'=>'Длина','value'=>'1 м']]];}
    public function test_identical_completions_are_reused_but_changed_facts_or_instructions_are_not():void {
        Yandex::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(['description'=>'Кабель для подключения.','confidence'=>80,'uncertain'=>[]],JSON_UNESCAPED_UNICODE)]]]])]);
        $g=app(RegDescriptionGenerator::class);$facts=$this->facts();
        $a=$g->generate($facts);$b=$g->generate($facts);
        $this->assertSame($a->draft,$b->draft);$this->assertNull($a->confidence);$this->assertSame($a->assessment,$b->assessment);$this->assertTrue(request()->attributes->get('catalog_description_cache_hit'));Http::assertSentCount(2);
        $facts['specifications'][0]['value']='2 м';$g->generate($facts);Http::assertSentCount(4);
        $facts['user_instruction']='Сократи';$g->generate($facts);Http::assertSentCount(6);
        config(['ai.reg.model'=>'another-model']);$g->generate($facts);Http::assertSentCount(8);
    }
    public function test_identical_provider_failure_has_cooldown_and_never_becomes_a_draft():void {
        Yandex::fake(['ai.reg.cloud/*'=>Http::response([],503)]);
        foreach([1,2] as $attempt)try{app(RegDescriptionGenerator::class)->generate($this->facts());$this->fail('Must fail');}
        catch(DescriptionProviderException $e){$this->assertStringContainsString('REG.ru',$e->getMessage());}
        Http::assertSentCount(1);$this->travel(21)->seconds();
        try{app(RegDescriptionGenerator::class)->generate($this->facts());$this->fail('Must fail');}catch(DescriptionProviderException){}
        Http::assertSentCount(2);
    }
    public function test_concurrent_identical_generation_cannot_make_a_second_provider_call():void {
        $cache=app(DescriptionCompletionCache::class);$calls=0;
        $draft=$cache->run([['content'=>'same']],1024,function()use($cache,&$calls){
            $calls++;
            try{$cache->run([['content'=>'same']],1024,function()use(&$calls){$calls++;return ['draft'=>'bad','confidence'=>1,'uncertain'=>[]];});$this->fail('Must be locked');}
            catch(DescriptionProviderException $e){$this->assertStringContainsString('уже готовится',$e->getMessage());}
            return ['draft'=>'good','confidence'=>90,'uncertain'=>[]];
        });
        $this->assertSame('good',$draft['draft']);$this->assertSame(1,$calls);Http::assertNothingSent();
    }
    public function test_refusal_is_not_a_ready_draft_and_does_not_trigger_another_paid_attempt():void {
        Yandex::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Недостаточно данных для описания.']]]])]);
        foreach([1,2] as $attempt)try{app(RegDescriptionGenerator::class)->generate($this->facts());$this->fail('Must reject refusal');}
        catch(DescriptionProviderException $e){$this->assertSame(1002,$e->getCode());}
        Http::assertSentCount(1);
    }
    public function test_recent_unsuccessful_search_is_reused_and_identity_change_invalidates_it():void {
        Yandex::fake(['www.wikidata.org/*'=>Http::response(['search'=>[]]),'search'=>Http::response(['results'=>[]])]);
        $p=Product::create(['name'=>'Example ZX-100','brand'=>'Example','sku'=>'ZX-100']);$state=[];
        $search=app(CatalogResearch::class);$search->search($p,$state);$before=count(Http::recorded());
        $result=$search->search($p,$state);$this->assertTrue($result['reused']);$this->assertSame(0,$result['usage']['search_requests']);
        $this->assertCount($before,Http::recorded());
        $p->sku='ZX-200';$p->name='Example ZX-200';$search->search($p,$state);
        $this->assertGreaterThan($before,count(Http::recorded()));
    }
    public function test_valid_retailer_evidence_is_reused_even_without_manufacturer_narrative():void {
        config(['catalog-knowledge.enabled'=>true,'catalog-research.manufacturer_check'=>true]);
        $p=Product::create(['name'=>'Example ZX-100','brand'=>'Example','sku'=>'ZX-100']);$sources=[];
        foreach(['one.example.com','two.example.org'] as $host){$url='https://'.$host.'/zx-100';$sources[substr(hash('sha256',$url),0,16)]=[
            'url'=>$url,'title'=>$p->name,'text'=>"Example ZX-100\nCapacity: 16 GB",'product_id'=>$p->id,
            'sku'=>$p->sku,'verified_identifier'=>$p->sku,'scope'=>'exact_product','official'=>false,'fetched_at'=>now()->toIso8601String()];}
        $k=app(CatalogKnowledge::class);$k->remember($p,['research_sources'=>$sources],['sources'=>array_values($sources)]);
        $state=[];$result=app(CatalogResearch::class)->search($p,$state);
        $this->assertTrue($result['reused']);$this->assertSame(2,$result['counts']['usable_sources']);Http::assertNothingSent();
    }
}
