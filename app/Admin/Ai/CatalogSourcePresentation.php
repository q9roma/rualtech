<?php
namespace App\Admin\Ai;

final class CatalogSourcePresentation
{
    /** Restore omitted display metadata only from the exact URL in the same saved answer. */
    public static function turns(array $turns):array
    {
        foreach($turns as &$turn){
            $discovery=[];
            foreach($turn['cards']??[] as $card)if(($card['kind']??null)==='sources')foreach($card['sources']??[] as $source){
                if(empty($source['url']))continue;
                $providers=array_filter([$source['search_provider']??null,...($source['search_providers']??[])],fn($provider)=>in_array($provider,['deepseek','yandex'],true));
                $discovery[$source['url']]=array_values(array_unique([...($discovery[$source['url']]??[]),...$providers]));
            }
            foreach($turn['cards']??[] as $index=>$card){
                if(($card['kind']??null)!=='draft')continue;
                foreach($card['sources']??[] as $i=>$source){
                    if(!empty($source['search_provider'])||!empty($source['search_providers']))continue;
                    $providers=$discovery[$source['url']??'']??[];
                    if(count($providers)===1)$turn['cards'][$index]['sources'][$i]['search_provider']=$providers[0];
                    elseif($providers)$turn['cards'][$index]['sources'][$i]['search_providers']=$providers;
                }
            }
        }unset($turn);
        return $turns;
    }
}
