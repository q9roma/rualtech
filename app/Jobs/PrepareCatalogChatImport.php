<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\{Auth,DB};
use App\Models\{CatalogPriceUpload,User};
use App\Admin\CatalogImportOperations;
final class PrepareCatalogChatImport implements ShouldQueue {
    use Queueable;
    public int $tries=1;public int $timeout=300;
    public function __construct(public string $id){}
    public function handle(\App\Admin\Ai\CatalogFileImport $service):void {
        $upload=CatalogPriceUpload::find($this->id);if(!$upload)return;
        if($upload->status==='cancel_requested'){$upload->update(['status'=>'cancelled']);app(CatalogImportOperations::class)->remove($upload);return;}
        if($upload->status!=='preparing')return;
        $user=User::find($upload->user_id);if(!$user||!$user->canAccessAdmin()){$this->failed();return;}
        Auth::setUser($user);
        try {
            $parsed=$service->parse($upload->directory());
            DB::transaction(function()use($parsed){
                $current=CatalogPriceUpload::whereKey($this->id)->lockForUpdate()->first();if(!$current)return;
                if($current->status==='cancel_requested'){$current->update(['status'=>'cancelled']);return;}
                if($current->status!=='preparing')return;
                $data=[...$current->data,...$parsed];$operations=app(CatalogImportOperations::class);
                if(!isset($parsed['inspection']))$data=$operations->resolveBrand($data);
                $operations->save($this->id,$data,isset($parsed['inspection'])?'mapping':'uploaded');
            });
            $current=CatalogPriceUpload::find($this->id);if($current?->status==='cancelled')app(CatalogImportOperations::class)->remove($current);
        }catch(\Throwable $error){report($error);$this->failed($error);}
        finally{Auth::forgetGuards();}
    }
    public function failed(?\Throwable $exception=null):void {
        $upload=CatalogPriceUpload::find($this->id);if(!$upload)return;
        if($upload->status==='cancel_requested'){$upload->update(['status'=>'cancelled']);app(CatalogImportOperations::class)->remove($upload);}
        elseif($upload->status==='preparing')$upload->update(['status'=>'failed','error'=>'Разбор файла не завершён. Повторите загрузку исходного файла.']);
    }
}
