<?php

namespace App\Admin\Search;

final class LiteralQueryInterpreter implements CatalogQueryInterpreter
{
    public function interpret(string $query): array
    {
        $words = array_values(array_unique(preg_split('/[^\p{L}\p{N}_.%-]+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY)));
        $stop = ['для', 'с', 'и', 'на', 'в', 'из', 'по', 'мне', 'нужен', 'нужна', 'нужно', 'найди', 'пожалуйста'];
        $ignored = array_values(array_intersect($words, $stop));
        $terms = array_values(array_diff($words, $stop));
        $unsupported = array_intersect($words, ['не', 'без', 'кроме', 'до', 'от', 'больше', 'меньше', 'дороже', 'дешевле', 'более', 'менее']);
        $refine = !$terms || count($terms) > 12 || !!$unsupported;
        return ['terms' => array_slice($terms, 0, 12), 'ignored' => $ignored, 'mode' => 'literal', 'needs_refinement' => $refine,
            'notice' => $refine ? 'Укажите от 1 до 12 ключевых слов. Базовый поиск не понимает отрицания и сравнения цен или характеристик.'
                : 'ИИ не подключён. Поиск буквальных фрагментов, без понимания назначения и совместимости. Частичные совпадения не подтверждают соответствие всем требованиям.'];
    }
}
