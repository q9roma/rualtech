<?php
namespace App\Http\Controllers\Admin;
use App\Admin\Ai\CatalogConversationOutline;
use App\Http\Controllers\Controller;
use App\Models\{CatalogConversation,Product};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
final class CatalogConversationOutlineController extends Controller {
    public function __invoke(Request $request,string $conversation,CatalogConversationOutline $outline) {
        Gate::authorize('viewAny',Product::class);
        $owned=CatalogConversation::where('user_id',$request->user()->id)->findOrFail($conversation);
        return response()->json($outline->build($owned));
    }
}
