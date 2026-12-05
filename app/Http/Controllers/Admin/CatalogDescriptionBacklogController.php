<?php
namespace App\Http\Controllers\Admin;

use App\Admin\Ai\{CatalogDescriptionBacklog, CatalogExecution};
use App\Http\Controllers\Controller;
use App\Models\{CatalogConversation, Product};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Gate};

final class CatalogDescriptionBacklogController extends Controller {
    private function owned(Request $request, string $id): CatalogConversation {
        Gate::authorize('viewAny', Product::class);
        return CatalogConversation::where('user_id', $request->user()->id)->findOrFail($id);
    }
    public function open(Request $request, string $conversation, CatalogDescriptionBacklog $backlog) {
        $request->validate(['message' => 'nullable|string|max:1000']);
        $chat = $this->owned($request, $conversation);
        CatalogExecution::whileIdle($chat, function () use ($chat, $request, $backlog) {
            Cache::lock('catalog-conversation-'.$chat->id, 15)->block(3, function () use ($chat, $request, $backlog) {
                $chat->refresh(); $backlog->activate($chat, $request->input('message'));
            });
        });
        return response()->json(['conversation_id' => $chat->id, 'type' => $chat->type]);
    }
    public function index(Request $request, string $conversation, CatalogDescriptionBacklog $backlog) {
        $chat = $this->owned($request, $conversation);
        abort_unless($chat->type === CatalogDescriptionBacklog::TYPE, 404);
        $data = $request->validate(['filter' => 'sometimes|in:missing,supplier,ready,processing', 'cursor' => 'nullable|integer|min:0', 'search' => 'nullable|string|max:200']);
        return response()->json($backlog->page($chat, $data['filter'] ?? 'missing', (int)($data['cursor'] ?? 0), trim($data['search'] ?? '')));
    }
    public function prepare(Request $request, string $conversation, Product $product, CatalogDescriptionBacklog $backlog) {
        $chat = $this->owned($request, $conversation);
        $item = $backlog->prepare($chat, $product);
        return response()->json(['conversation_id' => $chat->id, 'product_id' => $product->id, 'status' => $item->status, 'execution_id' => $item->execution_id], 202);
    }
    public function resume(Request $request, string $conversation, CatalogDescriptionBacklog $backlog) {
        $chat = $this->owned($request, $conversation);
        abort_unless($chat->type === CatalogDescriptionBacklog::TYPE, 404);
        $backlog->resume($chat);
        return response()->json(['conversation_id'=>$chat->id]);
    }
}
