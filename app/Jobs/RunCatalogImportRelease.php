<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\{ShouldQueue,ShouldBeEncrypted};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use App\Admin\CatalogImportReleaseOperation;
final class RunCatalogImportRelease implements ShouldQueue,ShouldBeEncrypted {
    use Queueable;
    public int $tries=1;
    public int $timeout=600;
    public function __construct(public string $id,public int $userId,public string $conversation,public string $upload,public string $action,public array $input){}
    public function handle():void {
        $state=\Illuminate\Support\Facades\Cache::get(CatalogImportReleaseOperation::key($this->id));if(!$state||$state['status']!=='running')return;
        $user=\App\Models\User::find($this->userId);if(!$user||!$user->canAccessAdmin()){$this->failed();return;}
        $previous=app('request');$request=Request::create('/','POST',$this->input);$request->setUserResolver(fn()=>$user);app()->instance('request',$request);Auth::setUser($user);
        try{$controller=app(\App\Http\Controllers\Admin\CatalogChatImportController::class);$response=$this->action==='photos'?$controller->photos($request,$this->conversation,$this->upload):$controller->publish($request,$this->conversation,$this->upload);CatalogImportReleaseOperation::finish($this->id,$response->getData(true));}
        catch(\Throwable $error){CatalogImportReleaseOperation::finish($this->id,null,$error instanceof \Illuminate\Validation\ValidationException?collect($error->errors())->flatten()->first():'Действие не завершено. Обновите список товаров перед повтором.');}
        finally{app()->instance('request',$previous);Auth::forgetGuards();}
    }
    public function failed(?\Throwable $error=null):void {CatalogImportReleaseOperation::finish($this->id,null,'Действие не завершено. Обновите список товаров перед повтором.');}
}
