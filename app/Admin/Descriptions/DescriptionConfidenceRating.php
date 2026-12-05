<?php
namespace App\Admin\Descriptions;

/** Admit an explained model judgement, never calculate a probability from claim counts. */
final class DescriptionConfidenceRating
{
    public function build(string $draft, mixed $proposal, array $assessment, array $sources):array
    {
        ksort($sources);
        $base=['version'=>1,'score'=>null,'text_hash'=>hash('sha256',$draft),
            'sources_hash'=>hash('sha256',json_encode($sources,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),
            'source_ids'=>[]];
        $unrated=fn(string $reason)=>[...$base,'reason'=>$reason];
        if(!is_array($proposal))return $unrated('Модель не предоставила оценку с основанием.');
        $score=$proposal['score']??null;$reason=$proposal['reason']??null;$ids=$proposal['source_ids']??null;
        if($score===null)return $unrated(is_string($reason)&&trim($reason)!==''?mb_substr(trim($reason),0,1000):'Недостаточно оснований для численной оценки.');
        if(!is_int($score)||$score<0||$score>100||!is_string($reason)||trim($reason)===''||!is_array($ids)||!$ids)
            return $unrated('Оценка не содержит корректного числа, основания или ссылок на материалы.');
        if(($assessment['text_hash']??null)!==hash('sha256',$draft)||($assessment['state']??null)!=='current')return $unrated('Проверка относится к другой версии текста.');
        $claims=$assessment['claims']??[];
        if(!$claims)return $unrated('Проверка утверждений не выполнена.');
        foreach($claims as $claim){
            if(($claim['status']??null)==='contradicted')return $unrated('Обнаружено противоречие источникам; число скрыто до его разрешения.');
            if(($claim['status']??null)!=='confirmed'||!($claim['matched']??false))return $unrated('Проверка не завершена или остались неподтверждённые утверждения.');
        }
        $reviewed=[];
        foreach($claims as $claim)foreach($claim['evidence']??[] as $evidence){
            $id=$evidence['id']??'';$quote=$evidence['quote']??'';
            if(($evidence['trusted']??false)&&($sources[$id]['trusted']??false)&&is_string($quote)&&$quote!==''&&str_contains($sources[$id]['text'],$quote))$reviewed[$id]=true;
        }
        foreach($ids as $id)if(!is_string($id)||!isset($sources[$id],$reviewed[$id]))return $unrated('Основание оценки не связано с проверенными цитатами использованных материалов.');
        return [...$base,'score'=>$score,'reason'=>mb_substr(trim($reason),0,1000),'source_ids'=>array_values(array_unique($ids))];
    }
}
