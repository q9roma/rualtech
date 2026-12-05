<?php

namespace App\Admin\Ai;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Gate, Validator};
use Lunar\Models\{Order, OrderLine, ProductVariant};

/** Read-only business tools. Decimal arithmetic stays on the server. */
final class CatalogCommerceTools
{
    public const NAMES = ['read_orders', 'product_order_statistics', 'calculate_catalog_price'];

    public static function definitions(): array
    {
        $period = ['from'=>['type'=>'string','description'=>'Начальная дата YYYY-MM-DD, включительно, UTC'],
            'to'=>['type'=>'string','description'=>'Конечная дата YYYY-MM-DD, включительно, UTC'],
            'statuses'=>['type'=>'array','minItems'=>1,'maxItems'=>20,'items'=>['type'=>'string'],'description'=>'Точные статусы. Если не задано, все статусы, включая отменённые; это не оплаченные продажи.']];
        $specs = [
            ['read_orders','Прочитать размещённые заказы за явный период (до 366 дней). Не изменяет заказы. До 10 заказов, можно указать точный номер reference.', $period + ['reference'=>['type'=>'string','maxLength'=>100]], ['from','to']],
            ['product_order_statistics','Статистика позиций выбранной карточки по размещённым заказам за явный период. Суммы по статусам и валютам, не прибыль и не подтверждение оплаты.', $period + ['product_id'=>['type'=>'integer']], ['product_id','from','to']],
            ['calculate_catalog_price','Рассчитать количества × текущие цены выбранных карточек. Не импортирует файл и не меняет данные. Не добавляет налоги, скидки, маржу или доставку. Количества — целые единицы каталога.', ['items'=>['type'=>'array','minItems'=>1,'maxItems'=>10,'items'=>['type'=>'object','properties'=>['product_id'=>['type'=>'integer'],'quantity'=>['type'=>'integer','minimum'=>1,'maximum'=>1000000]],'required'=>['product_id','quantity'],'additionalProperties'=>false]]], ['items']],
        ];
        return array_map(fn($s)=>['type'=>'function','function'=>['name'=>$s[0],'description'=>$s[1], 'parameters'=>['type'=>'object','properties'=>$s[2],'required'=>$s[3],'additionalProperties'=>false]]], $specs);
    }

    public function execute(string $name, array $args, array $state): array
    {
        Gate::authorize('viewAny', Product::class);
        if ($name === 'calculate_catalog_price') return $this->calculate($args, $state);
        Gate::authorize('viewAny', Order::class);
        $stats = $name === 'product_order_statistics';
        $data = Validator::make(['args'=>$args], [
            'args'=>['required', $stats ? 'array:from,to,statuses,product_id' : 'array:from,to,statuses,reference'],
            'args.from'=>['required','date_format:Y-m-d'], 'args.to'=>['required','date_format:Y-m-d','after_or_equal:args.from'],
            'args.statuses'=>['sometimes','array','min:1','max:20'], 'args.statuses.*'=>['required','string','max:100'],
            'args.product_id'=>[$stats ? 'required' : 'prohibited','integer','min:1'], 'args.reference'=>['sometimes','string','max:100'],
        ])->validate()['args'];
        $from = CarbonImmutable::parse($data['from'], 'UTC')->startOfDay();
        $until = CarbonImmutable::parse($data['to'], 'UTC')->addDay()->startOfDay();
        if ($from->diffInDays($until) > 366) throw new \InvalidArgumentException('Укажите период не более 366 дней.');
        $query = Order::whereNotNull('placed_at')->where('placed_at','>=',$from)->where('placed_at','<',$until);
        if (isset($data['statuses'])) $query->whereIn('status', $data['statuses']);
        $heading = "Период: {$data['from']} — {$data['to']} включительно (UTC, placed_at). Статусы: ".implode(', ', $data['statuses'] ?? ['все, включая отменённые']).'.';
        if ($stats) {
            $product = $this->product($data['product_id'], $state);
            $variant = DB::table('commerce_product_links')->where('product_id',$product->id)->value('variant_id');
            if (!$variant) return $this->report($heading."\nКарточка №{$product->id}: связь с вариантом заказа отсутствует; статистика недоступна, это не нулевые продажи.");
            $orderTable = (new Order)->getTable(); $lineTable = (new OrderLine)->getTable();
            $groups = DB::table($lineTable.' as l')->joinSub($query->select('id','status','currency_code'),'o','o.id','=','l.order_id')
                ->where('l.purchasable_id',$variant)->where('l.purchasable_type',(new ProductVariant)->getMorphClass())
                ->selectRaw('o.status, o.currency_code, COUNT(DISTINCT o.id) as orders_count, COUNT(*) as lines_count, SUM(l.quantity) as quantity, SUM(l.total) as total_minor, COUNT(l.total) as priced_lines, COUNT(l.quantity) as quantified_lines')
                ->groupBy('o.status','o.currency_code')->orderBy('o.status')->orderBy('o.currency_code')->get();
            $rows = [$heading, "Карточка №{$product->id}. Источник: {$orderTable} + {$lineTable}, commerce_product_links; связь по ID варианта и типу, не по артикулу."];
            foreach ($groups as $g) $rows[] = "{$g->status} / ".($g->currency_code ?: 'валюта неизвестна').": заказов {$g->orders_count}; количество ".($g->quantified_lines == $g->lines_count ? $g->quantity : 'неполное')." единиц заказа; сумма строк ".($g->priced_lines == $g->lines_count ? (string)$g->total_minor : 'неполная').' в минимальных денежных единицах валюты (Lunar).';
            if ($groups->isEmpty()) $rows[] = 'В этом периоде и фильтре связанных позиций заказов не найдено.';
            $rows[] = 'Суммы сохранены в заказах; не являются прибылью, оплатой или выручкой за вычетом возвратов. Статусы не объединены.';
            return $this->report(implode("\n", $rows));
        }
        if (isset($data['reference'])) $query->where('reference',$data['reference']);
        $orders = $query->orderByDesc('placed_at')->orderByDesc('id')->limit(11)->get();
        $rows = [$heading, 'Источник: '.(new Order)->getTable().'; только размещённые заказы. Номер: '.($data['reference'] ?? 'любой').'.'];
        foreach ($orders->take(10) as $order) {
            Gate::authorize('view', $order);
            $rows[] = "№{$order->id}, номер {$order->reference}, {$order->status}, {$order->placed_at}: ".($order->getRawOriginal('total') ?? 'неизвестно').' '.($order->currency_code ?: 'валюта неизвестна').' в минимальных денежных единицах (Lunar).';
            if (isset($data['reference'])) {
                $lines = $order->lines()->orderBy('id')->limit(21)->get();
                foreach ($lines->take(20) as $line) $rows[] = "  Позиция №{$line->id}: ".mb_substr($line->description,0,160).'; количество '.($line->getRawOriginal('quantity') ?? 'неизвестно').'; unit_quantity '.($line->getRawOriginal('unit_quantity') ?? 'неизвестно').'; цена единицы '.($line->getRawOriginal('unit_price') ?? 'неизвестно').'; сохранённая сумма '.($line->getRawOriginal('total') ?? 'неизвестно').' '.($order->currency_code ?: 'валюта неизвестна').' в минимальных денежных единицах.';
                if ($lines->count() > 20) $rows[] = '  Показаны первые 20 позиций; полный состав — в карточке заказа.';
            }
        }
        if ($orders->isEmpty()) $rows[] = 'Размещённых заказов по фильтру не найдено.';
        if ($orders->count() > 10) $rows[] = 'Показаны последние 10 заказов; сузьте период или укажите номер.';
        return $this->report(implode("\n",$rows));
    }

    private function product(int $id, array $state): Product
    {
        if (!in_array($id, $state['known_ids'] ?? [], true)) throw new \InvalidArgumentException('Сначала найдите или прикрепите карточку товара.');
        $product = Product::findOrFail($id); Gate::authorize('view', $product);
        return $product;
    }

    private function calculate(array $args, array $state): array
    {
        $data = Validator::make(['args'=>$args], ['args'=>['required','array:items'],'args.items'=>['required','array','min:1','max:10'],
            'args.items.*'=>['array:product_id,quantity'],'args.items.*.product_id'=>['required','integer','min:1','distinct'],
            'args.items.*.quantity'=>['required','integer','min:1','max:1000000']])->validate()['args'];
        $rows = ['Источник: products.price / currency на '.now('UTC')->toIso8601String().'. Расчёт текущей цены, не исторического файла прайса. Количество — единицы каталога; упаковки не пересчитываются.'];
        $totals = []; $missing = false;
        foreach ($data['items'] as $item) {
            $p = $this->product((int)$item['product_id'], $state);
            if ($p->price === null || !preg_match('/^\d+(?:\.\d{1,2})?$/D', $p->price) || !preg_match('/^[A-Z]{3}$/D', (string)$p->currency)) {
                $missing = true; $rows[] = "№{$p->id}: цена или валюта отсутствует/некорректна; сумма неизвестна."; continue;
            }
            $sum = bcmul($p->price, (string)$item['quantity'], 2);
            $totals[$p->currency] = bcadd($totals[$p->currency] ?? '0', $sum, 2);
            $rows[] = "№{$p->id}: {$item['quantity']} × {$p->price} {$p->currency} = {$sum} {$p->currency}. Остаток (исходное значение): ".($p->stock_free ?? 'неизвестен').'.';
        }
        foreach ($totals as $currency=>$sum) $rows[] = ($missing ? 'Частичная сумма известных строк' : 'Итого').": {$sum} {$currency}.";
        if ($missing) $rows[] = 'Полный итог недоступен: неизвестные значения не заменены нулями.';
        $rows[] = 'Валюты не конвертируются. Налоги, скидки, доставка и наценка не добавлены; их правила не заданы. Доступность и резерв не гарантируются. Данные не изменены.';
        return $this->report(implode("\n", $rows));
    }

    private function report(string $text): array
    {
        return ['kind'=>'report','description'=>$text];
    }
}
