<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Cache};
use Tests\TestCase;

class CatalogConversationOutlineTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {
        parent::setUp(); Cache::flush();Http::preventStrayRequests();
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'test','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions']);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
    }
    private function conversation(int $count=1):CatalogConversation {
        return CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Тест','state'=>[],'drafts'=>[],
            'history'=>array_map(fn($i)=>['user'=>'Задача '.$i,'answer'=>'Результат '.$i,'cards'=>[]],range(0,$count-1))]);
    }
    private function response(int $index):array {return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(['items'=>[['turn'=>$index,'title'=>'Важный этап']]])]]]];}
    private function url(CatalogConversation $c):string {return '/admin/assistant/conversations/'.$c->id.'/outline';}
    public function test_whole_history_is_processed_once_and_restored_with_no_provider_calls():void {
        $c=$this->conversation(85);
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->response(0))->push($this->response(40))->push($this->response(84))->push($this->response(85))]);
        $this->postJson($this->url($c))->assertOk()->assertJsonPath('pending',true)->assertJsonPath('items.0.turn',0);
        $this->postJson($this->url($c))->assertOk()->assertJsonPath('pending',true);
        $this->postJson($this->url($c))->assertOk()->assertJsonPath('pending',false)->assertJsonPath('items.2.turn',84);
        $this->postJson($this->url($c))->assertOk()->assertJsonCount(3,'items');
        Http::assertSentCount(3);
        $history=$c->history;$history[]=['user'=>'Новая задача','answer'=>'Новый этап','cards'=>[]];$c->update(['history'=>$history]);

        $this->postJson($this->url($c))->assertOk()->assertJsonPath('items.0.turn',0)->assertJsonPath('items.2.turn',85);
    }
    public function test_failure_keeps_previous_outline_and_cooldown_avoids_repeated_cost():void {
        $c=$this->conversation();Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->response(0))->push(['error'=>'unavailable'],503)]);
        $this->postJson($this->url($c))->assertOk();
        $c->update(['history'=>[...$c->history,['user'=>'Ещё','answer'=>'Ответ','cards'=>[]]]]);
        $this->postJson($this->url($c))->assertOk()->assertJsonPath('failed',true)->assertJsonPath('items.0.turn',0);
        $this->postJson($this->url($c))->assertOk()->assertJsonPath('failed',true);
        Http::assertSentCount(2);
    }
    public function test_invalid_targets_are_rejected_and_chats_and_owners_are_isolated():void {
        $first=$this->conversation();$second=$this->conversation();
        Http::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->response(0))->push($this->response(999))]);
        $this->postJson($this->url($first))->assertOk()->assertJsonCount(1,'items');
        $this->postJson($this->url($second))->assertOk()->assertJsonCount(0,'items')->assertJsonPath('failed',true);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->postJson($this->url($first))->assertNotFound();Http::assertSentCount(2);
    }
}
