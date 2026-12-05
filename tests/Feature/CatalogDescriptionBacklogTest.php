<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogDescriptionBacklog, CatalogExecution};
use App\Jobs\RunCatalogChat;
use App\Models\{CatalogConversation, CatalogDescriptionBacklogItem, Product, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http, Queue};
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogDescriptionBacklogTest extends TestCase {
    use RefreshDatabase;
    private User $user;
    private CatalogConversation $chat;
    protected function setUp(): void {
        parent::setUp(); $this->withoutVite(); config(['inertia.ssr.enabled'=>false]);
        Http::preventStrayRequests(); Queue::fake();
        $this->user=User::factory()->create(['is_admin'=>true]);$this->actingAs($this->user);
        $this->chat=CatalogConversation::create(['user_id'=>$this->user->id,'title'=>'Новый диалог','state'=>[],'history'=>[],'drafts'=>[]]);
    }
    private function url(): string { return '/admin/assistant/conversations/'.$this->chat->id.'/description-backlog'; }
    private function open(): void { $this->postJson($this->url())->assertOk();$this->chat->refresh(); }

    public function test_open_is_persistent_idempotent_and_has_visible_type_without_api_calls(): void {
        $this->open();$this->open();
        $this->assertSame('description_backlog',$this->chat->type);
        $this->assertCount(1,$this->chat->history);
        $this->getJson('/admin/assistant?read_only=1&conversation_id='.$this->chat->id)->assertOk()->assertJsonPath('conversations.0.type','description_backlog');
        $this->assertDatabaseCount('catalog_conversations',1);
        Http::assertNothingSent();Queue::assertNothingPushed();
    }
    public function test_natural_language_opens_mode_without_model_request(): void {
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$this->chat->id,'message'=>'Хочу потоковое описание товаров'])->assertOk();
        $this->assertSame('description_backlog',$this->chat->fresh()->type);Http::assertNothingSent();
    }
    public function test_categories_use_supplier_text_and_ready_drafts_not_only_own_field(): void {
        $this->open();
        $empty=Product::create(['name'=>'Empty','description'=>'<p> </p>']);
        $supplier=Product::create(['name'=>'Supplier']);
        $own=Product::create(['name'=>'Own','description'=>'Описание в карточке']);
        $draftProduct=Product::create(['name'=>'Prepared']);
        DB::table('catalog_source_products')->insert(['product_id'=>$supplier->id,'source'=>'supplier-price-32','identity_hash'=>hash('sha256','supplier-fixture'),'supplier_data'=>json_encode(['Описание'=>'Исходное описание поставщика'],JSON_UNESCAPED_UNICODE),'created_at'=>now(),'updated_at'=>now()]);
        $token=(string)Str::uuid();$this->chat->update(['drafts'=>[$token=>['product_id'=>$draftProduct->id,'draft'=>'Готовый черновик']]]);
        CatalogDescriptionBacklogItem::create(['conversation_id'=>$this->chat->id,'product_id'=>$draftProduct->id,'status'=>'ready','draft_token'=>$token]);
        $this->getJson($this->url().'?filter=missing')->assertOk()->assertJsonCount(1,'items')->assertJsonPath('items.0.id',$empty->id);
        $this->getJson($this->url().'?filter=supplier')->assertOk()->assertJsonCount(1,'items')->assertJsonPath('items.0.existing_description','Исходное описание поставщика');
        $this->chat->update(['history'=>[['user'=>'Покажи товар','answer'=>'Товар','cards'=>[['kind'=>'product','product'=>['id'=>$supplier->id]]]]]]);
        $this->getJson('/admin/assistant?read_only=1&conversation_id='.$this->chat->id)->assertOk()
            ->assertJsonPath('turns.0.cards.0.product.description_origin','supplier')
            ->assertJsonPath('turns.0.cards.0.product.existing_description','Исходное описание поставщика');
        $this->getJson($this->url().'?filter=ready')->assertOk()->assertJsonCount(2,'items')->assertJsonPath('items.1.draft_token',$token);
        $this->assertNull($draftProduct->fresh()->description);Http::assertNothingSent();
    }
    public function test_pagination_is_bounded_and_search_is_server_side(): void {
        $this->open();for($i=0;$i<25;$i++)Product::create(['name'=>'Fixture '.$i]);
        $first=$this->getJson($this->url())->assertOk()->assertJsonCount(20,'items')->assertJsonPath('has_more',true)->json();
        $this->getJson($this->url().'?cursor='.$first['cursor'])->assertOk()->assertJsonCount(5,'items')->assertJsonPath('has_more',false);
        $this->getJson($this->url().'?search=Fixture%2024')->assertOk()->assertJsonCount(1,'items');
    }
    public function test_clicks_queue_individual_products_without_duplicate_jobs_and_completion_advances(): void {
        $this->open();$a=Product::create(['name'=>'A']);$b=Product::create(['name'=>'B']);
        $this->postJson($this->url().'/'.$a->id)->assertAccepted();
        $this->postJson($this->url().'/'.$a->id)->assertAccepted();
        $this->postJson($this->url().'/'.$b->id)->assertAccepted();
        Queue::assertPushed(RunCatalogChat::class,1);$this->assertDatabaseCount('catalog_description_backlog_items',2);
        $item=CatalogDescriptionBacklogItem::where('product_id',$a->id)->firstOrFail();
        $token=(string)Str::uuid();
        CatalogExecution::start($item->execution_id,$this->chat,'test');
        $this->chat->update(['drafts'=>[$token=>['product_id'=>$a->id,'draft'=>'Черновик A']], 'history'=>[['execution_id'=>$item->execution_id,'cards'=>[['kind'=>'draft','product'=>['id'=>$a->id],'url'=>'/admin/products/'.$a->id.'/edit?description_draft='.$token]]]]]);
        CatalogExecution::finish($item->execution_id,'completed');
        app(CatalogDescriptionBacklog::class)->afterExecution($this->chat->id,$item->execution_id);
        $this->assertSame('ready',$item->fresh()->status);$this->assertSame($token,$item->fresh()->draft_token);
        Queue::assertPushed(RunCatalogChat::class,2);
        $this->postJson($this->url().'/'.$a->id)->assertAccepted();Queue::assertPushed(RunCatalogChat::class,2);
        $this->assertNull($a->fresh()->description);$this->assertNull($b->fresh()->description);Http::assertNothingSent();
    }
    public function test_failed_job_can_be_retried_and_foreign_chat_cannot_be_used(): void {
        $this->open();$product=Product::create(['name'=>'A']);
        $this->postJson($this->url().'/'.$product->id)->assertAccepted();
        $item=CatalogDescriptionBacklogItem::first();$old=$item->execution_id;
        CatalogExecution::finish($old,'failed');app(CatalogDescriptionBacklog::class)->afterExecution($this->chat->id,$old);
        $this->assertSame('failed',$item->fresh()->status);
        $this->postJson($this->url().'/'.$product->id)->assertAccepted();$this->assertNotSame($old,$item->fresh()->execution_id);Queue::assertPushed(RunCatalogChat::class,2);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->getJson($this->url())->assertNotFound();$this->postJson($this->url())->assertNotFound();$this->postJson($this->url().'/'.$product->id)->assertNotFound();
    }
    public function test_backlog_is_isolated_between_chats_and_deleted_with_owner(): void {
        $this->open();$product=Product::create(['name'=>'A']);
        CatalogDescriptionBacklogItem::create(['conversation_id'=>$this->chat->id,'product_id'=>$product->id,'status'=>'failed']);
        $other=CatalogConversation::create(['user_id'=>$this->user->id,'title'=>'Other','type'=>'description_backlog','state'=>[],'history'=>[],'drafts'=>[]]);
        $this->getJson('/admin/assistant/conversations/'.$other->id.'/description-backlog?filter=processing')->assertOk()->assertJsonCount(0,'items')->assertJsonPath('queue.failed',0);
        $this->chat->delete();$this->assertDatabaseCount('catalog_description_backlog_items',0);
    }
    public function test_real_queue_handler_persists_draft_and_automatically_dispatches_next_product(): void {
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','catalog-research.yandex_key'=>'']);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Монитор Samsung с матрицей IPS.']]]])]);
        $this->open();
        $a=Product::create(['name'=>'Test monitor','brand'=>'Samsung','specifications'=>[['name'=>'Panel','value'=>'IPS']]]);
        $b=Product::create(['name'=>'Second monitor','brand'=>'Samsung','specifications'=>[['name'=>'Panel','value'=>'IPS']]]);
        $this->postJson($this->url().'/'.$a->id)->assertAccepted();$this->postJson($this->url().'/'.$b->id)->assertAccepted();
        $job=Queue::pushed(RunCatalogChat::class)->first();$job->handle();
        $item=CatalogDescriptionBacklogItem::where('product_id',$a->id)->firstOrFail();
        $this->assertSame('ready',$item->status, json_encode($this->chat->fresh()->history,JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($this->chat->fresh()->drafts[$item->draft_token]['draft']);
        Queue::assertPushed(RunCatalogChat::class,2);
        Queue::pushed(RunCatalogChat::class)->last()->handle();
        $second=CatalogDescriptionBacklogItem::where('product_id',$b->id)->firstOrFail();
        $this->assertSame('ready',$second->status);
        $this->assertSame($b->id,(int)$this->chat->fresh()->drafts[$second->draft_token]['product_id']);
        $this->assertCount(2,$this->chat->fresh()->drafts);
        $this->assertNull($a->fresh()->description);$this->assertNull($b->fresh()->description);
    }
    public function test_reconnect_recovers_completed_record_without_another_generation(): void {
        $this->open();$product=Product::create(['name'=>'A']);
        $this->postJson($this->url().'/'.$product->id)->assertAccepted();
        $item=CatalogDescriptionBacklogItem::first();$token=(string)Str::uuid();
        CatalogExecution::start($item->execution_id,$this->chat,'test');
        $this->chat->update(['drafts'=>[$token=>['product_id'=>$product->id,'draft'=>'Сохранённый текст']], 'history'=>[['execution_id'=>$item->execution_id,'cards'=>[['kind'=>'draft','product'=>['id'=>$product->id],'url'=>'?description_draft='.$token]]]]]);
        CatalogExecution::finish($item->execution_id,'completed');
        $this->postJson($this->url().'/resume')->assertOk();
        $this->postJson($this->url().'/resume')->assertOk();
        $this->assertSame('ready',$item->fresh()->status);Queue::assertPushed(RunCatalogChat::class,1);Http::assertNothingSent();
    }
    public function test_duplicate_delivery_does_not_fail_a_running_item(): void {
        $this->open();$product=Product::create(['name'=>'A']);
        $this->postJson($this->url().'/'.$product->id)->assertAccepted();$item=CatalogDescriptionBacklogItem::first();
        CatalogExecution::start($item->execution_id,$this->chat,'test');
        app(CatalogDescriptionBacklog::class)->afterExecution($this->chat->id,$item->execution_id);
        $this->assertSame('queued',$item->fresh()->status);
        $this->getJson($this->url().'?filter=processing')->assertOk()->assertJsonPath('items.0.status','running');Queue::assertPushed(RunCatalogChat::class,1);
    }
}
