<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{CatalogConversation, Product};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Gate, DB};

class CatalogChatDraftController extends Controller
{
    public function update(Request $request, string $conversation, string $draft)
    {
        return $this->persist($request, $conversation, $draft, false);
    }

    public function show(Request $request, string $conversation, string $draft)
    {
        Gate::authorize('viewAny', Product::class);
        $record = CatalogConversation::where('user_id', $request->user()->id)->findOrFail($conversation);
        $candidate = $record->drafts[$draft] ?? null;
        abort_unless(is_array($candidate), 404);
        $product = Product::findOrFail($candidate['product_id']);
        Gate::authorize('update', $product);
        return response()->json(['draft'=>$candidate['draft'], 'product_id'=>$product->id, 'product_version'=>hash('sha256', (string)$product->description), 'applied'=>$candidate['draft'] === (string)$product->description]);
    }

    public function apply(Request $request, string $conversation, string $draft)
    {
        return $this->persist($request, $conversation, $draft, true);
    }

    private function persist(Request $request, string $conversation, string $draft, bool $apply)
    {
        Gate::authorize('viewAny', Product::class);
        $data = $request->validate(['product_id'=>['required','integer'], 'draft'=>['required','string','max:20000'], 'original'=>['required','string','max:20000']]);
        if ($apply) $data += $request->validate(['product_version'=>['required','string','size:64']]);
        $record = CatalogConversation::where('user_id', $request->user()->id)->findOrFail($conversation);
        $lock = Cache::lock('catalog-conversation-'.$record->id, 100);
        if (!$lock->get()) return response()->json(['message'=>'Дождитесь завершения текущего запроса.'], 409);
        try {
            $record->refresh();
            $drafts = $record->drafts;
            $candidate = $drafts[$draft] ?? null;
            abort_unless(is_array($candidate) && (int)$candidate['product_id'] === (int)$data['product_id'], 404);
            Gate::authorize('update', Product::findOrFail($candidate['product_id']));
            if ($candidate['draft'] !== $data['original']) return response()->json(['message'=>'Черновик изменён в другом окне. Закройте редактор и обновите диалог. Ваш текст можно скопировать.'], 409);
            if($candidate['draft']!==$data['draft']){
                $drafts[$draft]['assessment']=[...($candidate['assessment']??['version'=>1,'text'=>$candidate['draft'],'claims'=>[]]),'state'=>'stale'];
                $drafts[$draft]['confidence']=null;
                $drafts[$draft]['uncertain']=[];
            }
            $drafts[$draft]['draft'] = $data['draft'];
            // A saved manual version becomes the current draft, including edits to older cards.
            $updated=$drafts[$draft];unset($drafts[$draft]);$drafts[$draft]=$updated;
            $replace = function (array $turns) use ($draft, $data, $drafts): array {
                foreach ($turns as &$turn) foreach ($turn['cards'] as &$card) {
                    parse_str(parse_url($card['url'] ?? '', PHP_URL_QUERY) ?? '', $query);
                    if (($query['description_draft'] ?? null) === $draft && (int)($card['product']['id'] ?? 0) === (int)$data['product_id']) {$card['draft'] = $data['draft'];$card['assessment']=$drafts[$draft]['assessment']??null;$card['confidence']=null;$card['uncertain']=[];}
                }
                return $turns;
            };
            $state = $record->state;
            $state['turns'] = $replace($state['turns'] ?? []);
            $version = DB::transaction(function () use ($apply, $candidate, $data, $record, $drafts, $replace, $state) {
                $product = Product::whereKey($candidate['product_id'])->lockForUpdate()->firstOrFail();
                Gate::authorize('update', $product);
                if ($apply) {
                    abort_unless(hash_equals(hash('sha256', (string)$product->description), $data['product_version']), 409, 'Описание товара изменилось. Закройте редактор и откройте снова перед сохранением.');
                    $product->update(['description'=>$data['draft']]);
                }
                $record->fill(['drafts'=>$drafts, 'history'=>$replace($record->history), 'state'=>$state])->save();
                return hash('sha256', (string)$product->description);
            });
            return response()->json(['draft'=>$data['draft'], 'product_id'=>$candidate['product_id'], 'applied'=>$apply, 'product_version'=>$version]);
        } finally { $lock->release(); }
    }
}
