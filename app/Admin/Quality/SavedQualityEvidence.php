<?php
namespace App\Admin\Quality;

use App\Admin\Ai\CatalogEvidencePolicy;
use App\Models\{Product,CatalogKnowledgeSource};

/** Read only authenticated current receipts. Never discover/revalidate manufacturers over HTTP. */
final class SavedQualityEvidence
{
    public function sources(Product $p): array
    {
        if(!config('catalog-knowledge.enabled'))return [];
        $policy=app(CatalogEvidencePolicy::class);$sources=[];
        $rows=CatalogKnowledgeSource::with('document')->where('product_id',$p->id)->where('identity',$policy->identity($p))
            ->where('status','confirmed')->where('verifier_version',config('catalog-knowledge.verifier_version'))->where('expires_at','>',now())
            ->latest('fetched_at')->limit(30)->get();
        foreach($rows as $r){
            if(!$r->document)continue;
            $s=[...$r->metadata,'product_id'=>$p->id,'sku'=>$p->sku,'url'=>$r->url,'title'=>$r->title,'text'=>$r->document->text,
                'identity_only'=>$r->metadata['identity_only']??false,'scope'=>$r->scope,'unambiguous_identity'=>true,'knowledge_id'=>$r->id,
                'identity_fingerprint'=>$r->identity,'fetched_at'=>$r->fetched_at->toIso8601String(),'expires_at'=>$r->expires_at->toIso8601String()];
            if($policy->sealed($s))$sources[(string)$r->id]=$s;
        }
        // The sealed branch still applies current identity, expiry and isolation checks, without network fallback.
        return $policy->bundle($policy->admit($p,$sources)['accepted']);
    }
}
