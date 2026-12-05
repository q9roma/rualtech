<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogConversationListingTest extends TestCase
{
    use RefreshDatabase;
    public function test_product_preview_reads_catalog_without_mutating_it():void
    {
        Http::preventStrayRequests();
        $product=\App\Models\Product::create(['name'=>'Тестовый товар','sku'=>'PREVIEW-1','description'=>'Сохранённое описание','specifications'=>[['name'=>'Цвет','value'=>'Белый']]]);
        $this->actingAs(User::factory()->create(['is_admin'=>true]))->getJson('/admin/assistant/products/'.$product->id.'/preview')->assertOk()->assertJsonPath('product.id',$product->id)->assertJsonPath('product.sku','PREVIEW-1')->assertJsonPath('description','Сохранённое описание')->assertJsonPath('specifications.0.value','Белый')->assertJsonPath('form.record.sku','PREVIEW-1')->assertJsonPath('form.readOnly',true)->assertJsonPath('form.productHistory.product.id',$product->id);
        $this->assertSame('Сохранённое описание',$product->fresh()->description);
        $this->actingAs(User::factory()->create(['is_admin'=>false]))->getJson('/admin/assistant/products/'.$product->id.'/preview')->assertForbidden();
        Http::assertNothingSent();
    }
    public function test_message_updates_do_not_reorder_conversations_and_draft_edits_do_not_mark_new_messages():void
    {
        Http::preventStrayRequests();
        $this->freezeTime();
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $old=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Первый','history'=>[['user'=>'Вопрос','answer'=>'Ответ','cards'=>[]]],'state'=>[],'drafts'=>[]]);
        $this->travel(1)->seconds();
        $new=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Второй','history'=>[],'state'=>[],'drafts'=>[]]);
        $before=$this->getJson('/admin/assistant/conversations')->assertOk()->json('conversations');
        $this->assertSame([$new->id,$old->id],array_column($before,'id'));
        $this->travel(2)->seconds();
        $old->update(['history'=>[['user'=>'Вопрос','answer'=>'Ответ','cards'=>[]],['user'=>'Ещё','answer'=>'Новый ответ','cards'=>[]]]]);
        $after=$this->getJson('/admin/assistant/conversations')->assertOk()->json('conversations');
        $this->assertSame(array_column($before,'id'),array_column($after,'id'));
        $this->assertNotSame($before[1]['message_version'],$after[1]['message_version']);
        $history=$old->history;$history[1]['cards']=[['kind'=>'draft','draft'=>'Ручная правка']];$old->update(['history'=>$history]);
        $this->getJson('/admin/assistant/conversations')->assertJsonPath('conversations.1.message_version',$after[1]['message_version']);
        $this->actingAs(User::factory()->create(['is_admin'=>true]))->getJson('/admin/assistant/conversations')->assertJsonCount(0,'conversations');
        Http::assertNothingSent();
    }
}
