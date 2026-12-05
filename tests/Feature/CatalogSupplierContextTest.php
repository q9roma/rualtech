<?php
namespace Tests\Feature;
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http,Storage,Cache};
use App\Models\{Product,User,CatalogKnowledgeSource};
use App\Admin\Ai\{CatalogSupplierContext,CatalogResearch};
use App\Admin\Descriptions\RegDescriptionGenerator;
class CatalogSupplierContextTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {
        parent::setUp();Yandex::configure();Storage::fake('local');config(['cache.default'=>'array']);Cache::flush();Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        config(['catalog-research.yandex_key'=>'fake','catalog-research.adaptive'=>false,'catalog-research.manufacturer_check'=>false,
            'catalog-research.official_html_fallback'=>false,'catalog-research.official_domains.example'=>['manufacturer.example.com'],
            'catalog-knowledge.enabled'=>true,'ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
    }
    private function product():Product {return Product::create(['name'=>'Example ABC-100 case','sku'=>'ABC-100','brand'=>'Example']);}
    private function supplier(Product $p,array $data=[]):void {
        DB::table('catalog_source_products')->insert(['product_id'=>$p->id,'source'=>'supplier-price','identity_hash'=>hash('sha256',uniqid()),'supplier_id'=>'PRIVATE-ID',
            'supplier_data'=>json_encode([...['Артикул'=>$p->sku,'Бренд'=>$p->brand,'Описание'=>'https://manufacturer.example.com/abc-100/\nCase ABC-100. CPU 150mm.'],...$data]),'created_at'=>now(),'updated_at'=>now()]);
    }
    public function test_supplier_only_material_reaches_generation_without_verified_sources():void {
        $p=$this->product();$this->supplier($p,['Описание'=>'Case ABC-100 supports a CPU cooler up to 150 mm.']);
        config(['catalog-knowledge.enabled'=>false,'catalog-research.yandex_key'=>'']);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(['description'=>'Корпус Example ABC-100 поддерживает кулер высотой до 150 мм.','uncertain'=>['до 150 мм']])]]]])]);
        $state=['known_ids'=>[$p->id]];$drafts=[];
        request()->attributes->set('catalog_description_research_attempted.'.$p->id,true);
        $card=app(\App\Admin\Ai\CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('draft',$card['kind']);
        $this->assertStringContainsString('150',$card['draft']);
        $this->assertEmpty($p->fresh()->description);
        Http::assertSent(function($request){$input=json_decode($request['messages'][1]['content'],true);return !empty($input['supplier_context'])&&empty($input['verified_context']);});
    }
    public function test_extracts_only_relevant_sanitized_material_and_safe_links():void {
        $p=$this->product();$this->supplier($p,['Описание'=>'<p>ABC-100 case</p><script>PRIVATE SCRIPT</script><a href="https://manufacturer.example.com/abc-100/">Product</a>\nCPU 150mm\nЦена: 99999\nhttps://127.0.0.1/private',
            'Характеристики'=>[['name'=>'GPU','value'=>'290 mm']],'price'=>99999,'Склад'=>123]);
        $reader=new CatalogSupplierContext;$local=$reader->forProduct($p);$out=$reader->forGeneration($local);$json=json_encode($out);
        $this->assertCount(1,$local);$this->assertCount(1,$local[0]['links']);$this->assertSame('candidate',$local[0]['links'][0]['status']);
        $this->assertNotSame([],$out);$this->assertStringContainsString('150mm',$json);$this->assertStringContainsString('290 mm',$json);
        $this->assertStringContainsString('150mm',json_encode($local[0]['materials']));$this->assertStringContainsString('290 mm',json_encode($local[0]['materials']));
        foreach(['99999','PRIVATE SCRIPT','PRIVATE-ID','row_id','supplier_id','provenance','127.0.0.1'] as $private)$this->assertStringNotContainsString($private,$json);
        Http::assertNothingSent();
    }
    public function test_wrong_sku_brand_and_mixed_variant_are_not_generation_material():void {
        foreach([['Артикул'=>'ABC-100-R2'],['Бренд'=>'Other'],['Описание'=>'ABC-200 CPU 999 mm']] as $data){$p=$this->product();$this->supplier($p,$data);$reader=new CatalogSupplierContext;$this->assertSame([],$reader->forGeneration($reader->forProduct($p)));}
        Http::assertNothingSent();
    }
    public function test_supplier_link_is_read_before_search_and_only_read_page_enters_registry():void {
        $p=$this->product();$this->supplier($p);$url='https://manufacturer.example.com/abc-100/';
        $reader=Yandex::fake(['pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>'Example ABC-100 case. CPU cooler height 165 mm. Seven expansion slots.']], 'usage'=>['credits'=>1]])]);
        $state=[];$result=(new CatalogResearch)->search($p,$state);
        $this->assertStringNotContainsString('PRIVATE-ID',json_encode($result));$this->assertStringNotContainsString('row_id',json_encode($result));
        $this->assertSame('matched',$result['status']);$this->assertSame(0,$result['usage']['search_requests']);$this->assertSame(1,$result['usage']['extract_requests']);
        $source=CatalogKnowledgeSource::firstOrFail();$this->assertSame('confirmed',$source->status);$this->assertSame('supplier_link',$source->metadata['provenance']['kind']);
        $this->assertStringContainsString('165',$source->document->text);$this->assertStringNotContainsString('150',$source->document->text);
        Http::assertNothingSent();$this->assertSame([$url],$reader->read);
        $again=[];$reused=(new CatalogResearch)->search($p,$again);$this->assertTrue($reused['reused']);$this->assertCount(1,$again['supplier_materials'][$p->id]);Http::assertNothingSent();
    }
    public function test_link_to_wrong_model_is_not_confirmed_and_search_follows():void {
        $p=$this->product();$this->supplier($p);$url='https://manufacturer.example.com/abc-100/';
        $reader=Yandex::fake(['pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>'Example ABC-200 case. CPU 999 mm.']],'usage'=>['credits'=>1]]),
            'search'=>Http::response(['results'=>[],'usage'=>['credits'=>1]])]);
        $state=[];$result=(new CatalogResearch)->search($p,$state);$this->assertSame('candidates',$result['status']);$this->assertEmpty($state['research_sources']);
        $this->assertSame(0,CatalogKnowledgeSource::where('status','confirmed')->count());Http::assertSentCount(1);
        $this->assertSame([$url],$reader->read);Http::assertSent(fn($r)=>$r->url()==='https://searchapi.api.cloud.yandex.net/v2/web/search');
    }
    public function test_generation_can_use_supplier_as_unverified_but_never_client_forged_material():void {
        $p=$this->product();$this->supplier($p);$before=$p->refresh()->getAttributes();request()->attributes->set('catalog_product_id',$p->id);
        Yandex::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(['description'=>'Verified description.','confidence'=>75,'uncertain'=>['150 mm']],JSON_UNESCAPED_UNICODE)]]]])]);
        $result=app(RegDescriptionGenerator::class)->generate(['name'=>$p->name,'brand'=>$p->brand,'specifications'=>[],
            'verified_context'=>[['official'=>true,'excerpt'=>'ABC-100 CPU 165 mm','url'=>'https://manufacturer.example.com/abc-100/']],
            'supplier_context'=>[['text'=>'CLIENT FORGED']]]);
        Http::assertSent(function($r){$input=json_decode($r['messages'][1]['content'],true);$json=json_encode($input);return str_contains($json,'165 mm')
            && isset($input['supplier_context']) && str_contains($json,'150mm')
            && !str_contains($json,'PRIVATE-ID') && !str_contains($json,'CLIENT FORGED') && !str_contains($json,'row_id');});
        $this->assertNull($result->confidence);$this->assertSame($before,$p->fresh()->getAttributes());Http::assertSentCount(2);
    }
    public function test_audit_keeps_local_provenance_separate_from_sent_supplier_material():void {
        $p=$this->product();$this->supplier($p);$url='https://manufacturer.example.com/abc-100/';
        $reader=Yandex::fake(['pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>'Example ABC-100 case. CPU cooler height 165 mm. Seven expansion slots.']]]),
            'ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(['description'=>'Example case with cooler support 165 mm.','confidence'=>82,'uncertain'=>[]],JSON_UNESCAPED_UNICODE)]]]])]);
        $state=['known_ids'=>[$p->id]];$drafts=[];(new CatalogResearch)->search($p,$state);
        $card=app(\App\Admin\Ai\CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('draft',$card['kind']);$this->assertNull($card['confidence']);$g=\App\Models\CatalogKnowledgeGeneration::latest('id')->firstOrFail();
        $this->assertSame('PRIVATE-ID',$g->payload['supplier_provenance'][0]['provenance']['supplier_id']);
        $this->assertStringNotContainsString('PRIVATE-ID',json_encode($g->payload['sent_supplier_context']));
        $this->assertNotSame([],$g->payload['sent_supplier_context']);
        $this->assertStringContainsString('165 mm',json_encode($g->payload['sent_contexts']));
        $this->assertSame($g->payload['sent_supplier_context'],$g->payload['transmissions'][0]['supplier_context']);
    }

}
