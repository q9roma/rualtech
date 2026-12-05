<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\File;
use RuntimeException;

class CompanyRegistry
{
    public const INN = '5029287690';
    public const OGRN = '1245000090720';
    public const SOURCE = 'https://egrul.nalog.ru/';

    public function current(): ?array
    {
        foreach ([storage_path('app/company/registry.json'), resource_path('data/company-registry.json')] as $path) {
            if (!is_file($path)) continue;
            $data = json_decode(File::get($path), true);
            if (!is_array($data) || ($data['inn'] ?? '') !== self::INN || ($data['ogrn'] ?? '') !== self::OGRN) continue;
            $date = \DateTimeImmutable::createFromFormat('!d.m.Y', $data['registeredOn'] ?? '');
            if (!$date || $date->format('d.m.Y') !== $data['registeredOn'] || empty($data['checkedAt']) || empty($data['name'])) continue;
            return $data;
        }
        return null;
    }

    /** Public search interface, not a contracted API. Captcha is never bypassed. */
    public function refresh(): array
    {
        $cookies = new \GuzzleHttp\Cookie\CookieJar;
        $client = Http::withOptions(['cookies' => $cookies])->connectTimeout(10)->timeout(25);
        $search = $client->asForm()->post(self::SOURCE, ['query' => self::INN, 'region' => '', 'PreventChromeAutocomplete' => ''])->throw()->json();
        if (!empty($search['captchaRequired']) || empty($search['t']) || !preg_match('/^[A-Fa-f0-9]+$/', $search['t'])) {
            throw new RuntimeException('ФНС требует ручную проверку или изменила формат ответа. Сохранённые данные не изменены.');
        }
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $result = $client->get(self::SOURCE.'search-result/'.$search['t'], ['r' => (int) (microtime(true) * 1000)])->throw()->json();
            if (isset($result['rows'])) break;
            sleep(1);
        }
        $rows = array_values(array_filter($result['rows'] ?? [], fn ($row) => ($row['i'] ?? '') === self::INN && ($row['o'] ?? '') === self::OGRN && ($row['k'] ?? '') === 'ul'));
        if (count($rows) !== 1) throw new RuntimeException('ФНС не вернула единственное точное совпадение ИНН и ОГРН.');
        $row = $rows[0];
        $date = \DateTimeImmutable::createFromFormat('!d.m.Y', $row['r'] ?? '');
        if (!$date || $date->format('d.m.Y') !== $row['r'] || empty($row['n']) || !preg_match('/^\d{9}$/', $row['p'] ?? '')) {
            throw new RuntimeException('Неполные данные ФНС. Сохранённые данные не изменены.');
        }
        $data = ['inn' => self::INN, 'ogrn' => self::OGRN, 'kpp' => $row['p'], 'name' => $row['n'],
            'registeredOn' => $row['r'], 'region' => $row['rn'] ?? null,
            'terminatedOn' => $row['e'] ?? null, 'checkedAt' => now()->toIso8601String(), 'source' => self::SOURCE];
        $path = storage_path('app/company/registry.json');
        File::ensureDirectoryExists(dirname($path));
        File::replace($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        return $data;
    }
}
