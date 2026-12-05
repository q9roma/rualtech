<?php
namespace Tests\Feature;

use App\Admin\Ai\CatalogExecution;
use App\Jobs\RunCatalogChat;
use App\Models\{CatalogConversation,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Queue};
use Tests\TestCase;

class CatalogChatResilienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_execution_timestamps_survive_reload_and_polling():void
    {
        Queue::fake();$user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $c=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Clock','state'=>[],'history'=>[],'drafts'=>[]]);
        $id=(string)\Illuminate\Support\Str::uuid();CatalogExecution::register($id,$c);
        CatalogExecution::enqueue($id,$c,['message'=>'Test']);$this->travel(2)->seconds();
        CatalogExecution::start($id,$c,'test');
        $url='/admin/assistant/conversations/'.$c->id.'/executions/'.$id;
        $first=$this->getJson($url)->assertOk()->json('execution');
        $this->travel(5)->seconds();$second=$this->getJson($url)->assertOk()->json('execution');
        foreach(['created_at','queued_at','started_at','expires_at'] as $key){$this->assertNotNull($first[$key]);$this->assertSame($first[$key],$second[$key]);}
        $this->assertNotSame($first['server_now'],$second['server_now']);$this->assertIsInt($second['expires_at']);
        CatalogExecution::finish($id,'completed');$third=$this->getJson($url)->json('execution');
        $this->travel(5)->seconds();$fourth=$this->getJson($url)->json('execution');
        $this->assertNotNull($third['finished_at']);$this->assertSame($third['finished_at'],$fourth['finished_at']);
        $this->assertSame($first['started_at'],$fourth['started_at']);$this->assertTrue($fourth['terminal']);
    }

    public function test_another_tab_discovers_owned_work_and_cannot_enqueue_a_second_run():void
    {
        Queue::fake();Http::preventStrayRequests();
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $conversation=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Работа','state'=>[],'history'=>[],'drafts'=>[]]);
        $base='/admin/assistant/conversations/'.$conversation->id.'/executions';
        $first=$this->postJson($base)->assertCreated()->json('execution.id');
        $second=$this->postJson($base)->assertCreated()->json('execution.id');
        $this->postJson($base.'/'.$first.'/run',['message'=>'Найди монитор'])->assertAccepted();
        $this->postJson($base.'/'.$second.'/run',['message'=>'Другой запрос'])->assertStatus(409);
        $this->deleteJson('/admin/assistant/conversations/'.$conversation->id,['conversation_id'=>$conversation->id])->assertStatus(409);
        $this->assertDatabaseHas('catalog_conversations',['id'=>$conversation->id]);
        $this->getJson('/admin/assistant/conversations')->assertOk()
            ->assertJsonPath('conversations.0.execution.id',$first)
            ->assertJsonPath('conversations.0.execution.message','Найди монитор')
            ->assertJsonPath('conversations.0.execution.status','queued');
        Queue::assertPushed(RunCatalogChat::class,1);
        $this->postJson($base.'/'.$first.'/cancel')->assertOk();
        $this->postJson($base.'/'.$second.'/run',['message'=>'Другой запрос'])->assertAccepted();
        Queue::assertPushed(RunCatalogChat::class,2);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->getJson('/admin/assistant/conversations')->assertJsonCount(0,'conversations');
        $this->getJson($base.'/'.$first)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_terminal_history_has_execution_identity_and_read_only_navigation_does_not_activate_it():void
    {
        Http::preventStrayRequests();config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
        Http::fake(['ai.reg.cloud/*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Готово']]]])]);
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $conversation=CatalogConversation::create(['user_id'=>$user->id,'title'=>'A','state'=>[],'history'=>[],'drafts'=>[]]);
        $other=CatalogConversation::create(['user_id'=>$user->id,'title'=>'B','state'=>[],'history'=>[],'drafts'=>[]]);
        $id=(string)\Illuminate\Support\Str::uuid();CatalogExecution::register($id,$conversation);
        $this->postJson('/admin/assistant/messages',['conversation_id'=>$conversation->id,'execution_id'=>$id,'message'=>'Добрый день'])
            ->assertOk()->assertJsonPath('turns.0.execution_id',$id);
        $this->getJson('/admin/assistant?conversation_id='.$other->id)->assertOk();
        $this->getJson('/admin/assistant?conversation_id='.$conversation->id.'&read_only=1')->assertOk()->assertJsonPath('turns.0.execution_id',$id);
        $this->getJson('/admin/assistant')->assertJsonPath('conversationId',$other->id);
    }
}
