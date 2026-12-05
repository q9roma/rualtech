<?php

namespace Tests\Feature;

use App\Admin\Descriptions\{DescriptionDraft, DescriptionGenerator};
use App\Models\{Product, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductDescriptionAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/products/description-draft';
    private function facts(): array { return ['name' => 'Клавиатура K1', 'brand' => 'Example', 'specifications' => [['name' => 'Интерфейс', 'value' => 'USB']]]; }
    private function staff(): void { $this->actingAs(User::factory()->create(['is_admin' => true])); }

    public function test_only_authorized_staff_can_prepare_a_draft(): void
    {
        $this->postJson(self::URL, $this->facts())->assertRedirect('/admin/login');
        $this->actingAs(User::factory()->create(['is_admin' => false]))->postJson(self::URL, $this->facts())->assertForbidden();
        $this->staff();
        Gate::before(fn () => false);
        $this->postJson(self::URL, $this->facts())->assertForbidden();
    }

    public function test_demo_is_deterministic_uses_unsaved_facts_and_never_saves_or_calls_http(): void
    {
        Http::preventStrayRequests();
        $this->staff();
        $product = Product::create(['name' => 'Старое название', 'description' => 'Существующее описание']);
        $original = $product->refresh()->getAttributes();
        $facts = [...$this->facts(), 'product_id' => $product->id, 'description' => 'Не использовать', 'api_key' => 'ignored'];
        $first = $this->postJson(self::URL, $facts)->assertOk()->assertJsonPath('mode', 'demo')->assertJsonPath('status', 'ready');
        $this->assertSame("Клавиатура K1\nБренд: Example.\n\nХарактеристики:\nИнтерфейс: USB.", $first->json('draft'));
        $this->assertStringContainsString('Шаблонный режим', $first->json('notice'));
        $this->assertNotEmpty($first->json('answered_at'));
        $again = $this->postJson(self::URL, $facts)->assertOk()->json();
        unset($again['answered_at']);$stable = $first->json();unset($stable['answered_at']);
        $this->assertSame($stable, $again);
        $this->assertSame($original, $product->fresh()->getAttributes());
        Http::assertNothingSent();
        $this->put('/admin/products/'.$product->id, ['name' => $product->name, 'description' => $first->json('draft').' Отредактировано.'])->assertSessionHasNoErrors();
        $this->assertSame($first->json('draft').' Отредактировано.', $product->fresh()->description);
    }

    public function test_missing_facts_do_not_produce_invented_description(): void
    {
        $this->staff();
        $this->postJson(self::URL, ['name' => 'Клавиатура', 'brand' => 'Example', 'specifications' => []])->assertOk()->assertJsonPath('status', 'insufficient_data')->assertJsonPath('draft', '')->assertJsonCount(1, 'missing');
        $this->postJson(self::URL, ['name' => '<b></b>', 'specifications' => []])->assertOk()->assertJsonCount(2, 'missing');
        $this->assertDatabaseCount('products', 0);
    }

    public function test_request_bounds_and_characteristic_shape_are_validated(): void
    {
        $this->staff();
        foreach ([
            ['name' => ['bad']], ['name' => str_repeat('x',256)], ['brand' => str_repeat('x',256)],
            ['specifications' => 'invalid'], ['specifications' => [['name'=>'RAM','value'=>'']]],
            ['specifications' => [['name'=>'RAM','value'=>'16','unexpected'=>'yes']]],
            ['specifications' => array_fill(0,101,['name'=>'RAM','value'=>'16'])],
            ['specifications' => array_fill(0,10,['name'=>'RAM','value'=>str_repeat('x',2000)])],
        ] as $invalid) $this->postJson(self::URL, [...$this->facts(), ...$invalid])->assertUnprocessable();
        $this->postJson(self::URL, [...$this->facts(), 'product_id' => 999999])->assertNotFound();
    }

    public function test_generator_can_be_replaced_and_failures_are_safe(): void
    {
        $this->staff();
        $this->app->instance(DescriptionGenerator::class, new class implements DescriptionGenerator {
            public function generate(array $facts): DescriptionDraft { return new DescriptionDraft('ready', $facts['name'], 'ai', 'Тестовый провайдер'); }
        });
        $this->postJson(self::URL, $this->facts())->assertOk()->assertJsonPath('mode', 'ai')->assertJsonPath('draft', 'Клавиатура K1');
        $this->app->instance(DescriptionGenerator::class, new class implements DescriptionGenerator {
            public function generate(array $facts): DescriptionDraft { throw new \RuntimeException('private provider detail'); }
        });
        $this->postJson(self::URL, $this->facts())->assertStatus(503)->assertDontSee('private provider detail');
    }
}
