<?php
namespace Tests\Feature;

use App\Admin\Descriptions\{DescriptionClaimAssessment,DescriptionCompletionCache};
use Tests\TestCase;

class DescriptionClaimAssessmentTest extends TestCase
{
    public function test_quote_and_trust_are_required_and_unmatched_claims_never_disappear():void
    {
        $service=new DescriptionClaimAssessment;
        $sources=$service->sources(['verified_context'=>[['source_id'=>'official','url'=>'https://example.org','excerpt'=>'Предел 165 мм.']],
            'unverified_context'=>[['source_id'=>'shop','excerpt'=>'Предел 180 мм.']]]);
        $rows=[
            ['text'=>'Предел 180 мм.','status'=>'confirmed','evidence'=>[['source_id'=>'shop','quote'=>'Предел 180 мм.']]],
            ['text'=>'Предел 180 мм.','status'=>'contradicted','evidence'=>[['source_id'=>'official','quote'=>'Предел 165 мм.']]],
            ['text'=>'Несуществующая фраза','status'=>'confirmed','evidence'=>[['source_id'=>'official','quote'=>'выдуманная цитата']]],
        ];
        $result=$service->validate('Предел 180 мм. Есть WiFi.',json_encode(['claims'=>$rows]),$sources);
        $this->assertSame('needs_review',$result['claims'][0]['status']);
        $this->assertSame('contradicted',$result['claims'][1]['status']);
        $this->assertSame('https://example.org',$result['claims'][1]['evidence'][0]['url']);
        $this->assertFalse($result['claims'][2]['matched']);
        $this->assertSame('Есть WiFi.',$result['claims'][3]['text']);
        $this->assertSame('needs_review',$result['claims'][3]['status']);
    }

    public function test_broken_review_keeps_entire_draft_marked_and_cache_keeps_metadata():void
    {
        $service=new DescriptionClaimAssessment;
        $assessment=$service->validate('Полезный черновик.','not json',[]);
        $this->assertSame('needs_review',$assessment['claims'][0]['status']);
        config(['ai.description_cache.enabled'=>true,'cache.default'=>'array']);
        $payload=['draft'=>'Полезный черновик.','confidence'=>null,'uncertain'=>[],'assessment'=>$assessment];
        $cache=app(DescriptionCompletionCache::class);
        $cache->run([['role'=>'user','content'=>'claim-cache-test']],4096,fn()=>$payload);
        $cached=$cache->run([['role'=>'user','content'=>'claim-cache-test']],4096,function(){throw new \RuntimeException('Must not call provider');});
        $this->assertSame($assessment,$cached['assessment']);
    }
}
