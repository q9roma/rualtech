<?php
namespace App\Admin;

use App\Models\{CatalogPriceUpload,Product};
use Illuminate\Support\Facades\{DB,Gate,Storage};

/** Shared registry and lifecycle. Neither dialogue nor model owns catalog writes. */
class CatalogImportOperations
{
    public function brandScope(array $data): array
    {
        $rows=[];
        if(!empty($data['selected']) && isset($data['staged_hash']))
            $rows=app(\App\Admin\Ai\CatalogFileImport::class)->rows([...$data,'selected_brands'=>[]]);
        $counts=[];
        foreach($rows as $row)if(filled($row['brand']??null))$counts[$row['brand']]=($counts[$row['brand']]??0)+1;
        ksort($counts,SORT_NATURAL|SORT_FLAG_CASE);
        return ['available_brands'=>array_map(fn($name,$count)=>['name'=>(string)$name,'count'=>$count],array_keys($counts),array_values($counts)),
            'category_scope_total'=>count($rows),
            'selected_scope_total'=>count(array_filter($rows,fn($row)=>empty($data['selected_brands'])||in_array($row['brand'],$data['selected_brands'],true)))];
    }

    public function selectScope(array $data,array $categories,array $brands): array
    {
        $changed=$categories!==($data['selected']??[]);
        $previous=$data['selected_brands']??[];
        $data['selected']=$categories;
        $available=array_column($this->brandScope($data)['available_brands'],'name');
        $removed=array_values(array_diff($brands,$available));
        // Only a carried-over selection may be pruned; new out-of-scope choices are invalid.
        abort_if($removed && (!$changed || array_diff($removed,$previous)),422,'Выберите бренды из выбранных категорий.');
        $data['selected_brands']=array_values(array_intersect($brands,$available));
        unset($data['selection_notice']);
        if($removed)$data['selection_notice']='После смены категорий сняты недоступные бренды: '.implode(', ',$removed).'. Пустой выбор брендов означает все бренды выбранных категорий.';
        if($brands!==$previous)unset($data['pending_brand'],$data['selection_error']);
        if(isset($data['pending_brand']))$data=$this->resolveBrand($data);
        return $data;
    }

    public function save(string $id,array $data,string $status,array $extra=[]): CatalogPriceUpload
    {
        $upload=CatalogPriceUpload::findOrFail($id);
        $upload->fill([
            'data'=>$data,'status'=>$status,'source_profile'=>$data['profile']??$upload->source_profile,
            'staged_hash'=>$data['staged_hash']??$upload->staged_hash,'rules_version'=>$data['version']??$upload->rules_version,
            'fingerprint'=>$data['fingerprint']??null,'summary'=>$data['preview']['summary']??null,
            'safety'=>$data['safety']??null,'safety_ack'=>null,...$extra,
        ])->save();
        return $upload;
    }

    public function invalidate(array $data): array
    {
        unset($data['preview'],$data['token'],$data['fingerprint'],$data['safety']);
        return $data;
    }

    public function selectionVersion(array $data,?string $date): string
    {
        return hash('sha256',json_encode([$date,$data['selected']??[],$data['selected_brands']??[],$data['pending_brand']??null,$data['mapping']??null,$data['staged_hash']??null],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }

    public function assertSelectionVersion(?string $version,array $data,?string $date): void
    {
        // Optional for existing clients; new clients send the version from the file payload.
        abort_if($version!==null&&!hash_equals($this->selectionVersion($data,$date),$version),409,'Выбор файла уже изменён. Обновите состояние и повторите действие.');
    }

    public function issues(array $data): array
    {
        $groups=[];
        foreach($data['preview']['details']??[] as $row)foreach($row['issues']??[] as $code){
            if(!isset($groups[$code]))$groups[$code]=['code'=>$code,'scope'=>'row','count'=>0,'rows'=>[]];
            $groups[$code]['count']++;
            if(count($groups[$code]['rows'])<20)$groups[$code]['rows'][]=$row['row'];
        }
        return array_values($groups);
    }

    public function context(string $conversation,?string $active=null): array
    {
        if(!Gate::allows('create',Product::class))return ['active_id'=>null,'files'=>[],'actions'=>[]];
        $files=CatalogPriceUpload::where('user_id',auth()->id())->where('conversation_id',$conversation)
            ->whereNull('archived_at')->whereNotIn('status',['cancelled','cancel_requested'])->get();
        if($active!==null)abort_unless($files->contains('id',$active),422,'Активный файл отсутствует в этом диалоге.');
        $editable=$files->whereNotIn('status',['completed','applying']);
        $active??=$editable->count()===1?$editable->first()->id:null;
        return ['active_id'=>$active,'actions'=>['set_import_brand'], 'files'=>$files->map(fn($u)=>[
            'id'=>$u->id,'name'=>$u->name,'status'=>$u->status,'mode'=>$u->mode,'price_date'=>$u->price_date,
            'mapping_report'=>$u->data['mapping_report']??null,
            'brands'=>array_slice($u->data['brands']??[],0,500),'selected'=>$u->data['selected']??[],
            ...$this->brandScope($u->data??[]),
            'selected_brands'=>$u->data['selected_brands']??[],'pending_brand'=>$u->data['pending_brand']??null,
            'issues'=>$this->issues($u->data??[]),'safety'=>$u->data['safety']??null,
        ])->all()];
    }

    public function resolveBrand(array $data): array
    {
        if(!isset($data['pending_brand']))return $data;
        $normal=fn($s)=>mb_strtolower(trim($s));
        $needle=$normal($data['pending_brand']);
        if(in_array($needle,['майкрософт','микрософт'],true))$needle='microsoft';
        $brands=empty($data['selected'])?($data['brands']??[]):array_column($this->brandScope($data)['available_brands'],'name');
        $matches=array_values(array_filter($brands,fn($b)=>$normal($b)===$needle));
        if(count($matches)===1){$data['selected_brands']=$matches;unset($data['pending_brand'],$data['selection_error']);}
        else {
            if(!empty($data['selected']))$data['selected_brands']=[];
            $data['selection_error']='Бренд не найден однозначно в выбранной области. Уточните категории или бренд: применение заблокировано.';
        }
        return $data;
    }

    public function refineBrand(string $conversation,string $brand,?string $active=null): ?string
    {
        Gate::authorize('create',Product::class);
        return DB::transaction(function()use($conversation,$brand,$active){
            $context=$this->context($conversation,$active);
            if(!$context['files'])return null;
            if(!$context['active_id']&&!array_filter($context['files'],fn($f)=>!in_array($f['status'],['completed','applying'],true)))return 'Нет неприменённого файла. Загрузите новый прайс для изменения выбора.';
            if(!$context['active_id'])return 'В диалоге несколько файлов. Выберите нужный прайс, затем повторите ограничение бренда. Выбор не изменён.';
            $u=CatalogPriceUpload::whereKey($context['active_id'])->lockForUpdate()->firstOrFail();
            if($u->archived_at || in_array($u->status,['completed','applying','cancelled','cancel_requested']))return 'Этот импорт нельзя изменить. Выберите неприменённый файл.';
            if($u->status==='failed')return 'Разбор этого файла завершился ошибкой. Загрузите его повторно; выбор не изменён.';
            $d=$this->invalidate($u->data??[]);$d['pending_brand']=$brand;
            if(in_array($u->status,['uploading','preparing','queued','mapping'],true)){
                $this->save($u->id,$d,$u->status);
                return 'Для файла «'.$u->name.'» сохранено ограничение бренда «'.$brand.'». Проверю его после разбора и сопоставления колонок. Ничего не применено.';
            }
            $d=$this->resolveBrand($d);$this->save($u->id,$d,'uploaded');
            return isset($d['pending_brand'])?$d['selection_error']:'В прайсе «'.$u->name.'» выбран только бренд '.$d['selected_brands'][0].'. Категории сохранены. Создайте новый предпросмотр. Ничего не применено.';
        });
    }

    public function remove(CatalogPriceUpload $upload): string
    {
        return DB::transaction(function()use($upload){
            if($upload->conversation_id){
                $conversation=\App\Models\CatalogConversation::whereKey($upload->conversation_id)->lockForUpdate()->first();
                if($conversation)DB::table('catalog_import_sessions')->insertOrIgnore(['conversation_id'=>$upload->conversation_id,'import_id'=>$upload->id,'created_at'=>now()]);
            }
            $u=CatalogPriceUpload::whereKey($upload->id)->lockForUpdate()->firstOrFail();
            if($u->hasAppliedResults()){DB::table('catalog_price_uploads')->where('id',$u->id)->update(['archived_at'=>now()]);return 'archived';}
            abort_if($u->status==='applying',409,'Дождитесь результата применения. Удаление не отменяет изменения каталога.');
            if(in_array($u->status,['preparing','cancel_requested'],true)){$u->update(['status'=>'cancel_requested']);return 'cancel_requested';}
            $directory=$u->directory();
            abort_unless(in_array($directory,['catalog-prices/'.$u->user_id.'/'.$u->id,'catalog-chat-imports/'.$u->user_id.'/'.$u->id],true),409,'Некорректный путь файла.');
            $u->delete();
            DB::afterCommit(fn()=>Storage::disk('local')->deleteDirectory($directory));
            return 'deleted';
        });
    }
}
