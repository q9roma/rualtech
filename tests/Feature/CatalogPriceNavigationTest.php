<?php
namespace Tests\Feature;

use App\Models\{CatalogPriceUpload,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Queue,Storage};
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogPriceNavigationTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp():void
    {
        parent::setUp();$this->withoutVite();Storage::fake('local');Queue::fake();
        config(['inertia.ssr.enabled'=>false]);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
    }
    private function upload(string $status,bool $summary=true):CatalogPriceUpload
    {
        return CatalogPriceUpload::create(['id'=>(string)Str::uuid(),'user_id'=>auth()->id(),'name'=>'steps.xlsx','status'=>$status,'mode'=>'full','file_hash'=>hash('sha256',(string)Str::uuid()),'source_profile'=>'altech-price','summary'=>$summary?['rows'=>1]:null]);
    }
    public static function blockedStages():array
    {
        return [['queued','apply'],['preparing','photos'],['ready','photos'],['ready','result'],['stale','apply'],['failed','apply'],['cancel_requested','result'],['cancelled','photos']];
    }
    #[DataProvider('blockedStages')]
    public function test_future_url_cannot_unlock_a_step_even_with_old_summary(string $status,string $requested):void
    {
        $u=$this->upload($status);
        foreach(range(1,2) as $_)$this->get('/admin/catalog-prices/'.$u->id.'?section='.$requested)->assertOk()
            ->assertInertia(fn(Assert $page)=>$page->where('section','compare')->where('navigation.section','compare')->where('navigation.steps.'.$requested.'.enabled',false)->where('navigation.steps.apply.completed',false)->where('photoQueue',null)->where('release',null)->where('navigation.notice',fn($value)=>is_string($value)&&$value!==''));
        $this->assertSame($status,$u->fresh()->status);$this->assertDatabaseCount('catalog_import_batches',0);Queue::assertNothingPushed();
    }
    public function test_ready_allows_confirmation_but_does_not_apply_or_open_photos():void
    {
        $u=$this->upload('ready');
        $this->get('/admin/catalog-prices/'.$u->id.'?section=apply')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('section','apply')->where('navigation.steps.compare.completed',true)->where('navigation.steps.apply.enabled',true)->where('navigation.steps.apply.completed',false)->where('navigation.steps.photos.enabled',false));
        $this->assertSame('ready',$u->fresh()->status);Queue::assertNothingPushed();
    }
    public function test_polling_receives_navigation_and_can_return_to_comparison_after_failure():void
    {
        $u=$this->upload('applying');$url='/admin/catalog-prices/'.$u->id.'?section=apply';
        $this->get($url)->assertOk()->assertInertia(fn(Assert $p)=>$p->where('section','apply')->where('navigation.steps.photos.enabled',false));
        $u->update(['status'=>'failed','error'=>'Fixture failure']);
        $version=app(\App\Http\Middleware\HandleInertiaRequests::class)->version(\Illuminate\Http\Request::create($url));
        $this->get($url,['X-Inertia'=>'true','X-Inertia-Version'=>$version,'X-Inertia-Partial-Component'=>'Admin/CatalogPrice','X-Inertia-Partial-Data'=>'upload,section,navigation'])->assertOk()->assertJsonPath('props.section','compare')->assertJsonPath('props.navigation.steps.apply.enabled',false);
        $this->post('/admin/catalog-prices/'.$u->id.'/refresh')->assertRedirect();
        $this->get($url)->assertOk()->assertInertia(fn(Assert $p)=>$p->where('section','compare')->where('upload.status','queued')->where('navigation.steps.compare.completed',false));
    }
    public function test_completed_can_view_every_step_and_skip_photos_without_claiming_photo_completion():void
    {
        $u=$this->upload('completed');
        foreach(['upload','compare','apply','photos','result'] as $step)$this->get('/admin/catalog-prices/'.$u->id.'?section='.$step)->assertOk()->assertInertia(fn(Assert $p)=>$p->where('section',$step)->where('navigation.steps.'.$step.'.enabled',true)->where('navigation.steps.apply.completed',true)->where('navigation.steps.photos.completed',false));
        $this->assertDatabaseCount('catalog_photo_tasks',0);Queue::assertNothingPushed();
    }
    public function test_switching_imports_does_not_inherit_completed_navigation():void
    {
        $a=$this->upload('completed');$b=$this->upload('preparing',false);
        $this->get('/admin/catalog-prices/'.$a->id.'?section=result')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('navigation.steps.photos.enabled',true));
        $this->get('/admin/catalog-prices/'.$b->id.'?section=result')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('section','compare')->where('upload.id',$b->id)->where('navigation.steps.photos.enabled',false)->where('navigation.steps.compare.completed',false));
        $this->get('/admin/catalog-prices')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('navigation.section','upload')->where('navigation.steps.compare.enabled',false));
    }
}
