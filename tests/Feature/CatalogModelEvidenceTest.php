<?php
namespace Tests\Feature;
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage,Cache};
use App\Models\{Product,User,CatalogKnowledgeSource};
use App\Admin\Ai\{CatalogModelEvidence,CatalogResearch,CatalogKnowledge};
class CatalogModelEvidenceTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {parent::setUp();Yandex::configure();Storage::fake('local');config(['cache.default'=>'array','catalog-knowledge.enabled'=>true]);Cache::flush();Http::preventStrayRequests();$this->actingAs(User::factory()->create(['is_admin'=>true]));}
    private function evidence(string $brand,string $name,string $sku,string $path,bool $second=true,bool $wrong=false):array {
        $p=Product::create(['brand'=>$brand,'name'=>$name,'sku'=>$sku]);$model=CatalogModelEvidence::modelName($p);$url='https://manufacturer.example.com/'.$path;
        config(['catalog-research.official_domains.'.strtolower($brand)=>['manufacturer.example.com']]);
        $state=['research_model_candidates'=>[['product_id'=>$p->id,'sku'=>$sku,'url'=>$url,'title'=>$name,'official'=>true,'text'=>$name."\nUseful feature with precise control.\nWarranty two years.\nRegional QWERTY layout.",'fetched_at'=>now()->toIso8601String()]]];
        $a='https://seller-a.example.com/product';$b='https://seller-b.example.org/product';$proof=str_repeat($name.' '.($wrong?$sku.'-OTHER':$sku)."\n",12);
        $calls=[];$result=(new CatalogModelEvidence)->search($p,$state,function($endpoint,$body)use($a,$b,$proof,$second,&$calls){
            $calls[]=[$endpoint,$body];return $endpoint==='search'?['results'=>[['url'=>$a,'title'=>$proof],['url'=>$b,'title'=>$proof]],'usage'=>['credits'=>1]]:
                ['results'=>array_slice([['url'=>$a,'raw_content'=>$proof,'fetched_at'=>now()->toIso8601String()],['url'=>$b,'raw_content'=>$proof,'fetched_at'=>now()->toIso8601String()]],0,$second?2:1),'usage'=>['credits'=>1]];
        });return [$p,$result,$state,$calls];
    }
    public function test_category_neutral_bridge_for_mouse_keyboard_and_other_brand():void {
        foreach([
            ['Razer','Razer Basilisk V3 35K','RZ01-05230100-R3M1','gaming-mice/razer-basilisk-v3-35k'],
            ['Razer','Razer Huntsman V3 Pro Tenkeyless','RZ03-04980100-R3M1','gaming-keyboards/razer-huntsman-v3-pro-tenkeyless'],
            ['Samsung','Samsung Odyssey G4','LS25HG400EIXCI','monitors/samsung-odyssey-g4'],
        ] as $case){[$p,$out,$state,$calls]=$this->evidence(...$case);$this->assertSame('matched',$out['status']);$this->assertStringContainsString('"'.$p->sku.'"',$calls[0][1]['query']);
            if($p->sku!==$case[2])$this->fail('SKU changed');$this->assertStringNotContainsString('keyboard',$calls[0][1]['query']);
            $source=array_values($state['research_sources'])[0];$this->assertSame('model_common',$source['scope']);$this->assertTrue(CatalogModelEvidence::validBridge($p,$source));
            $this->assertStringNotContainsString('Warranty',$source['text']);$this->assertStringNotContainsString('QWERTY',$source['text']);
            (new CatalogKnowledge)->remember($p,$state,$out);$reuse=[];$saved=(new CatalogKnowledge)->reuse($p,$reuse);$this->assertTrue($saved['reused']);$this->assertSame('model_common',array_values($reuse['research_sources'])[0]['scope']);
        }
    }
    public function test_missing_second_proof_wrong_suffix_and_wrong_model_or_category_are_rejected():void {
        $case=['Razer','Razer Basilisk V3 35K','RZ01-05230100-R3M1','gaming-mice/razer-basilisk-v3-35k'];
        $this->assertSame('candidates',$this->evidence(...[...$case,false])[1]['status']);$this->assertSame('candidates',$this->evidence(...[...$case,true,true])[1]['status']);
        foreach(['gaming-mice/razer-basilisk-v3-pro-35k','gaming-mice/razer-basilisk-v3','gaming-keyboards/razer-huntsman-v3-pro'] as $path){$case[3]=$path;$this->assertSame('candidates',$this->evidence(...$case)[1]['status']);}
    }
    public function test_real_saved_mouse_page_and_read_receipts_survive_normal_registry_boundary():void {
        config(['catalog-research.yandex_key'=>'fake','catalog-research.adaptive'=>true,'catalog-research.manufacturer_check'=>false,'catalog-research.official_domains.razer'=>['razer.com']]);
        $p=Product::create(['name'=>'Мышь Razer Basilisk V3 35K черный (RZ01-05230100-R3M1)','brand'=>'Razer','sku'=>'RZ01-05230100-R3M1']);
        $right='https://www.razer.com/gaming-mice/razer-basilisk-v3-35k';$wrong='https://www.razer.com/gaming-mice/razer-basilisk-v3-pro-35k';
        $a='https://seller-a.example.com/product';$b='https://seller-b.example.org/product';$read=[];
        Yandex::fake(['search'=>fn($r)=>Http::response(['results'=>isset($r['exclude_domains'])?[['url'=>$a,'title'=>$p->name],['url'=>$b,'title'=>$p->name]]:[['url'=>$wrong,'title'=>'Razer Basilisk V3 Pro 35K'],['url'=>$right,'title'=>'Razer Basilisk V3 35K']],'usage'=>['credits'=>1]]),
            'pages'=>function($r)use($right,$p,&$read){$rows=[];foreach($r['urls'] as $url){$read[]=$url;$rows[]=['url'=>$url,'raw_content'=>$url===$right?file_get_contents(base_path('tests/Fixtures/catalog-research/basilisk-v3-35k.txt')):$p->name];}return Http::response(['results'=>$rows,'usage'=>['credits'=>1]]);}]);
        $state=[];$result=(new CatalogResearch)->search($p,$state);$this->assertSame('matched',$result['status']);$this->assertNotContains($wrong,$read);
        $validated=$state;(new CatalogKnowledge)->validateState($p,$validated);$this->assertCount(1,$validated['research_sources']);
        $this->assertStringContainsString('HYPERSCROLL',array_values($validated['research_sources'])[0]['text']);
        $this->assertStringNotContainsString('25,600',array_values($validated['research_sources'])[0]['text']);
        $this->assertStringContainsString('35,000',array_values($validated['research_sources'])[0]['text']);
        Http::assertSentCount(2);
    }
    public function test_saved_non_razer_case_still_uses_exact_official_sku():void {
        config(['catalog-research.yandex_key'=>'fake','catalog-research.manufacturer_check'=>false,'catalog-research.official_domains.accord pc'=>['accordpc.com']]);
        $p=Product::create(['name'=>'Корпус ACCORD ACC A-300','brand'=>'Accord PC','sku'=>'ACC A-300']);$url='https://www.accordpc.com/ru/product/a-300';
        Yandex::fake(['search'=>Http::response(['results'=>[['url'=>$url,'title'=>'ACCORD A-300']]]),'pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>file_get_contents(base_path('tests/Fixtures/catalog-research/accord-a300.txt'))]]])]);
        $state=[];$result=(new CatalogResearch)->search($p,$state);$this->assertSame('matched',$result['status']);$source=array_values($state['research_sources'])[0];$this->assertSame('exact_product',$source['scope']);$this->assertStringContainsString('265',$source['text']);Http::assertSentCount(1);
    }
}
