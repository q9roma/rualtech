<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogSpecificationTools,CatalogSpecificationProvenance,CatalogSpecificationCandidates};
use App\Models\{Product,User,CatalogConversation,CatalogSpecificationProposal};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,DB};
use Tests\TestCase;

class CatalogSpecificationCandidatesTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp():void {parent::setUp();$this->actingAs(User::factory()->create(['is_admin'=>true]));Http::preventStrayRequests();}
    private function fixture():array
    {
        $p=Product::create(['name'=>'Веб-камера Logitech Brio 300 белый (960-001444)','brand'=>'Logitech','sku'=>'960-001444','description'=>'Wi-Fi: 99 ГГц']);
        $text=file_get_contents(base_path('tests/Fixtures/brio300-specification-source.txt'));
        $url='https://www.xcom-shop.ru/logitech_brio_300_1272704.html';$token=(string)\Illuminate\Support\Str::uuid();
        $draft=['product_id'=>$p->id,'draft'=>'Готовое описание: Частота 999 ГГц','generation_facts'=>['name'=>$p->name,'brand'=>$p->brand,'identity'=>['sku'=>$p->sku],'unverified_context'=>[['url'=>$url,'excerpt'=>$text]]]];
        $c=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Brio candidate fixture','history'=>[],'drafts'=>[$token=>$draft],
            'state'=>['research_candidates'=>['xcom'=>['product_id'=>$p->id,'sku'=>$p->sku,'url'=>$url,'text'=>$text,'fetched_at'=>now()->toIso8601String()]]]]);
        return [$p,$c,$token];
    }
    private function prepare(CatalogConversation $c,string $token):array {return $this->postJson('/admin/assistant/conversations/'.$c->id.'/drafts/'.$token.'/specifications')->assertOk()->json('card');}
    public function test_search_provider_survives_proposal_and_read_without_guessing_for_legacy_sources():void
    {
        [$p,$c,$token]=$this->fixture();
        $legacy=$this->prepare($c,$token);
        $this->assertArrayNotHasKey('search_provider',$legacy['rows'][0]['evidence'][0]);
        $state=$c->state;
        $state['research_candidates']['xcom']['search_provider']='yandex';
        $state['research_candidates']['xcom']['retrieval']=['provider'=>'deepseek','method'=>'deepseek_fetch'];
        $c->update(['state'=>$state]);
        $card=$this->prepare($c,$token);
        $this->assertSame('yandex',$card['rows'][0]['evidence'][0]['search_provider']);
        $this->getJson($card['url'])->assertOk()->assertJsonPath('rows.0.evidence.0.search_provider','yandex');
        $this->assertEmpty($p->fresh()->specifications);
        Http::assertNothingSent();
    }
    public function test_brio_without_confirmed_registry_proposes_real_fields_and_only_selected_values_apply():void
    {
        [$p,$c,$token]=$this->fixture();$card=$this->prepare($c,$token);$rows=collect($card['rows'])->keyBy('name');
        $this->assertSame('specification_proposal',$card['kind']);$this->assertEmpty($p->fresh()->specifications);
        foreach(['Микрофон','Число мегапикселей матрицы','Разрешение (видео)','Максимальная частота кадров','Тип сенсора','Масса'] as $name)$this->assertTrue($rows->has($name),$name);
        $this->assertSame('CMOS',$rows['Тип сенсора']['value']);$this->assertSame('75 г',$rows['Масса']['value']);
        $this->assertSame('unverified',$rows['Микрофон']['verification']);$this->assertSame('read_page',$rows['Микрофон']['evidence'][0]['source_kind']);
        foreach(['Самовывоз','Передача в ТК','В наличии','Включая НДС 879,10 ₽','Wi-Fi'] as $name)$this->assertFalse($rows->has($name));
        $row=$rows['Микрофон'];$selection=['id'=>$row['id'],'action'=>'add'];
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[$selection]])->assertUnprocessable();
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[[...$selection,'manual_acceptance'=>true]]])->assertOk()->assertJsonPath('applied_count',1);
        $this->assertSame([['name'=>'Микрофон','value'=>'Да']],$p->fresh()->specifications);
        $event=DB::table('catalog_product_events')->where('kind','specifications_proposal_applied')->first();$this->assertSame('assistant_manual_review',$event->source);
        $this->assertSame('unverified',json_decode($event->context,true)['rows'][0]['verification']);
        $facts=app(CatalogSpecificationProvenance::class)->separate($p->fresh(),$p->fresh()->specifications);
        $this->assertEmpty($facts['specifications']);$this->assertCount(1,$facts['unverified_context']);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[[...$selection,'manual_acceptance'=>true]]])->assertConflict();Http::assertNothingSent();
    }
    public function test_changed_material_tampering_foreign_owner_and_product_guard():void
    {
        [$p,$c,$token]=$this->fixture();$card=$this->prepare($c,$token);$selection=['version'=>$card['version'],'selections'=>[['id'=>$card['rows'][0]['id'],'action'=>'add','manual_acceptance'=>true]]];
        $owner=auth()->user();$this->actingAs(User::factory()->create(['is_admin'=>true]));$this->postJson($card['url'].'/apply',$selection)->assertNotFound();$this->actingAs($owner);
        $drafts=$c->fresh()->drafts;$drafts[$token]['generation_facts']['unverified_context'][0]['excerpt'].="\nЦвет: Черный";$c->update(['drafts'=>$drafts]);
        $this->postJson($card['url'].'/apply',$selection)->assertConflict();
        $card=$this->prepare($c,$token);$r=CatalogSpecificationProposal::find($card['proposal_id']);$payload=$r->payload;$payload['rows'][0]['value']='Подмена';$r->update(['payload'=>$payload]);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$card['rows'][0]['id'],'action'=>'add','manual_acceptance'=>true]]])->assertConflict();
        $card=$this->prepare($c,$token);$p->update(['sku'=>'960-001437']);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$card['rows'][0]['id'],'action'=>'add','manual_acceptance'=>true]]])->assertConflict();$this->assertEmpty($p->fresh()->specifications);
    }
    public function test_source_conflict_requires_explicit_resolution_and_only_one_value():void
    {
        [$p,$c,$token]=$this->fixture();$drafts=$c->drafts;$drafts[$token]['generation_facts']['unverified_context'][]=['url'=>'https://example.com/960-001444','excerpt'=>"Logitech 960-001444\nМикрофон: Нет"];$c->update(['drafts'=>$drafts]);
        $card=$this->prepare($c,$token);$rows=collect($card['rows'])->where('name','Микрофон')->values();$this->assertCount(2,$rows);$this->assertSame('source_conflict',$rows[0]['status']);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$rows[0]['id'],'action'=>'add','manual_acceptance'=>true]]])->assertUnprocessable();
        $selection=$rows->map(fn($r)=>['id'=>$r['id'],'action'=>'resolve','manual_acceptance'=>true])->all();
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>$selection])->assertUnprocessable();$this->assertEmpty($p->fresh()->specifications);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[$selection[0]]])->assertOk();$this->assertCount(1,$p->fresh()->specifications);
    }
    public function test_snippets_need_exact_identity_and_never_mix_other_modifications():void
    {
        [$p,$c,$token]=$this->fixture();$drafts=$c->drafts;$drafts[$token]['generation_facts']['unverified_context']=[
            ['url'=>'https://example.com/960-001444','excerpt'=>"Logitech 960-001444\nЦвет: Белый"],
            ['url'=>'https://example.com/960-001437','excerpt'=>"Logitech 960-001437\nЦвет: Черный"],
            ['url'=>'https://example.com/960-001444/compare','excerpt'=>"Logitech 960-001444 и 960-001437\nМикрофон: Нет"],
        ];$c->update(['drafts'=>$drafts]);$card=$this->prepare($c,$token);
        $this->assertCount(1,$card['rows']);$this->assertSame('Белый',$card['rows'][0]['value']);$this->assertSame('search_excerpt',$card['rows'][0]['evidence'][0]['source_kind']);Http::assertNothingSent();
    }
    public function test_supplier_prose_is_a_candidate_not_verified_and_no_description_is_parsed():void
    {
        [$p,$c,$token]=$this->fixture();$drafts=$c->drafts;$drafts[$token]['generation_facts']['unverified_context']=[];$c->update(['drafts'=>$drafts]);
        DB::table('catalog_source_products')->insert(['product_id'=>$p->id,'source'=>'fixture','identity_hash'=>hash('sha256','supplier'),'supplier_id'=>'fixture',
            'supplier_data'=>json_encode(['Артикул'=>$p->sku,'Бренд'=>$p->brand,'Описание'=>'Веб-камера с разрешением Full HD (1080p).'],JSON_UNESCAPED_UNICODE),'created_at'=>now(),'updated_at'=>now()]);
        $card=$this->prepare($c,$token);$this->assertCount(1,$card['rows']);$row=$card['rows'][0];$this->assertSame('Full HD (1080p)',$row['value']);$this->assertSame('supplier',$row['evidence'][0]['source_kind']);
        $this->assertNotEmpty($row['evidence'][0]['provenance']['row_id']);$this->assertSame('unverified',$row['verification']);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$row['id'],'action'=>'add','manual_acceptance'=>true]]])->assertOk();Http::assertNothingSent();
    }
    public function test_manual_field_revision_duplicate_units_and_selected_application():void
    {
        [$p,$c,$token]=$this->fixture();$card=$this->prepare($c,$token);$body=['version'=>$card['version'],'revision'=>0,'name'=>'Длина кабеля','value'=>'2','unit'=>'см'];
        $next=$this->postJson($card['url'].'/manual',$body)->assertOk()->assertJsonPath('revision',1)->json();
        $row=collect($next['rows'])->firstWhere('method','manual');$this->assertSame('20 мм',$row['value']);$this->assertSame('product',$row['scope']);$this->assertEmpty($p->fresh()->specifications);
        $this->postJson($card['url'].'/manual',$body)->assertConflict();
        $this->postJson($card['url'].'/manual',[...$body,'revision'=>1])->assertUnprocessable();
        $this->postJson($card['url'].'/manual',[...$body,'revision'=>1,'name'=>'Частота обновления','value'=>'10','unit'=>'Вт'])->assertUnprocessable();
        $selection=['id'=>$row['id'],'action'=>'add','manual_acceptance'=>true];
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[$selection]])->assertConflict();
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'revision'=>1,'selections'=>[$selection]])->assertOk();
        $this->assertSame([['name'=>'Длина кабеля','value'=>'20 мм']],$p->fresh()->specifications);Http::assertNothingSent();
    }
    public function test_stale_prepare_again_returns_new_valid_proposal_and_restores_worker_limit():void
    {
        [$p,$c,$token]=$this->fixture();$before=(int)ini_get('max_execution_time');$card=$this->prepare($c,$token);
        $this->assertSame($before,(int)ini_get('max_execution_time'));
        config(['catalog-specifications.evidence_version'=>'candidate-review-next']);
        $this->getJson($card['url'])->assertOk()->assertJsonPath('stale',true);
        $new=$this->prepare($c,$token);$this->assertNotSame($new['proposal_id'],$card['proposal_id']);$this->getJson($new['url'])->assertOk()->assertJsonPath('stale',false);
        $this->assertEmpty($p->fresh()->specifications);
        $p->update(['sku'=>'960-001437']);
        (new \App\Jobs\PrepareCatalogSpecifications(auth()->id(),$c->id,$token))->handle();
        $activity=\App\Admin\Ai\CatalogConversationActivity::state($c->id);$this->assertSame('failed',$activity['status']);$this->assertStringContainsString('Идентичность',$activity['message']);
        $this->assertSame($before,(int)ini_get('max_execution_time'));Http::assertNothingSent();
    }
    public function test_official_pdf_footnotes_and_links_are_not_specifications():void
    {
        $p=Product::create(['name'=>'Synology RS4021xs+','sku'=>'RS4021xs+']);
        $text="Примечания:\n1. Показатели производительности получены в результате тестирования.\nсовместимости (http://sy.to/rs4021xspdsnc) .\n(http://sy.to/rs4021xspdeu) , продаются отдельно.\n4. Проверьте наш список совместимости (http://sy.to/disks)\nЧисло отсеков: 16";
        $source=['knowledge_id'=>661,'url'=>'https://example.com/datasheet.pdf','title'=>'Official datasheet','text'=>$text,'fetched_at'=>now()->toIso8601String()];
        $rows=app(CatalogSpecificationTools::class)->preview($p,[$source])['rows'];
        $this->assertCount(1,$rows);
        $this->assertSame('Число отсеков',$rows[0]['name']);
        $this->assertSame('16',$rows[0]['value']);
        $this->assertFalse(CatalogSpecificationCandidates::nonSpecification('Интерфейс','USB 3.0'));
    }
    public function test_empty_sources_still_allow_explicit_manual_field_without_provider():void
    {
        [$p,$c,$token]=$this->fixture();$drafts=$c->drafts;$drafts[$token]['generation_facts']['unverified_context']=[];$c->update(['drafts'=>$drafts,'state'=>[]]);
        $card=$this->prepare($c,$token);$this->assertSame('empty',$card['outcome']);$this->assertEmpty($card['rows']);
        $this->postJson($card['url'].'/manual',['version'=>$card['version'],'revision'=>0,'name'=>'Материал крепления','value'=>'Сталь'])->assertOk()->assertJsonPath('rows.0.method','manual');
        $this->assertEmpty($p->fresh()->specifications);Http::assertNothingSent();
    }
    public function test_legacy_rs_footnotes_are_hidden_without_rewriting_history_and_cannot_apply():void
    {
        [$p,$c,$token]=$this->fixture();$card=$this->prepare($c,$token);
        $saved=json_decode(file_get_contents(base_path('tests/Fixtures/specification-quality.json')),true);
        $old=$saved['legacy_rows'];$this->assertCount(9,$old);
        $proposal=CatalogSpecificationProposal::findOrFail($card['proposal_id']);$payload=$proposal->payload;$payload['rows']=$old;unset($payload['validation_version']);$proposal->update(['payload'=>$payload]);
        $this->getJson($card['url'])->assertOk()->assertJsonPath('stale',true)->assertJsonCount(0,'rows');
        $this->assertSame($payload,$proposal->fresh()->payload);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$old[0]['id'],'action'=>'add','manual_acceptance'=>true]]])->assertConflict();
        $this->assertEmpty($p->fresh()->specifications);
    }
}
