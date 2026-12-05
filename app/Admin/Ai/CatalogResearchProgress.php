<?php
namespace App\Admin\Ai;

use App\Models\Product;

final class CatalogResearchProgress
{
    private const BUCKETS=['research_sources','research_candidates','research_family_candidates','research_model_candidates'];
    public static function restore(Product $product,array &$state):void
    {
        if(request()->attributes->get('catalog_description_refresh_sources'))return;
        $saved=$state['research_memory'][$product->id]??null;
        if(!$saved || ($saved['expires_at']??0)<=time() || ($saved['identity']??'')!==app(CatalogEvidencePolicy::class)->identity($product))return;
        foreach(self::BUCKETS as $bucket)$state[$bucket]=array_filter($state[$bucket]??[],fn($row)=>(int)($row['product_id']??0)===(int)$product->id)+($saved['buckets'][$bucket]??[]);
        if(isset($saved['summary']))$state['generative_summaries'][$product->id]=$saved['summary'];
        $state['research_resume'][$product->id]=array_intersect_key($saved,array_flip(['identity','expires_at']));
    }

    /** Persist only research, never in-flight turns or an unverified draft as a final answer. */
    private static function persist(array $state):void
    {
        $id=$state['conversation_id']??null;
        if(!$id || !auth()->id())return;
        \Illuminate\Support\Facades\DB::transaction(function()use($id,$state){
            $c=\App\Models\CatalogConversation::where('user_id',auth()->id())->lockForUpdate()->find($id);
            if(!$c)return;
            $saved=$c->state;
            $saved['research_memory']=$state['research_memory']??[];
            $c->update(['state'=>$saved]);
        });
    }
    public static function draftReady(Product $product,array $state):bool
    {
        return (bool)preg_match('/описан|черновик/iu',(string)request()->attributes->get('catalog_user_instruction',''))
            && self::hasMaterial($product,$state);
    }
    public static function hasMaterial(Product $product,array $state):bool
    {
        foreach(['research_sources','research_candidates','research_family_candidates','research_model_candidates'] as $bucket)
            foreach($state[$bucket]??[] as $row){
                if((int)($row['product_id']??0)!==(int)$product->id)continue;
                $text=(string)($row['text']??$row['excerpt']??'');
                if(mb_strlen(trim($text))<80 || ($row['identity_only']??false))continue;
                if(CatalogIdentity::matches((string)$product->sku,$text) && !CatalogIdentity::hasOtherVariants((string)$product->sku,$text))return true;
            }
        return false;
    }

    public static function remember(Product $product,array &$state):void
    {
        \Illuminate\Support\Facades\Gate::authorize('view',$product);
        $buckets=[];
        foreach(self::BUCKETS as $bucket)$buckets[$bucket]=array_filter($state[$bucket]??[],fn($row)=>(int)($row['product_id']??0)===(int)$product->id);
        $summary=$state['generative_summaries'][$product->id]??null;
        if(!array_filter($buckets) && !$summary)return;
        $identity=app(CatalogEvidencePolicy::class)->identity($product);
        $old=$state['research_memory'][$product->id]??[];
        // Reuse must not renew the original freshness window indefinitely.
        $expires=($old['identity']??null)===$identity && ($old['buckets']??null)===$buckets ? $old['expires_at'] : time()+1800;
        $state['research_memory'][$product->id]=['identity'=>$identity,'expires_at'=>$expires,'buckets'=>$buckets,'summary'=>$summary];
        if(self::hasMaterial($product,$state))$state['research_resume'][$product->id]=['identity'=>$identity,'expires_at'=>$expires];
        self::persist($state);
    }

    public static function reusable(Product $product,array $state):bool
    {
        $saved=$state['research_resume'][$product->id]??[];
        return ($saved['expires_at']??0)>time()
            && ($saved['identity']??'')===app(CatalogEvidencePolicy::class)->identity($product)
            && self::hasMaterial($product,$state);
    }
}
