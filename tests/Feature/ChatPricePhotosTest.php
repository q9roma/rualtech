<?php
namespace Tests\Feature;

use App\Models\{CatalogConversation,CatalogPriceUpload,Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Queue,Storage};
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ChatPricePhotosTest extends TestCase
{
    use RefreshDatabase;

    public function test_completed_chat_price_supports_photos_after_publication_and_without_conversation():void
    {
        Storage::fake('local');Queue::fake();$this->withoutVite();
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $conversation=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Photos','state'=>[],'history'=>[],'drafts'=>[]]);
        $hash=hash('sha256','published-photo-fixture');
        $batch=DB::table('catalog_import_batches')->insertGetId(['source'=>'altech-price','file_hash'=>$hash,'rules_version'=>'fixture','status'=>'completed','summary'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $upload=CatalogPriceUpload::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'conversation_id'=>$conversation->id,'mode'=>'partial','name'=>'price.xlsx','source_profile'=>'altech-price','file_hash'=>$hash,'status'=>'completed','summary'=>['batch_id'=>$batch]]);
        $product=Product::create(['name'=>'Published item','brand'=>'Fixture','sku'=>'PHOTO-1','price'=>100,'is_active'=>true]);
        $outsider=Product::create(['name'=>'Other item','brand'=>'Fixture','sku'=>'OTHER','price'=>200,'is_active'=>true]);
        DB::table('catalog_source_products')->insert(['product_id'=>$product->id,'source'=>'altech-price','identity_hash'=>hash('sha256','photo-link'),'supplier_data'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        DB::table('catalog_import_rows')->insert(['batch_id'=>$batch,'source_row'=>2,'decision'=>'include','operation'=>'created_drafts','product_id'=>$product->id,'payload'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $updated=Product::create(['name'=>'Updated item','brand'=>'Fixture','sku'=>'UPDATED','price'=>300,'is_active'=>true]);
        $preserved=Product::create(['name'=>'Updated with photo','brand'=>'Fixture','sku'=>'PRESERVED','price'=>400,'is_active'=>true,'photos'=>['product-photos/existing.jpg']]);
        foreach([[$updated,'updated'],[$preserved,'updated'],[$outsider,'held']] as $index=>[$item,$operation]) {
            DB::table('catalog_source_products')->insert(['product_id'=>$item->id,'source'=>'altech-price','identity_hash'=>hash('sha256','link-'.$item->id),'supplier_data'=>'{}','created_at'=>now(),'updated_at'=>now()]);
            DB::table('catalog_import_rows')->insert(['batch_id'=>$batch,'source_row'=>$index+3,'decision'=>'include','operation'=>$operation,'product_id'=>$item->id,'payload'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        }
        $this->assertSame([$product->id],app(\App\Admin\CatalogRelease::class)->scope($upload),'Publication scope must still contain only new products.');
        $url='/admin/catalog-prices/'.$upload->id;
        $this->get($url.'?section=photos')->assertOk()->assertInertia(fn(Assert $page)=>$page->component('Admin/ChatPricePhotos')->where('productCount',3));
        $this->assertDatabaseCount('catalog_photo_tasks',0);
        $this->post($url.'/photos',['confirmed'=>true])->assertRedirect();
        $this->assertDatabaseHas('catalog_photo_tasks',['product_id'=>$product->id,'status'=>'queued']);
        $this->assertDatabaseHas('catalog_photo_tasks',['product_id'=>$updated->id,'status'=>'queued']);
        $this->assertDatabaseHas('catalog_photo_tasks',['product_id'=>$preserved->id,'status'=>'preserved']);
        $this->assertSame(['product-photos/existing.jpg'],$preserved->fresh()->photos);
        $this->assertTrue($updated->fresh()->is_active);
        $this->assertEquals(300,$updated->fresh()->price);
        $this->getJson('/admin/catalog-photo-queue/progress?upload='.$upload->id)->assertOk()->assertJsonPath('total',3);
        $this->assertDatabaseMissing('catalog_photo_tasks',['product_id'=>$outsider->id]);
        $this->assertTrue($product->fresh()->is_active);
        $this->assertEquals(100,$product->fresh()->price);
        Queue::assertPushed(\App\Jobs\FindCatalogImportPhoto::class);
        $this->post($url.'/photos',['confirmed'=>true])->assertRedirect();
        $this->assertDatabaseCount('catalog_photo_tasks',3);
        $upload->update(['conversation_id'=>null,'archived_at'=>now()]);
        $this->get($url.'?section=photos')->assertOk()->assertInertia(fn(Assert $page)=>$page->component('Admin/ChatPricePhotos')->where('productCount',3));
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->get($url.'?section=photos')->assertNotFound();
        $this->post($url.'/photos',['confirmed'=>true])->assertNotFound();
    }
}
