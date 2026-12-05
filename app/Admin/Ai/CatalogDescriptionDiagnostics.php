<?php
namespace App\Admin\Ai;

/** Request-local trace: no prompts, credentials, response bodies or invented quality score. */
final class CatalogDescriptionDiagnostics
{
    private const KEY='catalog_description_trace';
    public static function begin():void { if(!request()->attributes->has(self::KEY))request()->attributes->set(self::KEY,[]); }
    public static function measure(string $stage,callable $run):mixed
    {
        if(!request()->attributes->has(self::KEY))return $run();
        $start=microtime(true);$status='completed';$error=null;$details=[];
        try{
            $result=$run();
            if($result instanceof \Illuminate\Http\Client\Response){
                $details['http_status']=$result->status();
                if($stage==='http.reg.chat.completions' && strlen($result->body())<=131072){
                    $choice=$result->json('choices.0',[]);
                    $details+=['finish_reason'=>$choice['finish_reason']??null,
                        'content_chars'=>mb_strlen($choice['message']['content']??''),
                        'reasoning_tokens'=>$result->json('usage.completion_tokens_details.reasoning_tokens')];
                }
            }
            return $result;
        }
        catch(\Throwable $e){
            $status='failed';$error=get_class($e);
            for($cause=$e;$cause;$cause=$cause->getPrevious())if(method_exists($cause,'getHandlerContext')){
                $context=$cause->getHandlerContext();
                if(isset($context['errno']))$details['transport_errno']=(int)$context['errno'];
                foreach(['connect_time','appconnect_time','starttransfer_time','total_time'] as $metric)
                    if(isset($context[$metric])&&is_numeric($context[$metric]))$details[$metric]=(float)$context[$metric];
            }
            throw $e;
        }
        finally {
            if($stage==='http.reg.chat.completions')$details+=request()->attributes->get('catalog_reg_last_limits',[]);
            $rows=request()->attributes->get(self::KEY,[]);
            $rows[]=['stage'=>$stage,'status'=>$status,'seconds'=>round(microtime(true)-$start,3),
                'remaining_seconds'=>round(max(0,(float)request()->attributes->get('catalog_ai_deadline',microtime(true))-microtime(true)),3),'error_type'=>$error,...$details];
            request()->attributes->set(self::KEY,array_slice($rows,-100));
        }
    }
    public static function finish(int $id,array $state,?array $result):array
    {
        $events=request()->attributes->get(self::KEY,[]);
        $research=$state['research_results'][$id]??[];$counts=$research['counts']??[];
        $rejections=[];
        foreach($state['research_candidates']??[] as $row){
            if(($row['product_id']??$id)!==$id)continue;
            if($reason=$row['rejection']??null)$rejections[$reason]=($rejections[$reason]??0)+1;
        }
        foreach($state['research_validation'][$id]['reasons']??[] as $reason)$rejections[$reason]=($rejections[$reason]??0)+1;
        $card=request()->attributes->get('catalog_auto_research',[]);
        foreach([...($card['sources']??[]),...($card['rejected_sources']??[])] as $row)
            if($reason=$row['rejection']??null)$rejections[$reason]=($rejections[$reason]??0)+1;
        // A failed optional HTTP attempt is evidence about that attempt, not a
        // terminal pipeline failure when the enclosing stage handled it.
        $failed=array_values(array_filter($events,fn($e)=>$e['status']==='failed'&&!str_starts_with($e['stage'],'http.')));
        $generation=array_values(array_filter($events,fn($e)=>$e['stage']==='generation'));
        $outcome=match(true){
            ($result['kind']??null)==='draft'=>'draft_requires_review',
            (bool)array_filter($generation,fn($e)=>$e['status']==='failed')=>'generation_failed',
            ($result['kind']??null)==='error'=>'pipeline_failed',
            (bool)$failed=>'pipeline_failed',
            !empty($research['diagnostics'])=>'research_incomplete',
            ($research['status']??'')==='not_configured'=>'search_not_configured',
            ($research['status']??'')==='needs_identity'=>'missing_identity',
            ($counts['found_pages']??0)===0=>'no_candidates',
            ($counts['read_pages']??0)===0=>'no_readable_sources',
            ($counts['identity_matched_pages']??0)===0 && !array_filter($state['research_candidates']??[],fn($s)=>($s['product_id']??null)===$id&&($s['unambiguous_identity']??false))=>'identity_not_confirmed',
            ($counts['usable_sources']??0)===0=>'facts_not_corroborated',
            default=>'insufficient_generation_input',
        };
        return ['version'=>1,'outcome'=>$outcome,'events'=>$events,'source_counts'=>$counts,
            'rejections'=>$rejections,'research_diagnostics'=>$research['diagnostics']??[],
            'fallback'=>$state['generative_research'][$id]??null,
            'access_blocks'=>$state['research_access_blocks'][$id]??[],
            'characters'=>mb_strlen($result['draft']??''),'quality_approved'=>false];
    }
}
