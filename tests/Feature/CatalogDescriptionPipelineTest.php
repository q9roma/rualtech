<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogChatTools,CatalogKnowledge};
use App\Models\{Product,User,CatalogConversation};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage};
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;

class CatalogDescriptionPipelineTest extends TestCase {
    use RefreshDatabase;
    public function test_large_completed_draft_is_persisted_and_returned_instead_of_size_error():void {
        $p=Product::create(['name'=>'Example BIG-1','brand'=>'Example','sku'=>'BIG-1','specifications'=>[['name'=>'Interface','value'=>'USB']]]);
        config(['catalog-research.yandex_key'=>'','catalog-research.mode'=>'legacy']);
        $this->app->instance(\App\Admin\Descriptions\DescriptionGenerator::class,new class implements \App\Admin\Descriptions\DescriptionGenerator {
            public function generate(array $facts):\App\Admin\Descriptions\DescriptionDraft {
                return new \App\Admin\Descriptions\DescriptionDraft('ready','Готовый текст.','ai','Черновик.',assessment:['version'=>1,'text'=>'Готовый текст.','state'=>'current','claims'=>[],'sources'=>['s'=>['text'=>str_repeat('Сохранённый материал. ',4000)]]]);
            }
        });
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'tool_calls','message'=>['content'=>null,'tool_calls'=>[['id'=>'search','type'=>'function','function'=>['name'=>'search_products','arguments'=>'{"query":"BIG-1"}']]]]]]])]);
        $response=$this->postJson('/admin/assistant/messages',['message'=>'Сделай описание BIG-1'])->assertOk();
        $c=CatalogConversation::findOrFail($response->json('conversationId'));
        $cards=$c->state['turns'][0]['cards'];$draft=collect($cards)->firstWhere('kind','draft');
        $this->assertNotNull($draft);$this->assertSame('Готовый текст.',$draft['draft']);
        $this->assertGreaterThan(64000,strlen(json_encode($cards,JSON_UNESCAPED_UNICODE)));
        $this->assertCount(1,$c->drafts);$this->assertNull($p->fresh()->description);
        $this->assertStringNotContainsString('слишком большой',$c->state['turns'][0]['answer']);
    }
    protected function setUp():void {
        parent::setUp();Yandex::configure();$this->actingAs(User::factory()->create(['is_admin'=>true]));Storage::fake('local');
        config(['catalog-knowledge.enabled'=>true,'catalog-research.yandex_key'=>'fake','catalog-research.adaptive'=>false,
            'catalog-research.official_domains'=>['seagate'=>['seagate.com'],'pccooler'=>['pccooler.com']],
            'catalog-research.manufacturer_check'=>false,'ai.description_provider'=>'reg','ai.reg.api_key'=>'fake',
            'ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions']);Http::preventStrayRequests();
    }
    public function test_real_failed_source_excerpts_survive_search_preparation_and_generation():void {
        $fixtures=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-description-regression.json')),true);
        foreach([484=>'ST10000NM017B',488=>'ST16000NM000J'] as $id=>$sku){
            $p=Product::forceCreate(['id'=>$id,'name'=>'Seagate Exos '.($id===484?'10TB':'16TB').' '.$sku,'brand'=>'Seagate','sku'=>$sku]);
            $rows=$fixtures[$id];
            Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
            Yandex::fake(['search'=>Http::response(['results'=>$rows]),
                'pages'=>Http::response(['results'=>array_map(fn($r)=>['url'=>$r['url'],'raw_content'=>$r['excerpt']],$rows)]),
                'ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Описание '.$sku]]]])]);
            $state=['known_ids'=>[$id]];$drafts=[];$tools=app(CatalogChatTools::class);
            $search=$tools->execute('search_product_sources',['product_id'=>$id],$state,$drafts);
            $this->assertSame($id===488?'candidates':'matched',$search['status']);
            if($id===484)$this->assertGreaterThan(0,$search['counts']['usable_sources']);
            else $this->assertSame(0,$search['counts']['usable_sources']);
            $this->assertSame(count($rows),$search['counts']['read_pages']);
            $before=count($state['research_sources']);app(CatalogKnowledge::class)->validateState($p,$state);
            $this->assertCount($before,$state['research_sources']);
            $draft=$tools->execute('prepare_description',['product_id'=>$id],$state,$drafts);
            $this->assertNull($p->fresh()->description);
            if($id===488){$this->assertSame('draft',$draft['kind']);$this->assertNotEmpty($drafts);continue;}
            $this->assertSame('draft',$draft['kind']);
            Http::assertSent(function($r)use($id){
                if(!str_contains($r->url(),'ai.reg.cloud'))return false;
                $facts=json_decode($r['messages'][1]['content'],true);$context=json_encode($facts['verified_context']??[]);
                if($id===488)return empty($facts['verified_context']) && !str_contains($context,'18TB');
                return !empty($facts['verified_context']) && !str_contains($context,'ST9500420AS') && !str_contains($context,'ST1000LM024');
            });
            $this->assertContains('prepare_description',array_column($state['server_actions'],'action'));
        }
    }
    public function test_model_gets_conversation_id_and_automatic_action_results_on_followup():void {
        $p=Product::create(['name'=>'Example keyboard','brand'=>'Example','sku'=>'KEY-1','specifications'=>[['name'=>'Color','value'=>'Black']]]);
        config(['catalog-research.yandex_key'=>'']);
        Yandex::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Описание клавиатуры.']]]])]);
        $response=$this->postJson('/admin/assistant/messages',['message'=>'Создай описание','selected_product_ids'=>[$p->id]])->assertOk();
        $id=$response->json('conversationId');
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$id,'message'=>'Дай ID чата и разбери ошибки'])->assertOk();
        Http::assertSent(fn($r)=>str_contains($r['messages'][0]['content'],$id)&&str_contains($r['messages'][0]['content'],'prepare_description')&&str_contains($r['messages'][0]['content'],'"result":"draft"'));
        $this->assertSame($id,CatalogConversation::find($id)->state['conversation_id']);
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$id,'message'=>'Создай описание для этого товара','selected_product_ids'=>[$p->id]])->assertOk()->assertJsonPath('turns.2.cards.0.kind','draft_choice');
        $this->assertCount(1,CatalogConversation::find($id)->drafts);
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$id,'message'=>'Сформировать новое','selected_product_ids'=>[$p->id]])->assertOk()->assertJsonPath('turns.3.cards.0.kind','draft');
        $this->assertCount(2,CatalogConversation::find($id)->drafts);
    }
    public function test_compound_identifier_and_manufacturer_part_number_survive_registry_validation():void {
        $p=Product::create(['name'=>'Кулер PCCOOLER RZ700D BK','brand'=>'PCCOOLER','sku'=>'RZ700D BK']);
        $url='https://www.pccooler.com/details/304';
        Yandex::fake(['search'=>Http::response(['results'=>[['url'=>$url,'title'=>'PCCOOLER RZ700D BK']]]),
            'pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>"PCCOOLER RZ700D\n| Model No. | RZ700D BK |\n| P/N | RZ700D-BKNWYX-GL |\n| CPU Socket | Intel LGA1851 AMD AM4/AM5 |\n| Product Dimension | 122×111×159.5mm |\n| Fans Included | 2pcs |"]]])]);
        $state=[];$result=app(\App\Admin\Ai\CatalogResearch::class)->search($p,$state);
        $this->assertSame('matched',$result['status']);$this->assertSame(0,$result['counts']['identity_only_sources']);
        $source=array_values(app(CatalogKnowledge::class)->sources($p))[0];
        $this->assertStringContainsString('159.5',$source['text']);
        $this->assertFalse(\App\Admin\Ai\CatalogIdentity::hasOtherVariants('RZ700D BK','RZ700D-BK'));
        $this->assertTrue(\App\Admin\Ai\CatalogIdentity::hasOtherVariants('ST16000NM000J','ST18000NM000J'));
    }
    public function test_multimodel_table_selects_capacity_and_performance_for_exact_column():void {
        $text="| Specification | SATA | SAS | SATA | SAS |\n| Capacity | 18TB | 18TB | 16TB | 16TB |\n| Standard Model | ST18000NM000J | ST18000NM004J | ST16000NM000J | ST16000NM004J |\n| Speed | 270 | 270 | 261 | 261 |\n";
        $selected=\App\Admin\Ai\CatalogEvidenceTable::select($text,'ST16000NM000J');
        $this->assertStringContainsString('| Capacity | 16TB |',$selected);$this->assertStringContainsString('| Speed | 261 |',$selected);
        $this->assertStringNotContainsString('18TB',$selected);$this->assertStringNotContainsString('ST16000NM004J',$selected);
    }
    public function test_actual_pdf_glyph_positions_select_only_the_16tb_sata_column():void {
        $items=json_decode(file_get_contents(base_path('tests/Fixtures/exos-x18-positions.json')),true);
        $text=\App\Admin\Ai\CatalogPdfTable::fromPositions($items,'ST16000NM000J');
        $this->assertStringContainsString('| Capacity | 16TB |',$text);
        $this->assertStringContainsString('| Max. Sustained Transfer Rate OD (MB/s,MiB/s) | 261/249 |',$text);
        $this->assertStringContainsString('| Cache, Multisegmented (MB) | 256 |',$text);
        $this->assertStringNotContainsString('18TB',$text);$this->assertStringNotContainsString('270/258',$text);
        $this->assertSame('',\App\Admin\Ai\CatalogPdfTable::fromPositions($items,'ST999999UNKNOWN'));
    }
    public function test_corroborated_description_sources_are_reusable_for_specifications_from_original_draft():void {
        config(['ai.description_provider'=>'demo']);
        $p=Product::create(['name'=>'Example TEST-100 disk','brand'=>'Example','sku'=>'TEST-100','category'=>'Жёсткие диски']);
        $k=app(CatalogKnowledge::class);$sources=[];$contexts=[];
        foreach(['one.example.com','two.example.org'] as $host){$url='https://'.$host.'/product';$id=substr(hash('sha256',$url),0,16);
            $sources[$id]=['product_id'=>$p->id,'sku'=>$p->sku,'verified_identifier'=>$p->sku,'scope'=>'exact_product','official'=>false,
                'identity_fingerprint'=>$k->identity($p),'fetched_at'=>now()->toIso8601String(),'url'=>$url,'title'=>'Example TEST-100',
                'text'=>"Example TEST-100\n| Capacity | 10 TB |\n| Interface | SATA |",'unambiguous_identity'=>true];
            $contexts[]=['url'=>$url,'excerpt'=>$sources[$id]['text']."\nUnrelated shop navigation"];
        }
        $state=['known_ids'=>[$p->id],'research_sources'=>$sources];$drafts=[];
        request()->attributes->set('catalog_user_instruction','Доп. характеристики');
        request()->attributes->set('catalog_specification_draft_context',['product_id'=>$p->id,'contexts'=>$contexts]);
        $result=app(CatalogChatTools::class)->execute('prepare_specifications',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('specification_proposal',$result['kind']);$this->assertNotEmpty($result['rows']);
        $this->assertCount(2,$k->sources($p));$this->assertEmpty($p->fresh()->specifications);
        $this->travel(7)->hours();$this->assertEmpty($k->sources($p));$this->travelBack();Http::assertNothingSent();
    }
    public function test_core_product_fields_are_excluded_from_tables_and_model_candidates():void {
        $p=Product::create(['name'=>'Microsoft Windows','brand'=>'Microsoft','sku'=>'KW9-00132']);
        $source=['knowledge_id'=>1,'url'=>'https://manufacturer.example/spec','title'=>'Windows','fetched_at'=>now()->toIso8601String(),
            'text'=>"| Артикул | KW9-00132 |\n| Бренд | Microsoft |\n| Битность | 64 bit |"];
        $preview=app(\App\Admin\Ai\CatalogSpecificationTools::class)->preview($p,[$source]);
        $this->assertCount(1,$preview['rows']);$this->assertSame('Битность',$preview['rows'][0]['name']);
        $candidate=['product_id'=>$p->id,'sku'=>$p->sku,'source_id'=>1,'name'=>'Артикул','value'=>$p->sku,'original_name'=>'Артикул','original_value'=>$p->sku,'quote'=>'| Артикул | KW9-00132 |'];
        $this->assertFalse(app(\App\Admin\Ai\CatalogSpecificationModel::class)->grounded($p,[$source],$candidate));
        $schema=app(\App\Admin\Ai\CatalogSpecificationSchema::class);
        foreach(['SKU','Код производителя','Бренд'] as $label)$this->assertTrue($schema->isCoreField($p,$label));
    }
}
