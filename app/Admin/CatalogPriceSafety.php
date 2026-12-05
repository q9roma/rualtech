<?php
namespace App\Admin;

use App\Models\CatalogPriceUpload;
use Illuminate\Support\Facades\Storage;

class CatalogPriceSafety
{
    public static function inspect(CatalogPriceUpload $upload, array $rows): array
    {
        $latest=CatalogPriceUpload::where('source_profile',$upload->source_profile)->where('status','completed')
            ->where('id','!=',$upload->id)->orderByDesc('price_date')->orderByDesc('created_at')->orderByDesc('id')->first();
        $blocked=[]; $warnings=[];
        if (!$rows) $blocked['empty_price']='Пустой прайс нельзя применять.';
        $same=CatalogPriceUpload::where('source_profile',$upload->source_profile)->where('status','completed')->where('file_hash',$upload->file_hash)->where('id','!=',$upload->id)->get();
        $scope=function($u){$d=$u->data??[];$categories=$d['selected']??[];$brands=$d['selected_brands']??[];sort($categories);sort($brands);return [$categories,$brands];};
        $duplicate=$same->contains(fn($u)=>$u->mode==='full'||($upload->mode==='partial'&&$scope($u)===$scope($upload)));
        if ($duplicate) {
            $blocked['duplicate_applied_scope']='Этот файл уже применялся раньше. Его повторное применение может вернуть устаревшие данные.';
        }
        if ($latest && (($upload->price_date && $latest->price_date)
            ? ($upload->price_date < $latest->price_date || ($upload->price_date===$latest->price_date && $upload->created_at->lt($latest->created_at)))
            : $upload->created_at->lt($latest->created_at))) {
            $blocked['newer_applied_price']='Есть более новый применённый прайс. Загрузите актуальный файл.';
        }
        if (!$upload->price_date) $warnings['price_date_missing']='Дата прайса не указана: возраст исходного файла не подтверждён.';
        $baseline=CatalogPriceUpload::where('source_profile',$upload->source_profile)->where('status','completed')->where('mode','full')->where('id','!=',$upload->id)->orderByDesc('price_date')->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($baseline && $upload->mode!=='partial') {
            $path=$baseline->directory().'/staged-products.json';
            if (!Storage::disk('local')->exists($path)) $blocked['baseline_missing']='Не найден предыдущий снимок для проверки полноты.';
            else {
                $json=Storage::disk('local')->get($path);
                if (!hash_equals($baseline->staged_hash ?? '',hash('sha256',$json))) $blocked['baseline_integrity_failed']='Предыдущий снимок не прошёл проверку целостности.';
                else {
                    $old=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
                    if (!$old) $blocked['baseline_empty']='Предыдущий снимок пуст: полноту нового файла нельзя подтвердить.';
                    $key=fn($r)=>CatalogDraftImport::itemKey($upload->source_profile,$r);
                    $before=array_unique(array_map($key,$old)); $after=array_unique(array_map($key,$rows));
                    $missing=count(array_diff($before,$after));
                    if (count($before) && $missing/count($before)>=0.3) $warnings['large_missing_share']="Из прайса исчезло {$missing} из ".count($before).' позиций (не менее 30%). Проверьте, что файл полный.';
                }
            }
        }
        return ['blocked'=>array_values($blocked),'warnings'=>array_values($warnings),'issues'=>[...array_map(fn($code)=>['code'=>$code,'scope'=>'import','blocking'=>true],array_keys($blocked)),...array_map(fn($code)=>['code'=>$code,'scope'=>'import','blocking'=>false],array_keys($warnings))],'token'=>hash('sha256',json_encode([$upload->file_hash,$upload->price_date,$upload->mode,$scope($upload),$upload->fingerprint,$latest?->id,$latest?->price_date,$blocked,$warnings]))];
    }
}
