<?php
namespace Tests\Feature;

use App\Admin\Ai\CatalogExecution;
use App\Jobs\RunCatalogChat;
use App\Models\{CatalogConversation,Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,Http,Queue,Storage};
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;

/** The ordinary UI contract: attach -> reserve -> enqueue -> job -> controller -> persisted draft. */
class CatalogDescriptionWorkflowTest extends TestCase
{
    use RefreshDatabase;
    private User $admin;
    protected function setUp():void {
        parent::setUp();Yandex::configure();$this->admin=User::factory()->create(['is_admin'=>true]);$this->actingAs($this->admin);
        Storage::fake('local');Cache::flush();Http::preventStrayRequests();
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','ai.description_cache.enabled'=>true,
            'catalog-knowledge.enabled'=>true,'catalog-research.yandex_key'=>'fake','catalog-research.result_cache_enabled'=>true,
            'catalog-research.adaptive'=>false,'catalog-research.manufacturer_check'=>false,'catalog-research.official_html_fallback'=>false]);
    }
    private function submit(Product $p):CatalogConversation {
        $this->travel(61)->seconds(); // independent user submissions, outside HTTP throttle window
        $this->actingAs($this->admin);Queue::fake();
        $c=CatalogConversation::create(['user_id'=>$this->admin->id,'title'=>'Description workflow','state'=>['turns'=>[]],'history'=>[],'drafts'=>[]]);
        $base='/admin/assistant/conversations/'.$c->id.'/executions';
        $id=$this->postJson($base)->assertCreated()->json('execution.id');
        $body=['message'=>'Создай описание для этого товара','selected_product_ids'=>[$p->id]];
        $this->postJson($base.'/'.$id.'/run',$body)->assertAccepted();
        $this->postJson($base.'/'.$id.'/run',$body)->assertAccepted();Queue::assertPushed(RunCatalogChat::class,1);
        (new RunCatalogChat($this->admin->id,$c->id,$id,$body))->handle();
        $this->assertSame('completed',CatalogExecution::owned($id,$c)['status']);
        $c->refresh();$this->assertSame($body['message'],$c->history[0]['user']);
        return $c;
    }
    public function test_existing_server_monitor_and_cable_facts_do_not_depend_on_external_search():void {
        foreach([
            ['Сервер Example SV-100','SV-100',[['name'=>'Оперативная память','value'=>'32 ГБ']]],
            ['Монитор Example MON-100','MON-100',[['name'=>'Разрешение','value'=>'1920 × 1080']]],
            ['Кабель Example CAB-100','CAB-100',[['name'=>'Длина','value'=>'1 м']]],
        ] as [$name,$sku,$specs]){
            Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
            Yandex::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response([],503),'ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>$name.'.']]]])]);
            $p=Product::create(['name'=>$name,'brand'=>'Example','sku'=>$sku,'specifications'=>$specs,'description'=>'Editor text']);
            $c=$this->submit($p);$this->assertCount(1,$c->drafts);$this->assertSame('Editor text',$p->fresh()->description);
            Http::assertNotSent(fn($r)=>str_contains($r->url(),'tavily'));Http::assertSentCount(2);
        }
    }
    public function test_recorded_adapter_and_ssd_sources_produce_ordinary_drafts_and_reuse_results():void {
        foreach([
            ['Cudy','WE1300','Беспроводной адаптер Cudy WE1300 PCI-E','catalog-cudy-consensus.json','867 Mbps'],
            ['Kingston','SNV3S/2000G','Накопитель SSD Kingston SNV3S/2000G','catalog-ssd-consensus.json','2 TB'],
        ] as [$brand,$sku,$name,$fixture,$fact]){
            Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
            $rows=json_decode(file_get_contents(base_path('tests/Fixtures/'.$fixture)),true);
            $sentContexts=[];
            Yandex::fake(['www.wikidata.org/*'=>Http::response(['search'=>[]]),
                'search'=>Http::response(['results'=>array_map(fn($r)=>['url'=>$r['url'],'title'=>$name],$rows)]),
                'pages'=>Http::response(['results'=>array_map(fn($r)=>['url'=>$r['url'],'raw_content'=>$r['excerpt']],$rows)]),
                'ai.reg.cloud/*'=>function($r)use(&$sentContexts,$name){$input=json_decode($r['messages'][1]['content'],true);if(isset($input['verified_context']))$sentContexts=$input['verified_context'];
                    return Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>$name.'.']]]]);}]);
            $p=Product::create(['name'=>$name,'brand'=>$brand,'sku'=>$sku,'description'=>'Editor text']);
            $c=$this->submit($p);$this->assertCount(1,$c->drafts);$this->assertCount(2,$sentContexts);
            $this->assertStringContainsString($fact,json_encode($sentContexts));
            $before=count(Http::recorded());$again=$this->submit($p);
            $this->assertCount(1,$again->drafts);$this->assertContains(count(Http::recorded())-$before,[0,2],'Knowledge admission may reuse the same material or regenerate draft and review once; the following stable request must be cached');
            $stable=count(Http::recorded());$this->submit($p);
            $this->assertCount($stable,Http::recorded(),'An unchanged material set must reuse draft and review');
            $this->assertSame('Editor text',$p->fresh()->description);
        }
    }
    public function test_description_sources_survive_policy_rollover_into_specification_button():void {
        config(['catalog-knowledge.verifier_version'=>'evidence-contract-v5']);
        $rows=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-ssd-consensus.json')),true);
        Yandex::fake(['www.wikidata.org/*'=>Http::response(['search'=>[]]),
            'search'=>Http::response(['results'=>array_map(fn($r)=>['url'=>$r['url'],'title'=>'Kingston SNV3S/2000G'],$rows)]),
            'pages'=>Http::response(['results'=>array_map(fn($r)=>['url'=>$r['url'],'raw_content'=>$r['excerpt']],$rows)]),
            'ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Kingston SSD. Скорость: 99999 МБ/с.']]]])]);
        $p=Product::create(['name'=>'Накопитель SSD Kingston SNV3S/2000G','brand'=>'Kingston','sku'=>'SNV3S/2000G','description'=>'Editor text']);
        $c=$this->submit($p);$this->assertCount(1,$c->drafts);$before=count(Http::recorded());
        config(['catalog-knowledge.verifier_version'=>'evidence-contract-v6','ai.reg.api_key'=>'']);
        $this->actingAs($this->admin);
        $token=array_key_first($c->drafts);
        $card=$this->postJson('/admin/assistant/conversations/'.$c->id.'/drafts/'.$token.'/specifications')->assertOk()->json('card');
        $this->assertSame('specification_proposal',$card['kind']);$this->assertNotEmpty($card['rows']);
        $this->assertStringNotContainsString('99999',json_encode($card['rows']));
        $this->assertCount($before,Http::recorded());
        $this->assertSame('Editor text',$p->fresh()->description);$this->assertEmpty($p->fresh()->specifications);
    }
    public function test_unavailable_sources_do_not_present_the_catalog_title_as_a_generated_description():void {
        Yandex::fake(['www.wikidata.org/*'=>Http::response(['search'=>[]]),'searchapi.api.cloud.yandex.net/*'=>Http::response([],503)]);
        $p=Product::create(['name'=>'Сетевой адаптер USB-A Cudy UE25A, 1х2.5 Гбит/с, USB-A 3.0','brand'=>'Cudy','sku'=>'UE25A']);
        $c=$this->submit($p);$this->assertEmpty($c->drafts);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'ai.reg.cloud'));
        $this->assertNull($p->fresh()->description);
    }
    public function test_unidentified_product_has_concrete_refusal_before_any_paid_call():void {
        $p=Product::create(['name'=>'Товар']);$c=$this->submit($p);
        $this->assertEmpty($c->drafts);$this->assertStringContainsString('бренд и полный артикул',$c->history[0]['answer']);
        Http::assertNothingSent();
    }
}
