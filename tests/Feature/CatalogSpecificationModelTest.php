<?php
namespace Tests\Feature;
use App\Admin\Ai\{CatalogKnowledge,CatalogSpecificationModel,CatalogSpecificationTools};
use App\Models\{Product,User,CatalogSpecificationProposal};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogSpecificationModelTest extends TestCase {
    use RefreshDatabase;
    private function setupProduct():array {
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        config(['catalog-knowledge.enabled'=>true,'catalog-research.official_domains.fixture'=>['fixture.example'],
            'ai.description_provider'=>'reg','ai.reg.api_key'=>'test-key']);Http::preventStrayRequests();
        request()->attributes->set('catalog_user_instruction','Подготовь характеристики');
        $p=Product::create(['name'=>'Fixture TEST-1','brand'=>'Fixture','sku'=>'TEST-1','category'=>'Неизвестная категория','description'=>'Invented Wi-Fi 7']);
        $url='https://fixture.example/TEST-1';$s=['product_id'=>$p->id,'sku'=>$p->sku,'verified_identifier'=>$p->sku,'url'=>$url,'title'=>$p->name,
            'text'=>"Fixture TEST-1\nThe enclosure uses a tool-free latch.\nThe panel is 10 mm thick.",'official'=>true,'scope'=>'exact_product','fetched_at'=>now()->toIso8601String()];
        app(CatalogKnowledge::class)->remember($p,['research_sources'=>[substr(hash('sha256',$url),0,16)=>$s]],['sources'=>[['url'=>$url,'title'=>$p->name,'read_status'=>'read']]]);
        $sources=app(CatalogKnowledge::class)->sources($p);$s=reset($sources);
        $c=['product_id'=>$p->id,'sku'=>$p->sku,'source_id'=>$s['knowledge_id'],'quote'=>'The enclosure uses a tool-free latch.',
            'original_name'=>'latch','original_value'=>'tool-free latch','name'=>'Способ открытия корпуса','value'=>'Защёлка без инструмента','unit'=>null,'existing_names'=>[]];
        return [$p,$sources,$c];
    }
    private function response(array $data):array {return ['choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant','content'=>json_encode($data,JSON_UNESCAPED_UNICODE)]]],'usage'=>['total_tokens'=>100]];}
    public function test_prose_unknown_translation_review_cache_and_explicit_save():void {
        [$p,$sources,$c]=$this->setupProduct();
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->response(['candidates'=>[$c]]))->push($this->response(['accepted'=>[0]]))]);
        $state=['known_ids'=>[$p->id]];$card=app(CatalogSpecificationTools::class)->execute(['product_id'=>$p->id],$state,[]);
        $this->assertCount(1,$card['rows']);$row=$card['rows'][0];$this->assertSame('Защёлка без инструмента',$row['value']);
        $this->assertSame('tool-free latch',$row['evidence'][0]['original_value']);$this->assertSame($c['quote'],$row['evidence'][0]['quote']);
        $this->assertEmpty($p->fresh()->specifications);Http::assertSentCount(2);
        $again=app(CatalogSpecificationTools::class)->preparePreview($p,$sources);$this->assertTrue($again['model_cached']);Http::assertSentCount(2);
        // Translation/display config changes do not invalidate a signed reviewed row.
        config(['catalog-specifications.version'=>'new-translations','catalog-specifications.value_translations.yes'=>'Да, перевод']);
        $this->getJson($card['url'])->assertOk()->assertJsonPath('stale',false);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$row['id'],'action'=>'add']]])->assertOk();
        $this->assertSame([['name'=>'Способ открытия корпуса','value'=>'Защёлка без инструмента']],$p->fresh()->specifications);Http::assertSentCount(2);
    }
    public function test_missing_quote_wrong_model_numbers_units_and_semantic_fabrication_rejected():void {
        [$p,$sources,$c]=$this->setupProduct();$bad=[];
        $bad[]=[...$c,'quote'=>'This sentence was never read.'];$bad[]=[...$c,'sku'=>'TEST-2'];
        $bad[]=[...$c,'quote'=>'The panel is 10 mm thick.','original_value'=>'10 mm','value'=>'100 мм'];
        $bad[]=[...$c,'quote'=>'The panel is 10 mm thick.','original_value'=>'10 mm','value'=>'10 см'];
        $bad[]=[...$c,'name'=>'Поддержка беспроводной сети','value'=>'Поддерживается'];
        $validator=app(CatalogSpecificationModel::class);foreach(array_slice($bad,0,4) as $candidate)$this->assertFalse($validator->grounded($p,$sources,$candidate));
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->response(['candidates'=>[$c,...$bad]]))->push($this->response(['accepted'=>[0]]))]);
        $result=app(CatalogSpecificationTools::class)->preparePreview($p,$sources);$this->assertCount(1,$result['rows']);$this->assertCount(5,$result['rejected']);
        $this->assertNotContains('Поддержка беспроводной сети',array_column($result['rows'],'name'));$this->assertEmpty($p->fresh()->specifications);
    }
    public function test_seal_binds_localized_value_and_all_source_texts():void {
        [$p,$sources,$c]=$this->setupProduct();$model=app(CatalogSpecificationModel::class);
        $row=$model->seal($p,$sources,['name'=>$c['name'],'value'=>$c['value']]);$this->assertTrue($model->validSeal($p,$sources,$row));
        $this->assertFalse($model->validSeal($p,$sources,[...$row,'value'=>'Другое значение']));
        $changed=$sources;$id=array_key_first($changed);$changed[$id]['text'].=' Additional contradictory evidence.';
        $this->assertFalse($model->validSeal($p,$changed,$row));
        config(['catalog-specifications.evidence_version'=>'changed-validation']);$this->assertFalse($model->validSeal($p,$sources,$row));
    }
}
