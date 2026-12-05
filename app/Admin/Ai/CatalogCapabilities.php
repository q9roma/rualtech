<?php
namespace App\Admin\Ai;

use App\Admin\Resources;
use App\Admin\Search\CatalogProductQuery;
use App\Models\Product;
use Illuminate\Support\Facades\Gate;

/** Inventory, tool exposure and honest fallback share this contract. */
final class CatalogCapabilities
{
    public static function entries(): array
    {
        $rows=[];
        foreach (Resources::MODELS as $module=>$model) $rows[$module]=[
            'module'=>$module,'label'=>Resources::LABELS[$module], 'model'=>$model,'ability'=>'viewAny',
            'coverage'=>'ui_only','tools'=>[],'result'=>'navigation','route'=>'/admin/'.$module,
            'limitations'=>['Действия этого раздела пока выполняются через интерфейс.']];
        $extra=[
            'product-editing'=>['Редактирование товаров','/admin/products',['prepare_description','revise_description','prepare_specifications'],'draft','Остальные поля, удаление и публикация — через интерфейс; массовая запись не поддерживается.'],
            'descriptions'=>['Описания и знания','/admin/assistant',['prepare_description','revise_description','search_product_sources'],'draft','Подготовка черновика; сохранение выполняет редактор.'],
            'specifications'=>['Характеристики','/admin/products',['prepare_specifications'],'proposal','Подготовка и ручное применение. Типизированное сравнение и массовое исправление пока недоступны.'],
            'orders'=>['Заказы','/admin/orders',['read_orders','product_order_statistics'],'report','Чтение ограничено периодом; изменение статуса доступно в интерфейсе.'],
            'prices'=>['Прайсы','/admin/catalog-prices',['answer_import_questions','set_import_brand','calculate_catalog_price'],'report','Разбор и выбор бренда; применение и публикация только через интерфейс.'],
            'photos'=>['Фотографии','/admin/catalog-photo-queue',[],'navigation','Модерация фото только через интерфейс.'],
            'history'=>['История товара','/admin/products',[],'navigation','История доступна в карточке товара.'],
            'finder'=>['Подбор','/admin/product-finder',['search_products'],'products','Точные фильтры; семантическое сравнение не реализовано.'],
            'dashboard'=>['Обзор','/admin',[],'navigation','Единого инструмента управленческого обзора пока нет.'],
            'notifications'=>['Уведомления','/admin/notifications',[],'navigation','Чтение и управление уведомлениями через интерфейс.'],
            'assistant'=>['Помощник','/admin/assistant',['list_capabilities','capability_limit'],'capabilities','Не выполняет произвольный SQL и неподдерживаемые действия.'],
            'auth'=>['Вход и оболочка','/admin/login',[],'navigation','Пароли никогда не передаются модели.'],
        ];
        foreach($extra as $key=>[$label,$route,$tools,$result,$limitation]) $rows[$key]=['module'=>$key,'label'=>$label,
            'model'=>$key==='orders'?\Lunar\Models\Order::class:Product::class,'ability'=>'viewAny',
            'coverage'=>$tools?'partial':'ui_only','tools'=>$tools,'result'=>$result,'route'=>$route,'limitations'=>[$limitation]];
        $rows['products']=array_replace($rows['products'],['coverage'=>'partial',
            'tools'=>['search_products','read_product','prepare_description','revise_description','search_product_sources','prepare_specifications'],
            'result'=>'products_or_draft','limitations'=>['Изменения применяются через интерфейс.']]);
        return array_values($rows);
    }

    public static function available(): array
    {
        if (!auth()->user()?->is_admin) return [];
        return array_values(array_filter(self::entries(),fn($r)=>Gate::allows($r['ability'],$r['model'])));
    }

    public static function definitions(): array
    {
        $names=array_unique(array_merge(...array_column(self::available(),'tools')));
        $definitions=CatalogChatTools::baseDefinitions();
        $tool=fn($name,$description,$properties)=>['type'=>'function','function'=>['name'=>$name,'description'=>$description,
            'parameters'=>['type'=>'object','properties'=>(object)$properties,'additionalProperties'=>false]]];
        $definitions[]=$tool('list_capabilities','Показать реальные возможности, ограничения и маршруты разделов админки.',[]);
        $definitions[]=$tool('capability_limit','Вернуть честное ограничение для неподдерживаемого условия или действия. Не подменять его широким поиском.', ['module'=>['type'=>'string'],'request'=>['type'=>'string','maxLength'=>300]]);
        foreach($definitions as &$definition) if($definition['function']['name']==='search_products') {
            $properties=['query'=>['type'=>'string','maxLength'=>200],'without_description'=>['type'=>'boolean'],
                'description_presence'=>['type'=>'string','enum'=>CatalogProductQuery::PRESENCE],
                'brand'=>['type'=>'string'],'category_id'=>['type'=>'integer'],'is_active'=>['type'=>'boolean'],
                'source'=>['type'=>'string','enum'=>array_keys(\App\Admin\CatalogPresence::SOURCES)],
                'current_price'=>['type'=>'string','enum'=>['present','absent']],
                'price_min'=>['type'=>'number'],'price_max'=>['type'=>'number'],'currency'=>['type'=>'string'],
                'sort'=>['type'=>'string','enum'=>CatalogProductQuery::SORTS],'direction'=>['type'=>'string','enum'=>['asc','desc']],
                'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>5]];
            $definition['function']['parameters']['properties']=$properties;
            $definition['function']['description']='Типизированный поиск товаров. Заполненность: description_presence; Цена только с валютой. Для неподдерживаемого условия вызови capability_limit, не выполняй широкий поиск. query содержит только буквальные слова товара.';
        }
        unset($definition);
        return array_values(array_filter($definitions,fn($d)=>in_array($d['function']['name'],$names,true)));
    }

    public static function hint(): string
    {
        return ' Реестр возможностей: '.json_encode(self::available(),JSON_UNESCAPED_UNICODE).'. Для вопроса о возможностях используй list_capabilities. Неподдерживаемое условие возвращай через capability_limit; не игнорируй фильтры.';
    }

    public static function limitation(string $module,string $request): array
    {
        $entry=collect(self::available())->firstWhere('module',$module);
        return ['kind'=>'report','status'=>'unsupported','capability'=>$entry['module']??null,
            'requested'=>mb_substr($request,0,300),'executed'=>false,'route'=>$entry['route']??null,
            'limitations'=>$entry['limitations']??['Возможность недоступна.'],
            'note'=>'Это условие или действие не поддерживается помощником. Выборка не выполнялась.'.($entry?' Откройте раздел «'.$entry['label'].'»: '.$entry['route']:'')];
    }
}
