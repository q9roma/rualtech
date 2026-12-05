<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogExecution,CatalogConversationActivity};
use App\Models\{User,CatalogConversation};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,DB,Queue};
use Tests\TestCase;

class CatalogConversationBatchReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_batches_database_cache_reads_and_keeps_execution_ownership():void
    {
        config(['cache.default'=>'database']);Queue::fake();
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);
        $rows=[];for($i=0;$i<12;$i++)$rows[]=CatalogConversation::create(['user_id'=>$u->id,'title'=>'Chat '.$i,'state'=>[],'history'=>[],'drafts'=>[]]);
        $id=(string)\Illuminate\Support\Str::uuid();CatalogExecution::register($id,$rows[0]);
        CatalogExecution::enqueue($id,$rows[0],['message'=>'Test']);
        CatalogConversationActivity::start($rows[1]->id);
        // A corrupted pointer must never expose another conversation's execution/message.
        Cache::put('catalog-execution-current:'.$rows[2]->id,$id,60);
        $r=\Illuminate\Http\Request::create('/admin/assistant/conversations');$r->setUserResolver(fn()=>$u);
        $ctl=app(\App\Http\Controllers\Admin\CatalogChatController::class);
        DB::enableQueryLog();DB::flushQueryLog();
        $result=(new \ReflectionMethod($ctl,'listing'))->invoke($ctl,$r);
        $queries=DB::getQueryLog();DB::disableQueryLog();
        $this->assertCount(12,$result);
        $this->assertCount(4,$queries); // Conversation SELECT and three cache batches, independent of list length.
        $byId=array_column($result,null,'id');
        $this->assertSame($id,$byId[$rows[0]->id]['execution']['id']);
        $this->assertSame('queued',$byId[$rows[0]->id]['execution']['status']);
        $this->assertSame('running',$byId[$rows[1]->id]['activity']['status']);
        $this->assertNull($byId[$rows[2]->id]['execution']);
    }
}
