<?php
namespace Tests\Feature;

use App\Admin\Descriptions\{DescriptionClaimAssessment,DescriptionConfidenceRating};
use Tests\TestCase;

class DescriptionConfidenceRatingTest extends TestCase
{
    public function test_rating_requires_valid_explained_value_and_reviewed_evidence():void
    {
        $source=['s'=>['id'=>'s','text'=>'Предел 165 мм.','trusted'=>true]];
        $review=(new DescriptionClaimAssessment)->validate('Предел 165 мм.',json_encode(['claims'=>[['text'=>'Предел 165 мм.','status'=>'confirmed','reason'=>'Совпадает.','evidence'=>[['source_id'=>'s','quote'=>'Предел 165 мм.']]]]]),$source);
        $proposal=['score'=>84,'reason'=>'Предел совпадает с материалом выбранной модели.','source_ids'=>['s']];
        $service=new DescriptionConfidenceRating;
        $result=$service->build('Предел 165 мм.',$proposal,$review,$source);
        $this->assertSame(84,$result['score']);$this->assertSame(hash('sha256','Предел 165 мм.'),$result['text_hash']);
        $changed=$source;$changed['s']['text']='Предел 160 мм.';
        $this->assertNotSame($result['sources_hash'],$service->build('Предел 165 мм.',$proposal,$review,$changed)['sources_hash']);
        foreach([null,-1,101,84.5,'84',true] as $score)$this->assertNull($service->build('Предел 165 мм.',[...$proposal,'score'=>$score],$review,$source)['score']);
        $this->assertNull($service->build('Предел 165 мм.',[...$proposal,'source_ids'=>['invented']],$review,$source)['score']);
        $this->assertNull($service->build('Предел 165 мм.',null,$review,$source)['score']);
        $fallback=(new DescriptionClaimAssessment)->validate('Предел 165 мм.','{}',$source);
        $this->assertNull($service->build('Предел 165 мм.',$proposal,$fallback,$source)['score']);
        $review['claims'][0]['status']='contradicted';
        $this->assertStringContainsString('противоречие',$service->build('Предел 165 мм.',$proposal,$review,$source)['reason']);
    }
}
