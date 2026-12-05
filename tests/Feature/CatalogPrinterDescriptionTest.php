<?php
namespace Tests\Feature;
use App\Admin\Ai\{CatalogChat,CatalogChatTools,CatalogResearch};
use App\Admin\Descriptions\DescriptionProviderException;
use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\CatalogYandexFixtures as Yandex;
use Tests\TestCase;

class CatalogPrinterDescriptionTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {
        parent::setUp();Yandex::configure();Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        config(['catalog-knowledge.enabled'=>false,'ai.description_provider'=>'reg','ai.reg.api_key'=>'fake',
            'ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions']);
    }
    private function state(Product $p):array {
        $sources=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-printer-consensus.json')),true);$candidates=[];
        foreach($sources as $s)$candidates[substr(hash('sha256',$s['url']),0,16)]=[
            'product_id'=>$p->id,'sku'=>$p->sku,'verified_identifier'=>$p->sku,'url'=>$s['url'],
            'title'=>'HP LaserJet Pro M501dn (J8H61A)','text'=>$s['excerpt'],'scope'=>'exact_product',
            'official'=>false,'identity_only'=>false,'fetched_at'=>now()->toIso8601String(),
        ];
        return ['known_ids'=>[$p->id],'research_sources'=>[],'research_candidates'=>$candidates,
            'research_results'=>[$p->id=>['status'=>'candidates','counts'=>['usable_sources'=>0,'read_pages'=>2]]]];
    }
    public function test_attached_printer_request_creates_draft_from_previously_read_partial_evidence_without_researching():void {
        $p=Product::create(['name'=>'HP LaserJet Pro M501dn (J8H61A)','brand'=>'HP','sku'=>'J8H61A']);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'HP LaserJet Pro M501dn — лазерный принтер для чёрно-белой печати.']]]])]);
        $state=$this->state($p);$drafts=[];$attachment=['product'=>app(CatalogChatTools::class)->card($p),'description'=>'','specifications'=>[]];
        $reply=app(CatalogChat::class)->reply('Создай описание для этого товара',$state,$drafts,[$attachment]);
        $last=end($reply['turns']);$this->assertSame('draft',$last['cards'][0]['kind']);$this->assertCount(1,$drafts);
        $this->assertStringContainsString('Черновик готов',$last['answer']);$this->assertNull($p->fresh()->description);
        $this->assertCount(2,$last['cards'][0]['sources']);Http::assertSentCount(2);
        Http::assertSent(function($r){
            if(!str_contains($r->url(),'ai.reg.cloud'))return false;
            $facts=json_decode($r['messages'][1]['content'],true);if(!isset($facts['verified_context']))return false;$contexts=$facts['verified_context'];
            $this->assertCount(2,$contexts);$text=implode("\n",array_column($contexts,'excerpt'));
            $this->assertMatchesRegularExpression('/[Лл]азерн/u',$text);$this->assertMatchesRegularExpression('/[Чч]ерно-бел/u',$text);
            foreach(['USB','Ethernet','256','43','100000','А4'] as $unconfirmed)$this->assertStringNotContainsString($unconfirmed,$text);
            return true;
        });
    }
    public function test_stale_or_other_product_candidates_cannot_create_a_description():void {
        $p=Product::create(['name'=>'HP LaserJet Pro M501dn (J8H61A)','brand'=>'HP','sku'=>'J8H61A']);
        foreach(['expired','different_product'] as $case){
            $state=$this->state($p);foreach($state['research_candidates'] as &$s){if($case==='expired')$s['fetched_at']=now()->subDay()->toIso8601String();else $s['product_id']=$p->id+1;}unset($s);
            request()->attributes->set('catalog_description_research_attempted.'.$p->id,true);$drafts=[];
            $result=app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
            $this->assertSame('insufficient_data',$result['kind']);$this->assertEmpty($drafts);
        }
        Http::assertNothingSent();
    }
    public function test_research_budget_reserves_generation_time_and_restores_deadline_on_failure():void {
        $p=Product::create(['name'=>'HP LaserJet Pro M501dn (J8H61A)','brand'=>'HP','sku'=>'J8H61A']);
        $deadline=microtime(true)+75;request()->attributes->set('catalog_ai_deadline',$deadline);
        $research=new class {
            public ?float $observed=null;
            public function search(Product $p,array &$state):array {$this->observed=request()->attributes->get('catalog_ai_deadline');throw new DescriptionProviderException('Fixture search timed out.');}
            public function facts(array $rows,int $productId,array $state):array {return (new CatalogResearch)->facts($rows,$productId,$state);}
        };app()->instance(CatalogResearch::class,$research);
        $state=['known_ids'=>[$p->id]];$drafts=[];
        $result=app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame($deadline-25,$research->observed);$this->assertSame($deadline,request()->attributes->get('catalog_ai_deadline'));
        $this->assertSame('insufficient_data',$result['kind']);$this->assertSame('search_incomplete',$result['reason']);Http::assertNothingSent();
    }
}
