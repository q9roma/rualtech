<?php

namespace Tests\Feature;

use App\Admin\Search\CatalogQueryInterpreter;
use App\Models\{Product, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Gate, Http};
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminProductFinderTest extends TestCase
{
    use RefreshDatabase;
    private const URL = '/admin/product-finder/results';
    private function staff(): void { $this->actingAs(User::factory()->create(['is_admin'=>true])); }

    public function test_page_and_search_require_staff_and_product_policy(): void
    {
        $this->get('/admin/product-finder')->assertRedirect('/admin/login');
        $this->postJson(self::URL,['query'=>'server'])->assertRedirect('/admin/login');
        $this->actingAs(User::factory()->create(['is_admin'=>false]))->postJson(self::URL,['query'=>'server'])->assertForbidden();
        $this->staff();$this->withoutVite();
        $this->get('/admin/product-finder')->assertInertia(fn(Assert $page)=>$page->component('Admin/ProductFinder'));
        Gate::before(fn()=>false);
        $this->postJson(self::URL,['query'=>'server'])->assertForbidden();
    }

    public function test_search_returns_real_products_evidence_and_unmatched_requirements_without_writes(): void
    {
        Http::preventStrayRequests();$this->staff();
        $match=Product::create(['name'=>'Компьютер Office','brand'=>'Example','price'=>'42000.50','currency'=>'RUB','availability'=>'Под заказ','stock_free'=>'0','stock_transit'=>'2','specifications'=>[['name'=>'Память','value'=>'16 ГБ']], 'is_active'=>false]);
        $partial=Product::create(['name'=>'Компьютер Tower','specifications'=>[['name'=>'Память','value'=>'32 ГБ']]]);
        Product::create(['name'=>'Keyboard','brand'=>'Other']);
        $original=$match->refresh()->getAttributes();
        $data=$this->postJson(self::URL,['query'=>'компьютер для офиса с 16 ГБ'])->assertOk()->assertJsonPath('mode','literal')->json();
        $this->assertSame(['для','с'],$data['ignored']);
        $this->assertSame($match->id,$data['results'][0]['id']);
        $this->assertSame('/admin/products/'.$match->id.'/edit',$data['results'][0]['url']);
        $this->assertSame('42000.50',$data['results'][0]['price']);
        $this->assertFalse($data['results'][0]['is_active']);
        $this->assertContains('офиса',$data['results'][0]['missing']);
        $this->assertContains(['term'=>'16','label'=>'Память','value'=>'16 ГБ'],$data['results'][0]['evidence']);
        $this->assertSame($partial->id,$data['results'][1]['id']);
        $this->assertContains('16',$data['results'][1]['missing']);
        $this->assertCount(2,$data['results']);
        $this->assertSame($original,$match->fresh()->getAttributes());Http::assertNothingSent();
    }

    public function test_numbers_are_not_falsely_matched_and_sql_wildcards_are_literal(): void
    {
        $this->staff();
        Product::create(['name'=>'Device 216','specifications'=>[['name'=>'RAM','value'=>'32 GB']]]);
        $literal=Product::create(['name'=>'Device A_%','specifications'=>[['name'=>'RAM','value'=>'16 GB']]]);
        $this->postJson(self::URL,['query'=>'16'])->assertOk()->assertJsonCount(1,'results')->assertJsonPath('results.0.id',$literal->id);
        $this->postJson(self::URL,['query'=>'A_%'])->assertOk()->assertJsonCount(1,'results')->assertJsonPath('results.0.id',$literal->id);
        $this->postJson(self::URL,['query'=>'unknownword'])->assertOk()->assertJsonCount(0,'results');
    }

    public function test_validation_refinement_and_result_limits(): void
    {
        $this->staff();
        foreach ([null,[],str_repeat('a',201),'x'] as $query) $this->postJson(self::URL,['query'=>$query])->assertUnprocessable();
        foreach (['для с и','компьютер без монитора','цена до 50000','one two three four five six seven eight nine ten eleven twelve thirteen'] as $query) $this->postJson(self::URL,['query'=>$query])->assertOk()->assertJsonPath('needs_refinement',true)->assertJsonCount(0,'results');
        for($i=0;$i<25;$i++) Product::create(['name'=>'Server '.$i]);
        $this->postJson(self::URL,['query'=>'server'])->assertOk()->assertJsonCount(20,'results')->assertJsonPath('limited',true);
    }

    public function test_interpreter_is_replaceable_but_results_still_come_from_catalog(): void
    {
        $this->staff();$product=Product::create(['name'=>'Workstation']);
        $this->app->instance(CatalogQueryInterpreter::class,new class implements CatalogQueryInterpreter {
            public function interpret(string $query):array {return ['terms'=>['workstation'],'ignored'=>[],'mode'=>'test','notice'=>'Test','needs_refinement'=>false];}
        });
        $this->postJson(self::URL,['query'=>'test intent'])->assertOk()->assertJsonPath('results.0.id',$product->id)->assertJsonCount(1,'results');
    }
}
