<?php
namespace Tests\Feature;
use App\Models\{User,Product,CatalogConversation,CatalogPriceUpload};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Queue};
use Tests\TestCase;
class CatalogImportWebPhotoEntryTest extends TestCase {
 use RefreshDatabase;
 public function test_import_card_prepares_only_its_product_without_starting_paid_search():void {
  \Tests\Support\CatalogYandexFixtures::configure();
  $this->withoutVite();Http::preventStrayRequests();Queue::fake();$user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
  $conversation=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Import','state'=>[],'history'=>[],'drafts'=>[]]);
  $product=Product::create(['name'=>'Imported','brand'=>'Fixture','sku'=>'ONE','price'=>100]);$other=Product::create(['name'=>'Other','brand'=>'Fixture','sku'=>'OTHER','price'=>100]);
  $upload=CatalogPriceUpload::create(['id'=>(string)\Illuminate\Support\Str::uuid(),'user_id'=>$user->id,'conversation_id'=>$conversation->id,'mode'=>'partial','name'=>'fixture.xlsx','source_profile'=>'altech-price','file_hash'=>hash('sha256','fixture'),'status'=>'completed','summary'=>[]]);
  $this->mock(\App\Admin\CatalogRelease::class)->shouldReceive('photoScope')->twice()->withArgs(fn($candidate)=>$candidate->id===$upload->id)->andReturn([$product->id]);
  $url='/admin/assistant/conversations/'.$conversation->id.'/web-photos';
  $card=$this->postJson($url,['product_ids'=>[$product->id]])->assertOk()->json('card');
  $this->getJson($card['url'])->assertOk()->assertJsonPath('total',1)->assertJsonPath('selected_ids',[])->assertJsonPath('products.data.0.id',$product->id);
  $this->postJson($url,['product_ids'=>[$other->id]])->assertUnprocessable();
  Http::assertNothingSent();Queue::assertNothingPushed();$this->assertDatabaseCount('catalog_photo_tasks',0);
 }
}
