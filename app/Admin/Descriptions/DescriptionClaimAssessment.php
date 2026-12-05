<?php
namespace App\Admin\Descriptions;

/** Structural evidence checks are not a proof of factual truth. */
final class DescriptionClaimAssessment
{
    public function sources(array $input): array
    {
        $sources=[];
        foreach(['verified_context','unverified_context'] as $bucket)foreach($input[$bucket]??[] as $row){
            if(!is_array($row)||!is_string($row['excerpt']??null)||trim($row['excerpt'])==='')continue;
            // Saved generation_facts predate prompt normalization. Bind a local reference to
            // their actual URL and excerpt, exactly as the generator does; never invent evidence.
            $url=is_string($row['url']??null)?$row['url']:null;
            $id=is_string($row['source_id']??null)&&$row['source_id']!==''?$row['source_id']:substr(hash('sha256',($url??'').'|'.$row['excerpt']),0,16);
            $sources[$id]=['id'=>$id,'url'=>$url,'text'=>$row['excerpt'],'trusted'=>$bucket==='verified_context','scope'=>$row['scope']??null];
        }
        foreach($input['specifications']??[] as $i=>$row)$sources['spec-'.$i]=['id'=>'spec-'.$i,'url'=>null,'text'=>$row['name'].': '.$row['value'],'trusted'=>true,'scope'=>'catalogue'];
        foreach(['supplier_context','search_summary'] as $bucket)if(!empty($input[$bucket]))$sources[$bucket]=['id'=>$bucket,'url'=>null,'text'=>json_encode($input[$bucket],JSON_UNESCAPED_UNICODE),'trusted'=>false,'scope'=>$bucket];
        return $sources;
    }

    public function validate(string $draft, string $response, array $sources): array
    {
        $raw=json_decode(trim(preg_replace('/^```(?:json)?\s*|\s*```$/u','',trim($response))),true);
        $claims=[];$complete=is_array($raw['claims']??null)&&count($raw['claims'])>0&&count($raw['claims'])<=100;
        foreach(array_slice(is_array($raw['claims']??null)?$raw['claims']:[],0,100) as $row){
            if(!is_array($row)){$complete=false;continue;}
            $text=is_string($row['text']??null)?trim($row['text']):'';if($text===''){$complete=false;continue;}
            if(!in_array($row['status']??'', ['confirmed','needs_review','contradicted'],true))$complete=false;
            $status=in_array($row['status']??'', ['confirmed','needs_review','contradicted'],true)?$row['status']:'needs_review';
            $evidence=[];$trusted=false;
            foreach(is_array($row['evidence']??null)?$row['evidence']:[] as $item){
                $source=$sources[$item['source_id']??'']??null;$quote=trim((string)($item['quote']??''));
                if(!$source || $quote==='' || !str_contains($source['text'],$quote))continue;
                // Keep the full source once below, not once for every quoted claim.
                $evidence[]=[...array_diff_key($source,['text'=>true]),'quote'=>$quote];$trusted=$trusted||$source['trusted'];
            }
            $matched=str_contains($draft,$text);
            $reason=trim((string)($row['reason']??''));
            if(!$matched){$complete=false;$status='needs_review';$reason='Фрагмент не найден в тексте. Требуется повторная проверка. '.$reason;}
            if(($status==='confirmed' && !$trusted) || ($status==='contradicted' && !$evidence)){$status='needs_review';$reason='Нет проверяемой опоры в подтверждённых материалах. '.$reason;}
            $claims[]=['text'=>$text,'status'=>$status,'reason'=>$reason?:'Нужна редакторская проверка.','evidence'=>$evidence,'matched'=>$matched];
        }
        // Every uncovered sentence remains visibly unverified, including malformed/legacy replies.
        foreach(preg_split('/(?<=[.!?])\s+|\n+/u',$draft,-1,PREG_SPLIT_NO_EMPTY) as $sentence){
            $remaining=$sentence;
            foreach($claims as $claim)if($claim['matched'])$remaining=str_replace($claim['text'],'',$remaining);
            if(preg_match('/[\p{L}\p{N}]/u',$remaining)){$complete=false;$claims[]=['text'=>$sentence,'status'=>'needs_review','reason'=>'Проверка не охватила всё предложение.','evidence'=>[],'matched'=>true];}
        }
        $coverage=null;
        if($complete){
            $chars=preg_split('//u',$draft,-1,PREG_SPLIT_NO_EMPTY);$confirmed=[];$doubt=[];
            foreach($claims as $claim){$offset=0;while(($start=mb_strpos($draft,$claim['text'],$offset))!==false){
                $end=$start+mb_strlen($claim['text']);for($i=$start;$i<$end;$i++){if($claim['status']==='confirmed')$confirmed[$i]=true;else $doubt[$i]=true;}$offset=$end;
            }}
            $total=0;$supported=0;foreach($chars as $i=>$char)if(preg_match('/[\p{L}\p{N}]/u',$char)){$total++;if(isset($confirmed[$i])&&!isset($doubt[$i]))$supported++;}
            if($total)$coverage=['version'=>1,'method'=>'supported_text_characters','score'=>$supported===$total?100:min(99,(int)round(100*$supported/$total)),'supported_characters'=>$supported,'total_characters'=>$total];
        }
        $usedIds=array_unique(array_merge(...array_map(fn($claim)=>array_column($claim['evidence'],'id'),$claims)));
        return ['version'=>1,'text'=>$draft,'text_hash'=>hash('sha256',$draft),'state'=>'current','claims'=>$claims,'sources'=>array_intersect_key($sources,array_flip($usedIds)),
            'review_status'=>$complete?'completed':'incomplete','review_error'=>$complete?null:'incomplete_response','source_coverage'=>$coverage];
    }
}
