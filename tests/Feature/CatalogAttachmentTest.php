<?php
namespace Tests\Feature;
use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Gate};
use Tests\TestCase;
class CatalogAttachmentTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {parent::setUp();config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);Http::preventStrayRequests();}
    public function test_one_attachment_uses_actual_database_facts_and_persists_with_turn():void {
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);$p=Product::create(['name'=>'Actual keyboard','brand'=>'Brand','photos'=>[],'specifications'=>[['name'=>'Color','value'=>'Black']]]);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Read actual facts']]]])]);
        $r=$this->postJson('/admin/assistant/messages',['message'=>'Что известно о товаре?','selected_product_ids'=>[$p->id],'name'=>'FORGED NAME','specifications'=>[['name'=>'Color','value'=>'FORGED COLOR']]])->assertOk()->assertJsonPath('turns.0.attachments.0.name','Actual keyboard')->assertJsonPath('turns.0.attachments.0.images',[])->assertJsonPath('turns.0.attachments.0.image',null);
        Http::assertSent(function($request){$messages=json_encode($request['messages']);return str_contains($messages,'Actual keyboard')&&str_contains($messages,'Black')&&!str_contains($messages,'FORGED')&&!str_contains($messages,'imagePreviews');});
        $this->getJson('/admin/assistant?conversation_id='.$r->json('conversationId'))->assertOk()->assertJsonPath('turns.0.attachments.0.id',$p->id);
        $this->assertNull($p->fresh()->description);
    }
    public function test_multiple_missing_and_forbidden_products_never_call_provider():void {
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);$p=Product::create(['name'=>'A']);$second=Product::create(['name'=>'B']);Http::fake();
        $this->postJson('/admin/assistant/messages',['message'=>'Опиши','selected_product_ids'=>[$p->id,$second->id]])->assertUnprocessable();
        $this->postJson('/admin/assistant/messages',['message'=>'Опиши','selected_product_ids'=>[999999]])->assertNotFound();
        Gate::before(fn($user,$ability)=>$ability==='view'?false:null);
        $this->postJson('/admin/assistant/messages',['message'=>'Опиши','selected_product_ids'=>[$p->id]])->assertForbidden();
        Http::assertNothingSent();
    }
}
