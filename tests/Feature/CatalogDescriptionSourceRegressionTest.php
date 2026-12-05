<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogProductIdentity,CatalogResearch};
use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage};
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;

class CatalogDescriptionSourceRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp():void {parent::setUp();Yandex::configure();}

    public function test_port_counts_do_not_replace_the_hub_model_in_search():void
    {
        $p=new Product(['brand'=>'Genius','sku'=>'31240003400','name'=>'USB-Хаб Genius UH-500 Iron Grey (USB-C PD, USB 3.0x2, USB-Cx2, 4K HDM)']);
        $this->assertSame(['UH-500'],CatalogProductIdentity::codes($p));
        $this->assertSame('Genius "UH-500"',CatalogProductIdentity::query($p));
    }

    public function test_verified_hub_page_reaches_description_context_despite_numeric_catalog_sku():void
    {
        $this->actingAs(User::factory()->create(['is_admin'=>true]));Storage::fake('local');Http::preventStrayRequests();
        config(['catalog-research.yandex_key'=>'fake','catalog-research.adaptive'=>false,'catalog-research.manufacturer_check'=>false]);
        $p=Product::create(['brand'=>'Genius','sku'=>'31240003400','name'=>'USB-Хаб Genius UH-500 (USB 3.0x2, USB-Cx2)']);
        $url='https://www.geniusnet.com/en/products/view/uh_500';
        Yandex::fake(['search'=>Http::response(['results'=>[['url'=>$url,'title'=>'UH-500 | Genius']]]),
            'pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>"Genius UH-500\n5-in-1 USB Hub\nHDMI 4K video output at 60Hz\nOne USB-C PD port with an input power of up to 100W"]]])]);
        $state=[];$result=app(CatalogResearch::class)->search($p,$state);
        $this->assertSame('matched',$result['status']);
        $this->assertSame(1,$result['counts']['usable_sources']);
        $source=array_values($state['research_sources'])[0];
        $this->assertTrue($source['official']);$this->assertSame('model_common',$source['scope']);
        $this->assertStringContainsString('100W',$source['text']);
        Http::assertSentCount(1);
    }

    public function test_identity_only_pdf_triggers_a_search_for_a_product_page():void
    {
        $this->actingAs(User::factory()->create(['is_admin'=>true]));Storage::fake('local');Http::preventStrayRequests();
        config(['catalog-research.yandex_key'=>'fake','catalog-research.adaptive'=>false,'catalog-research.manufacturer_check'=>true,
            'catalog-research.official_domains.fixture'=>['fixture.example'],'catalog-research.official_html_fallback'=>false]);
        $p=Product::create(['brand'=>'Fixture','sku'=>'ABC12345','name'=>'Fixture ABC12345']);
        $pdf='https://fixture.example/series.pdf';$page='https://fixture.example/abc12345';
        Yandex::fake(['search'=>Http::sequence()
            ->push(['results'=>[['url'=>$pdf,'title'=>'Fixture ABC12345']]])
            ->push(['results'=>[['url'=>$page,'title'=>'Fixture ABC12345']]]),
            'pages'=>Http::sequence()
            ->push(['results'=>[['url'=>$pdf,'raw_content'=>'ABC12345']]])
            ->push(['results'=>[['url'=>$page,'raw_content'=>"Fixture ABC12345\nCapacity: 960 GB\nInterface: SATA 6 Gb/s"]]])]);
        $state=[];$result=app(CatalogResearch::class)->search($p,$state);
        $this->assertSame('matched',$result['status']);
        $this->assertSame(1,$result['counts']['usable_sources']);
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/search')&&str_contains($r['query']['queryText'],'-filetype:pdf'));
    }
}
