<?php
namespace App\Http\Controllers\Admin;

use App\Admin\Ai\CatalogFileImport;
use App\Admin\CatalogImportOperations;
use App\Admin\CatalogImportSession;
use App\Models\CatalogPriceUpload;
use App\Http\Controllers\Controller;
use App\Models\{CatalogConversation,Product};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Gate,Storage};
use Illuminate\Support\Str;

class CatalogChatImportController extends Controller
{
    private function conversation(Request $r,string $conversation): void {
        Gate::authorize('create',Product::class);
        CatalogConversation::where('user_id',$r->user()->id)->findOrFail($conversation);
    }
    private function query(Request $r,string $conversation) { $this->conversation($r,$conversation); return DB::table('catalog_price_uploads')->where('user_id',$r->user()->id)->where('conversation_id',$conversation)->whereNull('archived_at')->whereNotIn('status',['cancelled','cancel_requested']); }
    public function payload($row): array {
        $d=json_decode($row->data,true);
        $scope=app(CatalogImportOperations::class)->brandScope($d);
        $brands=array_column($scope['available_brands'],'name');
        $sections=\App\Models\ProductCategory::whereNull('parent_id')->get();
        $tree=collect(json_decode(file_get_contents(config_path('catalog-taxonomy.json')),true,flags:JSON_THROW_ON_ERROR))->keyBy('name');
        $categories=array_map(function($category)use($sections,$tree){
            $definition=$tree->get($category['name']);
            $matches=$definition?$sections->where('code',$definition['code']):$sections->where('name',$category['name']);
            return [...$category,'catalog_status'=>$matches->count()===1?'existing':($matches->isEmpty()?'new':'ambiguous'),'catalog_category_id'=>$matches->count()===1?$matches->first()->id:null];
        },$d['categories']);
        return ['id'=>$row->id,'name'=>$row->name,'price_date'=>$row->price_date,'status'=>$row->status,
            'conversation_title'=>CatalogConversation::whereKey($row->conversation_id)->value('title'),
            'import_session'=>app(CatalogImportSession::class)->state($row->conversation_id),
            'selection_version'=>app(CatalogImportOperations::class)->selectionVersion($d,$row->price_date),
            'issue_groups'=>app(CatalogImportOperations::class)->issues($d),
            'mode'=>$row->mode,'url'=>'/admin/catalog-prices/'.$row->id,'pending_brand'=>$d['pending_brand']??null,'selection_error'=>$d['selection_error']??null,'safety'=>$d['safety']??null,'error'=>$row->error??null,
            'date_source'=>$d['date_source']??'manual',
            ...$scope,'selection_notice'=>$d['selection_notice']??null,
            'categories'=>$categories,'brands'=>$brands,'brand_catalog'=>app(\App\Admin\CatalogImportBrands::class)->compare($brands),'selected'=>$d['selected'],'selected_brands'=>$d['selected_brands']??[],
            'total'=>$d['total'],'preview'=>$d['preview']??null,'token'=>$d['token']??null,
            'inspection'=>$d['inspection']??null,
            'suggestion'=>$d['suggestion']??null,
            'mapping_report'=>$d['mapping_report']??null,
            'taxonomy'=>\App\Models\ProductCategory::whereNotNull('parent_id')->with('parent')->get()->map(fn($c)=>['id'=>$c->id,'name'=>$c->name,'section'=>$c->parent?->name]),
            'warning'=>null];
    }
    public function index(Request $r,string $conversation) { return response()->json(['imports'=>$this->query($r,$conversation)->latest()->limit(10)->get()->map(fn($row)=>$this->payload($row)),'import_session'=>app(CatalogImportSession::class)->state($conversation)]); }
    public function reserve(Request $r,string $conversation) {
        $this->conversation($r,$conversation);
        $v=$r->validate(['import_id'=>'required|uuid','name'=>'required|string|max:255']);
        [$id,$created]=DB::transaction(function()use($v,$r,$conversation){
            $sessions=app(CatalogImportSession::class);[$id,$u]=$sessions->claim($conversation,$v['import_id']);
            if($u){
                if($u->archived_at || in_array($u->status,['cancelled','cancel_requested'],true))$sessions->fail($conversation,'import_session_closed','Сессия закрыта. Создайте новый диалог.');
                if($u->name!==$v['name'])$sessions->fail($conversation,'import_file_mismatch','В этой сессии уже выбран другой файл. Создайте новый диалог.');
                return [$id,false];
            }
            $dir='catalog-prices/'.$r->user()->id.'/'.$id;
            CatalogPriceUpload::create(['id'=>$id,'user_id'=>$r->user()->id,'conversation_id'=>$conversation,'mode'=>'partial','name'=>$v['name'],
                'status'=>'uploading','file_hash'=>str_repeat('0',64),'storage_directory'=>$dir,
                'data'=>['operation_id'=>$id,'directory'=>$dir,'categories'=>[],'brands'=>[],'selected'=>[],'selected_brands'=>[],'total'=>0,'date_source'=>'pending']]);
            CatalogConversation::findOrFail($conversation)->nameFromImport($v['name']);
            return [$id,true];
        });
        return response()->json($this->payload(DB::table('catalog_price_uploads')->where('id',$id)->first()),$created?201:200);
    }

    public function store(Request $r,string $conversation,CatalogFileImport $service) {
        $this->conversation($r,$conversation);
        $r->validate(['import_id'=>'nullable|uuid','reserved'=>'sometimes|boolean','file'=>'required|file|extensions:xlsx,xls|max:20480','last_modified'=>'nullable|integer|min:1|max:4102444800000','price_date'=>'nullable|date_format:Y-m-d|before_or_equal:'.now('Europe/Moscow')->toDateString()]);
        $date=$r->filled('price_date')?['date'=>$r->input('price_date'),'source'=>'manual']:\App\Admin\Ai\CatalogPriceDate::detect($r->file('file')->getClientOriginalName(),$r->file('file')->getRealPath(),$r->integer('last_modified')?:null);
        if(!$date) throw \Illuminate\Validation\ValidationException::withMessages(['price_date'=>'Не удалось определить дату прайса. Укажите её для этого файла.']);
        [$upload,$parse]=DB::transaction(function()use($r,$conversation,$date){
            $sessions=app(CatalogImportSession::class);[$id,$u]=$sessions->claim($conversation,$r->input('import_id'));
            if($r->boolean('reserved')&&!$u)$sessions->fail($conversation,'import_session_closed','Регистрация отсутствует. Сначала зарегистрируйте файл.');
            $hash=hash_file('sha256',$r->file('file')->getRealPath());
            if($u){
                if($u->archived_at || in_array($u->status,['cancelled','cancel_requested'],true))$sessions->fail($conversation,'import_session_closed','Сессия закрыта. Создайте новый диалог.');
                if(($u->file_hash!==str_repeat('0',64)&&!hash_equals($u->file_hash,$hash)) || ($u->status==='uploading' && $u->name!==$r->file('file')->getClientOriginalName()))
                    $sessions->fail($conversation,'import_file_mismatch','Это другой файл. Для другого прайса создайте новый диалог.');
                if(!in_array($u->status,['uploading','failed'],true))return [$u,false];
            }
            $dir=$u?->directory()??'catalog-prices/'.$r->user()->id.'/'.$id;
            $data=[...($u?->data??[]),'operation_id'=>$id,'directory'=>$dir,'file_hash'=>$hash,'date_source'=>$date['source'],
                'categories'=>[],'brands'=>[],'selected'=>[],'selected_brands'=>[],'total'=>0];
            if($u){$u->update(['status'=>'preparing','price_date'=>$date['date'],'file_hash'=>$hash,'data'=>$data,'error'=>null]);return [$u,true];}
            $u=CatalogPriceUpload::create(['id'=>$id,'user_id'=>$r->user()->id,'conversation_id'=>$conversation,'mode'=>'partial',
                'name'=>mb_substr($r->file('file')->getClientOriginalName(),0,255),'price_date'=>$date['date'],'status'=>'preparing',
                'file_hash'=>$hash,'storage_directory'=>$dir,'data'=>$data]);
            CatalogConversation::findOrFail($conversation)->nameFromImport($u->name);
            return [$u,true];
        });
        $id=$upload->id;$dir=$upload->directory();
        if(!$parse)return response()->json($this->payload(DB::table('catalog_price_uploads')->where('id',$id)->first()),$upload->status==='preparing'?202:200);
        try {
            $r->file('file')->storeAs($dir,'source.xlsx','local');
            if($r->boolean('async')){
                \App\Jobs\PrepareCatalogChatImport::dispatch($id)->onConnection('database')->onQueue('catalog-ai');
                return response()->json($this->payload(DB::table('catalog_price_uploads')->where('id',$id)->first()),202);
            }
            $parsed=$service->parse($dir);
            DB::transaction(function()use($id,$parsed){
                $u=CatalogPriceUpload::whereKey($id)->lockForUpdate()->firstOrFail();
                if($u->status==='cancel_requested'){$u->update(['status'=>'cancelled']);return;}
                abort_unless($u->status==='preparing',409);
                // Read the current row after parsing: a chat refinement may have arrived meanwhile.
                $d=[...$u->data,...$parsed];
                if(isset($u->data['pending_brand']))$d['pending_brand']=$u->data['pending_brand'];
                $ops=app(CatalogImportOperations::class);
                if(!isset($parsed['inspection']))$d=$ops->resolveBrand($d);
                $ops->save($id,$d,isset($parsed['inspection'])?'mapping':'uploaded');
            });
        } catch(\Throwable $e) {
            CatalogPriceUpload::whereKey($id)->where('status','preparing')->update(['status'=>'failed','error'=>'Разбор файла не завершён. Загрузите файл повторно или удалите его.']);
            CatalogPriceUpload::whereKey($id)->where('status','cancel_requested')->update(['status'=>'cancelled']);
            $cancelled=CatalogPriceUpload::whereKey($id)->where('status','cancelled')->first();
            if($cancelled){app(CatalogImportOperations::class)->remove($cancelled);return response()->json(['id'=>$id,'status'=>'cancelled']);}
            throw $e;
        }
        $upload->refresh();
        if($upload->status==='cancelled'){app(CatalogImportOperations::class)->remove($upload);return response()->json(['id'=>$id,'status'=>'cancelled']);}
        return response()->json($this->payload(DB::table('catalog_price_uploads')->where('id',$id)->first()));
    }
    public function destroy(Request $r,string $conversation,string $id) {
        $this->conversation($r,$conversation);
        $u=CatalogPriceUpload::where('user_id',$r->user()->id)->where('conversation_id',$conversation)->findOrFail($id);
        return response()->json(['id'=>$id,'status'=>app(CatalogImportOperations::class)->remove($u)]);
    }
    public function publication(Request $request,string $conversation,string $id) {
        $row=$this->query($request,$conversation)->where('id',$id)->firstOrFail();abort_unless($row->status==='completed',409);
        $preview=app(\App\Admin\CatalogRelease::class)->preview(CatalogPriceUpload::findOrFail($id),true);
        return response()->json($request->boolean('compact')?['unpublished'=>count($preview['publish'])+count($preview['blocked']),'operation'=>\App\Admin\CatalogImportReleaseOperation::publicState(\App\Admin\CatalogImportReleaseOperation::latest($id))]:$preview);
    }
    public function photoResults(Request $request,string $conversation,string $id) {
        $this->query($request,$conversation)->where('id',$id)->firstOrFail();$upload=CatalogPriceUpload::findOrFail($id);
        abort_unless($upload->status==='completed',409);
        $ids=app(\App\Admin\CatalogRelease::class)->photoScope($upload);
        return response()->json(app(\App\Admin\CatalogImportPhotoOverview::class)->data($request,$ids,$upload->id));
    }
    public function publicationOperation(Request $request,string $conversation,string $id,string $operation) {
        $this->query($request,$conversation)->where('id',$id)->firstOrFail();$state=\Illuminate\Support\Facades\Cache::get(\App\Admin\CatalogImportReleaseOperation::key($operation));
        abort_unless($state&&$state['upload_id']===$id&&$state['user_id']===$request->user()->id,404);
        return response()->json(\App\Admin\CatalogImportReleaseOperation::publicState($state));
    }
    public function publicationSelection(Request $request,string $conversation,string $id) {
        $this->query($request,$conversation)->where('id',$id)->firstOrFail();$upload=CatalogPriceUpload::findOrFail($id);abort_unless($upload->status==='completed',409);
        $input=$request->validate([...\App\Admin\CatalogImportReleaseSelection::rules(),'mode'=>'required|in:photos,publish','category'=>'nullable|integer|min:0','search'=>'nullable|string|max:200','page'=>'sometimes|integer|min:1','view'=>'sometimes|in:all,selected,unselected','operation'=>'nullable|in:select_matching,deselect_matching']);
        return response()->json(app(\App\Admin\CatalogImportReleaseSelection::class)->page(app(\App\Admin\CatalogRelease::class)->preview($upload,true),$input));
    }
    public function publish(Request $request,string $conversation,string $id) {
        $row=$this->query($request,$conversation)->where('id',$id)->firstOrFail();abort_unless($row->status==='completed',409);
        $data=$request->validate(['confirmed'=>'required|accepted','token'=>'required|string|size:64','product_ids'=>'required_without:selection|array|min:1','product_ids.*'=>'required|integer|distinct',...($request->has('selection')?\App\Admin\CatalogImportReleaseSelection::rules():[])]);
        $upload=CatalogPriceUpload::findOrFail($id);$service=app(\App\Admin\CatalogRelease::class);
        if($request->boolean('async'))return response()->json(['operation'=>\App\Admin\CatalogImportReleaseOperation::publicState(\App\Admin\CatalogImportReleaseOperation::register($upload,'publish',$data))],202);
        $ids=isset($data['selection'])?app(\App\Admin\CatalogImportReleaseSelection::class)->resolve($service->preview($upload,true),'publish',$data['selection']):array_map('intval',$data['product_ids']);
        $count=$service->execute($upload,'publish',$data['token'],$request->user()->id,['new'],$ids,true);
        $remaining=$service->preview($upload,true);return response()->json(['published_count'=>$count,'unpublished'=>count($remaining['publish'])+count($remaining['blocked'])]);
    }
    public function photos(Request $request,string $conversation,string $id) {
        $this->query($request,$conversation)->where('id',$id)->firstOrFail();
        $data=$request->validate(['confirmed'=>'required|accepted','token'=>'required_with:selection|string|size:64','product_ids'=>'required_without:selection|array|min:1','product_ids.*'=>'required|integer|distinct',...($request->has('selection')?\App\Admin\CatalogImportReleaseSelection::rules():[])]);
        if($request->boolean('async'))return response()->json(['operation'=>\App\Admin\CatalogImportReleaseOperation::publicState(\App\Admin\CatalogImportReleaseOperation::register(CatalogPriceUpload::findOrFail($id),'photos',$data))],202);
        $result=DB::transaction(function()use($id,$data){
            $upload=CatalogPriceUpload::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($upload->mode==='partial' && $upload->status==='completed',409);
            $release=app(\App\Admin\CatalogRelease::class);$preview=$release->preview($upload,true);
            if(isset($data['selection']))abort_unless(hash_equals($preview['token'],$data['token']??''),422,'Список изменился. Обновите выбор.');
            $ids=isset($data['selection'])?app(\App\Admin\CatalogImportReleaseSelection::class)->resolve($preview,'photos',$data['selection']):array_map('intval',$data['product_ids']);abort_unless($ids,422,'Выберите товары.');$scope=app(\App\Admin\CatalogRelease::class)->scope($upload);
            $products=\App\Models\Product::whereIn('id',$scope)->where('is_active',false)->lockForUpdate()->get();
            abort_if(array_diff($ids,$products->pluck('id')->all()),422,'Выберите новые неопубликованные товары этой партии.');
            foreach($products->whereIn('id',$ids) as $product)\Illuminate\Support\Facades\Gate::authorize('update',$product);
            $result=app(\App\Support\CatalogPhotoQueue::class)->plan($upload,$ids);
            foreach(DB::table('catalog_photo_tasks')->where('upload_id',$upload->id)->whereIn('product_id',$ids)->where('status','queued')->pluck('id') as $taskId)\App\Jobs\FindCatalogImportPhoto::dispatch($taskId)->onConnection('database')->onQueue('catalog-photos')->afterCommit();
            return $result;
        });
        return response()->json([...$result,'url'=>'/admin/catalog-photo-queue?upload='.$id]);
    }
    public function products(Request $r,string $conversation,string $id,CatalogFileImport $service) {
        $v=$r->validate(['category'=>'required|string|max:255','page'=>'sometimes|integer|min:1|max:10000']);
        $row=$this->query($r,$conversation)->where('id',$id)->firstOrFail();
        $d=json_decode($row->data,true);
        abort_unless(in_array($v['category'],array_column($d['categories'],'name'),true),422,'Категория отсутствует в файле.');
        // Read verified staged rows of this file, without changing its saved selection.
        $rows=$service->rows([...$d,'selected'=>[$v['category']],'selected_brands'=>[]]);
        $page=(int)($v['page']??1);$perPage=50;
        return response()->json(['category'=>$v['category'],'total'=>count($rows),'page'=>$page,'pages'=>max(1,(int)ceil(count($rows)/$perPage)),
            'products'=>array_map(fn($row)=>['row'=>$row['row'],'name'=>$row['name'],'sku'=>$row['sku'],'brand'=>$row['brand'],'price'=>$row['price']??null,'currency'=>$row['currency']??'RUB'],array_slice($rows,($page-1)*$perPage,$perPage))]);
    }
    public function preview(Request $r,string $conversation,string $id,CatalogFileImport $service) {
        $r->validate(['selection_version'=>'nullable|string|size:64','categories'=>'required|array|min:1|max:30','categories.*'=>'required|string|distinct|max:255','brands'=>'present|array|max:500','brands.*'=>'required|string|distinct|max:255']);
        return DB::transaction(function()use($r,$conversation,$id,$service){
            // Serialize before the first non-locking read (also on MySQL REPEATABLE READ).
            DB::table('product_categories')->orderBy('id')->lockForUpdate()->first();
            $q=$this->query($r,$conversation)->where('id',$id); $row=(clone $q)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($row->status,['uploaded','ready'],true),409,'Файл ещё не готов или уже применён.'); $d=json_decode($row->data,true);$d['operation_id']=$id;
            app(CatalogImportOperations::class)->assertSelectionVersion($r->input('selection_version'),$d,$row->price_date);
            abort_if(array_diff($r->input('categories'),array_column($d['categories'],'name')) || array_diff($r->input('brands'),$d['brands']??[]),422,'Выберите категории и бренды из файла.');
            $d=app(CatalogImportOperations::class)->selectScope($d,$r->input('categories'),$r->input('brands'));
            $result=$service->run($d,true); $d['fingerprint']=$result['fingerprint'];$d['safety']=$result['safety']; unset($result['fingerprint']);
            $d['preview']=$result; $d['token']=Str::random(64);
            app(CatalogImportOperations::class)->save($id,$d,'ready');
            return response()->json($this->payload($q->first()));
        });
    }
    public function selection(Request $r,string $conversation,string $id) {
        $r->validate(['selection_version'=>'nullable|string|size:64','categories'=>'present|array|max:30','categories.*'=>'required|string|distinct|max:255','brands'=>'present|array|max:500','brands.*'=>'required|string|distinct|max:255','price_date'=>'nullable|date_format:Y-m-d|before_or_equal:'.now('Europe/Moscow')->toDateString()]);
        return DB::transaction(function()use($r,$conversation,$id){
            $q=$this->query($r,$conversation)->where('id',$id);$row=(clone $q)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($row->status,['uploaded','ready']),409);$d=json_decode($row->data,true);
            app(CatalogImportOperations::class)->assertSelectionVersion($r->input('selection_version'),$d,$row->price_date);
            abort_if(array_diff($r->input('categories'),array_column($d['categories'],'name')) || array_diff($r->input('brands'),$d['brands']),422);
            $d=app(CatalogImportOperations::class)->selectScope($d,$r->input('categories'),$r->input('brands'));$d=app(CatalogImportOperations::class)->invalidate($d);
            if($r->filled('price_date'))$d['date_source']='manual';
            app(CatalogImportOperations::class)->save($id,$d,'uploaded',['price_date'=>$r->input('price_date')?:$row->price_date]);
            return response()->json($this->payload($q->first()));
        });
    }
    public function mapping(Request $r,string $conversation,string $id,CatalogFileImport $service) {
        $v=$r->validate(['selection_version'=>'nullable|string|size:64','sheet'=>'required|string|max:255','header_row'=>'required|integer|min:1|max:15','mapping'=>'required|array:name,brand,sku,price,currency,availability,stock_free,stock_transit,category',
            'mapping.*'=>'nullable|integer|min:1|max:60','mapping.name'=>'required|integer','mapping.sku'=>'required|integer','mapping.price'=>'required|integer',
            'mapping.availability'=>'required|integer','mapping.stock_free'=>'required|integer','brand'=>'nullable|string|max:255','supplier_name'=>'required|string|max:100','currency'=>'required|in:RUB','category_id'=>'required|integer','confirmed'=>'required|accepted']);
        return DB::transaction(function()use($r,$conversation,$id,$service,$v){
            $q=$this->query($r,$conversation)->where('id',$id);$row=(clone $q)->lockForUpdate()->firstOrFail();abort_unless($row->status==='mapping',409);
            $d=json_decode($row->data,true);app(CatalogImportOperations::class)->assertSelectionVersion($r->input('selection_version'),$d,$row->price_date);abort_unless(in_array($v['sheet'],array_column($d['inspection']['sheets'],'name')),422);
            $c=\App\Models\ProductCategory::whereNotNull('parent_id')->where('is_active',true)->with('parent')->findOrFail($v['category_id']);
            abort_unless($c->parent?->is_active,422);abort_unless(!empty($v['mapping']['brand']) || filled($v['brand']??null),422,'Выберите колонку бренда или укажите общий бренд.');
            $d=$service->adapt($d,[...$v,'section'=>$c->parent->name,'subcategory'=>$c->name]);$d=app(CatalogImportOperations::class)->resolveBrand(app(CatalogImportOperations::class)->invalidate($d));
            app(CatalogImportOperations::class)->save($id,$d,'uploaded');return response()->json($this->payload($q->first()));
        });
    }
    public function apply(Request $r,string $conversation,string $id,CatalogFileImport $service) {
        $r->validate(['token'=>'required|string|size:64','confirmed'=>'required|accepted','safety_ack'=>'nullable|string|size:64']);
        return DB::transaction(function()use($r,$conversation,$id,$service){
            DB::table('product_categories')->orderBy('id')->lockForUpdate()->first();
            $q=$this->query($r,$conversation)->where('id',$id); $row=(clone $q)->lockForUpdate()->firstOrFail(); $d=json_decode($row->data,true);
            abort_unless($row->status==='ready' && hash_equals($d['token']??'',$r->input('token')),409,'Подтверждение устарело. Подготовьте предпросмотр.');
            $d['operation_id']=$id;$d['safety_ack']=$r->input('safety_ack');$result=$service->run($d,false); unset($result['fingerprint']); $d['preview']=$result; unset($d['token']);
            app(CatalogImportOperations::class)->save($id,$d,'completed');
            return response()->json($this->payload($q->first()));
        });
    }
    public function suggest(Request $r,string $conversation,string $id) {
        $r->validate(['answer'=>'nullable|string|max:4000']);
        $q=$this->query($r,$conversation)->where('id',$id);$row=(clone $q)->firstOrFail();abort_unless($row->status==='mapping',409);
        app(\App\Admin\Ai\CatalogExcelMapping::class)->clarify($conversation,$id,$r->input('answer','')??'');
        return response()->json($this->payload($q->first()));
    }
}
