<?php
namespace App\Admin\Ai;

use App\Admin\Descriptions\DescriptionProviderException;

/** One research allowance per turn, shared by nested passes and page reads. */
final class CatalogResearchBudget
{
    public static function deadline():float
    {
        $attributes=request()->attributes;
        if(!$attributes->has('catalog_research_deadline'))
            $attributes->set('catalog_research_deadline',microtime(true)+max(1,(float)config('catalog-research.total_budget_seconds',45)));
        return min((float)$attributes->get('catalog_research_deadline'),(float)$attributes->get('catalog_ai_deadline',INF));
    }

    public static function beforeSearch():void
    {
        $count=(int)request()->attributes->get('catalog_research_search_requests',0);
        if(self::deadline()-microtime(true)<1)throw new CatalogResearchLimit('time_limit');
        if($count>=min(max(1,(int)config('catalog-research.max_search_requests',3)),
            (int)request()->attributes->get('catalog_search_request_limit',PHP_INT_MAX)))throw new CatalogResearchLimit('request_limit');
        request()->attributes->set('catalog_research_search_requests',$count+1);
    }

    public static function canSearch(float $minimumSeconds=1):bool
    {
        return self::deadline()-microtime(true)>=$minimumSeconds
            && (int)request()->attributes->get('catalog_research_search_requests',0)<min(
                max(1,(int)config('catalog-research.max_search_requests',3)),
                (int)request()->attributes->get('catalog_search_request_limit',PHP_INT_MAX));
    }
}
