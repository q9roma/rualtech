<?php
namespace App\Admin\Ai;

use App\Admin\Search\CatalogText;
use App\Models\{CatalogConversation, CatalogDescriptionBacklogItem, Product};
use Illuminate\Support\Facades\{Cache, DB, Gate};
use Illuminate\Support\Str;

/** A durable, conversation-owned queue. Generation still uses the normal chat pipeline. */
final class CatalogDescriptionBacklog {
    public const TYPE = 'description_backlog';

    public static function isCommand(string $message): bool {
        return (bool) preg_match('/(?:б[эе]клог|backlog).{0,40}описан|потоков\p{L}*.{0,30}описан|описан\p{L}*.{0,30}(?:поток|б[эе]клог)|(?:открой|покажи|собери).{0,25}(?:все\s+)?(?:карточки|товары)\s+без\s+описани/iu', $message);
    }

    public function activate(CatalogConversation $conversation, ?string $message = null): void {
        if ($conversation->type === self::TYPE) return;
        $state = $conversation->state ?? [];
        $turn = CatalogChat::answered(['user' => $message ?: 'Бэклог описаний',
            'answer' => 'Бэклог описаний открыт справа. Выберите товары для подготовки.', 'cards' => [], 'messages' => []]);
        $state['turns'] = array_slice([...($state['turns'] ?? []), $turn], -6);
        $conversation->fill(['type' => self::TYPE, 'state' => $state,
            'history' => [...($conversation->history ?? []), CatalogChat::visible(['turns' => [$turn]])[0]]])->save();
        $conversation->nameIfUntitled('Бэклог описаний');
    }

    public function page(CatalogConversation $conversation, string $filter, int $cursor, string $search): array {
        // Bounded pages; neither catalog text nor the full product list is sent to the model.
        $query = Product::query()->where('id', '>', $cursor)->orderBy('id');
        if ($search !== '') $query->search($search);
        if ($filter === 'processing') $query->whereIn('id', CatalogDescriptionBacklogItem::where('conversation_id', $conversation->id)->whereIn('status', ['queued', 'running', 'failed'])->select('product_id'));
        $products = []; $next = $cursor; $hasMore = false;
        $batchItems = collect(); $suppliers = collect(); $batchLast = 0;
        foreach ($query->lazyById(150) as $product) {
            if ($product->id > $batchLast) {
                $ids = (clone $query)->where('id', '>=', $product->id)->limit(150)->pluck('id');
                $batchLast = (int)$ids->last();
                $batchItems = CatalogDescriptionBacklogItem::where('conversation_id', $conversation->id)->whereIn('product_id', $ids)->get()->keyBy('product_id');
                $suppliers = DB::table('catalog_source_products')->whereIn('product_id', $ids)->where('source', 'supplier-price-32')
                    ->orderByDesc('updated_at')->orderByDesc('id')->get(['product_id','supplier_data'])->unique('product_id')->keyBy('product_id');
            }
            if (!Gate::allows('view', $product)) continue;
            $item = $batchItems->get($product->id);
            $supplier = json_decode($suppliers->get($product->id)?->supplier_data ?? '{}', true)['Описание'] ?? '';
            $origin = CatalogText::normalize($product->description) !== '' ? 'own' : (is_string($supplier) && CatalogText::normalize($supplier) !== '' ? 'supplier' : 'none');
            $ready = $item?->status === 'ready' && isset(($conversation->drafts ?? [])[$item->draft_token]);
            $group = $ready || $origin === 'own' ? 'ready' : ($origin === 'supplier' ? 'supplier' : 'missing');
            if ($filter !== 'processing' && $filter !== $group) continue;
            if (count($products) === 20) { $hasMore = true; break; }
            $status = $item?->status ?? 'idle';
            if ($item?->execution_id && in_array($status, ['queued', 'running'], true)) {
                try { $run = CatalogExecution::publicState(CatalogExecution::owned($item->execution_id, $conversation));
                    if ($run['status'] === 'running') $status = 'running';
                    if (in_array($run['status'], ['failed','expired','cancelled'], true)) $status = 'failed';
                } catch (\Throwable) { $status = 'failed'; }
            }
            $products[] = ['id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
                'existing_description' => $origin === 'own' ? CatalogText::normalize($product->description) : ($origin === 'supplier' ? CatalogText::normalize($supplier) : ''),
                'origin' => $origin, 'status' => $status, 'draft_token' => $ready ? $item->draft_token : null,
                'execution_id' => $item?->execution_id, 'error' => $status === 'failed' ? ($item?->error ?: 'Подготовка не завершена. Можно повторить.') : null,
                'url' => '/admin/products/'.$product->id.'/edit'];
            $next = $product->id;
        }
        $counts = CatalogDescriptionBacklogItem::where('conversation_id', $conversation->id)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        return ['conversation_id' => $conversation->id, 'type' => self::TYPE, 'items' => $products,
            'cursor' => $hasMore ? $next : null, 'has_more' => $hasMore,
            'queue' => ['pending' => (int)($counts['queued'] ?? 0) + (int)($counts['running'] ?? 0), 'ready' => (int)($counts['ready'] ?? 0), 'failed' => (int)($counts['failed'] ?? 0)]];
    }

    public function prepare(CatalogConversation $conversation, Product $product): CatalogDescriptionBacklogItem {
        Gate::authorize('update', $product);
        abort_unless($conversation->type === self::TYPE, 422, 'Сначала откройте бэклог описаний.');
        $item = Cache::lock('description-backlog:'.$conversation->id, 15)->block(3, function () use ($conversation, $product) {
            $item = CatalogDescriptionBacklogItem::firstOrCreate(['conversation_id' => $conversation->id, 'product_id' => $product->id]);
            if ($item->status === 'ready') return $item;
            if ($item->execution_id && in_array($item->status, ['queued','running'], true)) {
                try { if (!CatalogExecution::publicState(CatalogExecution::owned($item->execution_id, $conversation))['terminal']) return $item; }
                catch (\Throwable) {}
            }
            if ($item->status === 'failed' || $item->execution_id) $item->update(['status' => 'queued', 'execution_id' => null, 'error' => null]);
            return $item;
        });
        $this->dispatchNext($conversation);
        return $item->fresh();
    }

    public function dispatchNext(CatalogConversation $conversation): void {
        Cache::lock('description-backlog:'.$conversation->id, 15)->block(3, function () use ($conversation) {
            if ($conversation->type !== self::TYPE || !CatalogConversation::whereKey($conversation->id)->exists()) return;
            $current = CatalogExecution::current($conversation);
            if ($current && !$current['terminal']) return;
            $item = CatalogDescriptionBacklogItem::where('conversation_id', $conversation->id)->where('status', 'queued')->whereNull('execution_id')->orderBy('id')->first();
            if (!$item) return;
            $product = Product::find($item->product_id);
            if (!$product || !Gate::allows('update', $product)) { $item->update(['status' => 'failed', 'error' => 'Товар недоступен для подготовки.']); return; }
            $id = (string) Str::uuid();
            CatalogExecution::register($id, $conversation);
            $item->update(['execution_id' => $id, 'status' => 'queued', 'error' => null]);
            try { CatalogExecution::enqueue($id, $conversation, ['message' => 'Создай описание для этого товара', 'selected_product_ids' => [$product->id]]); }
            catch (\Throwable $error) { $item->update(['status' => 'failed', 'error' => 'Не удалось поставить подготовку в очередь. Повторите попытку.']); throw $error; }
        });
    }

    /** Reconnect recovers already requested work; it never retries a failed generation. */
    public function resume(CatalogConversation $conversation): void {
        foreach (CatalogDescriptionBacklogItem::where('conversation_id', $conversation->id)->whereIn('status',['queued','running'])->whereNotNull('execution_id')->get() as $item) {
            try { $terminal = CatalogExecution::publicState(CatalogExecution::owned($item->execution_id, $conversation))['terminal']; }
            catch (\Throwable) { $terminal = true; }
            if ($terminal) $this->afterExecution($conversation->id, $item->execution_id);
        }
        $this->dispatchNext($conversation);
    }

    public function afterExecution(string $conversationId, string $executionId): void {
        $conversation = CatalogConversation::find($conversationId);
        if (!$conversation || $conversation->type !== self::TYPE) return;
        try { if (!CatalogExecution::publicState(CatalogExecution::owned($executionId, $conversation))['terminal']) return; }
        catch (\Throwable) {}
        $item = CatalogDescriptionBacklogItem::where('conversation_id', $conversationId)->where('execution_id', $executionId)->first();
        if ($item) {
            $token = null;
            foreach ($conversation->history ?? [] as $turn) {
                if (($turn['execution_id'] ?? null) !== $executionId) continue;
                foreach ($turn['cards'] ?? [] as $card) {
                    if (($card['kind'] ?? '') !== 'draft' || (int)($card['product']['id'] ?? 0) !== (int)$item->product_id) continue;
                    parse_str(parse_url($card['url'] ?? '', PHP_URL_QUERY) ?? '', $params);
                    $candidate = $params['description_draft'] ?? null;
                    if ($candidate && trim($conversation->drafts[$candidate]['draft'] ?? '') !== '') $token = $candidate;
                }
            }
            $item->update($token ? ['status' => 'ready', 'draft_token' => $token, 'error' => null]
                : ['status' => 'failed', 'error' => 'Описание не подготовлено. Подробности — в ответе помощника.']);
        }
        $this->dispatchNext($conversation);
    }
}
