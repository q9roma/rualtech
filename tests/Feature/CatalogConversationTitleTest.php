<?php

namespace Tests\Feature;

use App\Admin\Ai\CatalogConversationTitle;
use App\Models\{CatalogConversation, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogConversationTitleTest extends TestCase
{
    use RefreshDatabase;

    public function test_extracts_task_and_product_from_both_speakers(): void
    {
        $service = new CatalogConversationTitle;
        $this->assertSame('Описание: Canon i-SENSYS MF3010', $service->suggest([
            ['user' => 'Привет! Напиши, пожалуйста, описание этого товара', 'answer' => 'Подготовлено описание «Canon i-SENSYS MF3010».'],
        ]));
        $this->assertSame('Поиск: клавиатуру', $service->suggest([
            ['user' => 'Найти клавиатуру', 'answer' => 'Ответ'],
        ]));
        $this->assertSame('Описание: Epson L3250', $service->suggest([
            ['user' => 'Напиши описание', 'answer' => 'Какой товар?'],
            ['user' => 'Epson L3250', 'answer' => 'Готово'],
        ]));
    }

    public function test_skips_empty_service_and_tool_messages_and_bounds_unicode(): void
    {
        $service = new CatalogConversationTitle;
        $this->assertNull($service->suggest([
            ['user' => 'Привет', 'answer' => 'Здравствуйте! Чем могу помочь?'],
            ['user' => 'Ок', 'answer' => 'Ошибка: API timeout'],
            ['role' => 'tool', 'content' => 'Secret product'],
            ['user' => 'Поздняя тема'],
        ]));
        $title = $service->suggest([['user' => 'Описание '.str_repeat('Ж', 100), 'answer' => null]]);
        $this->assertLessThanOrEqual(64, mb_strlen($title));
        $this->assertTrue(mb_check_encoding($title, 'UTF-8'));
        $this->assertSame('Поиск: принтера', $service->suggest([['user' => 'Найти принтера', 'answer' => 'Не удалось связаться с Provider API'] ]));
        $this->assertNull($service->suggest([['user' => 'Добрый день!', 'answer' => 'Произошла ошибка подключения'] ]));
        $this->assertSame('Лазерный принтер Катюша', $service->suggest([['user' => 'Покажи этот товар', 'answer' => 'Товар «Лазерный принтер Катюша»'] ]));
    }

    public function test_refines_early_title_then_freezes_and_preserves_state(): void
    {
        $service = new CatalogConversationTitle;
        $c = $this->conversation();
        $c->update(['history' => [['user' => 'Напиши описание', 'answer' => '']]]);
        $service->update($c);
        $this->assertSame('Описание', $c->title);
        $c->update(['history' => [...$c->history, ['user' => 'Canon MF3010', 'answer' => 'Готово']]]);
        $service->update($c);
        $this->assertSame('Описание: Canon MF3010', $c->title);
        $c->update(['history' => [...$c->history, ['user' => 'Спасибо', 'answer' => '']]]);
        $service->update($c);
        $this->assertTrue($c->state['automatic_title']['locked']);
        $c->update(['history' => [...$c->history, ['user' => 'Сравни Samsung', 'answer' => '']]]);
        $service->update($c);
        $this->assertSame('Описание: Canon MF3010', $c->fresh()->title);
        $this->assertSame([42], $c->state['selection']);
    }

    public function test_preserves_manual_import_and_legacy_titles(): void
    {
        $service = new CatalogConversationTitle;
        $c = $this->conversation();
        $c->update(['history' => [['user' => 'Найти принтер', 'answer' => '']]]);
        $service->update($c);
        $service->rename($c, $c->title); // Even an identical explicit rename locks it.
        $this->assertTrue($c->state['automatic_title']['locked']);
        $c->update(['title' => 'Мой проект']);
        $service->update($c);
        $this->assertSame('Мой проект', $c->fresh()->title);
        foreach (['Прайс.xlsx', 'Старый диалог'] as $title) {
            $c->update(['title' => $title, 'state' => []]);
            $service->update($c);
            $this->assertSame($title, $c->fresh()->title);
        }
    }

    public function test_detects_external_rename_and_ignores_late_history_without_provenance(): void
    {
        $service = new CatalogConversationTitle;
        $c = $this->conversation();
        $c->update(['history' => [['user' => 'Найти принтер', 'answer' => '']]]);
        $service->update($c);
        CatalogConversation::whereKey($c->id)->update(['title' => 'Моё название']);
        $service->update($c); // Stale caller must not overwrite a newer manual title.
        $this->assertSame('Моё название', $c->fresh()->title);
        $c->update(['title' => 'Новый диалог', 'state' => [], 'history' => array_fill(0, 4, ['user' => 'Найти принтер'])]);
        $service->update($c);
        $this->assertSame('Новый диалог', $c->fresh()->title);
    }

    private function conversation(): CatalogConversation
    {
        return CatalogConversation::create(['user_id' => User::factory()->create()->id,
            'title' => 'Новый диалог', 'state' => ['selection' => [42]], 'history' => [], 'drafts' => []]);
    }
}
