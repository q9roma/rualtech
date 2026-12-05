<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\{ShouldQueue,ShouldBeEncrypted};
use Illuminate\Foundation\Queue\Queueable;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
final class PrepareCatalogSpecifications implements ShouldQueue,ShouldBeEncrypted {
    use Queueable;
    public int $tries=1;public int $timeout=100;
    public function __construct(public int $userId,public string $conversation,public string $draft){}
    public function handle():void {
        $user=User::find($this->userId);if(!$user||!$user->canAccessAdmin()){$this->failed();return;}
        $previous=app('request');$request=Request::create('/','POST');$request->setUserResolver(fn()=>$user);
        app()->instance('request',$request);Auth::setUser($user);
        try{
            $response=app(\App\Http\Controllers\Admin\SpecificationProposalController::class)->prepareFromDraft($request,$this->conversation,$this->draft);
            if($response->getStatusCode()>=400)\App\Admin\Ai\CatalogConversationActivity::finish($this->conversation,false,$response->getData(true)['message']??'Подготовка характеристик не завершена.');
        }
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error){\App\Admin\Ai\CatalogConversationActivity::finish($this->conversation,false,$error->getMessage()?:'Черновик недоступен. Обновите диалог.');}
        catch(\Throwable $error){report($error);$this->failed();}
        finally{app()->instance('request',$previous);Auth::forgetGuards();}
    }
    public function failed(?\Throwable $exception=null):void {\App\Admin\Ai\CatalogConversationActivity::finish($this->conversation,false);}
}
