<?php
namespace Tests\Feature;

use App\Admin\Descriptions\DescriptionOutputValidator;
use App\Admin\Ai\{CatalogResearchBudget,CatalogResearchLimit};
use Tests\TestCase;

class DescriptionCustomerTextTest extends TestCase
{
    public function test_incident_service_sentences_are_removed_without_promoting_their_attributes():void {
        $text='Патч-корд Defender — сетевой кабель. В непроверенных источниках для похожих моделей указаны витая пара Cat5E и оболочка ПВХ; эти параметры могут относиться к другой длине, поэтому их стоит уточнять по маркировке на упаковке.';
        $result=(new DescriptionOutputValidator)->validate(json_encode(['description'=>$text,'uncertain'=>['оболочка ПВХ']],JSON_UNESCAPED_UNICODE));
        $this->assertSame('Патч-корд Defender — сетевой кабель.',$result['draft']);
        $this->assertSame([],$result['uncertain']);
        $this->assertTrue($result['excluded_service_text']);
    }
    public function test_customer_constraints_and_unverified_claim_markers_remain_separate():void {
        $text="Кабель с оболочкой ПВХ.\n\nПодключение возможно только к совместимому разъёму.";
        $result=(new DescriptionOutputValidator)->validate(json_encode(['description'=>$text,'uncertain'=>['оболочкой ПВХ']],JSON_UNESCAPED_UNICODE));
        $this->assertSame($text,$result['draft']);$this->assertSame(['оболочкой ПВХ'],$result['uncertain']);
        $this->assertSame('Выходной лоток OT-511.',(new DescriptionOutputValidator)->customerText('Выходной лоток OT-511. Совместимость с конкретной моделью стоит сверить по её документации.'));
    }
    public function test_service_text_filter_preserves_refusal_code_for_plain_and_json_answers():void {
        $refusal='Недостаточно данных для описания.';
        foreach([$refusal,json_encode(['description'=>$refusal],JSON_UNESCAPED_UNICODE)] as $answer){
            try{(new DescriptionOutputValidator)->validate($answer);$this->fail('Refusal must not become a draft');}
            catch(\App\Admin\Descriptions\DescriptionProviderException $error){$this->assertSame(1002,$error->getCode());}
        }
    }
    public function test_local_time_and_request_exhaustion_are_distinct():void {
        config(['catalog-research.max_search_requests'=>3]);
        request()->attributes->set('catalog_research_search_requests',3);
        $this->assertFalse(CatalogResearchBudget::canSearch());
        try{CatalogResearchBudget::beforeSearch();$this->fail();}catch(CatalogResearchLimit $e){$this->assertSame('request_limit',$e->reason);}
        request()->attributes->set('catalog_research_deadline',microtime(true)-1);
        try{CatalogResearchBudget::beforeSearch();$this->fail();}catch(CatalogResearchLimit $e){$this->assertSame('time_limit',$e->reason);}
    }
}
