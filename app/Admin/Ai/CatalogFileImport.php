<?php
namespace App\Admin\Ai;

use App\Admin\{CatalogDraftImport,CatalogPriceWorkflow};
use Illuminate\Support\Facades\{DB,Storage};
use Symfony\Component\Process\Process;

/** Deterministic partial import. File contents are data, never model instructions. */
class CatalogFileImport
{
    public function refineBrand(string $conversation,string $brand,?string $active=null): ?string
    {
        return app(\App\Admin\CatalogImportOperations::class)->refineBrand($conversation,$brand,$active);
    }
    public function parse(string $directory): array
    {
        $disk=Storage::disk('local'); $path=$disk->path($directory.'/source.xlsx');
        $zip=new \ZipArchive;
        $isZip=$zip->open($path)===true;
        if($isZip) { try { $bytes=0; for($i=0;$i<$zip->numFiles;$i++) $bytes+=$zip->statIndex($i)['size'];
            abort_if($zip->numFiles>10000 || $bytes>200*1024*1024,422,'Слишком большой распакованный Excel.');
        } finally { $zip->close(); } }
        // Matching is performed by the real importer, not by an LLM.
        $disk->put($directory.'/snapshot.json','[]');
        $process=new Process([config('catalog-import.python'),base_path('scripts/catalog_preview.py'),$path,
            '--existing',$disk->path($directory.'/snapshot.json'),'--output',$disk->path($directory)],base_path(),['PYTHONUTF8'=>'1']);
        $process->setTimeout(180); $process->run();
        if (!$process->isSuccessful()) {
            $p=new Process([config('catalog-import.python'),base_path('scripts/catalog_excel_adapter.py'),'inspect',$path,$disk->path($directory.'/inspection.json')],base_path(),['PYTHONUTF8'=>'1']);
            $p->setTimeout(90);$p->run();
            if(!$p->isSuccessful()) {
                logger()->error('Assistant Excel reader failed',['python'=>config('catalog-import.python'),'exit_code'=>$p->getExitCode(),'stderr'=>mb_substr($p->getErrorOutput(),0,4000),'stdout'=>mb_substr($p->getOutput(),0,1000)]);
                abort(422,'Не удалось запустить обработку Excel на сервере. Причина записана в журнал; это не означает, что файл защищён паролем.');
            }
            $inspection=json_decode($disk->get($directory.'/inspection.json'),true,flags:JSON_THROW_ON_ERROR);
            if(isset($inspection['records'])) {
                $json=json_encode($inspection['records'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$disk->put($directory.'/staged-products.json',$json);
                $summary=['source_profile'=>$inspection['profile'],'rules_version'=>'tradeonline-v1'];
            } else return app(CatalogExcelMapping::class)->resolve(['directory'=>$directory,'file_hash'=>hash_file('sha256',$path),'categories'=>[],'brands'=>[],'selected'=>[],'selected_brands'=>[],'total'=>0,'inspection'=>$inspection]);
        }
        $summary??=json_decode($disk->get($directory.'/summary.json'),true,flags:JSON_THROW_ON_ERROR);
        $json=$disk->get($directory.'/staged-products.json'); $rows=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
        $categories=collect($rows)->filter(fn($r)=>filled($r['section']))->groupBy('section')->map(fn($r,$name)=>['name'=>$name,'count'=>$r->count()])->values()->all();
        abort_unless(count($categories),422,'В прайсе нет распознанных категорий каталога.');
        $brands=collect($rows)->pluck('brand')->filter()->unique()->sort()->values()->all();
        return ['directory'=>$directory,'file_hash'=>hash_file('sha256',$path),'staged_hash'=>hash('sha256',$json),
            'profile'=>$summary['source_profile'],'version'=>$summary['rules_version'],'categories'=>$categories,'brands'=>$brands,'selected_brands'=>[],'total'=>count($rows),'selected'=>[]];
    }

    public function rows(array $data): array
    {
        $disk=Storage::disk('local');
        abort_unless($disk->exists($data['directory'].'/source.xlsx')&&$disk->exists($data['directory'].'/staged-products.json'),409,'Файл или подготовленный снимок недоступен. Загрузите файл заново.');
        abort_unless(hash_equals($data['file_hash'],hash_file('sha256',$disk->path($data['directory'].'/source.xlsx'))),409,'Исходный файл изменился. Загрузите его заново.');
        $json=$disk->get($data['directory'].'/staged-products.json');
        abort_unless(hash_equals($data['staged_hash'],hash('sha256',$json)),409,'Подготовленные данные изменились. Загрузите файл заново.');
        return array_values(array_filter(json_decode($json,true,flags:JSON_THROW_ON_ERROR),fn($r)=>in_array($r['section'],$data['selected'],true) && (empty($data['selected_brands']) || in_array($r['brand'],$data['selected_brands'],true))));
    }

    public function fingerprint(): string
    {
        return app(CatalogPriceWorkflow::class)->fingerprint();
    }

    public function adapt(array $data,array $config): array
    {
        $disk=Storage::disk('local');$dir=$data['directory'];$path=$disk->path($dir.'/source.xlsx');
        abort_unless(hash_equals($data['file_hash'],hash_file('sha256',$path)),409,'Файл изменился.');
        $disk->put($dir.'/mapping.json',json_encode($config,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $p=new Process([config('catalog-import.python'),base_path('scripts/catalog_excel_adapter.py'),'convert',$path,$disk->path($dir.'/staged-products.json'),'--config',$disk->path($dir.'/mapping.json')],base_path(),['PYTHONUTF8'=>'1']);
        $p->setTimeout(180);$p->run();abort_unless($p->isSuccessful(),422,'Не удалось преобразовать лист. Проверьте выбранные колонки и размер таблицы.');
        $json=$disk->get($dir.'/staged-products.json');$rows=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
        abort_unless(count($rows),422,'На листе нет товарных строк.');
        $categories=collect($rows)->filter(fn($r)=>filled($r['section']))->groupBy('section')->map(fn($r,$name)=>['name'=>$name,'count'=>$r->count()])->values()->all();
        return [...$data,'staged_hash'=>hash('sha256',$json),'profile'=>'excel-'.substr(hash('sha256',mb_strtolower(trim($config['supplier_name']))),0,32),'version'=>'excel-mapped-v2',
            'categories'=>$categories,'brands'=>collect($rows)->pluck('brand')->filter()->unique()->sort()->values()->all(),
            'selected'=>array_column($categories,'name'),'selected_brands'=>[],'total'=>count($rows),'mapping'=>$config,
            'mapping_report'=>[...($data['mapping_report']??[]),'rows'=>count($rows),'held'=>count(array_filter($rows,fn($r)=>!empty($r['errors'])||$r['status']==='review'))]];
    }

    public function run(array $data, bool $preview): array
    {
        abort_if(isset($data['pending_brand']),422,'Сначала уточните ожидающий выбор бренда.');
        $rows=$this->rows($data); abort_unless(count($rows),422,'Выберите непустую категорию.');
        $upload=\App\Models\CatalogPriceUpload::findOrFail($data['operation_id']);
        $upload->data=$data;
        $workflow=app(CatalogPriceWorkflow::class);
        DB::beginTransaction();
        try {
            $fingerprint=$workflow->fingerprint();
            if (!$preview) abort_unless(hash_equals($data['fingerprint'] ?? '',$fingerprint),409,'Каталог или правила изменились. Обновите предпросмотр.');
            $upload->fingerprint=$fingerprint;
            $safety=\App\Admin\CatalogPriceSafety::inspect($upload,$rows);
            if(!$preview){
                abort_if((bool)$safety['blocked'],422,implode(' ',$safety['blocked']));
                abort_if($safety['warnings'] && !hash_equals($safety['token'],$data['safety_ack']??''),422,'Подтвердите предупреждения актуального предпросмотра.');
            }
            $result=$workflow->executeRows($rows,$data['profile'],$data['file_hash'],$data['version'],$data['selected']);
            if($preview){unset($result['summary']['batch_id']);DB::rollBack();}
            else {
                DB::table('catalog_product_events')->where('batch_id',$result['summary']['batch_id'])->whereNull('user_id')->update(['user_id'=>auth()->id()]);
                DB::commit();
            }
            return [...$result,'fingerprint'=>$fingerprint,'safety'=>$safety];
        } catch (\Throwable $e) { DB::rollBack(); throw $e; }
    }
}
