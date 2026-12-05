<?php
namespace Tests\Feature;

use App\Admin\Ai\CatalogEvidencePolicy;
use App\Models\Product;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogDescriptionCorpusTest extends TestCase
{
    public function test_recorded_multicategory_corpus_keeps_evidence_admission_and_rejection():void
    {
        Http::preventStrayRequests();$policy=app(CatalogEvidencePolicy::class);$report=[];
        $cases=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-description-corpus.json')),true);
        foreach($cases as $case){
            $p=new Product($case['product']);$p->id=$case['product']['id'];$sources=[];$domains=[];
            foreach($case['sources'] as $s){
                // Offline replay isolates extraction/admission from age and manufacturer discovery.
                // These are recorded authorities; freshness/signatures have separate adversarial tests.
                if($s['official']??false)$domains[]=preg_replace('/^www\./','',parse_url($s['url'],PHP_URL_HOST));
                $s['fetched_at']=now()->toIso8601String();$s['identity_fingerprint']=$policy->identity($p);
                $sources[substr(hash('sha256',$s['url']),0,16)]=$s;
            }
            config(['catalog-research.official_domains'=>[mb_strtolower($p->brand)=>array_values(array_unique($domains))]]);
            $admission=$policy->admit($p,$sources);$usable=array_filter($admission['accepted'],fn($s)=>!($s['identity_only']??false));
            $report[]=['id'=>$p->id,'category'=>$p->category,'before'=>$case['recorded_status'],
                'after'=>$usable?'draft':'insufficient_evidence','accepted'=>count($usable),'reasons'=>array_count_values($admission['rejected'])];
            foreach($usable as $s){$this->assertSame($p->id,$s['product_id']);$this->assertTrue($policy->sealed($s));}
        }
        file_put_contents(storage_path('description-corpus-report.json'),json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
        $this->assertCount(18,$report);
        foreach($report as $row)$this->assertSame($row['before'],$row['after'],'Recorded product '.$row['id']);
        Http::assertNothingSent();
    }
}
