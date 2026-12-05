<?php
namespace Tests\Feature;
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage,Queue,Cache};
use App\Models\{User,Product,CatalogConversation};
use App\Admin\Ai\{CatalogExecution,CatalogExecutionCancelled};
use App\Jobs\RunCatalogChat;
class CatalogExecutionTest extends TestCase {
    use RefreshDatabase;
    private CatalogConversation $c;private Product $p;private User $u;
    protected function setUp():void {
        parent::setUp();Yandex::configure();Storage::fake('local');Http::preventStrayRequests();
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','catalog-research.yandex_key'=>'']);
        $this->u=User::factory()->create(['is_admin'=>true]);$this->actingAs($this->u);
        $this->p=Product::create(['name'=>'Test monitor','brand'=>'Samsung','specifications'=>[['name'=>'Panel','value'=>'IPS']]]);
        $this->c=CatalogConversation::create(['user_id'=>$this->u->id,'title'=>'Cancel test','history'=>[],'state'=>['turns'=>[]],'drafts'=>[]]);
    }
    private function base():string{return '/admin/assistant/conversations/'.$this->c->id.'/executions';}
    private function reserve():string{return $this->postJson($this->base())->assertCreated()->json('execution.id');}
    private function body(string $id):array{return ['conversation_id'=>$this->c->id,'execution_id'=>$id,'message'=>'Напиши описание без поиска','selected_product_ids'=>[$this->p->id]];}
    private function reply():array{return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Поздний текст']]]];}
    public function test_cancel_before_start_is_idempotent_and_prevents_requests():void {
        $id=$this->reserve();$this->postJson($this->base().'/'.$id.'/cancel')->assertOk()->assertJsonPath('execution.status','cancelled');
        $this->postJson($this->base().'/'.$id.'/cancel')->assertOk();
        $this->postJson('/admin/assistant/messages',$this->body($id))->assertStatus(409);
        Http::assertNothingSent();$this->assertSame([],$this->c->fresh()->history);
    }
    public function test_cancel_during_provider_discards_output_and_preserves_user_turn():void {
        $id=$this->reserve();Yandex::fake(['ai.reg.cloud/*'=>function()use($id){CatalogExecution::cancel($id,$this->c);return Http::response($this->reply());}]);
        $this->postJson('/admin/assistant/messages',$this->body($id))->assertOk()->assertJsonPath('execution.status','cancelled')->assertJsonPath('turns.0.user','Напиши описание без поиска')->assertJsonCount(0,'turns.0.cards');
        $this->assertSame([],$this->c->fresh()->drafts);$this->assertNull($this->p->fresh()->description);Http::assertSentCount(1);
        // A fresh execution succeeds; an old cancellation cannot affect it.
        Yandex::fake(['ai.reg.cloud/*'=>Http::response($this->reply())]);$next=$this->reserve();
        $this->postJson('/admin/assistant/messages',$this->body($next))->assertOk()->assertJsonPath('execution.status','completed');
        $this->postJson($this->base().'/'.$id.'/cancel')->assertOk()->assertJsonPath('execution.status','cancelled');
        $this->assertCount(1,$this->c->fresh()->drafts);
    }
    public function test_stop_after_commit_does_not_erase_completed_result_or_rerun():void {
        $id=$this->reserve();Yandex::fake(['ai.reg.cloud/*'=>Http::response($this->reply())]);
        $this->postJson('/admin/assistant/messages',$this->body($id))->assertOk()->assertJsonPath('execution.status','completed');
        $this->postJson($this->base().'/'.$id.'/cancel')->assertOk()->assertJsonPath('execution.status','completed');
        $this->postJson('/admin/assistant/messages',$this->body($id))->assertStatus(409);Http::assertSentCount(2);$this->assertCount(1,$this->c->fresh()->drafts);
    }
    public function test_control_endpoints_enforce_owner_and_do_not_take_session_lock():void {
        $id=$this->reserve();$this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->getJson($this->base().'/'.$id)->assertNotFound();$this->postJson($this->base().'/'.$id.'/cancel')->assertNotFound();
        $this->actingAs(User::factory()->create(['is_admin'=>false]));$this->postJson($this->base().'/'.$id.'/cancel')->assertForbidden();
        $route=app('router')->getRoutes()->match(\Illuminate\Http\Request::create($this->base().'/'.$id.'/cancel','POST'));
        $this->assertNull($route->locksFor());
    }
    public function test_queue_submission_is_idempotent_and_cancelled_job_never_runs():void {
        Queue::fake();$id=$this->reserve();$body=['message'=>'Напиши описание без поиска','selected_product_ids'=>[$this->p->id]];
        $this->postJson($this->base().'/'.$id.'/run',$body)->assertAccepted()->assertJsonPath('execution.status','queued');
        $this->postJson($this->base().'/'.$id.'/run',$body)->assertAccepted();Queue::assertPushed(RunCatalogChat::class,1);
        $this->postJson($this->base().'/'.$id.'/run',[...$body,'message'=>'Другой запрос'])->assertStatus(409);
        $this->postJson($this->base().'/'.$id.'/cancel')->assertOk()->assertJsonPath('execution.status','cancelled');
        (new RunCatalogChat($this->u->id,$this->c->id,$id,$body))->handle();Http::assertNothingSent();
    }
    public function test_queued_worker_runs_same_pipeline_and_persists_completed_state():void {
        Queue::fake();$id=$this->reserve();$body=['message'=>'Напиши описание без поиска','selected_product_ids'=>[$this->p->id]];
        $this->postJson($this->base().'/'.$id.'/run',$body)->assertAccepted();Yandex::fake(['ai.reg.cloud/*'=>Http::response($this->reply())]);
        (new RunCatalogChat($this->u->id,$this->c->id,$id,$body))->handle();
        $this->assertSame('completed',CatalogExecution::owned($id,$this->c)['status']);$this->assertCount(1,$this->c->fresh()->drafts);
        $this->assertNull($this->p->fresh()->description);Http::assertSentCount(2);
    }
    public function test_cancel_wins_final_commit_race():void {
        $id=$this->reserve();CatalogExecution::start($id,$this->c,'hash');CatalogExecution::cancel($id,$this->c);$saved=false;
        try{CatalogExecution::finish($id,'completed',function()use(&$saved){$saved=true;});$this->fail('Late save allowed');}catch(CatalogExecutionCancelled){$this->assertFalse($saved);}
    }
    public function test_cancel_during_research_prevents_extract_and_generation():void {
        config(['catalog-research.yandex_key'=>'fake']);$this->p->update(['sku'=>'TEST-SKU','specifications'=>[]]);$id=$this->reserve();
        Yandex::fake(['search'=>function()use($id){CatalogExecution::cancel($id,$this->c);return Http::response(['results'=>[]]);}]);
        $this->postJson('/admin/assistant/messages',[...$this->body($id),'message'=>'Напиши описание'])->assertOk()->assertJsonPath('execution.status','cancelled');
        Http::assertSentCount(1);$this->assertSame([],$this->c->fresh()->drafts);
    }
    public function test_status_polling_does_not_exhaust_submission_or_cancel_limits():void {
        Queue::fake();$id=$this->reserve();
        for($i=0;$i<12;$i++)$this->getJson($this->base().'/'.$id)->assertOk();
        $this->postJson($this->base().'/'.$id.'/run',['message'=>'Напиши описание','selected_product_ids'=>[$this->p->id]])->assertAccepted();
        $this->postJson($this->base().'/'.$id.'/cancel')->assertOk();
        Queue::assertPushed(RunCatalogChat::class,1);Http::assertNothingSent();
    }
    public function test_job_and_execution_timeouts_cover_read_budget_and_generation():void {
        $jobTimeout=RunCatalogChat::TIMEOUT_SECONDS;
        $readBudget=(float)config('catalog-research.read_budget_seconds');
        $readTimeout=(float)config('catalog-research.read_timeout_seconds');
        $retries=(int)config('catalog-research.read_retries');
        // Read phase + retry overhead + search/REG cushion must fit under the job timeout.
        $minimum=$readBudget+($readTimeout*($retries+1))+120;
        $this->assertGreaterThanOrEqual($minimum,$jobTimeout);
        $this->assertSame($jobTimeout,(new RunCatalogChat($this->u->id,$this->c->id,(string)\Illuminate\Support\Str::uuid(),[]))->timeout);
        $this->assertTrue(CatalogExecution::RUNNING_SECONDS>$jobTimeout,'Execution TTL must outlive the job timeout');
        $id=$this->reserve();$before=time();
        CatalogExecution::start($id,$this->c,'timeout-coverage');
        $run=CatalogExecution::owned($id,$this->c);
        $this->assertSame('running',$run['status']);
        $this->assertGreaterThanOrEqual($before+CatalogExecution::RUNNING_SECONDS-1,$run['expires_at']);
        $this->assertLessThanOrEqual($before+CatalogExecution::RUNNING_SECONDS+1,$run['expires_at']);
    }

    public function test_provider_phases_survive_polling_and_reload_without_provider_requests():void {
        $id=$this->reserve();CatalogExecution::start($id,$this->c,'progress');
        foreach(['connecting','waiting_response','receiving','failed'] as $phase){
            request()->attributes->set('catalog_execution_id',$id);
            CatalogExecution::providerProgress($phase,['purpose'=>'assessment','error_category'=>'tls_error','secret'=>'must-not-leak']);
            $this->getJson($this->base().'/'.$id)->assertOk()->assertJsonPath('execution.provider_progress.phase',$phase)->assertJsonPath('execution.provider_progress.purpose','assessment')->assertJsonMissingPath('execution.provider_progress.secret');
        }
        $this->getJson($this->base().'/'.$id)->assertOk()->assertJsonPath('execution.provider_progress.error_category','tls_error')->assertJsonPath('execution.provider_progress.request_number',1);
        Http::assertNothingSent();
    }
}
