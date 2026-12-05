<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\{ShouldQueue,ShouldBeEncrypted};
use Illuminate\Foundation\Queue\Queueable;
use App\Admin\Ai\{CatalogExecution,CatalogChat};
use App\Models\{User,CatalogConversation};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
final class RunCatalogChat implements ShouldQueue,ShouldBeEncrypted {
    use Queueable;
    /** Must cover search + read_budget + retries + REG generation; worker --timeout must be >= this. */
    public const TIMEOUT_SECONDS=600;
    public int $tries=1;public int $timeout=self::TIMEOUT_SECONDS;
    public function __construct(public int $userId,public string $conversationId,public string $executionId,public array $input){}
    public function handle():void {
        try { $this->execute(); }
        finally {
            $user=User::find($this->userId);
            if($user && $user->canAccessAdmin()) {
                Auth::setUser($user);
                try { app(\App\Admin\Ai\CatalogDescriptionBacklog::class)->afterExecution($this->conversationId,$this->executionId); }
                catch(\Throwable) { \Illuminate\Support\Facades\Log::warning('Description backlog follow-up failed', ['conversation_id'=>$this->conversationId]); }
                finally { Auth::forgetGuards(); }
            }
        }
    }
    public function failed(?\Throwable $error):void {
        $c=CatalogConversation::where('user_id',$this->userId)->find($this->conversationId);
        if(!$c)return;
        try { if(CatalogExecution::owned($this->executionId,$c)['status']!=='completed')CatalogExecution::finish($this->executionId,'failed'); } catch(\Throwable) {}
        $user=User::find($this->userId);
        if(!$user || !$user->canAccessAdmin())return;
        Auth::setUser($user);
        try { app(\App\Admin\Ai\CatalogDescriptionBacklog::class)->afterExecution($this->conversationId,$this->executionId); }
        catch(\Throwable) { \Illuminate\Support\Facades\Log::warning('Description backlog recovery failed', ['conversation_id'=>$this->conversationId]); }
        finally { Auth::forgetGuards(); }
    }
    private function execute():void {
        $c=CatalogConversation::where('user_id',$this->userId)->find($this->conversationId);
        if(!$c)return;
        $run=CatalogExecution::owned($this->executionId,$c);
        if(CatalogExecution::publicState($run)['status']!=='queued')return;
        $user=User::find($this->userId);
        if(!$user||!$user->canAccessAdmin()){CatalogExecution::finish($this->executionId,'failed');return;}
        $previous=app('request');
        $r=Request::create('/admin/assistant/messages','POST',[...$this->input,'conversation_id'=>$c->id,'execution_id'=>$this->executionId]);
        $r->headers->set('Accept','application/json');$r->setUserResolver(fn()=>$user);
        $session=new \Illuminate\Session\Store('catalog-worker',new \Illuminate\Session\ArraySessionHandler(120));$session->start();$r->setLaravelSession($session);
        app()->instance('request',$r);Auth::setUser($user);
        try{
            $response=app(\App\Http\Controllers\Admin\CatalogChatController::class)->send($r,app(CatalogChat::class));
            $run=CatalogExecution::owned($this->executionId,$c);
            if(!CatalogExecution::publicState($run)['terminal'])CatalogExecution::finish($this->executionId,'failed');
        }catch(\Throwable $e){
            $run=CatalogExecution::owned($this->executionId,$c);
            if(!CatalogExecution::publicState($run)['terminal'])CatalogExecution::finish($this->executionId,$run['status']==='cancel_requested'?'cancelled':'failed');
            // Safe state only; raw provider requests/errors must not enter failed_jobs.
        }finally{app()->instance('request',$previous);Auth::forgetGuards();}
    }
}
