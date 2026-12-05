<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogResearchBudget,CatalogResearchProgress,CatalogOfficialReader};
use App\Admin\Descriptions\{DescriptionGenerator,DescriptionDraft,DescriptionProviderException};
use App\Models\{Product,User,CatalogConversation};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\CatalogYandexFixtures as Yandex;
use Tests\TestCase;

class CatalogResearchRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public static function generatorFailures():array {return [[false],[true]];}

    #[\PHPUnit\Framework\Attributes\DataProvider('generatorFailures')]
    public function test_failed_generator_preserves_material_and_retry_does_not_search_again(bool $unexpected):void
    {
        Yandex::configure();Http::preventStrayRequests();
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','catalog-research.official_domains.example'=>['manufacturer.example']]);
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);
        $p=Product::create(['name'=>'Example ZX-120 keyboard','brand'=>'Example','sku'=>'ZX-120','specifications'=>[]]);
        $c=CatalogConversation::create(['user_id'=>$u->id,'title'=>'Recovery','state'=>['known_ids'=>[$p->id]],'history'=>[],'drafts'=>[]]);
        $url='https://shop.example/Example-ZX-120';
        Yandex::reader([$url=>null]);
        Http::fake([
            'ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'tool_calls','message'=>['content'=>null,'tool_calls'=>[
                ['id'=>'prepare','type'=>'function','function'=>['name'=>'prepare_description','arguments'=>json_encode(['product_id'=>$p->id])]]]]]]]),
            'searchapi.api.cloud.yandex.net/*'=>Http::response(Yandex::payload([['url'=>$url,'title'=>'Example ZX-120 keyboard','content'=>'Example ZX-120 keyboard has USB connectivity and backlit keys for comfortable everyday typing at a desk.']]))
        ]);
        $generator=new class($unexpected) implements DescriptionGenerator {
            public function __construct(private bool $unexpected){}
            public int $calls=0;
            public array $facts=[];
            public function generate(array $facts):DescriptionDraft {
                $this->facts=$facts;
                if(++$this->calls===1){if($this->unexpected)throw new \RuntimeException('PRIVATE_INTERNAL_ERROR');throw new DescriptionProviderException('Test provider timeout');}
                return new DescriptionDraft('ready','Клавиатура Example ZX-120 для работы за столом.','ai','Непроверенные материалы.');
            }
        };
        app()->instance(DescriptionGenerator::class,$generator);
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'Подготовь описание товара'])->assertStatus(503);
        $saved=$c->fresh();
        $this->assertNotEmpty($saved->state['research_candidates']);
        $this->assertTrue(CatalogResearchProgress::reusable($p,$saved->state));
        $this->assertNotEmpty($saved->state['description_diagnostics'][$p->id]['events']);
        $this->assertNotEmpty($saved->state['last_failure_diagnostics']['events']);
        $this->assertNotEmpty($saved->history[0]['api_usage']['rows']);
        $this->assertStringNotContainsString('PRIVATE_INTERNAL_ERROR',$saved->history[0]['answer']);
        $this->assertSame([],$saved->drafts);
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'Подготовь описание товара','selected_product_ids'=>[$p->id]])->assertOk();
        $this->assertSame(2,$generator->calls);
        $this->assertNotEmpty($generator->facts['unverified_context']);
        $this->assertCount(1,$c->fresh()->drafts);
        Http::assertSentCount(2); // One routing call, one search; generation is a local test double.
        $p->sku='ZX-999';
        $this->assertFalse(CatalogResearchProgress::reusable($p,$saved->state));
    }

    public function test_search_cap_counts_actual_uncached_requests():void
    {
        Yandex::configure();Http::preventStrayRequests();
        config(['catalog-research.max_search_requests'=>1]);
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(Yandex::payload([]))]);
        $client=new \App\Admin\Ai\CatalogYandexSearch;
        $client->post('search',['query'=>'Example first']);
        $client->post('search',['query'=>'Example first']); // Cached reads do not consume the allowance.
        try{$client->post('search',['query'=>'Example second']);$this->fail('Second paid request must be blocked');}
        catch(DescriptionProviderException $e){$this->assertStringContainsString('локальный лимит поисковых запросов',$e->getMessage());}
        Http::assertSentCount(1);
    }

    public function test_expired_budget_prevents_page_fetch_and_never_resets():void
    {
        Http::preventStrayRequests();Http::fake();
        request()->attributes->set('catalog_research_deadline',microtime(true)-1);
        $deadline=CatalogResearchBudget::deadline();
        $result=(new CatalogOfficialReader)->readMany(['https://example.com/one','https://example.com/two']);
        $this->assertSame([null,null],array_values($result));
        $this->assertSame($deadline,CatalogResearchBudget::deadline());
        Http::assertNothingSent();
    }
}
