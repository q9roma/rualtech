<?php
namespace App\Admin\Descriptions;

/** Deterministic format/refusal gate; editorial fact checking is still required. */
final class DescriptionOutputValidator
{
    /**
     * @return array{draft:string,confidence:?int,uncertain:list<string>}
     */
    public function validate(string $content):array
    {
        $raw=trim($content);
        if($raw==='')throw new DescriptionProviderException(\App\Admin\Ai\CatalogAiProvider::label().' вернул пустой ответ. Черновик не применён.');
        if(preg_match('/^```(?:json)?\s*(\{.*\})\s*```$/isu',$raw,$fence))$raw=trim($fence[1]);
        $payload=json_decode($raw,true);
        if(is_array($payload) && (isset($payload['description']) || isset($payload['draft']))) {
            $original=trim(strip_tags((string)($payload['description']??$payload['draft']??'')));
            $draft=$this->customerText($original);
            // Filtering editorial text must not erase a refusal error classification.
            if($draft==='')$this->assertDescription($original);
            $confidence=null; // Legacy percentages are not factual assessments.
            $uncertain=$this->uncertain($payload['uncertain']??$payload['uncertain_phrases']??[],$draft);
            $this->assertDescription($draft);
            return ['draft'=>$draft,'confidence'=>$confidence,'uncertain'=>$uncertain,'excluded_service_text'=>$original!==$draft,'rating_proposal'=>is_array($payload['confidence_rating']??null)?$payload['confidence_rating']:null];
        }
        $original=trim(strip_tags($raw));
        $draft=$this->customerText($original);
        if($draft==='')$this->assertDescription($original);
        $this->assertDescription($draft);
        // Legacy plain-text answers remain usable; confidence is unknown until a structured reply.
        return ['draft'=>$draft,'confidence'=>null,'uncertain'=>[]];
    }

    /** Remove entire editorial sentences, never turn a qualified claim into a promise. */
    public function customerText(string $text):string
    {
        $paragraphs=[];
        foreach(preg_split('/\R{2,}/u',$text) as $paragraph){
            $sentences=preg_split('/(?<=[.!?])\s+(?=[\p{Lu}\d])/u',$paragraph);
            $sentences=array_filter($sentences,fn($sentence)=>!preg_match(
                '/(?:непроверенн|неподтвержд[её]нн)\w*\s+(?:источник|данн|сведен|характеристик)|(?:источник|материал)\w*.{0,80}(?:похож|других модел|не подтвержд)|(?:параметр|сведен|характеристик)\w*.{0,80}(?:могут относиться|требуют провер|не подтвержд)|(?:уточн|провер|свер)\w*.{0,60}(?:упаковк|маркировк|производител|продавц|документаци)|(?:недостаточно|не хватает|отсутствуют)\s+(?:данных|сведений|подтверждений)|(?:поиск|проверка)\s+(?:источников|данных)\s+(?:не заверш|не выполн)/iu',$sentence));
            if($sentences)$paragraphs[]=trim(implode(' ',$sentences));
        }
        return trim(implode("\n\n",$paragraphs));
    }

    private function assertDescription(string $draft):void
    {
        if($draft==='')throw new DescriptionProviderException(\App\Admin\Ai\CatalogAiProvider::label().' вернул пустой ответ. Черновик не применён.');
        if(preg_match('/^(?:извините[,.!]?\s*)?(?:недостаточно (?:данных|сведений|информации)|не (?:могу|удалось) (?:составить|создать|подготовить|написать)|для (?:создания|подготовки|написания) описания (?:нужны|необходимо))/iu',$draft)
            || preg_match('/^```|^\s*\{\s*"/u',$draft))
            throw new DescriptionProviderException(\App\Admin\Ai\CatalogAiProvider::label().' вернул отказ или служебный ответ вместо описания. Подтверждённые материалы сохранены; черновик не создан.',1002);
    }

    /** @param  mixed  $items @return list<string> */
    private function uncertain(mixed $items,string $draft):array
    {
        if(!is_array($items))return [];
        $out=[];
        foreach($items as $item){
            if(!is_string($item))continue;
            $phrase=trim(preg_replace('/\s+/u',' ',strip_tags($item)));
            if($phrase==='' || mb_strlen($phrase)>500 || !str_contains($draft,$phrase))continue;
            if(!in_array($phrase,$out,true))$out[]=$phrase;
            if(count($out)>=20)break;
        }
        return $out;
    }
}
