<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
class CatalogQuoteTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {parent::setUp();config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);Http::preventStrayRequests();}
    private function conversation(User $user):CatalogConversation {
        return CatalogConversation::create(['user_id'=>$user->id,'title'=>'Source','state'=>[],'history'=>[['user'=>'Первый вопрос','answer'=>'Напиши описание товара. Цвет не подтверждён.','cards'=>[]]],'drafts'=>[]]);
    }
    public function test_verified_quote_and_card_are_user_context_and_persist():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);$c=$this->conversation($user);$p=Product::create(['name'=>'Клавиатура','photos'=>[]]);
        $quote=['text'=>'Напиши описание товара.','turn_index'=>0,'role'=>'assistant'];
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Это цитата для обсуждения.']]]])]);
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'Поясни этот фрагмент','quoted_context'=>$quote,'selected_product_ids'=>[$p->id]])->assertOk()->assertJsonPath('turns.1.quoted_context.conversation_id',$c->id)->assertJsonPath('turns.1.quoted_context.text',$quote['text'])->assertJsonPath('turns.1.attachments.0.id',$p->id);
        Http::assertSent(function($request) use($quote){$messages=$request['messages'];$last=end($messages);return $last['role']==='user'&&str_contains($last['content'],$quote['text'])&&!str_contains($messages[0]['content'],$quote['text']);});
        $this->assertNull($c->fresh()->state['pending_description']);
        $this->getJson('/admin/assistant?conversation_id='.$c->id)->assertOk()->assertJsonPath('turns.1.quoted_context.text',$quote['text']);
        $this->assertNull($p->fresh()->description);
    }
    public function test_forged_overlong_or_invalid_quote_never_calls_provider():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);$c=$this->conversation($user);Http::fake();
        foreach([
            ['text'=>'Not in source','turn_index'=>0,'role'=>'assistant'],
            ['text'=>str_repeat('a',1501),'turn_index'=>0,'role'=>'assistant'],
            ['text'=>'Первый вопрос','turn_index'=>999,'role'=>'user'],
            ['text'=>'Первый вопрос','turn_index'=>0,'role'=>'system'],
        ] as $quote) $this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'Объясни','quoted_context'=>$quote])->assertUnprocessable();
        Http::assertNothingSent();$this->assertCount(1,$c->fresh()->history);
    }
    public function test_quote_cannot_read_another_admins_conversation():void {
        $user=User::factory()->create(['is_admin'=>true]);$other=User::factory()->create(['is_admin'=>true]);$source=$this->conversation($other);$target=$this->conversation($user);$this->actingAs($user);Http::fake();
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$target->id,'message'=>'Объясни','quoted_context'=>['text'=>'Первый вопрос','conversation_id'=>$source->id,'turn_index'=>0,'role'=>'user']])->assertNotFound();
        Http::assertNothingSent();
    }
}
