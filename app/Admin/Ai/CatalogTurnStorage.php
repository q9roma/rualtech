<?php
namespace App\Admin\Ai;

/** Visible results are durable data; only the redundant model transcript has a context budget. */
final class CatalogTurnStorage
{
    public static function retain(array $turns):array
    {
        $turns=array_values(array_slice($turns,-6));
        foreach(array_keys($turns) as $index){
            // Recalculate against the updated array, not a captured pre-compaction copy.
            if(strlen(json_encode(array_column($turns,'messages'),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))<=64000)break;
            $turn=&$turns[$index];
            $turn['messages']=[['role'=>'user','content'=>$turn['user']],['role'=>'assistant','content'=>$turn['answer']."\nПодробные результаты этого хода сохранены в карточках диалога; содержимое инструментов не повторяется в контексте. Для фактов перечитай карточку товара или черновик."]];
            $turn['model_context_compacted']=true;
            unset($turn);
        }
        return $turns;
    }
}
