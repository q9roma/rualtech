<?php
namespace App\Admin;
use Illuminate\Validation\ValidationException;
/** Compact all/except selection over the existing release scope; pagination never defines scope. */
final class CatalogImportReleaseSelection {
    public static function rules():array {return ['selection'=>'required|array:all,ids','selection.all'=>'required|boolean','selection.ids'=>'present|array','selection.ids.*'=>'integer|min:1|distinct'];}
    public function candidates(array $preview,string $mode):array {
        return array_values(array_filter($mode==='photos'?[...$preview['publish'],...$preview['blocked']]:$preview['publish'],fn($row)=>$row['can_edit']&&$row['group']==='new'));
    }
    public function resolve(array $preview,string $mode,array $selection):array {
        $allowed=array_column($this->candidates($preview,$mode),'id');$ids=array_map('intval',$selection['ids']);
        if(array_diff($ids,array_column([...$preview['publish'],...$preview['blocked']],'id')))throw ValidationException::withMessages(['selection'=>'Список товаров изменился. Обновите выбор.']);
        return array_values($selection['all']?array_diff($allowed,$ids):array_intersect($allowed,$ids));
    }
    public function page(array $preview,array $input):array {
        $mode=$input['mode'];$selection=$input['selection'];$rows=$this->candidates($preview,$mode);$chosen=$this->resolve($preview,$mode,$selection);
        $category=(string)($input['category']??'');$search=mb_strtolower(trim($input['search']??''));
        $matched=array_values(array_filter($rows,function($row)use($category,$search){
            if($category!==''&&(string)($row['category_id']??0)!==$category)return false;
            $text=mb_strtolower($row['name'].' '.$row['sku'].' '.$row['brand']);
            foreach(preg_split('/\s+/u',$search,-1,PREG_SPLIT_NO_EMPTY) as $word)if(!str_contains($text,$word))return false;
            return true;
        }));
        $ids=array_column($matched,'id');$operation=$input['operation']??null;
        if($operation){
            $chosen=$operation==='select_matching'?array_values(array_unique([...$chosen,...$ids])):array_values(array_diff($chosen,$ids));
            $all=array_column($rows,'id');$excluded=array_values(array_diff($all,$chosen));
            $selection=count($excluded)<=count($chosen)?['all'=>true,'ids'=>$excluded]:['all'=>false,'ids'=>$chosen];
        }
        $selectedSet=array_fill_keys($chosen,true);$categories=[];
        foreach($rows as $row){$key=$row['category_id']??0;$categories[$key]??=['id'=>$key,'name'=>$row['category'],'section'=>$row['section'],'total'=>0,'selected'=>0];$categories[$key]['total']++;if(isset($selectedSet[$row['id']]))$categories[$key]['selected']++;}
        $matchedCount=count($matched);$matchedSelected=count(array_intersect($ids,$chosen));
        if(($input['view']??'all')==='selected')$matched=array_values(array_filter($matched,fn($row)=>isset($selectedSet[$row['id']])));
        if(($input['view']??'all')==='unselected')$matched=array_values(array_filter($matched,fn($row)=>!isset($selectedSet[$row['id']])));
        $total=count($matched);$pages=max(1,(int)ceil($total/40));$page=min($pages,(int)($input['page']??1));
        return ['rows'=>array_map(fn($row)=>[...$row,'selected'=>isset($selectedSet[$row['id']])],array_slice($matched,($page-1)*40,40)),
            'page'=>$page,'pages'=>$pages,'total'=>$total,'eligible'=>count($rows),'unpublished'=>count($preview['publish'])+count($preview['blocked']),
            'blocked'=>count($preview['blocked']),'selected'=>count($chosen),'matched'=>$matchedCount,'matched_selected'=>$matchedSelected,
            'categories'=>array_values($categories),'selection'=>$selection,'token'=>$preview['token']];
    }
}
