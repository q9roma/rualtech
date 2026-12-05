<?php
namespace Tests\Feature;
use App\Admin\CatalogImportPhotoOverview;
use App\Models\{User,ProductCategory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Storage};
use Tests\TestCase;
class CatalogImportPhotoOverviewTest extends TestCase {
 use RefreshDatabase;
 public function test_category_counts_use_assigned_files_not_candidates_and_cover_the_full_scope():void {
  Storage::fake('local');$this->actingAs(User::factory()->create(['is_admin'=>true]));\App\Support\CatalogTaxonomy::seed();
  $cats=ProductCategory::whereNotNull('parent_id')->limit(3)->pluck('id')->all();
  Storage::disk('local')->put('product-photos/fixture.jpg','fixture');
  $candidate=['file'=>str_repeat('a',64).'.jpg','source'=>'fixture','width'=>800,'height'=>600,'flags'=>[]];Storage::disk('local')->put('catalog-media-queue/media/'.$candidate['file'],'fixture');
  foreach(array_chunk(range(1,3000),100) as $chunk){$rows=[];foreach($chunk as $id)$rows[]=['id'=>$id,'name'=>'Fixture '.$id,'sku'=>'SKU-'.$id,'slug'=>'fixture-'.$id,'brand'=>'Fixture','catalog_category_id'=>$cats[intdiv($id-1,1000)],'photos'=>$id<=1000||$id===1001?json_encode(['product-photos/fixture.jpg']):null,'created_at'=>now(),'updated_at'=>now()];DB::table('products')->insert($rows);}
  DB::table('catalog_photo_tasks')->insert(['product_id'=>1002,'identity_hash'=>hash('sha256','candidate'),'upload_id'=>'fixture','payload'=>json_encode(['name'=>'Fixture 1002','sku'=>'SKU-1002','brand'=>'Fixture']),'status'=>'review','result'=>json_encode(['images'=>[$candidate]]),'created_at'=>now(),'updated_at'=>now()]);
  // A stale preserved task without assigned files must still count as without photo.
  DB::table('catalog_photo_tasks')->insert(['product_id'=>2001,'identity_hash'=>hash('sha256','stale'),'upload_id'=>'fixture','payload'=>'{}','status'=>'preserved','created_at'=>now(),'updated_at'=>now()]);
  $service=app(CatalogImportPhotoOverview::class);$ids=range(1,3000);
  $read=fn($query=[])=>$service->data(Request::create('/fixture','GET',$query),$ids);
  $all=$read();$this->assertSame(1001,$all['assigned']);$this->assertCount(0,$all['tasks']['data']);
  $groups=collect($all['categories'])->keyBy('id');
  $this->assertSame(1000,$groups[$cats[0]]['assigned']);$this->assertSame(1,$groups[$cats[1]]['assigned']);$this->assertSame(0,$groups[$cats[2]]['assigned']);$this->assertSame(1,$groups[$cats[1]]['review']);
  $partial=$read(['category_id'=>$cats[1],'assignment'=>'unassigned','limit'=>12]);$this->assertSame(999,$partial['tasks']['total']);$this->assertCount(12,$partial['tasks']['data']);$this->assertFalse($partial['tasks']['data'][0]['assigned']);$this->assertSame('review',$partial['tasks']['data'][0]['status']);
  $this->assertSame($all['categories'],$partial['categories'],'Filters do not alter category counters');
  $this->assertCount(0,$read(['category_id'=>$cats[0],'assignment'=>'unassigned'])['tasks']['data']);
  $this->assertCount(0,$read(['category_id'=>$cats[1],'search'=>'missing'])['tasks']['data']);
  $assigned=$read(['category_id'=>$cats[1],'assignment'=>'assigned']);$this->assertSame(1,$assigned['tasks']['total']);$this->assertCount(1,$assigned['tasks']['data'][0]['assignedImages']);
  $next=$read(['category_id'=>$cats[1],'assignment'=>'unassigned','offset'=>12,'limit'=>12]);$this->assertSame(1014,$next['tasks']['data'][0]['productId']);
 }
 public function test_approved_media_requires_matching_identity_and_existing_files():void {
  Storage::fake('local');$user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
  $image=['file'=>str_repeat('b',64).'.jpg','flags'=>[]];Storage::disk('local')->put('catalog-media-queue/media/'.$image['file'],'fixture');
  foreach([1,2] as $id){DB::table('products')->insert(['id'=>$id,'name'=>'Item '.$id,'sku'=>'SKU-'.$id,'brand'=>'Fixture','slug'=>'item-'.$id]);DB::table('catalog_approved_media')->insert(['product_id'=>$id,'task_id'=>$id,'user_id'=>$user->id,'identity'=>json_encode(['name'=>$id===1?'Item 1':'Old name','sku'=>'SKU-'.$id,'brand'=>'Fixture']),'images'=>json_encode([$image]),'origin'=>'manual','created_at'=>now(),'updated_at'=>now()]);}
  $read=fn()=>app(CatalogImportPhotoOverview::class)->data(Request::create('/fixture','GET',['category_id'=>0]),[1,2]);
  $data=$read();$this->assertSame(1,$data['assigned']);$this->assertTrue($data['tasks']['data'][0]['assigned']);$this->assertFalse($data['tasks']['data'][1]['assigned']);
  Storage::disk('local')->delete('catalog-media-queue/media/'.$image['file']);$this->assertSame(0,$read()['assigned']);
 }

}
