<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,CatalogPriceUpload,Product,ProductCategory,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Queue,Storage};
use Tests\TestCase;
class CatalogImportReleaseScaleTest extends TestCase {
    use RefreshDatabase;
    public function test_three_thousand_products_keep_global_selection_across_search_categories_pages_and_both_actions():void {
        Storage::fake('local');Queue::fake();$this->withoutVite();$this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);\App\Support\CatalogTaxonomy::seed();
        $categories=ProductCategory::whereNotNull('parent_id')->where('is_active',true)->limit(3)->get();$this->assertCount(3,$categories);
        $conversation=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Large fixture','state'=>[],'history'=>[],'drafts'=>[]]);
        $hash=hash('sha256','3000 fixture');$batch=DB::table('catalog_import_batches')->insertGetId(['source'=>'altech-price','file_hash'=>$hash,'rules_version'=>'fixture','status'=>'completed','summary'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $upload=CatalogPriceUpload::create(['id'=>(string)\Illuminate\Support\Str::uuid(),'user_id'=>$user->id,'conversation_id'=>$conversation->id,'mode'=>'partial','name'=>'large.xlsx','source_profile'=>'altech-price','file_hash'=>$hash,'status'=>'completed','summary'=>['batch_id'=>$batch]]);
        foreach(array_chunk(range(1,3000),100) as $chunk){$products=[];$links=[];$rows=[];foreach($chunk as $id){
            $products[]=['id'=>$id,'name'=>'Unit '.$id,'slug'=>'unit-'.$id,'brand'=>'Fixture','sku'=>sprintf('SKU-%05d',$id),'price'=>100,'is_active'=>false,'catalog_category_id'=>$categories[(int)floor(($id-1)/1000)]->id,'created_at'=>now(),'updated_at'=>now()];
            $links[]=['product_id'=>$id,'source'=>'altech-price','identity_hash'=>hash('sha256','id-'.$id),'supplier_data'=>'{}','created_at'=>now(),'updated_at'=>now()];
            $rows[]=['batch_id'=>$batch,'source_row'=>$id,'decision'=>'include','operation'=>'created_drafts','product_id'=>$id,'payload'=>'{}','created_at'=>now(),'updated_at'=>now()];
        }DB::table('products')->insert($products);DB::table('catalog_source_products')->insert($links);DB::table('catalog_import_rows')->insert($rows);}
        $outsider=Product::create(['name'=>'Foreign fixture','brand'=>'Fixture','sku'=>'OUTSIDE','price'=>100,'is_active'=>false]);
        $url='/admin/assistant/conversations/'.$conversation->id.'/imports/'.$upload->id;
        $query=['mode'=>'publish','selection'=>['all'=>true,'ids'=>[]],'page'=>1];
        $first=$this->postJson($url.'/publication/selection',$query)->assertOk()->assertJsonCount(40,'rows')->assertJsonPath('eligible',3000)->assertJsonPath('selected',3000)->assertJsonPath('pages',75)->json();
        $this->assertLessThan(40000,strlen(json_encode($first)),'The browser receives a page, never 3000 cards.');
        $none=$this->postJson($url.'/publication/selection',[...$query,'category'=>$categories[0]->id,'operation'=>'deselect_matching'])->assertOk()->assertJsonPath('selected',2000)->assertJsonPath('matched',1000)->json();
        $selected=$none['selection'];
        $this->postJson($url.'/publication/selection',[...$query,'selection'=>$selected,'page'=>75])->assertOk()->assertJsonPath('selected',2000)->assertJsonPath('rows.0.selected',true)->assertJsonPath('rows.0.id',2961);
        $this->postJson($url.'/publication/selection',[...$query,'selection'=>$selected,'search'=>'SKU-00010'])->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.selected',false)->assertJsonPath('selected',2000);
        $this->postJson($url.'/publication/selection',[...$query,'selection'=>['all'=>false,'ids'=>[$outsider->id]]])->assertUnprocessable();
        // Search selection affects all matching pages, not just the visible forty rows.
        $selected=$this->postJson($url.'/publication/selection',[...$query,'selection'=>['all'=>false,'ids'=>[]],'search'=>'Fixture','operation'=>'select_matching'])->assertOk()->assertJsonPath('selected',3000)->json('selection');
        $this->assertTrue($selected['all']);$this->assertSame([],$selected['ids']);
        $photoSelection=['all'=>true,'ids'=>[10]];
        $photoInput=['confirmed'=>true,'selection'=>$photoSelection,'token'=>$first['token'],'async'=>true];
        $photoOperation=$this->postJson($url.'/photos',$photoInput)->assertStatus(202)->json('operation');
        $this->postJson($url.'/photos',$photoInput)->assertStatus(202)->assertJsonPath('operation.id',$photoOperation['id']);
        Queue::assertPushed(\App\Jobs\RunCatalogImportRelease::class,1);$this->assertDatabaseCount('catalog_photo_tasks',0);
        $other=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Other','state'=>[],'history'=>[],'drafts'=>[]]);
        $this->getJson('/admin/assistant?read_only=1&conversation_id='.$other->id)->assertOk();
        $this->getJson($url.'/publication/operations/'.$photoOperation['id'])->assertOk()->assertJsonPath('status','running');
        $job=null;Queue::assertPushed(\App\Jobs\RunCatalogImportRelease::class,function($candidate)use(&$job){$job=$candidate;return $candidate->action==='photos';});
        $job->handle();$this->actingAs($user);
        $this->getJson($url.'/publication/operations/'.$photoOperation['id'])->assertOk()->assertJsonPath('status','completed')->assertJsonPath('result.planned',2999);
        $this->assertDatabaseCount('catalog_photo_tasks',2999);$this->assertDatabaseMissing('catalog_photo_tasks',['product_id'=>10]);$this->assertDatabaseMissing('catalog_photo_tasks',['product_id'=>$outsider->id]);
        $this->assertSame(0,Product::where('is_active',true)->count());$this->assertDatabaseCount('catalog_approved_media',0);
        $publish=$this->postJson($url.'/publication/selection',[...$query,'selection'=>$none['selection']])->assertOk()->assertJsonPath('selected',2000)->json();
        $publishOperation=$this->postJson($url.'/publication',['confirmed'=>true,'selection'=>$none['selection'],'token'=>$publish['token'],'async'=>true])->assertStatus(202)->json('operation');
        $this->assertSame(0,Product::where('is_active',true)->count());
        $job=null;Queue::assertPushed(\App\Jobs\RunCatalogImportRelease::class,function($candidate)use(&$job){if($candidate->action==='publish'){$job=$candidate;return true;}return false;});
        $job->handle();$job->handle();$this->actingAs($user);
        $this->getJson($url.'/publication/operations/'.$publishOperation['id'])->assertOk()->assertJsonPath('status','completed')->assertJsonPath('result.published_count',2000);
        $this->assertSame(range(1001,3000),Product::where('is_active',true)->orderBy('id')->pluck('id')->all());$this->assertFalse($outsider->fresh()->is_active);
        $this->assertDatabaseCount('catalog_product_events',2001); // outsider creation + selected publication audit
        $this->postJson($url.'/publication',['confirmed'=>true,'selection'=>$none['selection'],'token'=>$publish['token']])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));$this->postJson($url.'/publication/selection',$query)->assertNotFound();
    }
}
