<?php
namespace Tests\Feature;

use App\Admin\Ai\CatalogConversationApiUsage;
use App\Models\{CatalogConversation, User};
use Tests\TestCase;

class CatalogConversationApiUsageTest extends TestCase
{
    private function turn(string $id, float $cost = 0.2, int $unknown = 0): array
    {
        return ['execution_id'=>$id, 'api_usage'=>['rows'=>[['service'=>'reg','tool'=>'chat.completions','destination'=>'ai.reg.cloud','model'=>'deepseek-v4.1-flash',
            'requests'=>1,'failed_requests'=>$unknown,'unpriced_requests'=>$unknown,'known_cost_rub'=>$cost,'input_tokens'=>1000,'output_tokens'=>500,'credits'=>0]]]];
    }

    public function test_full_history_latest_duplicate_and_cached_turn_are_counted_once(): void
    {
        $history=[];
        for ($i=0; $i<9; $i++) $history[]=$this->turn('execution-'.$i);
        $history[]=$this->turn('execution-0',0.4); // corrected snapshot replaces original
        $history[]=['execution_id'=>'cache','api_usage'=>['rows'=>[]]];
        $total=CatalogConversationApiUsage::aggregate($history);
        $this->assertSame(9,$total['requests']);
        $this->assertEquals(2.0,$total['estimated_cost_rub']);
        $this->assertEquals(9000,$total['rows'][0]['input_tokens']);
        $this->assertSame($total,CatalogConversationApiUsage::aggregate($history));
    }

    public function test_partial_and_missing_history_never_become_complete_or_zero(): void
    {
        $total=CatalogConversationApiUsage::aggregate([$this->turn('a'),$this->turn('b',0,1),['user'=>'legacy']]);
        $this->assertEquals(0.2,$total['known_cost_rub']);
        $this->assertNull($total['estimated_cost_rub']);
        $this->assertSame(1,$total['unrecorded_turns']);
        $this->assertSame(1,$total['unpriced_requests']);
        $this->assertNull(CatalogConversationApiUsage::aggregate([[]])['estimated_cost_rub']);
        $this->assertEquals(0,CatalogConversationApiUsage::aggregate([])['estimated_cost_rub']);
    }

    public function test_sub_kopeck_turns_are_summed_before_display_rounding(): void
    {
        $total=CatalogConversationApiUsage::aggregate([$this->turn('a',0.004),$this->turn('b',0.004),$this->turn('c',0.004)]);
        $this->assertEquals(0.012,$total['known_cost_rub']);
        $this->assertEquals(0.012,$total['estimated_cost_rub']);
    }

    public function test_viewer_permissions_and_conversation_switch_have_independent_totals(): void
    {
        $admin=new User();$admin->is_admin=true;$admin->id=1;
        $first=new CatalogConversation(['id'=>'first','user_id'=>1,'history'=>[$this->turn('a')]]);
        $second=new CatalogConversation(['id'=>'second','user_id'=>1,'history'=>[$this->turn('b',0.5)]]);
        $this->assertEquals(0.2,CatalogConversationApiUsage::forViewer($first,$admin)['conversation_api_usage']['known_cost_rub']);
        $result=CatalogConversationApiUsage::forViewer($second,$admin)['conversation_api_usage'];
        $this->assertSame('second',$result['conversation_id']);
        $this->assertEquals(0.5,$result['known_cost_rub']);
        $admin->is_admin=false;$this->assertSame([],CatalogConversationApiUsage::forViewer($first,$admin));
        $admin->is_admin=true;$admin->id=2;$this->assertSame([],CatalogConversationApiUsage::forViewer($first,$admin));
    }
}
