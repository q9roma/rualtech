<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogCapabilities,CatalogChatTools,CatalogChatProductSearch};
use App\Admin\Search\{CatalogProductQuery,CatalogText};
use App\Jobs\AssessDescriptionBatch;
use App\Models\{Product,User,CatalogDescriptionAssessment};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Gate,Http,Queue};
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AssistantCapabilitiesQualityTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();$this->withoutVite();config(['inertia.ssr.enabled'=>false]);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));Http::preventStrayRequests();Queue::fake();
    }
    private function product(array $data=[]): Product {return Product::create($data+['name'=>'Сетевое устройство','brand'=>'Example','price'=>100,'currency'=>'RUB']);}
    private function supplier(Product $p,string $text): void
    {
        DB::table('catalog_source_products')->insert(['product_id'=>$p->id,'source'=>'supplier-price-32','identity_hash'=>hash('sha256',(string)$p->id),'supplier_data'=>json_encode(['Описание'=>$text]),'created_at'=>now(),'updated_at'=>now()]);
    }
    private function ids(array $f): array {$q=app(CatalogProductQuery::class);return $q->ids($q->normalize($f));}

    public function test_registry_covers_modules_and_exposes_only_authorized_tools(): void
    {
        $modules=array_column(CatalogCapabilities::entries(),'module');
        foreach([...array_keys(\App\Admin\Resources::MODELS),'orders','prices','photos','history','finder','dashboard','notifications','assistant','auth'] as $module)$this->assertContains($module,$modules);
        foreach(CatalogCapabilities::entries() as $entry)foreach(['tools','ability','result','limitations','route','coverage'] as $key)$this->assertArrayHasKey($key,$entry);
        $names=array_column(array_column(CatalogChatTools::definitions(),'function'),'name');
        $this->assertNotContains('assess_description',$names);$this->assertContains('list_capabilities',$names);
        $this->actingAs(User::factory()->create(['is_admin'=>false]));
        $this->assertSame([],CatalogCapabilities::available());$this->assertSame([],CatalogChatTools::definitions());
        $this->assertNotContains('quality',$modules);
    }

    public function test_unsupported_filter_is_structured_and_does_not_silently_search(): void
    {
        $this->product();$state=[];$drafts=[];
        $result=app(CatalogChatTools::class)->execute('search_products',['made_up_filter'=>true],$state,$drafts);
        $this->assertSame('unsupported',$result['status']);$this->assertFalse($result['executed']);
        $this->assertArrayNotHasKey('products',$result);$this->assertArrayNotHasKey('product_searches',$state);
        $result=CatalogCapabilities::limitation('services','Изменить цену услуги');
        $this->assertSame('/admin/services',$result['route']);
    }

    public function test_normalized_presence_and_legacy_false(): void
    {
        $empty=[];foreach([null,''," \t\n",'<p>&nbsp;</p>',"\u{00A0}\u{200B}"] as $text)$empty[]=$this->product(['description'=>$text])->id;
        $own=$this->product(['description'=>'Полезный текст.']);$supplier=$this->product(['description'=>'<br>']);$this->supplier($supplier,'<p>Текст поставщика</p>');
        $this->supplier(Product::find($empty[0]),'<p>&nbsp;</p>');
        $this->assertSame([$own->id],$this->ids(['description_presence'=>'own_present']));
        $this->assertSame([$supplier->id],$this->ids(['description_presence'=>'supplier_only']));
        $this->assertSame($empty,$this->ids(['description_presence'=>'effective_missing']));
        $this->assertSame([...$empty,$supplier->id],$this->ids(['without_description'=>true]));
        $this->assertCount(7,$this->ids(['without_description'=>false]));
        $this->assertSame('Текст поставщика',CatalogText::forProduct($supplier)['effective']);
        $this->get('/admin/products?description_presence=own_present')->assertInertia(fn(Assert $p)=>$p->where('records.total',1)->where('records.data.0.id',$own->id));
    }

    public function test_combined_filters_currency_scope_cursor_and_policy_totals(): void
    {
        $category=\App\Models\ProductCategory::create(['name'=>'Тест','slug'=>'test']);
        $attrs=['brand'=>'Lenovo','catalog_category_id'=>$category->id,'description'=>'Описание','is_active'=>true,'currency'=>'USD'];
        $first=$this->product($attrs+['name'=>'Z','price'=>20]);$second=$this->product($attrs+['name'=>'A','price'=>30]);
        $hidden=$this->product($attrs+['name'=>'B','price'=>25]);$this->product(['brand'=>'Lenovo Other','price'=>22,'currency'=>'USD']);
        Gate::before(fn($user,$ability,$args)=>$ability==='view'&&($args[0]->id??0)===$hidden->id?false:null);
        $filters=['brand'=>'Lenovo','category_id'=>$category->id,'is_active'=>true,'currency'=>'USD','price_min'=>10,'price_max'=>40,'description_presence'=>'own_present','sort'=>'name'];
        $state=[];$search=app(CatalogChatProductSearch::class);$a=$search->start($filters+['limit'=>1],$state);
        $this->assertSame(2,$a['total']);$this->assertSame($second->id,$a['products'][0]['id']);
        $this->product($attrs+['name'=>'New','price'=>25]);
        $b=$search->next($a['pagination']['search_id'],$a['pagination']['cursor'],$state);
        $this->assertSame([$first->id],array_column($b['products'],'id'));$this->assertFalse($b['pagination']['has_more']);
        $this->assertSame($a['applied_filters'],$b['applied_filters']);
        $this->assertNull($search->next($a['pagination']['search_id'],$a['pagination']['cursor'],$state));
        $this->assertSame(4,count($this->ids(['price_max'=>40,'currency'=>'USD'])));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(CatalogProductQuery::class)->normalize(['price_min'=>10]);
    }

    public function test_next_page_rechecks_permissions_and_changed_predicates(): void
    {
        $a=$this->product(['description'=>'A']);$b=$this->product(['description'=>'B']);$c=$this->product(['description'=>'C']);
        $state=[];$search=app(CatalogChatProductSearch::class);$first=$search->start(['description_presence'=>'own_present','limit'=>1],$state);
        $b->update(['description'=>'<p>&nbsp;</p>']);
        Gate::before(fn($u,$ability,$args)=>$ability==='view'&&($args[0]->id??0)===$c->id?false:null);
        $next=$search->next($first['pagination']['search_id'],$first['pagination']['cursor'],$state);
        $this->assertSame([],$next['products']);$this->assertSame(1,$next['total']);
    }

    public function test_existing_chat_search_keeps_id_cursor_and_snapshot_when_loading_more(): void
    {
        $first=$this->product(['name'=>'Legacy device']);
        $this->product(['name'=>'Other device']);
        $second=$this->product(['name'=>'Legacy device']);
        $last=$this->product(['name'=>'Legacy device']);
        $id=(string)Str::uuid();
        $state=['product_searches'=>[$id=>['query'=>'Legacy','without_description'=>true,'max_id'=>$last->id,'cursor'=>$first->id,'page_size'=>1,'has_more'=>true]]];
        $this->product(['name'=>'Legacy device']);
        $search=app(CatalogChatProductSearch::class);
        $next=$search->next($id,$first->id,$state);
        $this->assertSame([$second->id],array_column($next['products'],'id'));
        $this->assertSame($second->id,$next['pagination']['cursor']);
        $this->assertTrue($next['pagination']['has_more']);
        $this->assertNull($search->next($id,$first->id,$state));
        $next=$search->next($id,$second->id,$state);
        $this->assertSame([$last->id],array_column($next['products'],'id'));
        $this->assertFalse($next['pagination']['has_more']);
    }

    public function test_quality_entrypoints_are_retired_and_existing_data_is_untouched():void {
        $p=$this->product(['description'=>'Сохранённый текст']);
        foreach(app('router')->getRoutes() as $route)$this->assertStringNotContainsString('description-quality',$route->uri());
        $this->getJson('/admin/description-quality')->assertNotFound();
        $this->postJson('/admin/description-quality/products/'.$p->id.'/assess')->assertNotFound();
        $this->postJson('/admin/description-quality/products/'.$p->id.'/review',[])->assertNotFound();
        $this->postJson('/admin/description-quality/batches',[])->assertNotFound();
        $this->getJson('/admin/products?quality_status=approved')->assertUnprocessable();
        $this->getJson('/admin/products?rubric_version=editorial-v1')->assertUnprocessable();
        $state=[];$drafts=[];
        $result=app(CatalogChatTools::class)->execute('search_products',['quality_status'=>'approved'],$state,$drafts);
        $this->assertSame('unsupported',$result['status']);
        $this->assertArrayNotHasKey('product_searches',$state);
        (new AssessDescriptionBatch('retired-batch'))->handle();
        $this->assertSame('Сохранённый текст',$p->fresh()->description);
        $this->assertDatabaseCount('catalog_description_assessments',0);
        Queue::assertNothingPushed();Http::assertNothingSent();
    }
}
