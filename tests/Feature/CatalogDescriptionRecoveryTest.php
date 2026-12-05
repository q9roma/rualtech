<?php
namespace Tests\Feature;

use App\Admin\Ai\CatalogChatTools;
use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage};
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;

class CatalogDescriptionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp():void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        Storage::fake('local');Http::preventStrayRequests();
        Yandex::configure();
        config(['catalog-knowledge.enabled'=>true,'ai.description_provider'=>'demo',
            'catalog-research.adaptive'=>false,
            'catalog-research.manufacturer_check'=>false,'catalog-research.official_html_fallback'=>false,
            'catalog-research.official_domains'=>['example'=>['manufacturer.example.com']]]);
    }

    public function test_expired_previous_success_does_not_permanently_block_refresh():void
    {
        $p=Product::create(['name'=>'Example ABC-100 case','brand'=>'Example','sku'=>'ABC-100','description'=>'Editor text']);
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
        $url='https://manufacturer.example.com/abc-100';
        $reader=Yandex::reader([$url=>"Example ABC-100\n| Color | Black |\n| Width | 200 mm |"]);
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(Yandex::payload([['url'=>$url,'title'=>$p->name]])),
            'ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Example case.']]]])]);
        $state=['known_ids'=>[$p->id],'research_attempts'=>[$p->id=>['status'=>'matched']]];$drafts=[];
        $result=app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('draft',$result['kind']);
        Http::assertSentCount(3);$this->assertSame([$url],$reader->read);$this->assertSame('Editor text',$p->fresh()->description);
        Http::assertSent(fn($r)=>str_contains($r->url(),'ai.reg.cloud') &&
            str_contains($r['messages'][1]['content'],'200 mm'));
    }

    public function test_failed_search_does_not_return_a_long_product_name_as_a_ready_draft():void
    {
        $p=Product::create(['name'=>'USB-хаб Example ABC-100, HDMI, USB-C и два порта USB-A','brand'=>'Example','sku'=>'ABC-100']);
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response([],503)]);
        $state=['known_ids'=>[$p->id]];$drafts=[];
        $result=app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('insufficient_data',$result['kind']);
        $this->assertSame('search_incomplete',$result['reason']);
        $this->assertEmpty($drafts);
        $this->assertNull($p->fresh()->description);
    }

    public function test_explicit_local_only_request_never_starts_external_search():void
    {
        $p=Product::create(['name'=>'Example ABC-100 case','brand'=>'Example','sku'=>'ABC-100']);
        request()->attributes->set('catalog_user_instruction','Создай краткое описание без интернета');
        $state=['known_ids'=>[$p->id]];$drafts=[];
        app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        Http::assertNothingSent();$this->assertNull($p->fresh()->description);
    }

    public function test_failed_page_read_is_not_reported_as_absence_of_product_facts():void
    {
        $p=Product::create(['name'=>'Example ABC-100 case','brand'=>'Example','sku'=>'ABC-100']);
        request()->attributes->set('catalog_description_research_attempted.'.$p->id,true);
        $state=['known_ids'=>[$p->id],'research_attempts'=>[$p->id=>['status'=>'candidates']],
            'research_results'=>[$p->id=>['status'=>'candidates','counts'=>['read_pages'=>0],
                'usage'=>['failed_pages'=>3]]]];$drafts=[];
        $result=app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('insufficient_data',$result['kind']);
        $this->assertSame('source_read_failed',$result['reason']);
        $this->assertStringContainsString('Повторите поиск',implode(' ',$result['missing']));
        $this->assertEmpty($drafts);Http::assertNothingSent();
    }

    public function test_previous_turn_with_no_confirmed_sources_can_research_again_once():void
    {
        $p=Product::create(['name'=>'Example ABC-100 case','brand'=>'Example','sku'=>'ABC-100']);
        $recovery=app(\App\Admin\Ai\CatalogDescriptionRecovery::class);
        $state=['research_attempts'=>[$p->id=>['status'=>'candidates']]];
        $this->assertTrue($recovery->shouldSearch($p,$state));
        $this->assertFalse($recovery->shouldSearch($p,$state));
    }

    public function test_fallback_search_outage_survives_finalization_and_preparation():void
    {
        config(['catalog-research.adaptive'=>true]);
        $p=Product::create(['name'=>'Example ABC-100 case','brand'=>'Example','sku'=>'ABC-100']);
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::sequence()->push(Yandex::payload([]))->push([],503)]);
        $state=['known_ids'=>[$p->id]];$drafts=[];
        $search=app(CatalogChatTools::class)->execute('search_product_sources',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('fallback_search',$search['diagnostics'][0]['stage']);
        $this->assertStringContainsString('не полностью',$search['note']);
        $result=app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('search_incomplete',$result['reason']);
        $this->assertEmpty($drafts);Http::assertSentCount(2);
    }

    public function test_provider_failure_is_not_converted_to_insufficient_facts():void
    {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
        $p=Product::create(['name'=>'Example ABC-100 case','brand'=>'Example','sku'=>'ABC-100',
            'description'=>'Editor text','specifications'=>[['name'=>'Color','value'=>'Black']]]);
        Http::fake(['ai.reg.cloud/*'=>Http::response([],503)]);
        $state=['known_ids'=>[$p->id]];$drafts=[];
        try {
            app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
            $this->fail('Provider error must stay distinct from missing evidence.');
        } catch(\App\Admin\Descriptions\DescriptionProviderException $e) {
            $this->assertStringContainsString('REG.ru',$e->getMessage());
        }
        $this->assertEmpty($drafts);$this->assertSame('Editor text',$p->fresh()->description);
        Http::assertSentCount(1);
    }

    public function test_offered_short_draft_recovery_works_with_an_attached_product():void
    {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
        $p=Product::create(['name'=>'Example ABC-100 case','brand'=>'Example','sku'=>'ABC-100']);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop',
            'message'=>['content'=>'Example ABC-100 — корпус.']]]])]);
        $this->postJson('/admin/assistant/messages',['message'=>'Создай краткое описание только по названию',
            'selected_product_ids'=>[$p->id]])->assertOk();
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'searchapi.api.cloud.yandex.net'));
        $this->assertNull($p->fresh()->description);
        $conversation=\App\Models\CatalogConversation::firstOrFail();
        $this->assertCount(1,$conversation->drafts);
    }

    public function test_cudy_read_sources_survive_admission_storage_and_generation_prompt():void
    {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','catalog-research.official_domains'=>[]]);
        $p=Product::create(['name'=>'Cudy WE1300 PCI-E adapter','brand'=>'Cudy','sku'=>'WE1300','description'=>'Editor text']);
        $rows=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-cudy-consensus.json')),true);
        Yandex::reader(array_column($rows,'excerpt','url'));
        Http::fake(['www.wikidata.org/*'=>Http::response(['search'=>[]]),
            'searchapi.api.cloud.yandex.net/*'=>Http::response(Yandex::payload(array_map(fn($r)=>['url'=>$r['url'],'title'=>'Cudy WE1300 PCI-E adapter'],$rows))),
            'ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Проверяемый черновик.']]]])]);
        $state=['known_ids'=>[$p->id]];$drafts=[];$tools=app(CatalogChatTools::class);
        $search=$tools->execute('search_product_sources',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('matched',$search['status']);$this->assertSame(2,$search['counts']['usable_sources']);
        // Start preparation from the registry, not from the original in-memory sources.
        $state['research_sources']=[];
        $draft=$tools->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('draft',$draft['kind']);$this->assertCount(1,$drafts);
        Http::assertSent(function($r){
            if(!str_contains($r->url(),'ai.reg.cloud'))return false;
            $facts=json_decode($r['messages'][1]['content'],true);
            if(!isset($facts['verified_context']))return false;$this->assertCount(2,$facts['verified_context']);
            foreach($facts['verified_context'] as $context){
                $this->assertStringContainsString('5 GHz Wi-Fi Speed: 867 Mbps',$context['excerpt']);
                $this->assertStringContainsString('2.4 GHz Wi-Fi Speed: 400 Mbps',$context['excerpt']);
                foreach(['MIMO','Antennas','WPA','Weight','Windows'] as $unconfirmed)
                    $this->assertStringNotContainsString($unconfirmed,$context['excerpt']);
            }
            return true;
        });
        $this->assertSame('Editor text',$p->fresh()->description);
    }
}
