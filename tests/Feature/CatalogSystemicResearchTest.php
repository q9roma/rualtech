<?php
namespace Tests\Feature;
use App\Admin\Ai\{CatalogEvidenceConsensus,CatalogProductIdentity,CatalogModelEvidence,CatalogSpecificationSchema};
use App\Models\Product;
use Tests\TestCase;

class CatalogSystemicResearchTest extends TestCase {
    protected function setUp():void {parent::setUp();$this->actingAs((new \App\Models\User)->forceFill(['id'=>1,'is_admin'=>true]));}

    public function test_dash_separated_monitor_specs_match_vertical_labels_without_parsing_free_prose():void {
        $a="Тип матрицы - IPS\nЧастота обновления — 100 Гц\nВремя отклика – 5 мс\nКонтрастность - 1000 :1";
        $b="Тип матрицы экрана\nIPS\nЧастота обновления\n100 Гц\nВремя отклика\n5 мс";
        $out=CatalogEvidenceConsensus::filter([['url'=>'https://one.example/p','excerpt'=>$a],['url'=>'https://two.example/p','excerpt'=>$b]],'AB123');
        $this->assertCount(2,$out);$this->assertCount(3,CatalogEvidenceConsensus::rows($out[0]['excerpt']));
        $this->assertSame([],app(CatalogSpecificationSchema::class)->lines('Отличный монитор — лучший выбор для дома'));
        $rows=app(CatalogSpecificationSchema::class)->lines('Контрастность - 1000 :1');
        $this->assertSame('Контрастность',$rows[0]['label']);$this->assertSame('1000 :1',$rows[0]['value']);
    }
    public function test_psu_vertical_labels_corroborate_tables_without_transferring_conflicting_connectors():void {
        $a="Корректор коэффициента мощности (PFC)\nАктивный\nОтстёгивающиеся кабели\nНет\nКоличество разъемов SATA\n4\nКоличество разъемов 4 pin Molex\n1\nКоличество разъемов 6 pin PCI-E\n1\n| Разъем платы | 20+4 pin |";
        $b="| PFC | активный |\n| Отстегивающиеся кабели | нет |\n| Количество разъемов 15-pin SATA | 4 |\n| Количество разъемов 4-pin IDE (Molex) | 1 |\n| Количество разъемов 6-pin PCI-E | 1 |\n| Разъем платы | 24+4 pin |";
        $out=CatalogEvidenceConsensus::filter([['url'=>'https://one.example/p','excerpt'=>$a],['url'=>'https://two.example/p','excerpt'=>$b]],'AB123');
        $this->assertCount(2,$out);$this->assertCount(5,CatalogEvidenceConsensus::rows($out[0]['excerpt']));
        $this->assertStringNotContainsString('20+4',$out[0]['excerpt']);$this->assertStringNotContainsString('24+4',$out[1]['excerpt']);
        $this->assertSame([],CatalogEvidenceConsensus::filter([['url'=>'https://one.example/p','excerpt'=>'Количество разъемов SATA: 4'],['url'=>'https://two.example/p','excerpt'=>'Количество разъемов 15-pin SATA: 2']],'AB123'));
    }
    public function test_layout_whitespace_cannot_hide_brand_or_vertical_specs_in_read_pages():void {
        \Illuminate\Support\Facades\Cache::flush();
        \Tests\Support\CatalogYandexFixtures::configure();
        config(['catalog-research.result_cache_enabled'=>false,'catalog-research.adaptive'=>false,
            'catalog-research.manufacturer_check'=>false,'catalog-knowledge.enabled'=>false]);
        $p=new Product(['brand'=>'Example','sku'=>'AB123','name'=>'Example AB123']);$p->id=928;
        $urls=['https://one.example/AB123','https://two.example/AB123'];
        $rows=array_map(fn($url)=>['url'=>$url,'title'=>'Example AB123'],$urls);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['searchapi.api.cloud.yandex.net/*'=>\Illuminate\Support\Facades\Http::response(\Tests\Support\CatalogYandexFixtures::payload($rows))]);
        \Tests\Support\CatalogYandexFixtures::reader([
            $urls[0]=>'AB123'.str_repeat("\n \r\n ",25000)."Example AB123\nЦвет\nЧерный\nИнтерфейс\nUSB",
            $urls[1]=>"Example AB123\n| Цвет | Черный |\n| Интерфейс | USB |",
        ]);
        $state=[];$out=app(\App\Admin\Ai\CatalogResearch::class)->search($p,$state);
        $this->assertSame(2,$out['counts']['usable_sources']);
        $text=implode("\n",array_column($state['research_sources'],'text'));
        $this->assertStringContainsString('Черный',$text);$this->assertStringContainsString('USB',$text);
    }
    public function test_remaining_candidates_are_read_without_another_search_and_with_a_time_reserve():void {
        \Illuminate\Support\Facades\Cache::flush();
        config(['catalog-research.provider'=>'yandex','catalog-research.yandex_key'=>'fake','catalog-research.yandex_folder'=>'fake',
            'catalog-research.result_cache_enabled'=>false,'catalog-research.adaptive'=>false,'catalog-research.manufacturer_check'=>false,
            'catalog-research.official_html_fallback'=>false,'catalog-research.official_domains'=>['example'=>['example.com']], 'catalog-knowledge.enabled'=>false]);
        $p=new Product(['brand'=>'Example','sku'=>'AB123','name'=>'Example AB123']);$p->id=927;
        $reader=new class {public array $read=[];public function read(string $url):?array {
            $this->read[]=$url;
            return str_ends_with($url,'/4')?['url'=>$url,'raw_content'=>'Example AB123. A device with a USB interface designed for connection to compatible computers.','fetched_at'=>now()->toIso8601String()]:null;
        }};
        app()->instance(\App\Admin\Ai\CatalogOfficialReader::class,$reader);
        $xml='<response>';foreach(range(1,5) as $i)$xml.='<doc><url>https://example.com/'.$i.'</url><title>Example AB123</title></doc>';$xml.='</response>';
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['searchapi.api.cloud.yandex.net/v2/web/search'=>\Illuminate\Support\Facades\Http::response(['rawData'=>base64_encode($xml)])]);
        $state=[];$out=app(\App\Admin\Ai\CatalogResearch::class)->search($p,$state);
        $this->assertSame('matched',$out['status']);$this->assertCount(4,$reader->read);
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        \Illuminate\Support\Facades\Cache::flush();$reader->read=[];
        request()->attributes->set('catalog_ai_deadline',microtime(true)+39);
        $state=[];$out=app(\App\Admin\Ai\CatalogResearch::class)->search($p,$state);
        $this->assertSame('candidates',$out['status']);$this->assertCount(2,$reader->read);
    }
    public function test_failed_or_irrelevant_cached_pages_do_not_crowd_out_fresh_candidates():void {
        $url='https://fixture.example/p';$key='catalog-yandex:extract:v7:'.hash('sha256',$url);
        \Illuminate\Support\Facades\Cache::forget($key);
        $this->assertSame(0,\App\Admin\Ai\CatalogYandexSearch::readPriority($url,['AB123']));
        \Illuminate\Support\Facades\Cache::put($key,['failure'=>['reason'=>'timeout']],60);
        $this->assertLessThan(0,\App\Admin\Ai\CatalogYandexSearch::readPriority($url,['AB123']));
        \Illuminate\Support\Facades\Cache::put($key,['result'=>['raw_content'=>'Cookie consent only']],60);
        $this->assertLessThan(0,\App\Admin\Ai\CatalogYandexSearch::readPriority($url,['AB123']));
        \Illuminate\Support\Facades\Cache::put($key,['result'=>['raw_content'=>'AB123 product specifications']],60);
        $this->assertGreaterThan(0,\App\Admin\Ai\CatalogYandexSearch::readPriority($url,['AB123']));
    }
    public function test_nested_layout_table_preserves_specification_cells():void {
        $html='<html><body><table><tr><td>Navigation<table><tr><td>Максимальная высота кулера</td><td>170 мм</td></tr><tr><td>Максимальная длина видеокарты</td><td>340 мм</td></tr></table></td></tr></table></body></html>';
        $text=\App\Admin\Ai\CatalogOfficialReader::text($html);
        $this->assertStringContainsString('| Максимальная высота кулера | 170 мм |',$text);
        $this->assertStringContainsString('| Максимальная длина видеокарты | 340 мм |',$text);
        $other="Максимальная высота кулера:\n170 мм\nМаксимальная длина карт расширения:\n340 мм";
        $this->assertCount(2,CatalogEvidenceConsensus::filter([['url'=>'https://one.example/p','excerpt'=>$text],['url'=>'https://two.example/p','excerpt'=>$other]],'AB123'));
    }
    public function test_label_on_separate_line_preserves_literal_quote_without_stealing_next_label():void {
        $schema=new CatalogSpecificationSchema;
        $rows=$schema->lines("Цвет:\n\nЧерный\nИнтерфейс:\nUSB\nПустое поле:\nСледующее поле:\nПластик");
        $this->assertSame(['Цвет','Интерфейс','Следующее поле'],array_column($rows,'label'));
        $this->assertSame("Цвет:\n\nЧерный",$rows[0]['quote']);
        $this->assertSame([], $schema->lines("Объём накопителя:\n8 GB\n16 GB"));
        $this->assertSame([], $schema->lines("Цвет\nМатериал\nМасса"));
    }
    public function test_all_dimension_axes_must_agree_and_units_are_not_inferred():void {
        $table='| Размеры (ШхВхГ) | 220 x 495 x 416 мм |';
        $separate="Ширина\n220 мм\nВысота\n495 мм\nГлубина\n416 мм";
        $contexts=[['url'=>'https://one.example/p','excerpt'=>$table],['url'=>'https://two.example/p','excerpt'=>$separate]];
        $this->assertCount(2,CatalogEvidenceConsensus::filter($contexts,'AB123'));
        $contexts[1]['excerpt']=str_replace('416 мм','417 мм',$separate);
        $this->assertSame([],CatalogEvidenceConsensus::filter($contexts,'AB123'));
        $contexts[1]['excerpt']='Ширина: 220 мм';$this->assertSame([],CatalogEvidenceConsensus::filter($contexts,'AB123'));
        $schema=new CatalogSpecificationSchema;$rule=$schema->rule('Максимальная высота кулера',config('catalog-specifications.attributes'));
        $this->assertNull($schema->normalize('170',$rule,'Максимальная высота кулера'));
        $this->assertSame('170 мм',$schema->normalize('170',$rule,'Максимальная высота кулера (мм)'));
        $this->assertSame('cpu_cooler_height',$schema->key('Максимальная высота кулера (мм)',config('catalog-specifications.attributes')));
    }
    public function test_compact_specs_corroborate_tables_but_do_not_admit_the_whole_sentence():void {
        $a="| Номинальный объем | 1000 GB |\n| Объем буфера | 128 MB |\n| Скорость вращения | 7200 об/мин |";
        $b='Example ZX100 Hard Drive 1TB SATA3 6Gb/s 7200RPM 128MB Buffer, unverified benefit';
        $out=CatalogEvidenceConsensus::filter([['url'=>'https://one.example/p','excerpt'=>$a],['url'=>'https://two.example/p','excerpt'=>$b]],'ZX100');
        $this->assertCount(2,$out);$this->assertStringContainsString('7200RPM',$out[1]['excerpt']);
        $this->assertStringContainsString('128MB Buffer',$out[1]['excerpt']);
        $this->assertStringNotContainsString('SATA3',$out[1]['excerpt']);$this->assertStringNotContainsString('unverified',$out[1]['excerpt']);
        $bad=CatalogEvidenceConsensus::filter([['url'=>'https://one.example/p','excerpt'=>$a],['url'=>'https://two.example/p','excerpt'=>'up to 7200RPM, optional 128MB Buffer']], 'ZX100');
        $this->assertSame([],$bad);
        $conflict=CatalogEvidenceConsensus::filter([['url'=>'https://one.example/p','excerpt'=>'| Скорость вращения | 7200 об/мин |'],['url'=>'https://two.example/p','excerpt'=>'5400RPM']], 'ZX100');
        $this->assertSame([],$conflict);
    }
    public function test_multiword_model_bridge_requires_manufacturer_and_keeps_full_ordering_sku():void {
        $p=new Product(['name'=>'Корпус Example AIR 200 LITE Black','brand'=>'Example','sku'=>'AIR 200 LITE Black']);
        $this->assertContains('AIR 200 LITE',CatalogProductIdentity::codes($p));
        $this->assertSame('AIR 200 LITE Black',CatalogProductIdentity::primary($p));
        $source=['text'=>'Example AIR 200 LITE supports ATX motherboards.','official'=>false];
        $this->assertNull((new CatalogModelEvidence)->bindCatalogModel($p,$source,'AIR 200 LITE'));
        $source['official']=true;$bound=(new CatalogModelEvidence)->bindCatalogModel($p,$source,'AIR 200 LITE');
        $this->assertNotNull($bound);$this->assertSame('AIR 200 LITE Black',$bound['verified_identifier']);
    }
}
