<?php
namespace App\Admin\Ai;

/** Deterministic pre-routing choice; a choice never authorizes saving the product. */
final class CatalogDraftChoice
{
    private const REVISIONS=[
        'Сократить'=>'Сократи текущий черновик примерно вдвое. Сохрани существенные факты и ограничения. Не добавляй новые характеристики.',
        'Сделать проще'=>'Перепиши текущий черновик простым понятным языком. Сохрани факты и ограничения, не добавляй новые характеристики.',
        'Нейтральный тон'=>'Перепиши текущий черновик в нейтральном информационном тоне без рекламных обещаний. Сохрани факты и ограничения.',
        'Структурировать'=>'Раздели текущий черновик на короткие смысловые абзацы. Сохрани факты и ограничения, не добавляй новые характеристики.',
    ];
    public static function resolve(string $text,?array $draft,array &$state):?array
    {
        $choice=in_array(trim($text),['Сформировать новое','Переработать готовое',...array_keys(self::REVISIONS)],true)?trim($text):null;
        $pending=$state['pending_draft_choice']??null;
        if($pending && (!$draft || $pending['product_id']!==$draft['product_id'] || $pending['version']!==$draft['version'] || $pending['draft_token']!==$draft['draft_token']))unset($state['pending_draft_choice']);
        if($choice){
            unset($state['pending_draft_choice']);
            $submitted=request()->input('draft_choice');
            if($submitted && (!$pending || (int)$submitted['product_id']!==$pending['product_id'] || $submitted['version']!==$pending['version'] || $submitted['draft_token']!==$pending['draft_token']))
                return ['answer'=>'Этот выбор относится к прежнему черновику. Повторите запрос для текущей версии.','cards'=>[]];
            if(!$draft || !$pending || $pending['product_id']!==$draft['product_id'] || $pending['version']!==$draft['version'] || $pending['draft_token']!==$draft['draft_token'])
                return ['answer'=>'Товар или версия черновика изменились. Повторите запрос для текущего черновика.','cards'=>[]];
            if(isset(self::REVISIONS[$choice])){
                if(!in_array($choice,$pending['choices']??[],true))return ['answer'=>'Выберите действие для текущего черновика или напишите, что изменить.','cards'=>[]];
                return ['revision'=>self::REVISIONS[$choice]];
            }
            if($choice==='Сформировать новое'){
                request()->attributes->set('catalog_force_new_completion',true);
                return ['new'=>true];
            }
            $choices=array_keys(self::REVISIONS);
            if(mb_strlen($draft['text']??'')<300)$choices=array_values(array_diff($choices,['Сократить']));
            $state['pending_draft_choice']=[...array_intersect_key($draft,array_flip(['product_id','draft_token','version'])),'choices'=>$choices];
            return ['answer'=>'Что изменить в текущем черновике? Выберите вариант или напишите своё указание.',
                'cards'=>[['kind'=>'draft_choice',...$state['pending_draft_choice']]]];
        }
        if(!$draft)return null;
        // Explicit revisions already have a target and instruction; no extra question.
        if(preg_match('/перепиши|сократи|добавь|убери|измени|переработай|сделай.{0,20}(?:короче|длиннее)/iu',$text))return null;
        if(!preg_match('/(?:созда|сгенерир|подготов|состав|напиш|сдела).{0,60}(?:описан|черновик)|^(?:ещё раз|еще раз|повтори)[.!\s]*$/iu',trim($text)))return null;
        $state['pending_draft_choice']=array_intersect_key($draft,array_flip(['product_id','draft_token','version']));
        return ['answer'=>'У товара уже есть черновик. Сформировать новое описание или переработать готовое? Текущая версия: «'.mb_substr($draft['text']??'',0,180).'».',
            'cards'=>[['kind'=>'draft_choice',...$state['pending_draft_choice'],'choices'=>['Сформировать новое','Переработать готовое']]]];
    }
}
