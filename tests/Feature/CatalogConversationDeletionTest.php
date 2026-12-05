<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,Http};
use Tests\TestCase;
class CatalogConversationDeletionTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {
        parent::setUp();\Illuminate\Support\Facades\Storage::fake('local');$this->withoutVite();config(['inertia.ssr.enabled'=>false]);Http::preventStrayRequests();
    }
    private function conversation(User $user,string $title):CatalogConversation {
        return CatalogConversation::create(['user_id'=>$user->id,'title'=>$title,'state'=>[],'history'=>[],'drafts'=>[]]);
    }
    public function test_deleting_inactive_keeps_current_and_deleting_last_creates_empty_conversation():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $active=$this->conversation($user,'Активный');$other=$this->conversation($user,'Другой');
        $this->deleteJson('/admin/assistant/conversations/'.$other->id,['conversation_id'=>$active->id])->assertOk()->assertJsonPath('conversationId',$active->id)->assertJsonCount(1,'conversations');
        $this->assertDatabaseMissing('catalog_conversations',['id'=>$other->id]);
        $next=$this->deleteJson('/admin/assistant/conversations/'.$active->id,['conversation_id'=>$active->id])->assertOk()->assertJsonCount(0,'turns')->assertJsonCount(1,'conversations')->json('conversationId');
        $this->assertNotSame($active->id,$next);
        $this->getJson('/admin/assistant')->assertOk()->assertJsonPath('conversationId',$next);
        Http::assertNothingSent();
    }
    public function test_deleting_active_selects_remaining_owned_conversation():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $active=$this->conversation($user,'Активный');$remaining=$this->conversation($user,'Оставшийся');
        $this->deleteJson('/admin/assistant/conversations/'.$active->id,['conversation_id'=>$active->id])->assertOk()->assertJsonPath('conversationId',$remaining->id);
        $this->assertDatabaseMissing('catalog_conversations',['id'=>$active->id]);
    }
    public function test_foreign_delete_or_foreign_selection_cannot_delete_anything():void {
        $user=User::factory()->create(['is_admin'=>true]);$other=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $mine=$this->conversation($user,'Мой');$foreign=$this->conversation($other,'Чужой');
        $this->deleteJson('/admin/assistant/conversations/'.$foreign->id,['conversation_id'=>$mine->id])->assertNotFound();
        $this->deleteJson('/admin/assistant/conversations/'.$mine->id,['conversation_id'=>$foreign->id])->assertNotFound();
        $this->assertDatabaseCount('catalog_conversations',2);
    }
    public function test_in_flight_conversation_cannot_be_deleted():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);$c=$this->conversation($user,'Занят');
        $lock=Cache::lock('catalog-conversation-'.$c->id,100);$lock->get();
        try {$this->deleteJson('/admin/assistant/conversations/'.$c->id)->assertStatus(409);$this->assertDatabaseHas('catalog_conversations',['id'=>$c->id]);}
        finally {$lock->release();}
    }
    public function test_non_admin_cannot_delete_conversations():void {
        $owner=User::factory()->create(['is_admin'=>true]);$c=$this->conversation($owner,'Диалог');
        $this->actingAs(User::factory()->create(['is_admin'=>false]))->deleteJson('/admin/assistant/conversations/'.$c->id)->assertForbidden();
        $this->assertDatabaseHas('catalog_conversations',['id'=>$c->id]);
    }
    public function test_deleting_draft_conversation_preserves_saved_product_and_invalidates_draft():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $product=\App\Models\Product::create(['name'=>'Тестовый товар','description'=>'Сохранённое описание']);
        $c=$this->conversation($user,'Черновик');$token=(string)\Illuminate\Support\Str::uuid();
        $c->update(['drafts'=>[$token=>['product_id'=>$product->id,'draft'=>'Несохранённый черновик']]]);
        $this->deleteJson('/admin/assistant/conversations/'.$c->id)->assertOk();
        $this->assertSame('Сохранённое описание',$product->fresh()->description);
        $this->get('/admin/products/'.$product->id.'/edit?conversation_id='.$c->id.'&description_draft='.$token)->assertNotFound();
    }

    public function test_removed_import_session_does_not_prevent_conversation_deletion():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $c=$this->conversation($user,'Сессия прайса');$id=(string)\Illuminate\Support\Str::uuid();
        $this->postJson('/admin/assistant/conversations/'.$c->id.'/imports/reserve',['import_id'=>$id,'name'=>'fixture.xlsx'])->assertCreated();
        $this->deleteJson('/admin/assistant/conversations/'.$c->id.'/imports/'.$id)->assertOk()->assertJsonPath('status','deleted');
        $this->assertDatabaseHas('catalog_import_sessions',['conversation_id'=>$c->id]);
        $response=$this->deleteJson('/admin/assistant/conversations/'.$c->id,['conversation_id'=>$c->id])->assertOk();
        $this->assertNotSame($c->id,$response->json('conversationId'));
        $this->assertDatabaseMissing('catalog_conversations',['id'=>$c->id]);
        $this->getJson('/admin/assistant/conversations')->assertOk()->assertJsonMissing(['id'=>$c->id]);
    }
    public function test_archived_applied_price_survives_chat_deletion_and_can_be_opened_again():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $c=$this->conversation($user,'История импорта');$id=(string)\Illuminate\Support\Str::uuid();
        $this->postJson('/admin/assistant/conversations/'.$c->id.'/imports/reserve',['import_id'=>$id,'name'=>'fixture.xlsx'])->assertCreated();
        $upload=\App\Models\CatalogPriceUpload::findOrFail($id);$upload->update(['status'=>'completed']);
        \Illuminate\Support\Facades\Storage::disk('local')->put($upload->directory().'/source.xlsx','fixture');
        $this->deleteJson('/admin/assistant/conversations/'.$c->id.'/imports/'.$id)->assertOk()->assertJsonPath('status','archived');
        $this->deleteJson('/admin/assistant/conversations/'.$c->id)->assertOk();
        $this->assertDatabaseMissing('catalog_conversations',['id'=>$c->id]);
        $this->assertDatabaseHas('catalog_price_uploads',['id'=>$id,'conversation_id'=>null,'status'=>'completed']);
        $this->assertNotNull($upload->fresh()->archived_at);
        $this->get('/admin/catalog-prices/'.$id)->assertOk()->assertInertia(fn($page)=>$page->component('Admin/PreservedCatalogPrice')->where('upload.id',$id));
        $this->get('/admin/catalog-prices')->assertOk()->assertInertia(fn($page)=>$page->has('history',1));
        $this->get('/admin/catalog-prices/'.$id.'/source')->assertDownload('fixture.xlsx');
        $this->post('/admin/catalog-prices/'.$id.'/reopen')->assertRedirect();$next=$upload->fresh()->conversation_id;
        $this->assertNotSame($c->id,$next);$this->assertSame([],CatalogConversation::findOrFail($next)->history);
        $this->post('/admin/catalog-prices/'.$id.'/reopen')->assertRedirect();$this->assertSame($next,$upload->fresh()->conversation_id);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->get('/admin/catalog-prices/'.$id.'/source')->assertNotFound();$this->post('/admin/catalog-prices/'.$id.'/reopen')->assertNotFound();
    }
    public function test_unapplied_files_and_preview_are_deleted_with_chat_but_products_are_untouched():void {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $product=\App\Models\Product::create(['name'=>'Сохранённый черновик товара','description'=>'Сохранённое описание','specifications'=>[['name'=>'Материал','value'=>'Сталь']],'price'=>123,'stock_free'=>'8','stock_transit'=>'2','is_active'=>false]);
        $before=$product->fresh()->getAttributes();
        foreach(['uploading','uploaded','ready','mapping','failed','cancelled','queued'] as $status){
            $c=$this->conversation($user,'Прайс '.$status);$id=(string)\Illuminate\Support\Str::uuid();
            $this->postJson('/admin/assistant/conversations/'.$c->id.'/imports/reserve',['import_id'=>$id,'name'=>'fixture.xlsx'])->assertCreated();
            $upload=\App\Models\CatalogPriceUpload::findOrFail($id);$upload->update(['status'=>$status]);$dir=$upload->directory();
            foreach(['source.xlsx','staged-products.json','report.json'] as $name)\Illuminate\Support\Facades\Storage::disk('local')->put($dir.'/'.$name,'fixture');
            $this->deleteJson('/admin/assistant/conversations/'.$c->id)->assertOk();
            $this->assertDatabaseMissing('catalog_conversations',['id'=>$c->id]);$this->assertDatabaseMissing('catalog_price_uploads',['id'=>$id]);$this->assertDatabaseMissing('catalog_import_sessions',['conversation_id'=>$c->id]);
            \Illuminate\Support\Facades\Storage::disk('local')->assertDirectoryEmpty($dir);
            $this->deleteJson('/admin/assistant/conversations/'.$c->id)->assertNotFound();
            $this->assertSame($before,$product->fresh()->getAttributes());
        }
    }
    public function test_deletion_waits_for_parser_and_rechecks_application_result():void {
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        foreach(['preparing','applying'] as $status){
            $c=$this->conversation($user,'Обработка');$id=(string)\Illuminate\Support\Str::uuid();
            $this->postJson('/admin/assistant/conversations/'.$c->id.'/imports/reserve',['import_id'=>$id,'name'=>'fixture.xlsx'])->assertCreated();
            $upload=\App\Models\CatalogPriceUpload::findOrFail($id);$upload->update(['status'=>$status]);
            $this->deleteJson('/admin/assistant/conversations/'.$c->id)->assertStatus(202)->assertJsonPath('pending',true);
            $this->assertDatabaseHas('catalog_conversations',['id'=>$c->id]);
            $upload->refresh();$this->assertSame($status==='preparing'?'cancel_requested':'applying',$upload->status);
            // The worker acknowledges cancellation, or commits a real application before the retry.
            if($status==='preparing'){$upload->update(['status'=>'cancelled']);app(\App\Admin\CatalogImportOperations::class)->remove($upload);}
            else $upload->update(['status'=>'completed']);
            $this->deleteJson('/admin/assistant/conversations/'.$c->id)->assertOk();
            if($status==='applying')$this->assertDatabaseHas('catalog_price_uploads',['id'=>$id,'conversation_id'=>null,'status'=>'completed']);
            else $this->assertDatabaseMissing('catalog_price_uploads',['id'=>$id]);
        }
    }
}
