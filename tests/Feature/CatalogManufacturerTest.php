<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogManufacturer,CatalogResearch,CatalogKnowledge,CatalogEvidenceTable};
use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage};
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;

class CatalogManufacturerTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {
        parent::setUp();Yandex::configure();$this->actingAs(User::factory()->create(['is_admin'=>true]));Storage::fake('local');
        config(['catalog-research.official_domains'=>[],'catalog-research.yandex_key'=>'fake','catalog-research.adaptive'=>false,
            'catalog-research.manufacturer_check'=>false,'catalog-research.official_html_fallback'=>false,'catalog-knowledge.enabled'=>true]);
        Http::preventStrayRequests();
    }
    private function identity(string $brand,string $domain):callable {
        $entity=['labels'=>['en'=>['value'=>$brand.' Inc.']],
            'claims'=>['P856'=>[['mainsnak'=>['datavalue'=>['value'=>'https://www.'.$domain]]]]]];
        return fn($r)=>Http::response($r['action']==='wbsearchentities'
            ?['search'=>[['id'=>'Q1','label'=>$brand.' Inc.','description'=>'hardware manufacturer']]]
            :['entities'=>['Q1'=>$entity]]);
    }
    public function test_unlisted_manufacturer_is_verified_and_evidence_survives_storage():void {
        $p=Product::create(['name'=>'Synology D4RD-2666-16G','brand'=>'Synology','sku'=>'D4RD-2666-16G']);
        $url='https://www.synology.com/products/memory';
        $text="### D4RD-2666-16G\n* DDR4 ECC Registered DIMM\n* Capacity: 16GB\n#### Applied Models\nFS3400, FS6400\n### D4RD-2666-32G\n* Capacity: 32GB\n#### Applied Models\nFS9999";
        Yandex::fake(['www.wikidata.org/*'=>$this->identity('Synology','synology.com'),
            'search'=>Http::response(['results'=>[['url'=>$url,'title'=>'Synology Memory D4RD-2666-16G']]]),
            'pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>$text]]])]);
        $state=[];$out=app(CatalogResearch::class)->search($p,$state);
        $this->assertSame('matched',$out['status']);$this->assertSame(1,$out['counts']['confirmed_sources']);
        $this->assertSame([],config('catalog-research.official_domains'));
        $saved=array_values(app(CatalogKnowledge::class)->sources($p))[0];
        $this->assertStringContainsString('16GB',$saved['text']);$this->assertStringNotContainsString('32GB',$saved['text']);
        $this->assertStringContainsString('DDR4 ECC Registered DIMM',$saved['text']);
        $this->assertStringNotContainsString('FS9999',$saved['text']);$this->assertNotEmpty($saved['manufacturer_proof']['signature']);
        $this->assertTrue(app(CatalogManufacturer::class)->official($p,$url,$saved['manufacturer_proof']));
        $this->assertFalse(app(CatalogManufacturer::class)->official($p,'https://synology.com.attacker.example/product',$saved['manufacturer_proof']));
    }
    public function test_named_geographic_entity_cannot_supply_a_manufacturer_domain():void {
        $p=new Product(['brand'=>'Seagate']);
        Yandex::fake(['www.wikidata.org/*'=>Http::response(['search'=>[['id'=>'Q2','label'=>'Seagate','description'=>'gated community in Brooklyn']]])]);
        $this->assertSame([],app(CatalogManufacturer::class)->domains($p));Http::assertSentCount(1);
    }
    public function test_fallback_requires_two_read_independent_website_references():void {
        $p=new Product(['brand'=>'NewBrand']);Yandex::fake(['www.wikidata.org/*'=>Http::response(['search'=>[]])]);
        $calls=[];
        app(CatalogManufacturer::class)->discover($p,function($path,$body)use(&$calls){
            $calls[]=$path;
            return $path==='search'?['results'=>[
                ['url'=>'https://directory.example/company/newbrand','title'=>'NewBrand company'],
                ['url'=>'https://retailer.example/brands/newbrand','title'=>'NewBrand manufacturer'],
            ]]:['results'=>[
                ['url'=>'https://directory.example/company/newbrand','raw_content'=>"NewBrand\n**Website:** https://newbrand.example"],
                ['url'=>'https://retailer.example/brands/newbrand','raw_content'=>"NewBrand\nWebsite: https://newbrand.example"],
            ]];
        });
        $this->assertSame(['search','extract'],$calls);
        $this->assertSame(['newbrand.example'],app(CatalogManufacturer::class)->domains($p));
        $this->assertSame('two_read_website_references',app(CatalogManufacturer::class)->proof($p)['method']);
    }
    public function test_search_snippet_and_two_subdomains_do_not_prove_ownership():void {
        $p=new Product(['brand'=>'UnknownBrand']);Yandex::fake(['www.wikidata.org/*'=>Http::response(['search'=>[]])]);
        app(CatalogManufacturer::class)->discover($p,fn($path,$body)=>$path==='search'?['results'=>[
            ['url'=>'https://one.publisher.example/brand','title'=>'UnknownBrand','content'=>'Official website https://unknown.example'],
            ['url'=>'https://two.publisher.example/brand','title'=>'UnknownBrand'],
        ]]:['results'=>[
            ['url'=>'https://one.publisher.example/brand','raw_content'=>"UnknownBrand\nWebsite: https://unknown.example"],
            ['url'=>'https://two.publisher.example/brand','raw_content'=>"UnknownBrand\nWebsite: https://unknown.example"],
        ]]);
        $this->assertSame([],app(CatalogManufacturer::class)->domains($p));
    }
    public function test_catalog_model_and_official_page_survive_revalidation_without_sku_on_page():void {
        $p=Product::create(['name'=>'Монитор Asus TUF 27 VG279Q5R','brand'=>'Asus','sku'=>'90LM0BS0-B01E71']);
        $url='https://www.asus.com/monitors/tuf-gaming-vg279q5r/techspec';
        Yandex::fake(['www.wikidata.org/*'=>$this->identity('Asus','asus.com'),
            'search'=>Http::response(['results'=>[['url'=>$url,'title'=>'ASUS TUF VG279Q5R']]]),
            'pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>"ASUS TUF VG279Q5R\nPanel: Fast IPS\nResolution: 1920x1080\nRefresh rate: 200Hz\nWarranty: 3 years"]]])]);
        $state=[];$out=app(CatalogResearch::class)->search($p,$state);
        $this->assertSame('matched',$out['status']);$this->assertSame('corroborated_model',$out['sources'][0]['match']);
        app(CatalogKnowledge::class)->validateState($p,$state);$this->assertCount(1,$state['research_sources']);
        $source=array_values($state['research_sources'])[0];$this->assertSame('model_common',$source['scope']);
        $this->assertStringContainsString('200Hz',$source['text']);$this->assertStringNotContainsString('3 years',$source['text']);
        $p->update(['name'=>'Монитор Asus TUF VG279Q5A']);app(CatalogKnowledge::class)->validateState($p,$state);
        $this->assertSame([],$state['research_sources']);
    }
    public function test_section_selector_preserves_subheadings_but_excludes_neighbours():void {
        $text="# Memory\n### ABC-1\nCapacity: 16GB\n#### Compatibility\nHost-1\n### ABC-2\nCapacity: 32GB\n#### Compatibility\nHost-2";
        $this->assertSame("### ABC-1\nCapacity: 16GB\n#### Compatibility\nHost-1",CatalogEvidenceTable::section($text,'ABC-1'));
    }
    public function test_short_model_numeric_sku_selects_exact_variant_and_not_other_length():void {
        config(['catalog-research.official_domains.fixture'=>['fixture.example']]);
        $p=Product::create(['brand'=>'Fixture','name'=>'Удлинитель Fixture R330 7 м','sku'=>'99374']);
        $right='https://fixture.example/catalog/7';$wrong='https://fixture.example/catalog/2';
        Yandex::fake(['search'=>Http::response(['results'=>[['url'=>$wrong,'title'=>'Fixture'],['url'=>$right,'title'=>'Fixture']]]),
            'pages'=>Http::response(['results'=>[
                ['url'=>$wrong,'raw_content'=>"Fixture R330\nАртикул 99371\nДлина кабеля: 2 м"],
                ['url'=>$right,'raw_content'=>"Fixture R330\nАртикул 99374\nДлина кабеля: 7 м\nКоличество розеток: 3"],
            ]])]);
        $state=[];$result=app(CatalogResearch::class)->search($p,$state);
        $this->assertSame('matched',$result['status']);$this->assertCount(1,$state['research_sources']);
        $source=array_values($state['research_sources'])[0];$this->assertSame($right,$source['url']);
        $this->assertStringContainsString('7 м',$source['text']);$this->assertStringNotContainsString('2 м',$source['text']);
        Http::assertSent(fn($r)=>str_contains($r->url(),'/search')&&str_contains($r['query']['queryText'],'R330'));
    }
    public static function referenceFormats():array {return [
        'website field'=>["NewBrand\nСайт:\n\n https://newbrand.example/"],
        'credited logo'=>["NewBrand logo\n| Source | <http://newbrand.example/> |\n| Author | NewBrand |"],
        'plain website table'=>["NewBrand\n| Сайт производителя | www.newbrand.example |"],
    ];}
    #[\PHPUnit\Framework\Attributes\DataProvider('referenceFormats')]
    public function test_candidate_domain_needs_read_reference_and_corporate_identity_with_context(string $referenceText):void {
        $p=new Product(['brand'=>'NewBrand','name'=>'Удлинитель NewBrand R330','category'=>'Удлинители']);
        Yandex::fake(['www.wikidata.org/*'=>Http::response(['search'=>[]])]);
        $reader=new class($referenceText) {
            public function __construct(private string $referenceText){}
            public array $read=[];
            public function read(string $url):?array {
                $this->read[]=$url;
                if($url==='https://partner.example/company')return ['url'=>$url,'raw_content'=>$this->referenceText,'fetched_at'=>now()->toIso8601String()];
                if($url==='https://newbrand.example')return ['url'=>$url,'raw_content'=>'NewBrand products','site_identity'=>['title'=>'NewBrand','copyright'=>'© 2026 NewBrand Ltd']];
                return null;
            }
        };
        app()->instance(\App\Admin\Ai\CatalogOfficialReader::class,$reader);
        app(CatalogManufacturer::class)->discover($p,function($path,$body){
            if($path==='extract')return ['failed_results'=>[['url'=>'https://social.example/profile'],['url'=>'https://partner.example/company']]];
            if(($body['query']??'')==='newbrand.example')return ['results'=>[['url'=>'https://partner.example/company','title'=>'NewBrand partner'],['url'=>'https://social.example/profile','title'=>'NewBrand']]];
            if(($body['query']??'')==='NewBrand "сайт производителя"')return ['results'=>[]];
            $this->assertStringContainsString('Удлинител',$body['query']);
            return ['results'=>[['url'=>'https://newbrand.example/product','title'=>'NewBrand R330']]];
        });
        $this->assertSame(['newbrand.example'],app(CatalogManufacturer::class)->domains($p));
        $this->assertSame(['https://partner.example/company','https://newbrand.example'],$reader->read);
        $this->assertSame([],app(CatalogManufacturer::class)->domains(new Product(['brand'=>'NewBrand','category'=>'Автомобили'])));
    }
}
