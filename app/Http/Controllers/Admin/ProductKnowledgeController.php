<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Admin\Ai\CatalogKnowledge;
use App\Models\{Product,CatalogKnowledgeSource,CatalogKnowledgeGeneration};
use Illuminate\Support\Facades\Gate;
class ProductKnowledgeController extends Controller {
    public function __invoke(Product $product,CatalogKnowledge $knowledge) {
        Gate::authorize('view',$product);
        if(!$knowledge->enabled())return response()->json(['enabled'=>false,'sources'=>[]]);
        $rows=CatalogKnowledgeSource::with('document')->where('product_id',$product->id)->orderByDesc('id')->simplePaginate(20);
        $identity=$knowledge->identity($product);
        return response()->json(['enabled'=>true,'product_id'=>$product->id,'sources'=>array_map(function($r)use($identity){
            $status=$r->status;
            if($r->identity!==$identity)$status='identity_changed';
            elseif($r->status==='confirmed' && ($r->expires_at?->isPast() || $r->verifier_version!==config('catalog-knowledge.verifier_version')))$status='stale';
            return ['id'=>$r->id,'url'=>$r->url,'title'=>$r->title,'status'=>$status,'scope'=>$r->scope,
                'discovered_at'=>$r->discovered_at,'fetched_at'=>$r->fetched_at,'verified_at'=>$r->verified_at,'expires_at'=>$r->expires_at,
                'verified_identifier'=>$r->metadata['verified_identifier']??null,'excerpt'=>mb_substr($r->document?->text??'',0,600)];
        },$rows->items()),'next_page_url'=>$rows->nextPageUrl(),
        'generations'=>CatalogKnowledgeGeneration::where('product_id',$product->id)->where('user_id',auth()->id())->latest()->limit(10)->get()->map(fn($g)=>[
            'id'=>$g->id,'status'=>$g->status,'sent_at'=>$g->sent_at,'source_ids'=>$g->payload['source_ids']??[],
        ])]);
    }
}
