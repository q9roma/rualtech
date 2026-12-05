<?php
namespace Tests\Feature;

use App\Models\{CatalogConversation, Product, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Http};
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogChatDraftEditingTest extends TestCase
{
    use RefreshDatabase;

    public function test_saves_only_owned_draft_and_history_without_changing_product(): void
    {
        Http::preventStrayRequests();
        $user=User::factory()->create(['is_admin'=>true]);
        $product=Product::create(['name'=>'Товар','description'=>'Описание товара']);
        $token=(string)Str::uuid();
        $turns=[['user'=>'Подготовь описание','answer'=>'Готово','cards'=>[['kind'=>'draft','product'=>['id'=>$product->id],'draft'=>'Исходный','url'=>'/admin/products/'.$product->id.'/edit?description_draft='.$token]]]];
        $conversation=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Тест','state'=>['turns'=>$turns],'history'=>$turns,'drafts'=>[$token=>['product_id'=>$product->id,'draft'=>'Исходный']]]);
        $url='/admin/assistant/conversations/'.$conversation->id.'/drafts/'.$token;
        $body=['product_id'=>$product->id,'original'=>'Исходный','draft'=>'Изменённый'];
        $this->actingAs(User::factory()->create(['is_admin'=>true]))->patchJson($url,$body)->assertNotFound();
        $this->actingAs($user)->patchJson($url,[...$body,'product_id'=>$product->id+1])->assertNotFound();
        $lock=Cache::lock('catalog-conversation-'.$conversation->id,100);$lock->get();
        try {$this->patchJson($url,$body)->assertStatus(409);} finally {$lock->release();}
        $this->patchJson($url,$body)->assertOk()->assertJsonPath('draft','Изменённый');
        $conversation->refresh();
        $this->assertSame('Изменённый',$conversation->drafts[$token]['draft']);
        $this->assertSame('Изменённый',$conversation->history[0]['cards'][0]['draft']);
        $this->assertSame('Изменённый',$conversation->state['turns'][0]['cards'][0]['draft']);
        $this->assertSame('Описание товара',$product->fresh()->description);
        $this->patchJson($url,$body)->assertStatus(409);
        $this->patchJson($url,[...$body,'draft'=>''])->assertUnprocessable();
        $version=$this->getJson($url)->assertOk()->json('product_version');
        $product->update(['description'=>'Изменено другим редактором']);
        $apply=['product_id'=>$product->id,'original'=>'Изменённый','draft'=>'Применённый текст','product_version'=>$version];
        $this->postJson($url.'/apply',$apply)->assertStatus(409);
        $this->assertSame('Изменено другим редактором',$product->fresh()->description);
        $apply['product_version']=$this->getJson($url)->assertOk()->json('product_version');
        $this->actingAs(User::factory()->create(['is_admin'=>false]))->postJson($url.'/apply',$apply)->assertForbidden();
        $this->actingAs($user)->postJson($url.'/apply',$apply)->assertOk()->assertJsonPath('applied',true);
        $this->assertSame('Применённый текст',$product->fresh()->description);
        $this->assertSame('Применённый текст',$conversation->fresh()->history[0]['cards'][0]['draft']);
        Http::assertNothingSent();
    }
}
