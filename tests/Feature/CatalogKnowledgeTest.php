<?php
namespace Tests\Feature;
use App\Admin\Ai\{CatalogKnowledge,CatalogResearch,CatalogChatTools};
use App\Models\{Product,User,CatalogKnowledgeSource,CatalogKnowledgeGeneration};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage,DB};
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;
class CatalogKnowledgeTest extends TestCase {
    use RefreshDatabase;
    public function test_schema_change_refreshes_sparse_retailer_receipts_automatically():void {
        $p=$this->product();$urls=['https://one.example/product','https://two.example/product'];
        $rows=array_map(fn($url)=>['url'=>$url,'title'=>'Samsung LS25HG400EIXCI'],$urls);
        Yandex::reader(array_fill_keys($urls,"Samsung LS25HG400EIXCI\n| Цвет | Черный |"));
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(Yandex::payload($rows))]);
        $k=app(CatalogKnowledge::class);$state=[];app(CatalogResearch::class)->search($p,$state);
        $this->assertCount(2,$k->sources($p));
        config(['catalog-specifications.synonyms.Цвет'=>['Color','New colour label']]);
        $this->assertSame([],$k->sources($p));
        $state=[];app(CatalogResearch::class)->search($p,$state);
        $this->assertCount(2,$k->sources($p));$this->assertDatabaseCount('catalog_knowledge_sources',4);
        Http::assertSentCount(1);
    }
    protected function setUp():void {
        parent::setUp();$this->actingAs(User::factory()->create(['is_admin'=>true]));Storage::fake('local');
        Yandex::configure();
        config(['catalog-knowledge.enabled'=>true,'catalog-research.adaptive'=>false,
            'catalog-research.manufacturer_check'=>false,'catalog-research.official_domains.samsung'=>['samsung.com']]);
        Http::preventStrayRequests();
    }
    private function product():Product {return Product::create(['name'=>'Samsung monitor S25HG400EI','brand'=>'Samsung','sku'=>'LS25HG400EIXCI']);}
    public function test_previous_policy_receipts_are_authenticated_and_readmitted_without_search():void {
        config(['catalog-knowledge.verifier_version'=>'evidence-contract-v5']);
        $p=$this->product();$this->seedKnowledge($p);$record=CatalogKnowledgeSource::firstOrFail();
        config(['catalog-knowledge.verifier_version'=>'evidence-contract-v6']);
        $sources=app(CatalogKnowledge::class)->sources($p);
        $this->assertCount(1,$sources);
        $this->assertTrue(app(\App\Admin\Ai\CatalogEvidencePolicy::class)->sealed(array_values($sources)[0]));
        $this->assertSame('evidence-contract-v5',$record->fresh()->verifier_version);
        Http::assertSentCount(1);
        $metadata=$record->metadata;$record->update(['metadata'=>[...$metadata,'evidence_seal'=>str_repeat('0',64)]]);
        $this->assertEmpty(app(CatalogKnowledge::class)->sources($p));
        $record->update(['metadata'=>$metadata]);$this->travel(91)->days();
        $this->assertEmpty(app(CatalogKnowledge::class)->sources($p));$this->travelBack();
    }
    private function seedKnowledge(Product $p):array {
        $url='https://www.samsung.com/ls25hg400eixci';
        Yandex::reader([$url=>'Samsung LS25HG400EIXCI monitor. IPS panel, 25 inch.']);
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(Yandex::payload([['url'=>$url,'title'=>'Samsung LS25HG400EIXCI']]))]);
        $state=[];(new CatalogResearch)->search($p,$state);return $state;
    }
    public function test_separator_typography_is_exact_but_suffix_and_stale_retailer_evidence_are_rejected():void {
        $this->assertTrue(\App\Admin\Ai\CatalogIdentity::matches('ACC A-300','Model ACC-A-300'));
        $this->assertFalse(\App\Admin\Ai\CatalogIdentity::matches('ACC A-300','Model ACC-A-300-R2'));
        $this->assertFalse(\App\Admin\Ai\CatalogIdentity::matches('SDCS3/64GB','SDCS3/128GB'));
        $p=$this->product();$k=app(CatalogKnowledge::class);$sources=[];
        foreach(['one.example','two.example'] as $host)$sources[$host]=['url'=>'https://'.$host.'/product','product_id'=>$p->id,'sku'=>$p->sku,
            'verified_identifier'=>$p->sku,'scope'=>'exact_product','official'=>false,'text'=>'Samsung '.$p->sku."\nPanel type: IPS",
            'fetched_at'=>now()->toIso8601String(),'identity_fingerprint'=>$k->identity($p)];
        $sources['one.example']['text'].="\n Fans: 1x120mm";
        $state=['research_sources'=>$sources];$k->validateState($p,$state);$this->assertCount(2,$state['research_sources']);
        request()->attributes->set('catalog_product_id',$p->id);
        $inner=\Mockery::mock(\App\Admin\Descriptions\DescriptionGenerator::class);
        $inner->shouldReceive('generate')->once()->with(\Mockery::on(fn($facts)=>count($facts['verified_context'])===2 && !str_contains(implode(' ',array_column($facts['verified_context'],'excerpt')),'120')))->andReturn(new \App\Admin\Descriptions\DescriptionDraft('ready','Verified draft','ai','Notice'));
        $contexts=array_map(fn($v)=>['url'=>$v['url'],'excerpt'=>$v['text'],'official'=>false,'scope'=>'exact_product'],array_values($state['research_sources']));
        $result=(new \App\Admin\Ai\KnowledgeDescriptionGenerator($inner))->generate(['name'=>$p->name,'brand'=>$p->brand,'specifications'=>[],'verified_context'=>$contexts]);
        $this->assertSame('ready',$result->status);
        $this->assertCount(2,\App\Models\CatalogKnowledgeGeneration::latest('id')->first()->payload['live_source_evidence']);

        $single=['research_sources'=>array_slice($sources,0,1,true)];$k->validateState($p,$single);$this->assertEmpty($single['research_sources']);
        $this->travel(7)->hours();$k->validateState($p,$state);$this->assertEmpty($state['research_sources']);$this->travelBack();
        $this->assertDatabaseCount('catalog_knowledge_documents',0);
    }
    public function test_official_html_parser_keeps_specifications_and_removes_navigation():void {
        $text=\App\Admin\Ai\CatalogOfficialReader::text('<html><body><nav>OTHER MODEL</nav><main><h1>ABC-100</h1><p>Useful description</p><table><tr><td>GPU</td><td>290 mm (265 with fans)</td></tr></table><script>BAD SCRIPT</script></main></body></html>');
        $this->assertStringContainsString('290 mm (265 with fans)',$text);$this->assertStringNotContainsString('OTHER MODEL',$text);$this->assertStringNotContainsString('BAD SCRIPT',$text);
        $this->assertNull((new \App\Admin\Ai\CatalogOfficialReader)->read('https://127.0.0.1/private'));Http::assertNothingSent();
    }
    public function test_new_dialog_reuses_deduplicated_material_without_search():void {
        $p=$this->product();$original=$this->seedKnowledge($p);$state=[];$result=(new CatalogResearch)->search($p,$state);
        $before=array_values($original['research_sources'])[0];$after=array_values($state['research_sources'])[0];
        $this->assertSame($before['text'],$after['text']);$this->assertSame($before['evidence_seal'],$after['evidence_seal']);
        $this->assertTrue($result['reused']);$this->assertSame(0,$result['usage']['search_requests']);Http::assertSentCount(1);
        $this->assertDatabaseCount('catalog_knowledge_documents',1);$this->assertDatabaseCount('catalog_knowledge_sources',1);
        $this->assertSame($p->id,array_values($state['research_sources'])[0]['product_id']);
        $this->getJson('/admin/products/'.$p->id.'/knowledge')->assertOk()->assertJsonPath('sources.0.status','confirmed')->assertJsonPath('sources.0.verified_identifier',$p->sku);
        $this->assertStringNotContainsString('IPS panel',DB::table('catalog_knowledge_documents')->value('text'));
    }
    public function test_identity_expiry_and_verifier_changes_exclude_material():void {
        $p=$this->product();$old=$this->seedKnowledge($p);$k=app(CatalogKnowledge::class);
        $p->update(['sku'=>'LS27HG402EUXXU']);$k->validateState($p,$old);$this->assertEmpty($old['research_sources']);
        $this->getJson('/admin/products/'.$p->id.'/knowledge')->assertJsonPath('sources.0.status','identity_changed');
        $p->update(['sku'=>'LS25HG400EIXCI']);$this->assertCount(1,$k->sources($p));
        $p->update(['name'=>'Samsung different model']);$this->assertEmpty($k->sources($p));
        $p->update(['name'=>'Samsung monitor S25HG400EI']);$this->travel(91)->days();$this->assertEmpty($k->sources($p));$this->travelBack();
        config(['catalog-knowledge.verifier_version'=>'new']);$this->assertEmpty($k->sources($p));
    }
    public function test_cache_hit_does_not_extend_read_date_and_wrong_scope_is_not_reused():void {
        $p=$this->product();$state=$this->seedKnowledge($p);$read=CatalogKnowledgeSource::first()->fetched_at;
        CatalogKnowledgeSource::query()->delete();$this->travel(1)->hours();$again=[];(new CatalogResearch)->search($p,$again);
        $this->assertTrue($read->equalTo(CatalogKnowledgeSource::first()->fetched_at));Http::assertSentCount(1);
        $this->travelBack();CatalogKnowledgeSource::query()->delete();
        foreach($state['research_sources'] as &$source)$source['scope']='model_common';unset($source);
        app(CatalogKnowledge::class)->remember($p,$state,['sources'=>[['url'=>'https://www.samsung.com/ls25hg400eixci','title'=>'Series','read_status'=>'read']]]);
        $this->assertEmpty(app(CatalogKnowledge::class)->sources($p));
    }
    public function test_generation_records_actual_transmission_and_hides_other_users_generations():void {
        $p=$this->product();$this->seedKnowledge($p);
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions']);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Описание монитора Samsung.']]]])]);
        $state=['known_ids'=>[$p->id]];$drafts=[];
        app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $g=CatalogKnowledgeGeneration::firstOrFail();$this->assertSame('succeeded',$g->status);$this->assertNotNull($g->sent_at);
        $this->assertCount(1,$g->payload['sent_contexts']);$this->assertCount(1,$g->payload['source_ids']);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->getJson('/admin/products/'.$p->id.'/knowledge')->assertOk()->assertJsonCount(0,'generations')->assertJsonCount(1,'sources');
        $this->actingAs(User::factory()->create(['is_admin'=>false]));$this->getJson('/admin/products/'.$p->id.'/knowledge')->assertForbidden();
    }
    public function test_bounded_retrieval_and_query_count():void {
        $p=$this->product();$this->seedKnowledge($p);$original=CatalogKnowledgeSource::first();
        $template=array_values(app(CatalogKnowledge::class)->sources($p))[0];unset($template['evidence_seal']);
        for($i=0;$i<12;$i++){
            $copy=$original->replicate();$copy->url='https://www.samsung.com/spec/'.$i;$copy->record_hash=hash('sha256',(string)$i);
            $signed=app(\App\Admin\Ai\CatalogEvidencePolicy::class)->admit($p,[[...$template,'url'=>$copy->url]])['accepted'][0];
            $copy->metadata=[...$original->metadata,'evidence_seal'=>$signed['evidence_seal']];$copy->save();
        }
        DB::enableQueryLog();DB::flushQueryLog();$sources=app(CatalogKnowledge::class)->sources($p);$queries=DB::getQueryLog();DB::disableQueryLog();
        $this->assertCount(3,$sources);$this->assertLessThanOrEqual(2,count($queries));$this->assertDatabaseCount('catalog_knowledge_documents',1);
    }
    public function test_found_and_wrong_model_pages_never_become_confirmed():void {
        $p=$this->product();$url='https://www.samsung.com/ls27hg402euxxu';
        $reader=Yandex::reader([]);
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(Yandex::payload([['url'=>$url,'title'=>'Samsung LS27HG402EUXXU']]))]);
        $state=[];(new CatalogResearch)->search($p,$state);
        $this->assertEmpty(app(CatalogKnowledge::class)->sources($p));$this->assertDatabaseCount('catalog_knowledge_documents',0);
        $this->assertNotSame('confirmed',CatalogKnowledgeSource::first()->status);
        $this->assertSame([],$reader->read);
    }
    public function test_oversized_material_is_not_stored_and_price_does_not_invalidate():void {
        $p=$this->product();$state=$this->seedKnowledge($p);$p->update(['price'=>123]);$this->assertCount(1,app(CatalogKnowledge::class)->sources($p));
        CatalogKnowledgeSource::query()->delete();
        foreach($state['research_sources'] as &$s)$s['text']=str_repeat('x',6001);unset($s);
        app(CatalogKnowledge::class)->remember($p,$state,['sources'=>[['url'=>'https://www.samsung.com/ls25hg400eixci','title'=>'Samsung','read_status'=>'read']]]);
        $this->assertEmpty(app(CatalogKnowledge::class)->sources($p));$this->assertDatabaseCount('catalog_knowledge_documents',1);
    }
    public function test_mixed_variants_are_not_promoted_even_if_research_marked_exact():void {
        $p=$this->product();$state=$this->seedKnowledge($p);CatalogKnowledgeSource::query()->delete();
        foreach($state['research_sources'] as &$s)$s['text'].=' Samsung LS27HG402EUXXU 27 inch.';unset($s);
        app(CatalogKnowledge::class)->remember($p,$state,['sources'=>[['url'=>'https://www.samsung.com/ls25hg400eixci','title'=>'Samsung','read_status'=>'read']]]);
        $this->assertEmpty(app(CatalogKnowledge::class)->sources($p));
    }
    private function historicalFixture(Product $p):array {
        $url='https://www.samsung.com/ls25hg400eixci';$id=substr(hash('sha256',$url),0,16);
        $text='Samsung IPS monitor provides a wide viewing angle and a clear Full HD image.';
        $source=['product_id'=>$p->id,'sku'=>$p->sku,'verified_identifier'=>$p->sku,'url'=>$url,'title'=>'Samsung 25 inch monitor LS25HG400EIXCI | Samsung',
            'text'=>$text,'scope'=>'exact_product','official'=>true,'identity_basis'=>'official_sku_url_and_matching_heading','fetched_at'=>null];
        $token=(string)\Illuminate\Support\Str::uuid();
        $draft=['product_id'=>$p->id,'draft'=>'Previous description','sources'=>[['url'=>$url,'title'=>$source['title']]],
            'generation_facts'=>['name'=>$p->name,'brand'=>$p->brand,'identity'=>['sku'=>$p->sku],'verified_context'=>[['url'=>$url,'excerpt'=>$text,'scope'=>'exact_product','official'=>true]]]];
        Storage::disk('local')->put('catalog-research/historical.enc',encrypt(['endpoint'=>'extract','http_status'=>200,'time'=>now()->subHours(2)->toIso8601String(),
            'response'=>['results'=>[['url'=>$url,'raw_content'=>"Samsung 25 inch monitor\n".$text]]]]));
        return [['research_sources'=>[$id=>$source]],[$token=>$draft]];
    }
    public function test_historical_revision_recovers_exact_read_receipt_and_records_used_source():void {
        $this->freezeTime();
        $p=$this->product();[$state,$drafts]=$this->historicalFixture($p);$token=array_key_first($drafts);
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions']);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Updated description.']]]])]);
        request()->attributes->set('catalog_current_draft',['product_id'=>$p->id,'draft_token'=>$token,'version'=>hash('sha256',$drafts[$token]['draft'])]);
        request()->attributes->set('catalog_user_instruction','Make it shorter');
        app(\App\Admin\Ai\CatalogDraftRevision::class)->execute(['product_id'=>$p->id,'draft_token'=>$token,'version'=>hash('sha256',$drafts[$token]['draft']),'check_facts'=>false],$state,$drafts);
        $source=CatalogKnowledgeSource::firstOrFail();$g=CatalogKnowledgeGeneration::firstOrFail();
        $this->assertSame('confirmed',$source->status);$this->assertSame('historical_extract_audit',$source->metadata['provenance']['kind']);
        $this->assertTrue($source->fetched_at->equalTo(now()->subHours(2)->startOfSecond()));
        $this->assertSame([$source->id],$g->payload['source_ids']);$this->assertCount(1,$g->payload['sent_contexts']);
        $new=end($drafts);$this->assertSame($g->id,$new['knowledge_generation_id']);Http::assertSentCount(2);
        $fresh=[];$reuse=(new CatalogResearch)->search($p,$fresh);$this->assertTrue($reuse['reused']);Http::assertSentCount(2);
    }
    public function test_unproven_old_context_is_not_silently_removed_before_generation():void {
        $p=$this->product();[$state,$drafts]=$this->historicalFixture($p);Storage::disk('local')->delete('catalog-research/historical.enc');
        app(CatalogKnowledge::class)->linkHistorical($p,$state,$drafts);$this->assertDatabaseCount('catalog_knowledge_sources',0);
        request()->attributes->set('catalog_product_id',$p->id);
        try{app(\App\Admin\Descriptions\DescriptionGenerator::class)->generate(reset($drafts)['generation_facts']);$this->fail('Expected rejection');}
        catch(\InvalidArgumentException $e){$this->assertStringContainsString('Обновите источники',$e->getMessage());}
        Http::assertNothingSent();$this->assertDatabaseCount('catalog_knowledge_generations',0);
    }
    public function test_legacy_date_identity_and_excerpt_must_all_match():void {
        $p=$this->product();[$state,$drafts]=$this->historicalFixture($p);$k=app(CatalogKnowledge::class);
        $this->travel(91)->days();$k->linkHistorical($p,$state,$drafts);$this->assertDatabaseCount('catalog_knowledge_sources',0);$this->travelBack();
        $p->update(['name'=>'Different model']);$k->linkHistorical($p,$state,$drafts);$this->assertDatabaseCount('catalog_knowledge_sources',0);
        $p->update(['name'=>'Samsung monitor S25HG400EI']);
        $id=array_key_first($state['research_sources']);$state['research_sources'][$id]['text'].=' Unread new claim.';
        $token=array_key_first($drafts);$drafts[$token]['generation_facts']['verified_context'][0]['excerpt']=$state['research_sources'][$id]['text'];
        $k->linkHistorical($p,$state,$drafts);$this->assertDatabaseCount('catalog_knowledge_sources',0);Http::assertNothingSent();
    }
}
