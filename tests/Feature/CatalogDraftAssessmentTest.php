<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage};
use App\Models\{User,Product,CatalogConversation};
use App\Admin\Descriptions\DescriptionClaimAssessment;
class CatalogDraftAssessmentTest extends TestCase {
    use RefreshDatabase;
    public function test_complete_source_coverage_is_not_a_probability_and_errors_have_no_number():void {
        $a=new DescriptionClaimAssessment;$sources=$a->sources(['specifications'=>[['name'=>'Port','value'=>'USB']]]);
        $claims=[['text'=>'USB.','status'=>'confirmed','evidence'=>[['source_id'=>'spec-0','quote'=>'USB']]],['text'=>'RGB.','status'=>'needs_review','reason'=>'Подсветка не указана в материалах.']];
        $result=$a->validate('USB. RGB.',json_encode(['claims'=>$claims]),$sources);
        $this->assertSame('completed',$result['review_status']);$this->assertSame(50,$result['source_coverage']['score']);
        $broken=$a->validate('USB. RGB.','{}',$sources);$this->assertNull($broken['source_coverage']);$this->assertSame('incomplete',$broken['review_status']);
        $claims[0]['evidence'][0]['quote']='invented';$this->assertSame(0,$a->validate('USB. RGB.',json_encode(['claims'=>$claims]),$sources)['source_coverage']['score']);
    }
    public function test_saved_generation_facts_without_source_id_keep_their_actual_evidence():void {
        $service=new DescriptionClaimAssessment;
        $row=['scope'=>'exact_product','official'=>true,'excerpt'=>'USB port.','url'=>'https://example.test/spec'];
        $expected=substr(hash('sha256',$row['url'].'|'.$row['excerpt']),0,16);
        $sources=$service->sources(['verified_context'=>[$row],'unverified_context'=>[['scope'=>'exact_product','official'=>false,'excerpt'=>'RGB lights.','url'=>'https://example.test/shop']]]);
        $this->assertSame($row['excerpt'],$sources[$expected]['text']);$this->assertTrue($sources[$expected]['trusted']);
        $this->assertCount(2,$sources);$this->assertFalse(array_values($sources)[1]['trusted']);
        $this->assertSame($sources[$expected],$service->sources(['verified_context'=>[[...$row,'source_id'=>$expected]]])[$expected]);
        $this->assertSame([],$service->sources(['verified_context'=>[['url'=>$row['url']],['excerpt'=>'']]]));
        $review=$service->validate('USB port.',json_encode(['claims'=>[['text'=>'USB port.','status'=>'confirmed','evidence'=>[['source_id'=>$expected,'quote'=>'USB port.']]]]]),$sources);
        $this->assertSame(100,$review['source_coverage']['score']);
    }
    public function test_automatic_review_failure_never_fabricates_score_and_keeps_deadline():void {
        Http::preventStrayRequests();Storage::fake('local');
        config(['ai.description_provider'=>'deepseek','ai.deepseek.api_key'=>'fixture']);
        Http::fake(['api.deepseek.com/chat/completions'=>Http::response(['error'=>'Fixture'],503)]);
        $deadline=microtime(true)+90;request()->attributes->set('catalog_ai_deadline',$deadline);
        $review=app(\App\Admin\Descriptions\DescriptionDraftReview::class)->review('USB.',[]);
        $this->assertSame('USB.',$review['text']);$this->assertSame('failed',$review['review_status']);
        $this->assertSame('provider_error',$review['review_error']);$this->assertNull($review['source_coverage']);
        $this->assertSame($deadline,request()->attributes->get('catalog_ai_deadline'));
        Http::assertSentCount(1);
    }
}
