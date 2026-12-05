<?php

namespace App\Admin\Descriptions;

final class DemoDescriptionGenerator implements DescriptionGenerator
{
    public function generate(array $facts): DescriptionDraft
    {
        $plain = fn (?string $value): string => trim(preg_replace('/\s+/u', ' ', strip_tags($value ?? '')));
        $name = $plain($facts['name']);
        $brand = $plain($facts['brand']);
        $specifications = collect($facts['specifications'])->map(fn (array $row) => [
            'name' => $plain($row['name']), 'value' => $plain($row['value']),
        ])->filter(fn (array $row) => $row['name'] !== '' && $row['value'] !== '')->values();
        $missing = [];
        if ($name === '') $missing[] = 'Укажите название товара.';
        if ($specifications->isEmpty()) $missing[] = 'Добавьте хотя бы одну характеристику с названием и значением.';
        $notice = 'Шаблонный режим: запрос к ИИ не выполнялся. Использованы только данные карточки. Проверьте текст перед применением.';
        if ($missing) return new DescriptionDraft('insufficient_data', '', 'demo', $notice, $missing);

        $lines = [$name];
        if ($brand !== '') $lines[] = 'Бренд: '.$brand.'.';
        $lines[] = "\nХарактеристики:";
        foreach ($specifications as $row) $lines[] = $row['name'].': '.$row['value'].'.';
        return new DescriptionDraft('ready', implode("\n", $lines), 'demo', $notice, [], 100, []);
    }
}
