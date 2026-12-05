<?php
namespace App\Admin\Ai;

use App\Admin\Descriptions\DescriptionProviderException;

/** Server-only provider selection. Unknown providers never silently use another key. */
final class CatalogAiProvider
{
    public static function name(): string { return (string) config('ai.description_provider', 'demo'); }
    public static function option(string $key, mixed $default = null): mixed { return config('ai.'.self::name().'.'.$key, $default); }
    public static function label(): string { return self::name() === 'deepseek' ? 'DeepSeek' : 'REG.ru'; }
    public static function configured(): bool {
        return in_array(self::name(), ['reg', 'deepseek'], true) && trim((string) self::option('api_key')) !== '';
    }
    public static function endpoint(): string {
        $expected = match (self::name()) {
            'reg' => 'https://ai.reg.cloud/v1/chat/completions',
            'deepseek' => 'https://api.deepseek.com/chat/completions',
            default => null,
        };
        if (!$expected || self::option('endpoint') !== $expected || !self::configured())
            throw new DescriptionProviderException('Проверьте серверные настройки подключения ИИ.');
        return $expected;
    }
    public static function cacheIdentity(): array {
        return [self::name(), self::option('endpoint'), self::option('model'), hash('sha256', (string) self::option('api_key'))];
    }
    public static function publicInfo(): array {
        try {$search=array_map(fn($p)=>$p==='deepseek'?'DeepSeek':'Яндекс',CatalogSearchPolicy::providers());}
        catch(DescriptionProviderException){$search=[];}
        return ['name'=>self::name()==='deepseek'?'DeepSeek напрямую':(self::name()==='reg'?'DeepSeek через REG.ru':'ИИ не подключён'),
            'recipient'=>self::name()==='deepseek'?'DeepSeek':(self::name()==='reg'?'REG.ru':null),'search_order'=>$search];
    }
}
