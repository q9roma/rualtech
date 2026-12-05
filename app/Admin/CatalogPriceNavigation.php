<?php
namespace App\Admin;

use App\Models\CatalogPriceUpload;

/** Navigation availability is distinct from permission to execute an import. */
final class CatalogPriceNavigation
{
    public static function state(?CatalogPriceUpload $upload, ?string $requested=null): array
    {
        $status=$upload?->status;
        $applied=$status==='completed';
        $checked=(bool)$upload?->summary && in_array($status,['ready','applying','completed'],true);
        $canApply=$checked || $status==='applying' || $applied;
        $default=!$upload?'upload':($applied?'result':($status==='applying'?'apply':'compare'));
        $steps=[
            'upload'=>['enabled'=>true,'completed'=>(bool)$upload,'reason'=>''],
            'compare'=>['enabled'=>(bool)$upload,'completed'=>$checked,'reason'=>$upload?'':'Сначала загрузите прайс.'],
            'apply'=>['enabled'=>$canApply,'completed'=>$applied,'reason'=>$canApply?'':(in_array($status,['failed','stale'],true)?'Сначала повторите проверку прайса.':'Сначала дождитесь готового сравнения.')],
            'photos'=>['enabled'=>$applied,'completed'=>false,'reason'=>$applied?'':'Фотографии доступны после успешного применения прайса.'],
            'result'=>['enabled'=>$applied,'completed'=>false,'reason'=>$applied?'':'Итог доступен после успешного применения прайса.'],
        ];
        $section=$requested??$default;
        $notice='';
        if(!isset($steps[$section]) || !$steps[$section]['enabled']){
            $notice=$steps[$section]['reason']??'Этот этап пока недоступен.';
            $section=$default;
        }
        return compact('section','steps','notice');
    }
}
