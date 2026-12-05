<?php
namespace Tests\Feature;
use App\Models\{User,CatalogConversation};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogConversationResultIntegrationTest extends TestCase
{
    use RefreshDatabase;
    public function test_payload_has_scoped_total_and_latest_success_event_without_reusing_old_success():void
    {
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $turn=['user'=>'Описание','answer'=>'Готово','cards'=>[['kind'=>'draft','draft'=>'Описание товара']], 'api_usage'=>['rows'=>[]]];
        $a=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'A','state'=>[],'drafts'=>[],'history'=>[$turn]]);
        $b=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'B','state'=>[],'drafts'=>[],'history'=>[['user'=>'Характеристики','answer'=>'Готово','cards'=>[['kind'=>'specification_proposal','rows'=>[['name'=>'Цвет','value'=>'Белый']]]],'api_usage'=>['rows'=>[]]]]]);
        $read=fn($id)=>$this->getJson('/admin/assistant?read_only=1&conversation_id='.$id)->assertOk();
        $read($a->id)->assertJsonPath('conversation_api_usage.conversation_id',$a->id)->assertJsonPath('conversation_api_usage.requests',0);
        $response=$read($b->id)->assertJsonPath('conversation_api_usage.conversation_id',$b->id);
        $items=collect($response->json('conversations'))->keyBy('id');$this->assertSame('description',$items[$a->id]['result_event']);$this->assertSame('specifications',$items[$b->id]['result_event']);
        $a->update(['history'=>[$turn,['user'=>'Еще раз','answer'=>'Ошибка','cards'=>[]]]]);
        $items=collect($read($a->id)->json('conversations'))->keyBy('id');$this->assertNull($items[$a->id]['result_event']);
        $this->actingAs(User::factory()->create(['is_admin'=>true]));$readOther=$this->getJson('/admin/assistant?read_only=1&conversation_id='.$a->id);$readOther->assertNotFound()->assertJsonMissingPath('conversation_api_usage');
    }
}
