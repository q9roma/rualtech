<?php
namespace Tests\Feature;
use App\Admin\Ai\CatalogYandexSearch;
use App\Admin\Ai\CatalogResearch;
use App\Admin\Ai\CatalogOfficialReader;
use App\Admin\Descriptions\DescriptionProviderException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
class CatalogYandexSearchTest extends TestCase {
    public function test_open_search_groups_by_domain_but_official_domain_search_can_return_multiple_pages():void {
        config(['catalog-research.yandex_key'=>'fake','catalog-research.yandex_folder'=>'domain-diversity']);
        Http::preventStrayRequests();
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(['rawData'=>base64_encode('<yandexsearch><response><error code="15">Empty</error></response></yandexsearch>')])]);
        $client=new CatalogYandexSearch;
        $client->post('search',['query'=>'Example ABC-100']);
        $client->post('search',['query'=>'Example ABC-100','include_domains'=>['example.com']]);
        Http::assertSent(fn($r)=>$r['query']['queryText']==='Example ABC-100'&&$r['groupSpec']['groupMode']==='GROUP_MODE_DEEP');
        Http::assertSent(fn($r)=>str_contains($r['query']['queryText'],'site:example.com')&&$r['groupSpec']['groupMode']==='GROUP_MODE_FLAT');
        Http::assertSentCount(2);
    }
    public function test_rate_limit_is_retried_once_but_authorization_failure_is_not():void {
        config(['catalog-research.provider'=>'yandex','catalog-research.yandex_key'=>'fake','catalog-research.yandex_folder'=>'retry-test']);
        Http::preventStrayRequests();
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::sequence()->push([],429)
            ->push(['rawData'=>base64_encode('<yandexsearch><response><error code="15">No results</error></response></yandexsearch>')])
            ->push([],403)]);
        $client=new CatalogYandexSearch;
        $this->assertSame([],$client->post('search',['query'=>'retry test'])['results']);
        Http::assertSentCount(2);
        try{$client->post('search',['query'=>'forbidden']);$this->fail('Expected authorization failure');}
        catch(DescriptionProviderException $e){$this->assertSame(403,$e->getCode());}
        Http::assertSentCount(3);
    }
    public function test_image_slug_matching_preserves_memory_capacity():void {
        $method=new \ReflectionMethod(\App\Admin\Ai\CatalogWebPhotoSearch::class,'matchesImageUrl');
        $service=new \App\Admin\Ai\CatalogWebPhotoSearch;
        $p=new \App\Models\Product(['brand'=>'Kingston','sku'=>'KVR32N22S8/16']);
        $this->assertTrue($method->invoke($service,$p,'https://shop.example/kingston_kvr32n22s8_16-123.html'));
        $this->assertFalse($method->invoke($service,$p,'https://shop.example/kingston_kvr32n22s8_8-123.html'));
        $this->assertFalse($method->invoke($service,$p,'https://shop.example/kingston_kvr32n22s8_160-123.html'));
    }
    public function test_image_search_uses_yandex_and_keeps_original_image_source_pair():void {
        config(['catalog-research.provider'=>'yandex','catalog-research.yandex_key'=>'test-key','catalog-research.yandex_folder'=>'images-folder','catalog-research.tavily_key'=>'']);
        Http::preventStrayRequests();
        Http::fake(['searchapi.api.cloud.yandex.net/v2/image/search'=>Http::response(['rawData'=>base64_encode('<yandexsearch><response><doc><url>https://wrong.example/unrelated.jpg</url><image-properties><image-link>https://cdn.example/kingston-ABC.jpg</image-link><html-link>https://shop.example/kingston-ABC</html-link></image-properties></doc></response></yandexsearch>')])]);
        $result=(new CatalogResearch)->searchImages(new \App\Models\Product(['brand'=>'Kingston','sku'=>'ABC']));
        $this->assertSame('https://cdn.example/kingston-ABC.jpg',$result['images'][0]['url']);
        $this->assertSame('https://shop.example/kingston-ABC',$result['images'][0]['source']);
        $this->assertStringNotContainsString('wrong.example',$result['images'][0]['description']);
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/v2/image/search')&&!isset($r['responseFormat'])&&$r['query']['queryText']==='Kingston "ABC"');
    }
    public function test_search_routes_to_yandex_preserves_exact_sku_and_caches():void {
        config(['catalog-research.provider'=>'yandex','catalog-research.yandex_key'=>'test-key','catalog-research.yandex_folder'=>'folder']);
        Http::preventStrayRequests();
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response(['rawData'=>base64_encode('<yandexsearch><response><results><group><doc><url>https://kingston.com/test</url><title>Kingston <hlword>ABC</hlword></title><passages><passage>Exact ABC/16</passage></passages></doc></group></results></response></yandexsearch>')])]);
        $method=new \ReflectionMethod(CatalogResearch::class,'post');
        $body=['query'=>'Kingston "ABC/16"','include_domains'=>['kingston.com'],'exclude_domains'=>['example.com'],'max_results'=>5];
        $first=$method->invoke(new CatalogResearch,'search',$body);
        $second=$method->invoke(new CatalogResearch,'search',$body);
        $this->assertSame('Kingston ABC',$first['results'][0]['title']);
        $this->assertSame('Exact ABC/16',$first['results'][0]['content']);
        $this->assertTrue($second['cached']);
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>$r->hasHeader('Authorization','Api-Key test-key')&&$r['query']['fixTypoMode']==='FIX_TYPO_MODE_OFF'&&str_contains($r['query']['queryText'],'site:kingston.com')&&str_contains($r['query']['queryText'],'-site:example.com'));
    }
    public function test_rejects_xml_entities():void {
        $this->expectException(DescriptionProviderException::class);
        CatalogYandexSearch::parse('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>');
    }
    public function test_no_matches_is_empty_but_provider_error_is_not():void {
        $this->assertSame([],CatalogYandexSearch::parse('<yandexsearch><response><error code="15">No results</error></response></yandexsearch>'));
        $this->expectException(DescriptionProviderException::class);
        CatalogYandexSearch::parse('<yandexsearch><response><error code="32">Quota</error></response></yandexsearch>');
    }
}
