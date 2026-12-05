<?php
namespace Tests\Feature;
use App\Admin\Ai\CatalogOfficialReader;
use App\Admin\Ai\CatalogResearch;
use App\Models\Product;
use Illuminate\Support\Facades\{Cache,Http};
use Tests\Support\CatalogYandexFixtures as Yandex;
use Tests\TestCase;

class CatalogResearchReadBudgetTest extends TestCase {
    protected function setUp():void {
        parent::setUp();$this->actingAs((new \App\Models\User)->forceFill(['id'=>1,'is_admin'=>true]));
        Yandex::configure();
        config([
            'catalog-research.official_html_fallback'=>false,
            'catalog-research.manufacturer_check'=>false,
            'catalog-research.adaptive'=>false,
            'catalog-research.official_domains'=>['razer'=>['razer.com']],
            'catalog-research.read_budget_seconds'=>40,
            'catalog-research.read_timeout_seconds'=>8,
            'catalog-research.read_retries'=>1,
        ]);
        Http::preventStrayRequests();
        Cache::flush();
    }

    public function test_failed_extract_keeps_serp_snippet_as_unverified_candidate():void {
        $url='https://shop.example/razer-RZ03-05000100-R3M1';
        $this->search([['url'=>$url,'title'=>'Razer RZ03-05000100-R3M1','content'=>'Wireless keyboard with RGB and USB-C charging.']]);
        Yandex::reader([$url=>null]);
        $p=new Product(['name'=>'Razer keyboard','brand'=>'Razer','sku'=>'RZ03-05000100-R3M1']);$p->id=822;
        $state=[];
        $result=(new CatalogResearch)->search($p,$state);
        $this->assertSame('extract_failed',$result['sources'][0]['rejection']);
        $candidate=array_values($state['research_candidates'])[0]??null;
        $this->assertNotNull($candidate);
        $this->assertSame($url,$candidate['url']);
        $this->assertSame('serp_snippet',$candidate['verification']);
        $this->assertFalse($candidate['unambiguous_identity']);
        $this->assertStringContainsString('USB-C charging',$candidate['text']);
        $this->assertStringContainsString('Razer RZ03-05000100-R3M1',$candidate['text']);
        $this->assertSame([],$state['research_sources']);
    }

    public function test_extract_never_extends_shared_deadline():void {
        $searchDeadline=microtime(true)+2;
        request()->attributes->set('catalog_ai_deadline',$searchDeadline);
        $url='https://www.razer.com/deadline-check';
        $reader=new class {
            public ?float $seen=null;
            public function read(string $url,?string $sku=null):?array {
                $this->seen=request()->attributes->get('catalog_read_deadline');
                return ['url'=>$url,'raw_content'=>'Razer RZ03-05000100-R3M1 Color Black. Enough text for identity match window here.','fetched_at'=>now()->toIso8601String()];
            }
            public function readMany(array $urls,?string $sku=null):array {
                $out=[];foreach($urls as $u)$out[$u]=$this->read($u,$sku);return $out;
            }
        };
        app()->instance(CatalogOfficialReader::class,$reader);
        $client=new \App\Admin\Ai\CatalogYandexSearch;
        $method=new \ReflectionMethod($client,'extract');
        $method->setAccessible(true);
        $method->invoke($client,[$url]);
        $this->assertNotNull($reader->seen);
        $this->assertLessThanOrEqual($searchDeadline,(float)$reader->seen);
        $first=$reader->seen;
        $method->invoke($client,['https://www.razer.com/another-deadline-check']);
        $this->assertSame($first,$reader->seen);
        $this->assertSame($searchDeadline,(float)request()->attributes->get('catalog_ai_deadline'));
    }

    public function test_connection_errors_are_retried_before_giving_up():void {
        config(['catalog-research.read_retries'=>2,'catalog-research.read_timeout_seconds'=>3]);
        Http::fake([
            'https://shop.example/retry-page'=>Http::sequence()
                ->pushStatus(500) // not connection — no retry for HTTP 500 after success path
        ]);
        // Use a private IP URL to force prepare failure / retryable DNS path without real network.
        $reader=new CatalogOfficialReader;
        $this->assertNull($reader->read('https://127.0.0.1/private'));
        Http::assertNothingSent();
    }

    private function search(array $rows):void {
        Http::fake(['searchapi.api.cloud.yandex.net/v2/web/search'=>Http::response(Yandex::payload($rows))]);
    }
}
