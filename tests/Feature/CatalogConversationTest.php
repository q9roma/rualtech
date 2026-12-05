<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
class CatalogConversationTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {
        parent::setUp();$this->withoutVite();config(['inertia.ssr.enabled'=>false,'ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
        Http::preventStrayRequests();Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Ответ']]]])]);
    }
    public function test_create_switch_reload_and_full_history_are_persistent():void {
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);
        $first=$this->getJson('/admin/assistant')->assertOk()->json('conversationId');
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$first,'message'=>'Найти клавиатуру'])->assertOk();
        $second=$this->postJson('/admin/assistant/conversations')->assertOk()->assertJsonCount(0,'turns')->json('conversationId');
        $this->assertNotSame($first,$second);
        $this->getJson('/admin/assistant?conversation_id='.$first)->assertOk()->assertJsonPath('turns.0.user','Найти клавиатуру')->assertJsonPath('conversationId',$first);
        session()->flush();
        $this->getJson('/admin/assistant?conversation_id='.$first)->assertOk()->assertJsonPath('turns.0.user','Найти клавиатуру');
        $this->assertSame('Поиск: клавиатуру',CatalogConversation::findOrFail($first)->title);
        $this->assertDatabaseCount('catalog_conversations',2);
    }
    public function test_foreign_conversation_cannot_be_read_sent_to_or_used_for_drafts():void {
        $owner=User::factory()->create(['is_admin'=>true]);$other=User::factory()->create(['is_admin'=>true]);
        $p=Product::create(['name'=>'Клавиатура']);$token=(string)\Illuminate\Support\Str::uuid();
        $c=CatalogConversation::create(['user_id'=>$owner->id,'title'=>'Private','state'=>[],'history'=>[],'drafts'=>[$token=>['product_id'=>$p->id,'draft'=>'Private']]]);
        $this->actingAs($other);
        $this->getJson('/admin/assistant?conversation_id='.$c->id)->assertNotFound();
        $this->getJson('/admin/assistant?read_only=1&conversation_id='.$c->id)->assertNotFound();
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'Напиши описание'])->assertNotFound();
        $this->get('/admin/products/'.$p->id.'/edit?conversation_id='.$c->id.'&description_draft='.$token)->assertNotFound();
        Http::assertNothingSent();
    }
    public function test_background_read_does_not_activate_running_chat_or_mutate_session():void {
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);
        $a=$this->getJson('/admin/assistant')->assertOk()->json('conversationId');
        $b=$this->postJson('/admin/assistant/conversations')->assertOk()->json('conversationId');
        $conversation=CatalogConversation::findOrFail($a);
        $run=(string)\Illuminate\Support\Str::uuid();
        \App\Admin\Ai\CatalogExecution::register($run,$conversation);
        $running=\App\Admin\Ai\CatalogExecution::start($run,$conversation,'fixture');
        $legacy=['turns'=>[]];
        $this->withSession(['catalog_chat.'.$u->id=>$legacy]);
        $this->getJson('/admin/assistant?read_only=1&conversation_id='.$a)->assertOk()->assertJsonPath('conversationId',$a)
            ->assertSessionHas('catalog_conversation.'.$u->id,$b)->assertSessionHas('catalog_chat.'.$u->id,$legacy);
        $this->assertSame($running,\App\Admin\Ai\CatalogExecution::owned($run,$conversation));
        $this->assertSame($conversation->getRawOriginal(),$conversation->fresh()->getRawOriginal());
        $this->assertDatabaseCount('catalog_conversations',2);
        session()->forget('catalog_chat.'.$u->id);
        $this->getJson('/admin/assistant')->assertOk()->assertJsonPath('conversationId',$b);
        $this->getJson('/admin/assistant?conversation_id='.$a)->assertOk()->assertSessionHas('catalog_conversation.'.$u->id,$a);
        $this->getJson('/admin/assistant')->assertOk()->assertJsonPath('conversationId',$a);
        Http::assertNothingSent();
    }
    public function test_background_read_requires_existing_explicit_conversation():void {
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->getJson('/admin/assistant?read_only=1')->assertUnprocessable();
        $this->getJson('/admin/assistant?read_only=1&conversation_id='.(string)\Illuminate\Support\Str::uuid())->assertNotFound();
        $this->assertDatabaseCount('catalog_conversations',0);
        Http::assertNothingSent();
    }
    public function test_legacy_import_preserves_tool_context_and_draft_after_new_conversation():void {
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);$p=Product::create(['name'=>'Кабель']);
        $token=(string)\Illuminate\Support\Str::uuid();$draft=['product_id'=>$p->id,'facts'=>['name'=>'Кабель','brand'=>'','specifications'=>[]],'draft'=>'Черновик','mode'=>'ai','notice'=>'Проверить'];
        $state=['selection'=>[$p->id],'known_ids'=>[$p->id],'pending_description'=>['product_id'=>$p->id],'turns'=>[['user'=>'Напиши описание','answer'=>'Готово','messages'=>[],'cards'=>[['kind'=>'draft','draft'=>'Черновик','url'=>'/admin/products/'.$p->id.'/edit?description_draft='.$token]]]]];
        $this->withSession(['catalog_chat.'.$u->id=>$state,'catalog_chat_drafts.'.$u->id=>[$token=>$draft]]);
        $first=$this->getJson('/admin/assistant')->assertOk()->json('conversationId');
        $this->assertSame($state,CatalogConversation::findOrFail($first)->state);
        $this->postJson('/admin/assistant/conversations')->assertOk();session()->flush();
        $response=$this->getJson('/admin/assistant?conversation_id='.$first)->assertOk();
        $url=$response->json('turns.0.cards.0.url');$this->assertStringContainsString('conversation_id='.$first,$url);
        $this->get($url)->assertOk()->assertInertia(fn($page)=>$page->where('descriptionAssistantDraft.draft','Черновик'));
        $this->assertNull($p->fresh()->description);
    }
}
