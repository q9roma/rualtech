<?php
namespace App\Admin\Ai;

use App\Models\Product;
use App\Admin\Descriptions\DescriptionGenerator;
use Illuminate\Support\Facades\{Gate,Validator};

final class CatalogDraftRevision
{
    public static function current(array $state,array $drafts,array $attachments=[]):?array
    {
        $ids=$attachments?array_column(array_column($attachments,'product'),'id'):($state['selection']??[]);
        if(count($ids)!==1)return null;
        $ordered=array_reverse($drafts,true);
        $selected=$state['active_draft_token']??null;
        if($selected && isset($drafts[$selected]) && (int)$drafts[$selected]['product_id']===(int)$ids[0])$ordered=[$selected=>$drafts[$selected]]+$ordered;
        foreach($ordered as $token=>$draft)if((int)$draft['product_id']===(int)$ids[0]){
            $instructions=CatalogConversationContext::merge([...($draft['revision_instructions']??[]),...CatalogConversationContext::instructions($state,(int)$ids[0])]);
            // Recover editor instructions for drafts created before revision metadata existed.
            if(!$instructions)foreach($state['turns']??[] as $turn){
                $belongs=false;
                foreach($turn['cards']??[] as $card)if(($card['kind']??'')==='draft' && (int)($card['product']['id']??0)===(int)$ids[0])$belongs=true;
                if($belongs)$instructions[]=mb_substr((string)($turn['user']??''),0,1000);
            }
            return [
            'product_id'=>(int)$ids[0],'draft_token'=>$token,'version'=>hash('sha256',$draft['draft']),
            'text'=>$draft['draft'],'instructions'=>$instructions,
        ];}
        return null;
    }

    public function execute(array $args,array &$state,array &$drafts):array
    {
        CatalogExecution::checkpoint();
        $data=Validator::make($args,[
            'product_id'=>['required','integer'],'draft_token'=>['required','uuid'],
            'version'=>['required','string','size:64'],'check_facts'=>['required','boolean'],
        ])->validate();
        $current=request()->attributes->get('catalog_current_draft');
        if(!$current || $data['product_id']!==$current['product_id'] || $data['draft_token']!==$current['draft_token'] || !hash_equals($current['version'],$data['version']))throw new \InvalidArgumentException('Выберите актуальный черновик текущего товара; другая версия или другой товар не редактируются.');
        $old=$drafts[$data['draft_token']]??null;
        if(!$old || !hash_equals(hash('sha256',$old['draft']),$data['version']))throw new \InvalidArgumentException('Черновик изменился. Повторите запрос для актуальной версии.');
        $p=Product::findOrFail($data['product_id']);Gate::authorize('view',$p);Gate::authorize('update',$p);
        if(isset($old['generation_facts']['identity']['sku']) && $old['generation_facts']['identity']['sku']!==(string)$p->sku)throw new \InvalidArgumentException('Артикул товара изменился. Сначала подготовьте новый черновик с проверкой источников.');
        $instruction=(string)request()->attributes->get('catalog_user_instruction','');
        if(trim($instruction)==='')throw new \InvalidArgumentException('Нужно указание пользователя для переработки.');
        $instructions=CatalogConversationContext::merge([...($current['instructions']??[]),$instruction]);
        if(mb_strlen(implode("\n",$instructions))>12000)throw new \InvalidArgumentException('Накопилось слишком много указаний. Сформулируйте единое задание для нового описания; предыдущая версия сохранена.');
        $facts=['name'=>$p->name,'brand'=>(string)$p->brand,'specifications'=>$p->specifications??[],
            'identity'=>['sku'=>(string)$p->sku,'category'=>(string)$p->category]];
        $sources=$old['sources']??[];
        $contexts=$old['generation_facts']['verified_context']??[];
        $summary=$old['generation_facts']['search_summary']??null;
        $unverified=$old['generation_facts']['unverified_context']??[];
        if($summary && ($summary['identity']??'')!==app(CatalogEvidencePolicy::class)->identity($p))throw new \InvalidArgumentException('Данные товара изменились. Подготовьте новый черновик с проверкой источников.');
        app(CatalogKnowledge::class)->validateState($p,$state,[$data['draft_token']=>$old]);
        if($data['check_facts']){
            $research=app(CatalogResearch::class)->search($p,$state);
            request()->attributes->set('catalog_auto_research',$research);
            foreach(['research_candidates','research_family_candidates','research_model_candidates'] as $bucket)foreach($state[$bucket]??[] as $source){
                if((int)($source['product_id']??0)!==$p->id)continue;
                $excerpt=(string)($source['text']??$source['excerpt']??'');
                if(trim($excerpt)!=='')$unverified[]=['scope'=>$source['scope']??'candidate','excerpt'=>$excerpt,'url'=>$source['url']??'','official'=>false];
            }
            app(CatalogKnowledge::class)->validateState($p,$state,[$data['draft_token']=>$old]);
            $contexts=[];$sources=[];
            $summary=null;
            foreach($state['research_sources']??[] as $source)if((int)$source['product_id']===$p->id){
                $contexts[]=['scope'=>$source['scope'],'official'=>$source['official']??false,'excerpt'=>$source['text'],'url'=>$source['url']];
                $sources[]=['url'=>$source['url'],'title'=>$source['title'],'quote'=>mb_substr($source['text'],0,600),...array_intersect_key($source,array_flip(['search_provider','search_providers']))];
            }
        }
        if($unverified)$facts['unverified_context']=$unverified;
        if($contexts)$facts['verified_context']=$contexts;
        if($summary)$facts['search_summary']=$summary;
        $facts['revision']=['product_id'=>$p->id,'parent_token'=>$data['draft_token'],'parent_version'=>$data['version'],
            'previous_text'=>$old['draft'],'instructions'=>$instructions,'current_instruction'=>$instruction];
        request()->attributes->set('catalog_product_id',$p->id);
        $result=app(DescriptionGenerator::class)->generate($facts);
        if($result->status!=='ready')return ['kind'=>'insufficient_data','product'=>app(CatalogChatTools::class)->card($p),'missing'=>$result->missing];
        $notice=$result->notice;
        if($summary)$notice.=' '.CatalogGenerativeFallback::NOTICE;
        if($contexts && !array_filter($contexts,fn($c)=>$c['official']??false))$notice.=' Официальная страница точной модели не найдена; использованы согласованные сведения сторонних источников. Спорные характеристики и комплектность требуют проверки.';
        $token=(string)\Illuminate\Support\Str::uuid();
        $savedFacts=$facts;unset($savedFacts['revision']);
        $drafts[$token]=['product_id'=>$p->id,'facts'=>array_intersect_key($facts,array_flip(['name','brand','specifications'])),
            'generation_facts'=>$savedFacts,'sources'=>$sources,'draft'=>$result->draft,'mode'=>$result->mode,'notice'=>$notice,
            'assessment'=>$result->assessment,'confidence'=>$result->confidence,'uncertain'=>$result->uncertain,
            'parent_token'=>$data['draft_token'],'parent_version'=>$data['version'],'revision_instructions'=>$instructions];
        if($generationId=request()->attributes->get('catalog_last_knowledge_generation'))$drafts[$token]['knowledge_generation_id']=$generationId;
        $state['active_draft_token']=$token;
        return ['kind'=>'draft','product'=>app(CatalogChatTools::class)->card($p),'draft'=>$result->draft,'notice'=>$notice,
            'assessment'=>$result->assessment,'confidence'=>$result->confidence,'uncertain'=>$result->uncertain,
            'sources'=>$sources,'url'=>'/admin/products/'.$p->id.'/edit?description_draft='.$token];
    }
}
