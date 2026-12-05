<?php
namespace App\Admin\Ai;
use App\Admin\Descriptions\{DescriptionGenerator,DescriptionDraft};
use App\Models\{Product,CatalogKnowledgeGeneration};
use Illuminate\Support\Facades\Gate;

final class KnowledgeDescriptionGenerator implements DescriptionGenerator {
    public function __construct(private DescriptionGenerator $inner) {}
    public function generate(array $facts): DescriptionDraft {
        $knowledge=app(CatalogKnowledge::class);
        request()->attributes->remove('catalog_last_knowledge_generation');
        $id=request()->attributes->get('catalog_product_id');
        if(!$knowledge->enabled() || !$id)return $this->inner->generate($facts);
        $p=Product::findOrFail($id);Gate::authorize('update',$p);
        $live=['research_sources'=>request()->attributes->get('catalog_verified_live_sources.'.$p->id,[])];
        $knowledge->validateState($p,$live);
        $available=$live['research_sources'];$contexts=[];$ids=[];$used=0;
        // Revalidate at the generation boundary, including revisions of old drafts.
        foreach($facts['verified_context']??[] as $context)foreach($available as $source){
            if(($context['url']??null)!==$source['url'] || !str_contains($source['text'],$context['excerpt']??'') || empty($context['excerpt'])
                || ($context['official']??false)!==($source['official']??false)||($context['scope']??null)!==$source['scope']||($source['identity_only']??false))continue;
            $length=mb_strlen($context['excerpt']);if($used+$length>config('catalog-knowledge.max_total_chars'))continue;
            $contexts[]=$context;if(isset($source['knowledge_id']))$ids[]=$source['knowledge_id'];$used+=$length;break;
        }
        if(count($contexts)!==count($facts['verified_context']??[]))throw new \InvalidArgumentException('Материалы черновика не удалось подтвердить по идентичности и дате чтения. Обновите источники перед переработкой; прежний черновик сохранён.');
        // Admission already established corroboration. Never re-sanitize sealed excerpts here.
        unset($facts['verified_context']);if($contexts)$facts['verified_context']=$contexts;
        $record=CatalogKnowledgeGeneration::create(['product_id'=>$p->id,'user_id'=>auth()->id(),'status'=>'prepared',
            'payload'=>['identity'=>$knowledge->identity($p),'source_ids'=>array_values(array_unique($ids)),'contexts'=>$contexts,'live_source_evidence'=>array_values(array_filter($available,fn($s)=>!isset($s['knowledge_id']))),
                'parent_draft_token'=>$facts['revision']['parent_token']??null]]);
        request()->attributes->set('catalog_knowledge_generation',$record->id);
        try {
            $result=$this->inner->generate($facts);
            $record->refresh();$record->update(['status'=>$record->sent_at?'succeeded':'local_only','payload'=>[...($record->payload??[]),'description_assessment'=>$result->assessment]]);
            request()->attributes->set('catalog_last_knowledge_generation',$record->id);
            return $result;
        } catch(\Throwable $e){$record->refresh();$record->update(['status'=>'failed']);throw $e;}
        finally {request()->attributes->remove('catalog_knowledge_generation');}
    }
}
