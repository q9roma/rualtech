<?php
namespace Tests\Feature;
use App\Admin\Ai\RegChatClient;
use App\Admin\Descriptions\DescriptionProviderException;
use App\Jobs\RunCatalogChat;
use App\Models\{CatalogConversation,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Cache};
use Tests\TestCase;
class CatalogChatTimeoutTest extends TestCase {
    use RefreshDatabase;
    public function test_message_route_has_safe_runtime_budget_and_releases_lock_on_provider_timeout():void {
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'test','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions']);
        $c=CatalogConversation::create(['user_id'=>$u->id,'title'=>'Test','state'=>[],'history'=>[],'drafts'=>[]]);
        $before=(int)ini_get('max_execution_time');
        $timeout=RunCatalogChat::TIMEOUT_SECONDS;
        Http::preventStrayRequests();Http::fake(function()use($timeout){
            $this->assertSame($timeout,(int)ini_get('max_execution_time'));
            $remaining=request()->attributes->get('catalog_ai_deadline')-microtime(true);
            $this->assertGreaterThan($timeout-40,$remaining);$this->assertLessThanOrEqual($timeout-30+1,$remaining);
            throw new \Illuminate\Http\Client\ConnectionException('test timeout');
        });
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$c->id,'message'=>'Помоги с товаром'])->assertStatus(503)->assertJsonStructure(['message']);
        $this->assertSame($before,(int)ini_get('max_execution_time'));
        $lock=Cache::lock('catalog-conversation-'.$c->id,1);$this->assertTrue($lock->get());$lock->release();
        // The failed attempt remains visible for accounting; no draft was produced.
        $this->assertSame(1,$c->fresh()->history[0]['api_usage']['requests']);
        $this->assertNull($c->fresh()->history[0]['api_usage']['estimated_cost_rub']);
        $this->assertSame([],$c->fresh()->drafts);
    }
    public function test_expired_shared_deadline_does_not_start_another_paid_call():void {
        config(['ai.reg.api_key'=>'test']);request()->attributes->set('catalog_ai_deadline',microtime(true)-1);Http::preventStrayRequests();Http::fake();
        try{(new RegChatClient)->complete([['role'=>'user','content'=>'Test']]);$this->fail('Must stop');}
        catch(DescriptionProviderException){$this->assertTrue(true);}
        finally{request()->attributes->remove('catalog_ai_deadline');}
        Http::assertNothingSent();
    }
    public function test_session_lock_timeout_returns_actionable_json():void {
        $request=\Illuminate\Http\Request::create('/admin/assistant/messages','POST');
        $request->headers->set('Accept','application/json');
        $response=app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request,new \Illuminate\Contracts\Cache\LockTimeoutException);
        $this->assertSame(409,$response->getStatusCode());$this->assertStringContainsString('Предыдущий запрос',json_decode($response->getContent(),true)['message']);
    }
}
