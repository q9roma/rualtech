<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,Product,User};
use App\Admin\Ai\{CatalogWebPhotos,CatalogWebPhotoSearch,CatalogChatTools};
use App\Jobs\FindCatalogWebPhoto;
use App\Support\{CatalogWebImage,CatalogPhotoQueue};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Queue,Storage,Http,Cache};
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;
class CatalogWebPhotosTest extends TestCase {
    use RefreshDatabase;
    private function fixture(int $count=1):array {
        Storage::fake('local');Queue::fake();Http::preventStrayRequests();Cache::flush();$this->withoutVite();
        Yandex::configure();config(['catalog-research.official_domains.fixture'=>['fixture.example']]);
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);$products=new \Illuminate\Database\Eloquent\Collection();
        foreach(range(1,$count) as $i)$products->push(Product::create(['name'=>'Fixture Model '.$i,'brand'=>'Fixture','sku'=>'MODEL-'.$i,'price'=>100,'is_active'=>false]));
        $conversation=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Photos','state'=>['known_ids'=>$products->modelKeys()],'history'=>[],'drafts'=>[]]);
        return [$user,$conversation,$products,'/admin/assistant/conversations/'.$conversation->id.'/web-photos'];
    }
    public function test_manual_selection_has_no_numeric_product_cap_and_never_calls_provider_before_confirmation():void {
        [$user,$c,$products,$url]=$this->fixture(61);$ids=$products->modelKeys();
        $card=$this->postJson($url,['product_ids'=>$ids])->assertOk()->json('card');
        $this->getJson($card['url'])->assertOk()->assertJsonPath('total',61)->assertJsonPath('selected_ids',[])->assertJsonCount(20,'products.data');
        $this->postJson($card['url'].'/start',['confirmed'=>true,'all'=>true,'product_ids'=>$ids])->assertUnprocessable();
        $this->postJson($card['url'].'/start',['product_ids'=>$ids])->assertUnprocessable();Http::assertNothingSent();Queue::assertNothingPushed();
        $this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>$ids])->assertStatus(202);
        $this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>array_reverse($ids)])->assertStatus(202);
        Queue::assertPushed(FindCatalogWebPhoto::class,61);Http::assertNothingSent();$this->assertDatabaseCount('catalog_photo_tasks',61);
        $this->assertNull(app(CatalogPhotoQueue::class)->claim());
        $this->getJson($card['url'])->assertOk()->assertJsonPath('total',61)->assertJsonPath('completed',0)->assertJsonCount(3,'tasks.data');
        $this->assertSame(0,Product::where('is_active',true)->count());$this->assertDatabaseCount('catalog_approved_media',0);
    }
    public function test_foreign_products_conversations_and_changed_identity_are_rejected():void {
        [$user,$c,$products,$url]=$this->fixture();$p=$products->first();
        $other=Product::create(['name'=>'Other','brand'=>'Fixture','sku'=>'OTHER','price'=>100]);
        $this->postJson($url,['product_ids'=>[$other->id]])->assertUnprocessable();
        $card=$this->postJson($url,['product_ids'=>[$p->id]])->assertOk()->json('card');
        $this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>[$other->id]])->assertUnprocessable();
        $p->update(['sku'=>'CHANGED']);$this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>[$p->id]])->assertStatus(409);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));$this->getJson($card['url'])->assertNotFound();Http::assertNothingSent();
    }
    public function test_exact_official_photo_is_assigned_once_and_existing_photos_are_preserved():void {
        [$user,$c,$products,$url]=$this->fixture(2);$p=$products->first();$existing=$products->last();$existing->update(['photos'=>['existing.jpg']]);
        $file=str_repeat('a',64).'.jpg';Storage::disk('local')->put('catalog-media-queue/media/'.$file,'fixture');
        $this->mock(CatalogWebImage::class)->shouldReceive('fetch')->once()->with('https://cdn.example/model.jpg')->andReturn(['file'=>$file,'flags'=>[],'width'=>900,'height'=>900]);
        // Assignment consumes a verified read-page result; image-search captions alone are tested below.
        $research=new class {public int $calls=0;public function searchImages($p):array {$this->calls++;return ['results'=>[['url'=>'https://fixture.example/product/model-1','title'=>'Fixture MODEL-1','content'=>'Fixture MODEL-1','raw_content'=>'![Fixture MODEL-1](https://cdn.example/model.jpg) ![logo](https://cdn.example/logo.jpg)']]];}};
        app()->instance(\App\Admin\Ai\CatalogResearch::class,$research);
        $card=$this->postJson($url,['product_ids'=>$products->modelKeys()])->assertOk()->json('card');$this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>$products->modelKeys()])->assertStatus(202);
        $task=DB::table('catalog_photo_tasks')->where('product_id',$p->id)->first();$job=new FindCatalogWebPhoto($task->id);$job->handle();$job->handle();
        Http::assertNothingSent();$this->assertSame(1,$research->calls);$this->assertDatabaseHas('catalog_photo_tasks',['id'=>$task->id,'status'=>'preserved']);$this->assertDatabaseHas('catalog_approved_media',['product_id'=>$p->id]);
        $this->getJson($card['url'])->assertOk()->assertJsonPath('status','completed')->assertJsonPath('added',1)->assertJsonPath('preserved',1);
        $this->assertSame(['existing.jpg'],$existing->fresh()->photos);$this->assertFalse($p->fresh()->is_active);
    }
    public function test_caption_only_image_requires_review_and_provider_failure_is_not_retried():void {
        [$user,$c,$products,$url]=$this->fixture();$p=$products->first();$file=str_repeat('b',64).'.jpg';Storage::disk('local')->put('catalog-media-queue/media/'.$file,'fixture');
        $this->mock(CatalogWebImage::class)->shouldReceive('fetch')->once()->andReturn(['file'=>$file,'flags'=>[],'width'=>900,'height'=>900]);
        Http::fake(['searchapi.api.cloud.yandex.net/v2/image/search'=>Http::response(['rawData'=>base64_encode('<yandexsearch><response><doc><title>Fixture MODEL-1</title><image-properties><image-link>https://cdn.example/item.jpg</image-link><html-link>https://fixture.example/model-1</html-link></image-properties></doc></response></yandexsearch>')])]);
        $card=$this->postJson($url,['product_ids'=>[$p->id]])->assertOk()->json('card');$this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>[$p->id]])->assertStatus(202);
        $task=DB::table('catalog_photo_tasks')->first();(new FindCatalogWebPhoto($task->id))->handle();$this->assertDatabaseHas('catalog_photo_tasks',['id'=>$task->id,'status'=>'review']);$this->assertDatabaseCount('catalog_approved_media',0);
    }
    public function test_provider_failure_is_not_retried():void {
        [$user,$c,$products,$url]=$this->fixture();$p=$products->first();Http::fake(['searchapi.api.cloud.yandex.net/v2/image/search'=>Http::response([],503)]);
        $card=$this->postJson($url,['product_ids'=>[$p->id]])->assertOk()->json('card');$this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>[$p->id]])->assertStatus(202);
        $task=DB::table('catalog_photo_tasks')->orderByDesc('id')->first();$job=new FindCatalogWebPhoto($task->id);$job->handle();$job->handle();$this->assertDatabaseHas('catalog_photo_tasks',['id'=>$task->id,'status'=>'failed']);Http::assertSentCount(1);
    }
    public function test_shared_image_is_held_for_review_at_assignment_even_after_search_finished():void {
        [$user,$c,$products,$url]=$this->fixture(2);$first=$products->first();$second=$products->last();$file=str_repeat('c',64).'.jpg';Storage::disk('local')->put('catalog-media-queue/media/'.$file,'fixture');
        $image=['file'=>$file,'flags'=>[],'identity'=>'confirmed','width'=>900,'height'=>900,'url'=>'https://cdn.example/shared.jpg'];
        DB::table('catalog_approved_media')->insert(['product_id'=>$first->id,'task_id'=>999,'origin'=>'automatic','identity'=>json_encode(CatalogWebPhotos::identity($first)),'images'=>json_encode([$image]),'created_at'=>now(),'updated_at'=>now()]);
        $this->mock(CatalogWebPhotoSearch::class)->shouldReceive('run')->once()->andReturn(['status'=>'ready','images'=>[$image]]);
        $card=$this->postJson($url,['product_ids'=>[$second->id]])->assertOk()->json('card');$this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>[$second->id]])->assertStatus(202);
        $task=DB::table('catalog_photo_tasks')->first();(new FindCatalogWebPhoto($task->id))->handle();
        $this->assertDatabaseHas('catalog_photo_tasks',['id'=>$task->id,'status'=>'review']);$this->assertDatabaseMissing('catalog_approved_media',['product_id'=>$second->id]);
        $result=json_decode(DB::table('catalog_photo_tasks')->value('result'),true);$this->assertContains('shared_across_models',$result['images'][0]['flags']);
    }
    public function test_deleted_conversation_during_search_prevents_assignment():void {
        [$user,$c,$products,$url]=$this->fixture();$p=$products->first();$file=str_repeat('d',64).'.jpg';Storage::disk('local')->put('catalog-media-queue/media/'.$file,'fixture');
        $this->mock(CatalogWebPhotoSearch::class)->shouldReceive('run')->once()->andReturnUsing(function()use($c,$file){$c->delete();return ['status'=>'ready','images'=>[['file'=>$file,'flags'=>[],'identity'=>'confirmed']]];});
        $card=$this->postJson($url,['product_ids'=>[$p->id]])->assertOk()->json('card');$this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>[$p->id]])->assertStatus(202);
        $task=DB::table('catalog_photo_tasks')->first();(new FindCatalogWebPhoto($task->id))->handle();
        $this->assertDatabaseHas('catalog_photo_tasks',['id'=>$task->id,'status'=>'failed']);$this->assertDatabaseCount('catalog_approved_media',0);$this->assertFalse($p->fresh()->is_active);
    }
    public function test_product_button_accepts_only_the_completed_import_of_this_conversation():void {
        [$user,$c,$products,$url]=$this->fixture();$c->update(['state'=>[]]);$p=$products->first();
        $hash=hash('sha256','web-photo-import');$batch=DB::table('catalog_import_batches')->insertGetId(['source'=>'altech-price','file_hash'=>$hash,'rules_version'=>'fixture','status'=>'completed','summary'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $upload=\App\Models\CatalogPriceUpload::create(['id'=>(string)\Illuminate\Support\Str::uuid(),'user_id'=>$user->id,'conversation_id'=>$c->id,'mode'=>'partial','name'=>'fixture.xlsx','source_profile'=>'altech-price','file_hash'=>$hash,'status'=>'completed','summary'=>['batch_id'=>$batch]]);
        DB::table('catalog_import_rows')->insert(['batch_id'=>$batch,'source_row'=>1,'decision'=>'include','operation'=>'created_drafts','product_id'=>$p->id,'payload'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->postJson($url,['product_ids'=>[$p->id]])->assertOk()->assertJsonPath('card.count',1);
        $other=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Other','state'=>[],'history'=>[],'drafts'=>[]]);
        $this->postJson('/admin/assistant/conversations/'.$other->id.'/web-photos',['product_ids'=>[$p->id]])->assertUnprocessable();Http::assertNothingSent();Queue::assertNothingPushed();
    }
    public function test_missing_key_fails_before_proposal_or_jobs_and_before_start_if_removed_later():void {
        [$user,$c,$products,$url]=$this->fixture();$ids=$products->modelKeys();
        config(['catalog-research.yandex_key'=>'']);
        $this->postJson($url,['product_ids'=>$ids])->assertStatus(503)->assertJsonValidationErrors('search');
        $this->assertSame([],$c->fresh()->history);Queue::assertNothingPushed();Http::assertNothingSent();
        config(['catalog-research.yandex_key'=>'fixture']);$card=$this->postJson($url,['product_ids'=>$ids])->assertOk()->json('card');
        config(['catalog-research.yandex_key'=>'']);$this->getJson($card['url'])->assertOk()->assertJsonPath('available',false);
        $this->postJson($card['url'].'/start',['confirmed'=>true,'product_ids'=>$ids])->assertStatus(503)->assertJsonValidationErrors('search');
        Queue::assertNothingPushed();Http::assertNothingSent();$this->assertDatabaseCount('catalog_photo_tasks',0);
    }
    public function test_llm_cannot_launch_paid_search_or_use_undefined_scope():void {
        [$user,$c,$products,$url]=$this->fixture();$state=['conversation_id'=>$c->id,'known_ids'=>$products->modelKeys()];$drafts=[];
        request()->attributes->set('catalog_user_instruction','Найди фотографии');
        $card=app(CatalogChatTools::class)->execute('prepare_web_photos',['product_ids'=>$products->modelKeys()],$state,$drafts);$this->assertSame('report',$card['kind']);Http::assertNothingSent();Queue::assertNothingPushed();
        $hidden=app(CatalogChatTools::class)->execute('prepare_web_photos',[],$state,$drafts);
        $this->assertSame('report',$hidden['kind']);Http::assertNothingSent();Queue::assertNothingPushed();
    }
}
