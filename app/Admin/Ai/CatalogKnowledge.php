<?php
namespace App\Admin\Ai;

use App\Models\{Product,CatalogKnowledgeDocument,CatalogKnowledgeSource};
use Illuminate\Support\Facades\{DB,Gate};

final class CatalogKnowledge {
    private function schemaFingerprint():string {
        return hash('sha256',json_encode(config('catalog-specifications'),JSON_UNESCAPED_UNICODE));
    }
    public function enabled(): bool { return (bool)config('catalog-knowledge.enabled'); }
    public function identity(Product $p): string {
        return app(CatalogEvidencePolicy::class)->identity($p);
    }
    public function remember(Product $p,array $state,array $result): void {
        if(!$this->enabled())return;
        Gate::authorize('update',$p);
        $verified=app(CatalogEvidencePolicy::class)->admit($p,$state['research_sources']??[])['accepted'];
        foreach(array_slice($result['sources']??[],0,15) as $candidate) {
            $url=$candidate['url']; $source=$verified[substr(hash('sha256',$url),0,16)]??null;
            $fetched=$source['fetched_at']??$candidate['fetched_at']??null;
            $text=trim((string)($source['text']??''));
            $confirmed=$source!==null;
            $status=$confirmed?'confirmed':(in_array($candidate['read_status']??'', ['read','read_unconfirmed'],true)?'read':(($candidate['read_status']??'')==='failed'?'read_failed':'found'));
            DB::transaction(function()use($p,$candidate,$source,$url,$text,$confirmed,$status,$fetched){
                $document=$confirmed?CatalogKnowledgeDocument::firstOrCreate(['content_hash'=>hash('sha256','clean-v1:'.$text)],['text'=>$text,'bytes'=>strlen($text)]):null;
                $identity=$this->identity($p);
                CatalogKnowledgeSource::firstOrCreate(['record_hash'=>hash('sha256',json_encode([$p->id,$identity,$url,$document?->id,$fetched,$status,config('catalog-knowledge.verifier_version'),$this->schemaFingerprint()]))],[
                    'product_id'=>$p->id,'document_id'=>$document?->id,'identity'=>$identity,'verifier_version'=>config('catalog-knowledge.verifier_version'),
                    'url'=>$url,'title'=>$source['title']??mb_substr(strip_tags($candidate['title']??''),0,200),'status'=>$status,'scope'=>$source['scope']??null,
                    'metadata'=>['schema_fingerprint'=>$this->schemaFingerprint(),...array_intersect_key(array_merge($candidate,$source??[]),array_flip(['sku','verified_identifier','identity_basis','identity_quote','identity_only','official','narrative_present','rejection','read_status','provenance','model_name','identity_sources','evidence_version','manufacturer_proof','corroboration','evidence_seal','retrieval','search_provider']))],
                    'discovered_at'=>now(),'fetched_at'=>$fetched,'verified_at'=>$confirmed?now():null,
                    'expires_at'=>$confirmed?(($source['official']??false)?\Illuminate\Support\Carbon::parse($fetched)->addDays(config('catalog-knowledge.ttl_days')):\Illuminate\Support\Carbon::parse($fetched)->addHours(6)):null,
                ]);
            });
        }
    }
    public function sources(Product $p): array {
        if(!$this->enabled())return [];
        Gate::authorize('view',$p);
        $rows=CatalogKnowledgeSource::with('document')->where('product_id',$p->id)->where('identity',$this->identity($p))
            ->where('status','confirmed')->whereIn('verifier_version',array_unique([config('catalog-knowledge.verifier_version'),'evidence-contract-v5']))->where('expires_at','>',now())
            ->orderByDesc('fetched_at')->orderByDesc('id')->limit(30)->get();
        $result=[];$seen=[];$used=0;
        foreach($rows as $r){
            // Retailer documents contain only claims admitted by the old schema.
            // Re-read cached pages after a schema change so sparse receipts cannot
            // permanently hide newly recognizable, corroborated characteristics.
            if(!($r->metadata['official']??false) && ($r->metadata['schema_fingerprint']??null)!==$this->schemaFingerprint())continue;
            if(isset($seen[$r->url]))continue;$seen[$r->url]=true;
            $text=$r->document->text;$length=mb_strlen($text);
            if($r->scope==='model_common' && !CatalogModelEvidence::validBridge($p,[...$r->metadata,'url'=>$r->url,'title'=>$r->title,'text'=>$text]))continue;
            $source=[...$r->metadata,'product_id'=>$p->id,'sku'=>$p->sku,'url'=>$r->url,'title'=>$r->title,'text'=>$text,
                'identity_only'=>$r->metadata['identity_only']??false,
                'scope'=>$r->scope,'unambiguous_identity'=>true,'knowledge_id'=>$r->id,'identity_fingerprint'=>$r->identity,
                'fetched_at'=>$r->fetched_at->toIso8601String(),'expires_at'=>$r->expires_at->toIso8601String()];
            $source=app(CatalogEvidencePolicy::class)->upgradeReceipt($source,$r->verifier_version);
            if($source!==null)$result[substr(hash('sha256',$r->url),0,16)]=$source;
        }
        $result=app(CatalogEvidencePolicy::class)->admit($p,$result)['accepted'];
        return app(CatalogEvidencePolicy::class)->bundle($result);
    }
    public function reuse(Product $p,array &$state): ?array {
        $sources=$this->sources($p);if(!$sources || !array_filter($sources,fn($s)=>!($s['identity_only']??false)))return null;
        // Admission already established exact identity and independent corroboration.
        // A missing manufacturer narrative must not trigger the same paid search again.
        $state['research_sources']=$sources;$state['research_attempts'][$p->id]=['status'=>'matched'];
        $state['manufacturer_checks'][$p->id]=['status'=>array_filter($sources,fn($s)=>($s['official']??false)&&($s['narrative_present']??false))?'description_read':'unavailable'];
        return ['kind'=>'sources','status'=>'matched','reused'=>true,'sources'=>array_values(array_map(fn($s)=>[
            'id'=>substr(hash('sha256',$s['url']),0,16),'url'=>$s['url'],'title'=>$s['title'],'official'=>$s['official']??false,'match'=>($s['scope']==='model_common'?'corroborated_model':(($s['official']??false)?'exact_sku':'corroborated_exact_sku')),'read_status'=>'read','identity_sources'=>$s['identity_sources']??[],
            'excerpt'=>$s['text'],'identity_only'=>$s['identity_only']??false,'fetched_at'=>$s['fetched_at'],'expires_at'=>$s['expires_at'],'knowledge_id'=>$s['knowledge_id'],
            ...array_intersect_key($s,array_flip(['search_provider','search_providers'])),
        ],$sources)),'usage'=>['search_requests'=>0,'extract_requests'=>0,'requested_pages'=>0,'returned_pages'=>0,'failed_pages'=>0,'reported_credits'=>0],
            'manufacturer'=>$state['manufacturer_checks'][$p->id],'note'=>'Использованы сохранённые подтверждённые материалы точной модели.'];
    }
    private function official(Product $p,string $url,array $source=[]): bool {
        return app(CatalogManufacturer::class)->official($p,$url,$source['manufacturer_proof']??[]);
    }
    public function linkHistorical(Product $p,array $state,array $drafts): void {
        if(!$this->enabled())return;Gate::authorize('update',$p);
        $available=$this->sources($p);$accepted=[];
        foreach(array_slice($state['research_sources']??[],0,3,true) as $id=>$source){
            if(isset($available[$id]) || ($source['product_id']??null)!==$p->id || ($source['sku']??null)!==$p->sku
                || ($source['verified_identifier']??null)!==$p->sku || ($source['scope']??null)!=='exact_product'
                || !($source['official']??false) || !$this->official($p,$source['url'],$source) || mb_strlen($source['text']??'')>config('catalog-knowledge.max_text_chars'))continue;
            // A historical snapshot, not the current card, must bind name/brand/SKU to this excerpt.
            $snapshot=false;
            foreach($drafts as $token=>$draft){
                $facts=$draft['generation_facts']??[];
                if(($draft['product_id']??null)!==$p->id || ($facts['identity']['sku']??null)!==$p->sku)continue;
                $old=new Product(['name'=>$facts['name']??'','brand'=>$facts['brand']??'','sku'=>$facts['identity']['sku']]);
                if($this->identity($old)!==$this->identity($p))continue;
                foreach($facts['verified_context']??[] as $context)if(($context['url']??'')===$source['url'] && ($context['excerpt']??'')===$source['text']){$snapshot=$token;break 2;}
            }
            if($snapshot===false)continue;
            $recovered=app(CatalogKnowledgeProvenance::class)->recover($p,$source);
            if(!$recovered)continue;
            $recovered['provenance']['draft_token']=$snapshot;$accepted[$id]=$recovered;
        }
        if($accepted)$this->remember($p,['research_sources'=>$accepted],['sources'=>array_values(array_map(fn($s)=>[
            'url'=>$s['url'],'title'=>$s['title'],'read_status'=>'read','fetched_at'=>$s['fetched_at']],$accepted))]);
    }
    public function validateState(Product $p,array &$state,array $drafts=[]): void {
        CatalogDescriptionDiagnostics::measure('evidence_admission',function()use($p,&$state,$drafts){$this->validateEvidenceState($p,$state,$drafts);});
    }
    private function validateEvidenceState(Product $p,array &$state,array $drafts=[]): void {
        CatalogResearchProgress::restore($p,$state);
        if($this->enabled())$this->linkHistorical($p,$state,$drafts);
        // Previously read candidates may become usable after another source or a
        // schema improvement. Re-admit their receipts; never trust identity alone.
        $candidates=array_filter($state['research_candidates']??[],fn($s)=>($s['product_id']??null)===$p->id && ($s['sku']??null)===$p->sku);
        $admission=app(CatalogEvidencePolicy::class)->admit($p,($state['research_sources']??[])+$candidates);
        $fresh=app(CatalogEvidencePolicy::class)->bundle($admission['accepted']+$this->sources($p));
        $previous=$state['research_validation'][$p->id]??[];
        $reasons=$admission['rejected'];
        if(!$fresh && !$reasons && empty($state['research_sources']) && ($previous['identity']??null)===$this->identity($p))$reasons=$previous['reasons']??[];
        $state['research_validation'][$p->id]=['accepted'=>count($fresh),'discarded'=>count($reasons),
            'reasons'=>$reasons,'identity'=>$this->identity($p),'policy'=>config('catalog-knowledge.verifier_version')];
        $state['research_sources']=$fresh;
        request()->attributes->set('catalog_verified_live_sources.'.$p->id,$fresh);
    }
}
