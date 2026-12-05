<?php
namespace Tests\Feature;

use App\Admin\{CatalogImportPhotoOverview,CatalogRelease};
use App\Models\{CatalogPriceUpload,Product,ProductCategory,User};
use App\Support\CatalogPhotoQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogPhotoSessionIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Storage::fake('local');
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        \App\Support\CatalogTaxonomy::seed();
        $category=ProductCategory::whereNotNull('parent_id')->firstOrFail();
        $product=Product::create(['name'=>'Monitor','brand'=>'LG','sku'=>'SESSION-1','price'=>100,'is_active'=>false,'catalog_category_id'=>$category->id]);
        DB::table('catalog_source_products')->insert(['source'=>'fixture','identity_hash'=>hash('sha256','product'),'product_id'=>$product->id,'supplier_data'=>'{}']);
        $uploads=[];
        foreach(['A','B'] as $name){
            $hash=hash('sha256',$name);
            $batch=DB::table('catalog_import_batches')->insertGetId(['source'=>'fixture','file_hash'=>$hash,'rules_version'=>'test','status'=>'completed']);
            DB::table('catalog_import_rows')->insert(['batch_id'=>$batch,'source_row'=>1,'decision'=>'include','operation'=>'created_drafts','product_id'=>$product->id,'payload'=>'{}']);
            $uploads[]=CatalogPriceUpload::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'name'=>$name.'.xlsx','mode'=>'partial','status'=>'completed','source_profile'=>'fixture','file_hash'=>$hash,'summary'=>['batch_id'=>$batch]]);
        }
        return [$product,...$uploads];
    }

    private function overview(Product $product, CatalogPriceUpload $upload): array
    {
        return app(CatalogImportPhotoOverview::class)->data(Request::create('/','GET',['category_id'=>$product->catalog_category_id]),[$product->id],$upload->id);
    }

    public function test_two_imports_have_independent_idempotent_tasks_and_counters(): void
    {
        [$p,$a,$b]=$this->fixture();$queue=app(CatalogPhotoQueue::class);
        $queue->plan($a);$queue->plan($b);$queue->plan($a);$queue->plan($b);
        $this->assertDatabaseCount('catalog_photo_tasks',2);
        $ta=DB::table('catalog_photo_tasks')->where('upload_id',$a->id)->first();
        $tb=DB::table('catalog_photo_tasks')->where('upload_id',$b->id)->first();
        $this->assertNotSame($ta->id,$tb->id);
        DB::table('catalog_photo_tasks')->where('id',$ta->id)->update(['status'=>'review']);
        $this->assertSame(1,$this->overview($p,$a)['counts']['review']);
        $this->assertSame(['queued'=>1],$this->overview($p,$b)['counts']);
        $p->update(['sku'=>'SESSION-2']);$queue->plan($b);
        $this->assertDatabaseHas('catalog_photo_tasks',['id'=>$ta->id,'status'=>'review']);
        $this->assertDatabaseHas('catalog_photo_tasks',['id'=>$tb->id,'status'=>'superseded']);
    }

    public function test_attachment_counts_only_its_origin_and_refresh_preserves_gallery(): void
    {
        [$p,$a,$b]=$this->fixture();$queue=app(CatalogPhotoQueue::class);$queue->plan($a);
        $task=DB::table('catalog_photo_tasks')->first();
        $image=['file'=>str_repeat('a',64).'.jpg','flags'=>[]];Storage::disk('local')->put('catalog-media-queue/media/'.$image['file'],'fixture');
        DB::table('catalog_photo_tasks')->where('id',$task->id)->update(['status'=>'ready','result'=>json_encode(['images'=>[$image],'manual_review'=>['decision'=>'accept']])]);
        $this->assertTrue(app(\App\Support\CatalogPhotoAssignment::class)->assign($task->id));
        $before=DB::table('catalog_approved_media')->first();
        $queue->plan($b);$queue->plan($a);$queue->plan($b);
        $this->assertSame(1,$this->overview($p,$a)['assigned']);
        $read=$this->overview($p,$b);$this->assertSame(0,$read['assigned']);
        $this->assertTrue($read['tasks']['data'][0]['hasExistingPhotos']);
        $this->assertCount(1,$read['tasks']['data'][0]['existingImages']);
        $this->assertEquals($read,$this->overview($p,$b));
        $this->assertEquals($before,DB::table('catalog_approved_media')->first());
        $this->assertSame(1,DB::table('catalog_product_events')->where('kind','photos_assigned')->count());
        $this->assertFalse($p->fresh()->is_active);
    }

    public function test_foreign_review_and_ready_do_not_affect_publication(): void
    {
        [$p,$a,$b]=$this->fixture();app(CatalogPhotoQueue::class)->plan($a);
        $task=DB::table('catalog_photo_tasks')->first();
        DB::table('catalog_photo_tasks')->where('id',$task->id)->update(['status'=>'review']);
        $release=app(CatalogRelease::class);
        $this->assertCount(1,$release->preview($a)['blocked']);
        $preview=$release->preview($b);$this->assertCount(0,$preview['blocked']);$this->assertCount(1,$preview['publish']);
        $image=['file'=>str_repeat('b',64).'.jpg','flags'=>[]];Storage::disk('local')->put('catalog-media-queue/media/'.$image['file'],'fixture');
        DB::table('catalog_photo_tasks')->where('id',$task->id)->update(['status'=>'ready','result'=>json_encode(['images'=>[$image]])]);
        $this->assertCount(1,$release->preview($a)['photos']);
        $this->assertCount(0,$release->preview($b)['photos']);
        $this->assertSame(1,$release->execute($b,'publish',$preview['token'],auth()->id()));
        $this->assertTrue($p->fresh()->is_active);
        $this->assertSame(0,$release->execute($b,'publish',$release->preview($b)['token'],auth()->id()));
        $this->assertDatabaseCount('catalog_approved_media',0);
    }

    public function test_web_provenance_is_explicit_and_legacy_is_not_inferred(): void
    {
        [$p,$a,$b]=$this->fixture();
        foreach([['web_import_id'=>$a->id],['web_conversation_id'=>'legacy']] as $i=>$payload){
            DB::table('catalog_photo_tasks')->insert(['product_id'=>$p->id,'identity_hash'=>hash('sha256','web'.$i),'upload_id'=>'web:'.$i,'payload'=>json_encode($payload),'status'=>'review']);
        }
        $this->assertSame(['review'=>1],$this->overview($p,$a)['counts']);
        $this->assertSame(['not_started'=>1],$this->overview($p,$b)['counts']);
        $this->assertCount(0,$this->overview($p,$b)['tasks']['data'][0]['images']);
    }

    public function test_web_entry_validates_import_and_persists_provenance_without_network(): void
    {
        [$p,$a,$b]=$this->fixture();
        \Illuminate\Support\Facades\Http::preventStrayRequests();\Illuminate\Support\Facades\Queue::fake();
        \Tests\Support\CatalogYandexFixtures::configure();$this->withoutVite();
        $c=\App\Models\CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Session','state'=>['known_ids'=>[$p->id]],'history'=>[],'drafts'=>[]]);
        $a->update(['conversation_id'=>$c->id]);
        $url='/admin/assistant/conversations/'.$c->id.'/web-photos';
        $this->postJson($url,['product_ids'=>[$p->id],'import_id'=>$b->id])->assertNotFound();
        $card=$this->postJson($url,['product_ids'=>[$p->id],'import_id'=>$a->id])->assertOk()->json('card');
        foreach(range(1,2) as $repeat)$this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>[$p->id]])->assertStatus(202);
        $this->assertDatabaseCount('catalog_photo_tasks',1);
        $task=DB::table('catalog_photo_tasks')->first();
        $this->assertSame($a->id,json_decode($task->payload,true)['web_import_id']);
        $this->assertSame(['queued'=>1],$this->overview($p,$a)['counts']);
        $this->assertSame(['not_started'=>1],$this->overview($p,$b)['counts']);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\FindCatalogWebPhoto::class,1);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_legacy_identity_is_reused_only_by_its_recorded_import(): void
    {
        [$p,$a,$b]=$this->fixture();$queue=app(CatalogPhotoQueue::class);$queue->plan($a);
        $task=DB::table('catalog_photo_tasks')->first();
        // Recreate the original writer's field order: MySQL JSON reorders object keys on read.
        $stored=json_decode($task->payload,true);
        $payload=array_replace(array_fill_keys(['id','brand','sku','name','ean','ean_conflict'],null),$stored);
        $hash=hash('sha256',json_encode([$payload,[]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        DB::table('catalog_photo_tasks')->where('id',$task->id)->update(['identity_hash'=>$hash]);
        $queue->plan($a);$queue->plan($b);$queue->plan($a);
        $this->assertDatabaseCount('catalog_photo_tasks',2);
        $this->assertDatabaseHas('catalog_photo_tasks',['id'=>$task->id,'identity_hash'=>$hash,'upload_id'=>$a->id,'status'=>'queued']);
    }
}
