<?php
namespace Tests\Feature;
use App\Admin\Ai\CatalogTurnStorage;
use App\Admin\Descriptions\DescriptionClaimAssessment;
use Tests\TestCase;
class CatalogTurnStorageTest extends TestCase
{
    public function test_large_completed_result_preserves_cards_and_quotes_while_compacting_only_model_context():void {
        $card=['kind'=>'draft','draft'=>'Готовый текст.','sources'=>[['url'=>'https://example.org/product','quote'=>str_repeat('Дословный источник. ',5000)]]];
        $turn=['user'=>'Нужно описание','answer'=>'Черновик готов','cards'=>[$card],'messages'=>[['role'=>'tool','tool_call_id'=>'one','content'=>json_encode($card,JSON_UNESCAPED_UNICODE)]]];
        $saved=CatalogTurnStorage::retain([$turn]);
        $this->assertSame([$card],$saved[0]['cards']);$this->assertSame('Черновик готов',$saved[0]['answer']);
        $this->assertTrue($saved[0]['model_context_compacted']);
        $this->assertLessThan(64000,strlen(json_encode($saved[0]['messages'],JSON_UNESCAPED_UNICODE)));
        $this->assertSame(['user','assistant'],array_column($saved[0]['messages'],'role'));
    }
    public function test_full_source_is_saved_once_without_losing_per_claim_quotes_or_trust():void {
        $source=['id'=>'s','text'=>str_repeat('Материал USB. ',1000),'url'=>'https://example.org/product','trusted'=>true,'scope'=>'exact_product'];
        $claim=['text'=>'USB.','status'=>'confirmed','evidence'=>[['source_id'=>'s','quote'=>'USB.']]];
        $result=(new DescriptionClaimAssessment)->validate('USB.',json_encode(['claims'=>[$claim,$claim]]),['s'=>$source]);
        $this->assertSame($source,$result['sources']['s']);
        foreach($result['claims'] as $row){$this->assertArrayNotHasKey('text',$row['evidence'][0]);$this->assertSame('USB.',$row['evidence'][0]['quote']);$this->assertTrue($row['evidence'][0]['trusted']);}
    }
}
