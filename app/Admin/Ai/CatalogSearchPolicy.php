<?php
namespace App\Admin\Ai;

use App\Admin\Descriptions\DescriptionProviderException;

final class CatalogSearchPolicy
{
    public static function providers(): array {
        $mode=config('catalog-research.mode','legacy');
        $providers=match($mode){
            'legacy'=>[config('catalog-research.provider','yandex')],
            'single'=>[config('catalog-research.single','deepseek')],
            'priority'=>config('catalog-research.priority',['deepseek','yandex']),
            default=>[],
        };
        if(!is_array($providers)||!$providers||array_filter($providers,fn($p)=>!in_array($p,['deepseek','yandex'],true)))
            throw new DescriptionProviderException('Неизвестная политика поиска. Разрешены только Яндекс и DeepSeek; проверьте серверные настройки.');
        return array_values(array_unique($providers));
    }
    public static function configured(string $provider): bool {
        return match($provider){
            'deepseek'=>trim((string)config('catalog-research.deepseek_key'))!=='',
            'yandex'=>trim((string)config('catalog-research.yandex_key'))!=='' && trim((string)config('catalog-research.yandex_folder'))!=='',
            default=>false,
        };
    }
    public static function active(): string { return request()->attributes->get('catalog_search_provider',self::providers()[0]); }
    public static function fingerprint(): string {
        return hash('sha256',json_encode([self::providers(),config('catalog-research.mode'),
            hash('sha256',(string)config('catalog-research.deepseek_key')),
            hash('sha256',(string)config('catalog-research.yandex_key')),config('catalog-research.yandex_folder')]));
    }
    public static function post(string $path,array $body): array {
        $provider=self::active();
        if(!self::configured($provider))throw new DescriptionProviderException('Поиск '.($provider==='yandex'?'Яндекса':'DeepSeek').' не настроен.');
        return $provider==='deepseek'?app(CatalogDeepSeekSearch::class)->post($path,$body):app(CatalogYandexSearch::class)->post($path,$body);
    }
}
