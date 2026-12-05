<?php
namespace Tests\Feature;

use App\Admin\{CatalogImportPhotoOverview,CatalogPriceSafety,CatalogPriceComposition};
use App\Models\{CatalogConversation,CatalogPriceUpload,Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Storage,Queue,Http};
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogPriceFlowAccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();Storage::fake('local');Queue::fake();Http::preventStrayRequests();$this->withoutVite();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
    }

    private function upload(array $products, string $name): CatalogPriceUpload
    {
        $hash=hash('sha256',$name);
        $batch=DB::table('catalog_import_batches')->insertGetId(['source'=>'accounting','file_hash'=>$hash,'rules_version'=>'test','status'=>'completed']);
        foreach($products as $index=>$product)DB::table('catalog_import_rows')->insert(['batch_id'=>$batch,'source_row'=>$index+2,'decision'=>'include','operation'=>$index%2?'updated':'created_drafts','product_id'=>$product->id,'payload'=>'{}']);
        $conversation=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>$name,'state'=>[],'history'=>[],'drafts'=>[]]);
        return CatalogPriceUpload::create(['id'=>(string)Str::uuid(),'user_id'=>auth()->id(),'conversation_id'=>$conversation->id,'name'=>$name,'mode'=>'partial','status'=>'completed','source_profile'=>'accounting','file_hash'=>$hash,'summary'=>['batch_id'=>$batch]]);
    }

    private function task(Product $product,CatalogPriceUpload $upload,string $status,bool $web=false): int
    {
        return DB::table('catalog_photo_tasks')->insertGetId(['product_id'=>$product->id,'upload_id'=>$web?'web:'.Str::uuid():$upload->id,'identity_hash'=>hash('sha256',(string)Str::uuid()),'status'=>$status,
            'payload'=>json_encode(['name'=>$product->name,'sku'=>$product->sku,'brand'=>$product->brand,'web_import_id'=>$web?$upload->id:null]),'created_at'=>now(),'updated_at'=>now()]);
    }

    public function test_product_totals_are_session_scoped_and_not_started_is_not_completed(): void
    {
        $products=[];foreach(range(1,5) as $i)$products[]=Product::create(['name'=>'Item '.$i,'sku'=>'P'.$i,'brand'=>'Fixture']);
        $a=$this->upload($products,'A');$b=$this->upload($products,'B');
        foreach($products as $product)$this->task($product,$a,'review');
        $this->task($products[0],$b,'processing');
        $this->task($products[0],$b,'failed',true); // Later failed retry must not hide live work.
        $this->task($products[1],$b,'review');$this->task($products[1],$b,'review',true);
        $this->task($products[2],$b,'restricted');$this->task($products[3],$b,'superseded');
        $url='/admin/catalog-photo-queue/progress?upload='.$b->id;
        $counts=['processing'=>1,'review'=>1,'restricted'=>1,'not_started'=>2];
        foreach(range(1,2) as $_){
            $response=$this->getJson($url)->assertOk()->assertJsonPath('unit','products')->assertJsonPath('total',5)->assertJsonPath('started',3)->assertJsonPath('completed',2)->assertJsonPath('pending',1)->assertJsonPath('notStarted',2);
            $this->assertEquals($counts,$response->json('counts'));
        }
        $overview=$this->getJson('/admin/assistant/conversations/'.$b->conversation_id.'/imports/'.$b->id.'/photos/results')->assertOk()->assertJsonPath('total',5)->assertJsonPath('completed',2)->json();
        $this->assertEquals($counts,$overview['counts']);$this->assertSame(0,$overview['assigned']);
        $this->getJson($url.'&search=P1')->assertOk()->assertJsonPath('total',1)->assertJsonPath('counts.processing',1);
        $controller=app(\App\Http\Controllers\Admin\CatalogPhotoQueueController::class);
        $list=$controller->data(Request::create('/','GET',['status'=>'not_started']),array_column($products,'id'),uploadId:$b->id);
        $this->assertSame(2,$list['tasks']->total());$this->assertCount(2,$list['tasks']->items());
        $this->assertSame(5,array_sum($list['counts']->all()));
        $this->assertSame('not_started',$list['tasks']->items()[0]['status']);
        Http::assertNothingSent();
    }

    public function test_new_session_does_not_count_existing_gallery_as_new_assignment(): void
    {
        $p=Product::create(['name'=>'Shared','sku'=>'SHARED','brand'=>'Fixture']);$a=$this->upload([$p],'A');$b=$this->upload([$p],'B');
        $task=$this->task($p,$a,'preserved');$this->task($p,$b,'preserved');
        $images=[];foreach(['a','b'] as $letter){$file=str_repeat($letter,64).'.jpg';Storage::disk('local')->put('catalog-media-queue/media/'.$file,'fixture');$images[]=['file'=>$file,'flags'=>[]];}
        DB::table('catalog_approved_media')->insert(['product_id'=>$p->id,'task_id'=>$task,'origin'=>'manual','user_id'=>auth()->id(),'identity'=>json_encode(['name'=>$p->name,'sku'=>$p->sku,'brand'=>$p->brand]),'images'=>json_encode($images)]);
        $read=fn($u)=>app(CatalogImportPhotoOverview::class)->data(Request::create('/','GET',['category_id'=>0]),[$p->id],$u->id);
        $this->assertSame(1,$read($a)['assigned']);$this->assertSame(2,$read($a)['assignedImageCount']);
        $this->assertSame(0,$read($b)['assigned']);$this->assertSame(0,$read($b)['assignedImageCount']);$this->assertSame(1,$read($b)['existing']);
        $this->getJson('/admin/catalog-photo-queue/progress?upload='.$b->id)->assertOk()->assertJsonPath('assigned',0)->assertJsonPath('assignedImageCount',0)->assertJsonPath('existing',1);
        $this->assertEquals($read($b),$read($b));
    }

    public function test_late_worker_result_from_a_does_not_finish_or_populate_b(): void
    {
        $p=Product::create(['name'=>'Shared','sku'=>'SHARED','brand'=>'Fixture']);$a=$this->upload([$p],'A');$b=$this->upload([$p],'B');
        $id=$this->task($p,$a,'processing');
        DB::table('catalog_photo_tasks')->where('id',$id)->update(['lease_token'=>'old-lease','attempts'=>1]);
        $task=DB::table('catalog_photo_tasks')->find($id);
        $before=$this->getJson('/admin/catalog-photo-queue/progress?upload='.$b->id)->assertOk()->json();
        app(\App\Support\CatalogPhotoQueue::class)->finish($task,['status'=>'ready','images'=>[['file'=>str_repeat('c',64).'.jpg']]]);
        $after=$this->getJson('/admin/catalog-photo-queue/progress?upload='.$b->id)->assertOk()->assertJsonPath('counts.not_started',1)->assertJsonPath('completed',0)->assertJsonPath('assigned',0)->json();
        $this->assertSame($before,$after);
        $this->assertDatabaseHas('catalog_photo_tasks',['id'=>$id,'upload_id'=>$a->id,'status'=>'review']);
    }

    public function test_full_price_plans_only_accepted_products_of_its_own_batch(): void
    {
        $p=Product::create(['name'=>'Accepted','sku'=>'A','brand'=>'Fixture']);
        $held=Product::create(['name'=>'Held','sku'=>'H','brand'=>'Fixture']);
        $upload=$this->upload([$p,$held],'Full');
        DB::table('catalog_import_rows')->where('batch_id',$upload->summary['batch_id'])->where('product_id',$held->id)->update(['operation'=>'held']);
        $rows=[];foreach([$p,$held] as $product){
            $rows[]=['brand'=>$product->brand,'sku'=>$product->sku,'name'=>$product->name];
            DB::table('catalog_source_products')->insert(['source'=>'accounting','product_id'=>$product->id,'identity_hash'=>\App\Admin\CatalogDraftImport::identity($product->brand,$product->sku,$product->name)]);
        }
        $json=json_encode($rows);Storage::disk('local')->put($upload->directory().'/staged-products.json',$json);
        $upload->update(['mode'=>'full','staged_hash'=>hash('sha256',$json)]);
        $queue=app(\App\Support\CatalogPhotoQueue::class);$queue->plan($upload);$queue->plan($upload);
        $this->assertDatabaseCount('catalog_photo_tasks',1);
        $this->assertDatabaseHas('catalog_photo_tasks',['product_id'=>$p->id,'upload_id'=>$upload->id]);
        $this->getJson('/admin/catalog-photo-queue/progress?upload='.$upload->id)->assertOk()->assertJsonPath('total',1)->assertJsonPath('counts.queued',1);
    }

    public function test_reopening_old_import_cannot_make_an_older_price_current(): void
    {
        $old=$this->upload([],'Old');$old->update(['price_date'=>'2026-11-18','created_at'=>'2026-11-18 10:00:00','updated_at'=>'2026-11-18 10:00:00']);
        $latest=$this->upload([],'Latest');$latest->update(['price_date'=>'2026-11-21','created_at'=>'2026-11-21 10:00:00','updated_at'=>'2026-11-21 10:00:00']);
        $candidate=$this->upload([],'Candidate');$candidate->update(['status'=>'ready','price_date'=>'2026-11-20','created_at'=>'2026-11-22 10:00:00']);
        $before=CatalogPriceSafety::inspect($candidate,[['row'=>2]]);
        $old->update(['conversation_id'=>null]);$this->post('/admin/catalog-prices/'.$old->id.'/reopen')->assertRedirect();
        $after=CatalogPriceSafety::inspect($candidate,[['row'=>2]]);
        $this->assertNotEmpty($before['blocked']);$this->assertSame($before,$after);
        $candidate->update(['price_date'=>'2026-11-21','created_at'=>'2026-11-20 10:00:00']);
        $this->assertNotEmpty(CatalogPriceSafety::inspect($candidate,[['row'=>2]])['blocked'],'An older upload of the same date must not overwrite the newer one.');
        $candidate->update(['price_date'=>'2026-11-22']);
        $this->assertSame([],CatalogPriceSafety::inspect($candidate,[['row'=>2]])['blocked'],'A later supplier date takes priority over registration time.');
    }

    public function test_comparison_uses_its_saved_baseline_even_for_same_second_uploads(): void
    {
        $row=['row'=>2,'brand'=>'Fixture','sku'=>'OLD','name'=>'Old','price'=>'100','stock'=>['1','1','0']];
        $old=$this->upload([],'Old');$old->update(['mode'=>'full','created_at'=>now()->startOfSecond()]);
        $json=json_encode([$row]);Storage::disk('local')->put($old->directory().'/staged-products.json',$json);$old->update(['staged_hash'=>hash('sha256',$json)]);
        $current=$this->upload([],'Current');$current->update(['mode'=>'full','created_at'=>$old->created_at,'summary'=>['baseline_id'=>$old->id]]);
        $later=$this->upload([],'Later');$later->update(['mode'=>'full']);
        $result=CatalogPriceComposition::compare($current,[]);
        $this->assertSame($old->id,$result['baseline']['id']);$this->assertCount(1,$result['missing']);
    }
}
