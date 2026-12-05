<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
class CatalogPaginationTest extends TestCase {
    use RefreshDatabase;
    public function test_five_at_a_time_until_end_without_repeats_or_additional_model_calls():void {
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
        Product::create(['id'=>1000,'name'=>'Unrelated product']); // IDs must not accidentally equal cursor offsets.
        for($i=0;$i<12;$i++)Product::create(['name'=>'Клавиатура '.$i,'photos'=>[]]);
        Product::create(['name'=>'Мышь']);
        $call=['id'=>'call_1','type'=>'function','function'=>['name'=>'search_products','arguments'=>'{"query":"Клавиатура","limit":5}']];
        Http::preventStrayRequests();Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push(['choices'=>[['finish_reason'=>'tool_calls','message'=>['content'=>null,'tool_calls'=>[$call]]]]])->push(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Найдено']]]])]);
        $first=$this->postJson('/admin/assistant/messages',['message'=>'Покажи клавиатуры'])->assertOk()->assertJsonCount(5,'turns.0.cards.0.products');
        $id=$first->json('conversationId');$next=$first->json('turns.0.cards.0.pagination.next_url');$ids=array_column($first->json('turns.0.cards.0.products'),'id');
        Product::create(['name'=>'Клавиатура новая']); // Outside the initial high-water mark.
        $second=$this->getJson($next)->assertOk()->assertJsonCount(5,'products')->assertJsonCount(10,'turns.0.cards.0.products');
        $retry=$this->getJson($next)->assertOk()->assertJsonCount(5,'products')->assertJsonCount(10,'turns.0.cards.0.products');
        $this->assertSame($second->json('products'),$retry->json('products'));
        $ids=[...$ids,...array_column($second->json('products'),'id')];
        $last=$this->getJson($second->json('pagination.next_url'))->assertOk()->assertJsonCount(2,'products')->assertJsonPath('pagination.next_url',null);
        $ids=[...$ids,...array_column($last->json('products'),'id')];$this->assertCount(12,array_unique($ids));
        $this->getJson('/admin/assistant?conversation_id='.$id)->assertOk()->assertJsonCount(12,'turns.0.cards.0.products')->assertJsonPath('turns.0.cards.0.pagination.next_url',null);
        Http::assertSentCount(2);
        $other=User::factory()->create(['is_admin'=>true]);$this->actingAs($other)->getJson($next)->assertNotFound();
    }
    public function test_explicit_number_reads_actual_product_without_model_but_bare_sku_does_not():void {
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);$p=Product::create(['name'=>'Real keyboard','sku'=>'12345','photos'=>[]]);
        config(['ai.description_provider'=>'demo','ai.reg.api_key'=>'']);Http::preventStrayRequests();Http::fake();
        $this->postJson('/admin/assistant/messages',['message'=>'Найди товар №'.$p->id.'. Покажи его карточку.'])->assertOk()->assertJsonPath('turns.0.cards.0.product.id',$p->id);
        $this->postJson('/admin/assistant/messages',['message'=>'Найди 12345'])->assertStatus(503);Http::assertNothingSent();
        $this->assertNull($p->fresh()->description);
    }
}
