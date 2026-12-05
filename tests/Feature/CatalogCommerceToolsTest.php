<?php

namespace Tests\Feature;

use App\Admin\Ai\CatalogChatTools;
use App\Commerce\PrototypeSetup;
use App\Models\{Product, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Gate, Http};
use Illuminate\Validation\ValidationException;
use Lunar\Models\{Order, OrderLine, ProductVariant};
use Tests\TestCase;

class CatalogCommerceToolsTest extends TestCase
{
    use RefreshDatabase;

    private function runTool(string $name, array $args, array $ids = []): array
    {
        $state = ['known_ids'=>$ids]; $drafts = [];
        return app(CatalogChatTools::class)->execute($name, $args, $state, $drafts);
    }

    private function staff(): void
    {
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
    }

    public function test_decimal_calculation_separates_currencies_and_preserves_unknowns_without_writes(): void
    {
        $this->staff();
        $a = Product::create(['name'=>'A','price'=>'0.10','currency'=>'RUB']);
        $b = Product::create(['name'=>'B','price'=>'2.20','currency'=>'USD']);
        $c = Product::create(['name'=>'C','price'=>null,'currency'=>'RUB']);
        $before = DB::table('products')->get()->toJson();
        $report = $this->runTool('calculate_catalog_price',['items'=>[
            ['product_id'=>$a->id,'quantity'=>3], ['product_id'=>$b->id,'quantity'=>2], ['product_id'=>$c->id,'quantity'=>1],
        ]],[$a->id,$b->id,$c->id]);
        $this->assertStringContainsString('0.30 RUB',$report['description']);
        $this->assertStringContainsString('4.40 USD',$report['description']);
        $this->assertStringContainsString('Полный итог недоступен',$report['description']);
        $this->assertSame($before, DB::table('products')->get()->toJson());
    }

    public function test_order_filters_exclude_drafts_and_use_inclusive_end_date(): void
    {
        $this->staff(); app(PrototypeSetup::class)->run();
        Order::factory()->create(['currency_code'=>'RUB','reference'=>'IN','placed_at'=>'2026-11-14 23:59:59','status'=>'prototype-completed','total'=>123]);
        Order::factory()->create(['currency_code'=>'RUB','reference'=>'OUT','placed_at'=>'2026-11-15 00:00:00']);
        Order::factory()->create(['currency_code'=>'RUB','reference'=>'DRAFT','placed_at'=>null]);
        $before = DB::table((new Order)->getTable())->get()->toJson();
        $report = $this->runTool('read_orders',['from'=>'2026-11-14','to'=>'2026-11-14','statuses'=>['prototype-completed']]);
        $this->assertStringContainsString('номер IN',$report['description']);
        $this->assertStringNotContainsString('номер OUT',$report['description']);
        $this->assertStringNotContainsString('номер DRAFT',$report['description']);
        $this->assertSame($before, DB::table((new Order)->getTable())->get()->toJson());
    }

    public function test_statistics_use_variant_identity_and_group_statuses(): void
    {
        $this->staff(); app(PrototypeSetup::class)->run();
        $p = Product::create(['name'=>'A','sku'=>'DUPLICATE']);
        $variant = ProductVariant::factory()->create();
        DB::table('commerce_product_links')->insert(['product_id'=>$p->id,'variant_id'=>$variant->id]);
        foreach (['prototype-completed'=>250,'prototype-cancelled'=>400] as $status=>$total) {
            $o = Order::factory()->create(['currency_code'=>'RUB','placed_at'=>'2026-11-14 12:00:00','status'=>$status]);
            OrderLine::factory()->create(['order_id'=>$o->id,'purchasable_id'=>$variant->id,'quantity'=>2,'total'=>$total]);
            OrderLine::factory()->create(['order_id'=>$o->id,'purchasable_id'=>99999,'quantity'=>99,'total'=>99999,'meta'=>['sku'=>'DUPLICATE']]);
        }
        $r = $this->runTool('product_order_statistics',['product_id'=>$p->id,'from'=>'2026-11-14','to'=>'2026-11-14'],[$p->id]);
        $this->assertStringContainsString('prototype-completed / RUB: заказов 1; количество 2',$r['description']);
        $this->assertStringContainsString('сумма строк 250',$r['description']);
        $this->assertStringContainsString('сумма строк 400',$r['description']);
        $this->assertStringNotContainsString('99999',$r['description']);
    }

    public function test_missing_link_is_unknown_not_zero(): void
    {
        $this->staff(); $p = Product::create(['name'=>'Unlinked']);
        $r = $this->runTool('product_order_statistics',['product_id'=>$p->id,'from'=>'2026-11-01','to'=>'2026-11-14'],[$p->id]);
        $this->assertStringContainsString('статистика недоступна',$r['description']);
    }

    public function test_exact_reference_reads_saved_lines_not_current_catalog_prices(): void
    {
        $this->staff(); app(PrototypeSetup::class)->run();
        $order = Order::factory()->create(['reference'=>'EXACT','currency_code'=>'RUB','placed_at'=>'2026-11-14 09:00:00']);
        OrderLine::factory()->create(['order_id'=>$order->id,'purchasable_id'=>9999,'description'=>'Historical snapshot','unit_price'=>123,'quantity'=>2,'total'=>246]);
        $r = $this->runTool('read_orders',['from'=>'2026-11-14','to'=>'2026-11-14','reference'=>'EXACT']);
        $this->assertStringContainsString('Historical snapshot',$r['description']);
        $this->assertStringContainsString('сохранённая сумма 246 RUB',$r['description']);
    }

    public function test_invalid_periods_and_quantities_are_rejected(): void
    {
        $this->staff();
        foreach ([['from'=>'2026-11-15','to'=>'2026-11-14'],['from'=>'2026-02-30','to'=>'2026-03-01'],['from'=>'2020-01-01','to'=>'2026-11-14']] as $period) {
            try { $this->runTool('read_orders',$period); $this->fail('Invalid period accepted'); }
            catch (ValidationException|\InvalidArgumentException $e) { $this->assertNotEmpty($e->getMessage()); }
        }
        foreach ([0,-1,1.5,1000001] as $quantity) {
            try { $this->runTool('calculate_catalog_price',['items'=>[['product_id'=>1,'quantity'=>$quantity]]],[1]); $this->fail('Invalid quantity accepted'); }
            catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
    }

    public function test_customer_cannot_use_commerce_tools(): void
    {
        $this->actingAs(User::factory()->create(['is_admin'=>false]));
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $this->runTool('read_orders',['from'=>'2026-11-01','to'=>'2026-11-14']);
    }

    public function test_order_policy_is_checked_separately_from_catalog_access(): void
    {
        $this->staff();
        Gate::policy(Order::class, DenyAssistantOrdersPolicy::class);
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $this->runTool('read_orders',['from'=>'2026-11-01','to'=>'2026-11-14']);
    }

    public function test_unknown_selection_and_unexpected_fields_are_rejected(): void
    {
        $this->staff(); $p = Product::create(['name'=>'A']);
        try {
            $this->runTool('calculate_catalog_price',['items'=>[['product_id'=>$p->id,'quantity'=>1]]]);
            $this->fail('Unselected product accepted');
        } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('найдите',$e->getMessage()); }
        $this->expectException(ValidationException::class);
        $this->runTool('read_orders',['from'=>'2026-11-01','to'=>'2026-11-14','sql'=>'DELETE FROM orders']);
    }

    public function test_chat_renders_server_report_without_second_model_calculation(): void
    {
        $this->staff(); $this->withoutVite(); Http::preventStrayRequests();
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'test-not-real','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions','ai.reg.model'=>'deepseek-v4.1-flash']);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'tool_calls','message'=>['content'=>null,'tool_calls'=>[
            ['id'=>'report_1','type'=>'function','function'=>['name'=>'read_orders','arguments'=>json_encode(['from'=>'2026-11-01','to'=>'2026-11-14'])]],
        ]]]]])]);
        $this->postJson('/admin/assistant/messages',['message'=>'Покажи заказы с 1 по 14 ноября 2026'])
            ->assertOk()->assertJsonPath('turns.0.cards.0.kind','report')
            ->assertJsonPath('turns.0.answer','Результат расчёта и чтения данных показан ниже.');
        Http::assertSentCount(1);
    }
}

class DenyAssistantOrdersPolicy
{
    public function viewAny(User $user): bool { return false; }
}
