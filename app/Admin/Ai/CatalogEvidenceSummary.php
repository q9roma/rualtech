<?php
namespace App\Admin\Ai;

final class CatalogEvidenceSummary
{
    public function describe(array $result,array $accepted):array
    {
        $pages=[];
        foreach([...($result['sources']??[]),...($result['rejected_sources']??[])] as $page)$pages[$page['url']]=$page;
        $read=array_filter($pages,fn($s)=>in_array($s['read_status']??'', ['read','read_unconfirmed'],true));
        $matched=array_filter($read,fn($s)=>isset($accepted[substr(hash('sha256',$s['url']),0,16)])
            || in_array($s['rejection']??'', ['uncorroborated_claims','conflicting_claims'],true));
        $usable=array_filter($accepted,fn($s)=>!($s['identity_only']??false));
        $reasons=[];
        foreach($pages as $page){
            $reason=match($page['rejection']??''){
                'identity_not_matched'=>'артикул/модель или бренд не совпали в поисковой выдаче',
                'extract_failed','access_blocked'=>'страница недоступна',
                'empty_document'=>'получен пустой документ',
                'exact_sku_or_brand_missing_in_extracted_text'=>'артикул или бренд не подтверждён текстом',
                'different_model_in_title','different_named_model','ambiguous_identity'=>'другая или неоднозначная модификация',
                'uncorroborated_claims'=>'факты не согласованы независимыми источниками',
                'conflicting_claims'=>'противоречивые характеристики',
                default=>($page['read_status']??'')==='not_read'?'страница не читалась':null,
            };
            if($reason)$reasons[$reason]=($reasons[$reason]??0)+1;
        }
        arsort($reasons);
        $summary='Найдено страниц: '.count($pages).'; прочитано: '.count($read).'; модель подтверждена: '.count($matched).'; источников для текста: '.count($usable).'.';
        if($reasons)$summary.=' Исключения: '.implode('; ',array_map(fn($reason,$count)=>$reason.' — '.$count,array_keys($reasons),array_values($reasons))).'.';
        return ['found_pages'=>count($pages),'identity_matched_pages'=>count($matched),'summary'=>$summary];
    }
}
