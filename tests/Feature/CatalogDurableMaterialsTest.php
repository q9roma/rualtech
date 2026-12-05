<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogResearchProgress,CatalogConversationContext,CatalogCompletionReceipt,CatalogApiUsage,RegChatClient,CatalogDraftRevision};
use App\Models\{Product,User,CatalogConversation,CatalogKnowledgeGeneration};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogDurableMaterialsTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp():void
    {
        parent::setUp();$this->actingAs(User::factory()->create(['is_admin'=>true]));Http::preventStrayRequests();
    }
    private function product(string $sku='ZX-120'):Product
    {
        return Product::create(['name'=>'Example '.$sku,'brand'=>'Example','sku'=>$sku]);
    }
    public function test_existing_draft_prompts_for_choice_and_revision_details_without_any_http():void
    {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);$p=$this->product();
        $c=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Choice','state'=>['known_ids'=>[$p->id],'selection'=>[$p->id]],'history'=>[],
            'drafts'=>['token'=>['product_id'=>$p->id,'draft'=>'Current manual version']]]);
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'Создай описание для этого товара'])
            ->assertOk()->assertJsonPath('turns.0.cards.0.kind','draft_choice');
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'Переработать готовое'])
            ->assertOk()->assertJsonPath('turns.1.answer','Что изменить в текущем черновике? Выберите вариант или напишите своё указание.')
            ->assertJsonPath('turns.1.cards.0.choices.0','Сделать проще');
        Http::assertNothingSent();$this->assertNull($p->fresh()->description);
    }
    public function test_choice_is_bound_to_current_product_and_manual_version():void
    {
        $state=[];$draft=['product_id'=>1,'draft_token'=>'a','version'=>'v1'];
        \App\Admin\Ai\CatalogDraftChoice::resolve('ещё раз',$draft,$state);
        $draft['version']='manual-v2';
        $result=\App\Admin\Ai\CatalogDraftChoice::resolve('Сформировать новое',$draft,$state);
        $this->assertArrayNotHasKey('new',$result);$this->assertFalse(request()->attributes->has('catalog_force_new_completion'));
        $this->assertNull(\App\Admin\Ai\CatalogDraftChoice::resolve('Сократи текст',$draft,$state));
    }
    public function test_three_drafts_action_on_second_asks_before_paid_routing_or_cache_replay():void
    {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);$p=$this->product();$tokens=[];$drafts=[];
        foreach(['First text','Second manually updated text','Third text'] as $text){$token=(string)\Illuminate\Support\Str::uuid();$tokens[]=$token;$drafts[$token]=['product_id'=>$p->id,'draft'=>$text];}
        $c=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Three drafts','state'=>['known_ids'=>[$p->id],'selection'=>[$p->id]],'history'=>[],'drafts'=>$drafts]);
        $response=$this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'подготовить описание карточки','selected_product_ids'=>[$p->id],'selected_draft_token'=>$tokens[1]])->assertOk();
        $response->assertJsonPath('turns.0.cards.0.kind','draft_choice')->assertJsonPath('turns.0.cards.0.draft_token',$tokens[1]);
        $this->assertStringContainsString('Second manually updated text',$response->json('turns.0.answer'));
        $this->assertCount(3,$c->fresh()->drafts);Http::assertNothingSent();
    }
    public function test_revision_chip_uses_selected_manual_text_without_routing_or_search():void
    {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);$p=$this->product();$token=(string)\Illuminate\Support\Str::uuid();
        $manual=str_repeat('Текущая ручная версия. ',20);
        $c=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Revision chips','state'=>['known_ids'=>[$p->id],'selection'=>[$p->id]],'history'=>[],
            'drafts'=>[$token=>['product_id'=>$p->id,'draft'=>$manual,'sources'=>[]]]]);
        $send=fn($message)=>$this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>$message]);
        $send('Создай описание')->assertOk();
        $send('Переработать готовое')->assertOk()->assertJsonPath('turns.1.cards.0.choices.0','Сократить');
        $generator=\Mockery::mock(\App\Admin\Descriptions\DescriptionGenerator::class);
        $generator->shouldReceive('generate')->once()->with(\Mockery::on(fn($facts)=>$facts['revision']['previous_text']===$manual && $facts['revision']['parent_token']===$token && str_contains($facts['revision']['current_instruction'],'примерно вдвое')))
            ->andReturn(new \App\Admin\Descriptions\DescriptionDraft('ready','Сокращённая версия','ai','Проверьте текст'));
        app()->instance(\App\Admin\Descriptions\DescriptionGenerator::class,$generator);
        $send('Сократить')->assertOk()->assertJsonPath('turns.2.cards.0.kind','draft');
        $this->assertSame($manual,$c->fresh()->drafts[$token]['draft']);$this->assertCount(2,$c->fresh()->drafts);$this->assertNull($p->fresh()->description);Http::assertNothingSent();
    }
    public function test_research_survives_reload_product_switch_and_short_history_without_renewing_ttl():void
    {
        $p=$this->product();$q=$this->product('ZX-121');
        $c=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Memory','state'=>[],'history'=>[],'drafts'=>[]]);
        $row=['product_id'=>$p->id,'sku'=>$p->sku,'verification'=>'serp_snippet','text'=>str_repeat('Example ZX-120 keyboard USB connectivity. ',4)];
        $state=['conversation_id'=>$c->id,'research_candidates'=>['one'=>$row]];
        CatalogResearchProgress::remember($p,$state);$expires=$state['research_memory'][$p->id]['expires_at'];
        $state=$c->fresh()->state;$state['turns']=array_fill(0,6,['user'=>'unrelated']);
        CatalogResearchProgress::restore($q,$state);$this->assertEmpty($state['research_candidates']??[]);
        CatalogResearchProgress::restore($p,$state);$this->assertSame($row,$state['research_candidates']['one']);
        $this->assertTrue(CatalogResearchProgress::reusable($p,$state));
        CatalogResearchProgress::remember($p,$state);$this->assertSame($expires,$state['research_memory'][$p->id]['expires_at']);
        $p->update(['sku'=>'ZX-122']);$state['research_candidates']=[];
        CatalogResearchProgress::restore($p,$state);$this->assertEmpty($state['research_candidates']);
    }
    public function test_completed_model_text_survives_later_failure_and_reuses_without_charging_again():void
    {
        $p=$this->product();config(['ai.description_provider'=>'reg','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions','ai.reg.api_key'=>'fake']);
        $create=fn()=>CatalogKnowledgeGeneration::create(['product_id'=>$p->id,'user_id'=>auth()->id(),'status'=>'prepared','payload'=>['identity'=>app(\App\Admin\Ai\CatalogEvidencePolicy::class)->identity($p)]]);
        $record=$create();request()->attributes->set('catalog_knowledge_generation',$record->id);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Completed draft','reasoning_content'=>'NEVER SAVE REASONING']]]])]);
        CatalogApiUsage::begin();$client=app(RegChatClient::class);$messages=[['role'=>'user','content'=>'Write draft']];
        $first=$client->complete($messages);$record->update(['status'=>'failed']);
        $this->assertStringNotContainsString('NEVER SAVE REASONING',json_encode($record->fresh()->payload));
        $this->assertNotEmpty($record->fresh()->payload['completions']);
        $next=$create();request()->attributes->set('catalog_knowledge_generation',$next->id);CatalogApiUsage::begin();
        $this->assertSame($first,$client->complete($messages));$this->assertSame(0,CatalogApiUsage::snapshot()['requests']);Http::assertSentCount(1);
        request()->attributes->set('catalog_description_refresh_sources',true);$client->complete($messages);Http::assertSentCount(2);
    }
    public function test_context_keeps_user_constraints_and_manual_draft_after_six_turns_and_is_product_scoped():void
    {
        $p=$this->product();$q=$this->product('ZX-121');$state=['selection'=>[$p->id]];
        CatalogConversationContext::capture('Используй официальный тон',$state);
        for($i=0;$i<8;$i++)CatalogConversationContext::capture('Сколько товаров?',$state);
        CatalogConversationContext::capture('Используй дружелюбный тон',$state);
        $state['turns']=[];
        $drafts=['manual'=>['product_id'=>$p->id,'draft'=>'Ручная актуальная версия','revision_instructions'=>[]]];
        $current=CatalogDraftRevision::current($state,$drafts);
        $this->assertSame('Ручная актуальная версия',$current['text']);
        $this->assertSame(['Используй дружелюбный тон'],$current['instructions']);
        $this->assertEmpty(CatalogConversationContext::instructions($state,$q->id));
    }
}
