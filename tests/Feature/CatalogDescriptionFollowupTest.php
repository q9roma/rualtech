<?php
namespace Tests\Feature;
use App\Admin\Ai\{CatalogProductIdentity,CatalogModelEvidence};
use App\Models\Product;
use Tests\TestCase;
class CatalogDescriptionFollowupTest extends TestCase {
    protected function setUp():void {parent::setUp();$this->actingAs((new \App\Models\User)->forceFill(['id'=>1,'is_admin'=>true]));}

    public function test_compatibility_targets_and_network_standards_are_not_product_models():void {
        $memory=new Product(['brand'=>'Example','sku'=>'MEM-16G','name'=>'Memory Example MEM-16G 16GB DDR4-2666 ECC (for expanding FS3400, FS6400, SA3400)']);
        $this->assertSame([],CatalogProductIdentity::codes($memory));
        $network=new Product(['brand'=>'Example','sku'=>'RB952Ui-5ac2nD-TC','name'=>'Example hAP ac lite TC RB952Ui-5ac2nD-TC 802.11a/n/ac, 5*10/100 LAN, USB']);
        $this->assertNotContains('802.11a/n/ac',CatalogProductIdentity::codes($network));
        foreach([[$memory,'FS3400'],[$network,'802.11a/n/ac']] as [$p,$wrong]){
            $this->assertFalse(CatalogModelEvidence::validBridge($p,['official'=>true,'evidence_version'=>4,'identity_basis'=>'catalog_identifier_in_manufacturer_document','model_name'=>$wrong,'verified_identifier'=>$p->sku,'text'=>'Different product '.$wrong]));
        }
    }
    public function test_rule_key_cache_is_invalidated_when_schema_or_synonyms_change():void {
        $schema=app(\App\Admin\Ai\CatalogSpecificationSchema::class);
        $a=['first'=>['name'=>'Capacity','aliases'=>['Size']]];
        $b=['second'=>['name'=>'Capacity','aliases'=>['Size']]];
        $this->assertSame('first',$schema->key('Size',$a));$this->assertSame('second',$schema->key('Size',$b));
        config(['catalog-specifications.synonyms'=>['Alpha'=>['Alias']]]);$one=$schema->key('Alias',[]);
        config(['catalog-specifications.synonyms'=>['Beta'=>['Alias']]]);$this->assertNotSame($one,$schema->key('Alias',[]));
        $this->assertSame($schema->key('Beta',[]),$schema->key('Alias',[]));
    }
    public function test_url_slug_does_not_create_a_false_model_variant_but_visible_rival_does():void {
        $this->assertFalse(\App\Admin\Ai\CatalogIdentity::hasOtherVariants('M2 PRO','Hisense M2 PRO [каталог](https://manufacturer.example/M2PRO/)'));
        $this->assertTrue(\App\Admin\Ai\CatalogIdentity::hasOtherVariants('M2 PRO','Hisense M2 PRO [M3 PRO](https://manufacturer.example/M3PRO/)'));
        $this->assertTrue(\App\Admin\Ai\CatalogIdentity::hasOtherVariants('M2 PRO','Hisense M2 PRO; другая модель M2PROX'));
    }
    public function test_sentence_punctuation_is_not_a_conflicting_colour_or_load():void {
        $a=['url'=>'https://one.example/p','excerpt'=>"Цвет: Черный;\nМаксимальный вес устанавливаемого монитора, ТВ: 45 кг;"];
        $b=['url'=>'https://two.example/p','excerpt'=>"Цвет: черный.\nМаксимальный вес нагрузки, кг: 45."];
        $out=\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123');$this->assertCount(2,$out);$this->assertStringContainsString('45.',$out[1]['excerpt']);
        $b['excerpt']='Цвет: Белый.';$this->assertSame([],\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123'));
        $schema=app(\App\Admin\Ai\CatalogSpecificationSchema::class);$rule=['type'=>'literal','name'=>'Версия'];
        $this->assertSame('3.5',$schema->normalize('3.5',$rule,'Версия'));
        $this->assertSame('3...',$schema->normalize('3...',$rule,'Версия'));
    }
    public function test_apparent_and_active_power_agree_in_explicit_units_without_cross_matching():void {
        $a=['url'=>'https://one.example/p','excerpt'=>"| Полная выходная мощность: | 1 кВА |\n| Активная выходная мощность: | 0.6 кВт |"];
        $b=['url'=>'https://two.example/p','excerpt'=>"| Максимальная выходная мощность | 1000 ВА |\n| Эффективная мощность | 600 Ватт |"];
        $out=\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123');$this->assertCount(2,$out);$this->assertStringContainsString('600 Ватт',$out[1]['excerpt']);
        $b['excerpt']='| Максимальная выходная мощность | 1000 Вт |';$this->assertSame([],\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123'));
    }
    public function test_sparse_confirmed_facts_trigger_one_bounded_query_without_re_reading_old_pages():void {
        \Tests\Support\CatalogYandexFixtures::configure();\Illuminate\Support\Facades\Cache::flush();
        config(['catalog-knowledge.enabled'=>false,'catalog-research.result_cache_enabled'=>false,'catalog-research.adaptive'=>true,'catalog-research.manufacturer_check'=>false,'catalog-research.official_domains.example'=>['manufacturer.example.com']]);
        $p=new Product(['brand'=>'Example','sku'=>'AB123','name'=>'Example AB123']);$p->id=931;
        $old=['https://one.example/AB123','https://two.example/AB123'];$new=['https://three.example/AB123','https://four.example/AB123'];
        $pages=[];foreach([...$old,...$new] as $url)$pages[$url]="Example AB123\nColor: Black".(in_array($url,$new)?"\nRAM capacity: 16 GB\nStorage capacity: 512 GB\nInterface: USB":"");
        $reader=\Tests\Support\CatalogYandexFixtures::reader($pages);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['searchapi.api.cloud.yandex.net/*'=>function($r)use($old,$new){
            $urls=$r['query']['queryText']==='Example "AB123" specifications характеристики'?[...$old,...$new]:$old;
            return \Illuminate\Support\Facades\Http::response(\Tests\Support\CatalogYandexFixtures::payload(array_map(fn($url)=>['url'=>$url,'title'=>'Example AB123'],$urls)));
        }]);
        $state=[];$result=app(\App\Admin\Ai\CatalogResearch::class)->search($p,$state);
        $this->assertSame('matched',$result['status']);$this->assertStringContainsString('512 GB',json_encode($state['research_sources']));
        $this->assertCount(4,$reader->read);$this->assertSame(4,count(array_unique($reader->read)));
        $this->assertLessThanOrEqual(3,count(\Illuminate\Support\Facades\Http::recorded()));
    }
    public function test_units_in_labels_agree_without_equating_charging_and_nominal_voltage():void {
        $a=['url'=>'https://one.example/p','excerpt'=>"Емкость, Ач:\n12\n| Номинальное напряжение | 12 В |"];
        $b=['url'=>'https://two.example/p','excerpt'=>"| Емкость аккумулятора | 12000 mAh |\n| Номинальное напряжение аккумулятора | 12V |"];
        $this->assertCount(2,\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123'));
        $b['excerpt']='| Напряжение зарядки | 12 В |';
        $this->assertSame([],\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123'));
        $schema=app(\App\Admin\Ai\CatalogSpecificationSchema::class);$rules=config('catalog-specifications.attributes');
        $this->assertSame('cpu',$schema->key("Процессор: ",$rules));
        $this->assertNotSame('cpu',$schema->key('FASTON F2 (зажим) 6,35 мм',$rules));
        $this->assertNull($schema->normalize('12',$rules['battery_capacity'],'Емкость'));
    }
    public function test_community_on_manufacturer_domain_is_not_official_evidence_even_when_previously_sealed():void {
        $p=new Product(['brand'=>'Example','sku'=>'AB123','name'=>'Example AB123']);$p->id=910;
        config(['catalog-research.official_domains.example'=>['example.com']]);
        $manufacturer=app(\App\Admin\Ai\CatalogManufacturer::class);
        foreach(['https://learn.example.com/en-us/answers/questions/1/ab123','https://example.com/forum/ab123','https://techcommunity.example.com/t/ab123'] as $url){
            $this->assertFalse($manufacturer->official($p,$url));
            $s=['product_id'=>910,'sku'=>'AB123','verified_identifier'=>'AB123','url'=>$url,'official'=>true,'scope'=>'exact_product','text'=>'Example AB123\nPower: 10 W','fetched_at'=>now()->toIso8601String(),'evidence_seal'=>'old'];
            $out=app(\App\Admin\Ai\CatalogEvidencePolicy::class)->admit($p,[$s]);
            $this->assertSame('community_content',$out['rejected'][0]);$this->assertSame([],$out['accepted']);
        }
        $this->assertTrue($manufacturer->official($p,'https://learn.example.com/en-us/product/ab123'));
    }
    public function test_explicit_label_units_and_bluetooth_claims_are_preserved_but_not_invented():void {
        $schema=app(\App\Admin\Ai\CatalogSpecificationSchema::class);$rules=config('catalog-specifications.attributes');
        $rule=$schema->rule('Диагональ экрана (дюймы)',$rules);
        $this->assertSame('16 дюйм',$schema->normalize('16',$rule,'Диагональ экрана (дюймы)'));
        $ram=$schema->rule('Оперативная память',$rules);$this->assertNull($schema->normalize('16.000000',$ram,'Оперативная память'));
        $a=['url'=>'https://one.example/p','excerpt'=>'Example AB123 connects devices using Bluetooth 5.3.'];
        $b=['url'=>'https://two.example/p','excerpt'=>"Спецификация Bluetooth\n5.3"];
        $out=\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123');$this->assertCount(2,$out);
        $this->assertSame('Bluetooth 5.3',$out[0]['excerpt']);
        $a['excerpt']='Стандарт Bluetooth версии 5.3. Это не обещание высокой скорости.';
        $out=\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123');$this->assertCount(2,$out);
        $this->assertSame('Bluetooth версии 5.3',$out[0]['excerpt']);
        $a['excerpt']='Optional Bluetooth 5.3';$this->assertSame([],\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123'));
        $a['excerpt']='Bluetooth 5.2';$this->assertSame([],\App\Admin\Ai\CatalogEvidenceConsensus::filter([$a,$b],'AB123'));
    }
    public function test_sidebar_links_do_not_truncate_the_product_description():void {
        $raw="Example AB123\n".str_repeat("[Another category](https://example.com/category)\n",700)."# Example AB123\nBluetooth 5.3\nColour: Black";
        $clean=(new \ReflectionMethod(\App\Admin\Ai\CatalogResearch::class,'evidenceText'))->invoke(app(\App\Admin\Ai\CatalogResearch::class),$raw,0,'AB123');
        $this->assertStringContainsString('Bluetooth 5.3',$clean);$this->assertStringContainsString('Colour: Black',$clean);
        $this->assertStringNotContainsString('Another category',$clean);
    }
    public function test_brand_prefix_and_layout_spaces_do_not_discard_terminal_model_suffix():void {
        $p=new Product(['brand'=>'Example','sku'=>'Example GP 12120 F2','name'=>'Battery Example GP 12120 F2']);
        $this->assertSame('GP12120F2',CatalogProductIdentity::primary($p));
        $source=['official'=>false,'text'=>'Example GP12120F2 battery. Voltage: 12 V'];
        $this->assertNotNull((new CatalogModelEvidence)->bindCatalogModel($p,$source,'GP12120F2'));
        foreach(['GP12120','GP12120F1'] as $wrong)$this->assertNull((new CatalogModelEvidence)->bindCatalogModel($p,[...$source,'text'=>'Example '.$wrong.' battery'],$wrong));
    }
    public function test_sibling_span_property_rows_preserve_labels_without_guessing_units_or_options():void {
        $html='<main><div><span>Процессор</span><span aria-hidden="true"></span><span>Ryzen AI 5 330</span></div><div><span>Оперативная память</span><span>16.000000</span></div><div><span>Выбор памяти</span><span>8 GB</span><span>16 GB</span></div></main>';
        $text=\App\Admin\Ai\CatalogOfficialReader::text($html);
        $this->assertStringContainsString('| Процессор | Ryzen AI 5 330 |',$text);
        $this->assertStringContainsString('| Оперативная память | 16.000000 |',$text);
        $this->assertStringNotContainsString('| Выбор памяти |',$text);
        $this->assertStringNotContainsString('16 GB |',$text);
    }
    public function test_software_architecture_never_links_unrelated_product_families():void {
        foreach(['64-bit','64Bit','32-bit','x86-64','ARM64','24Core'] as $generic){
            $p=new Product(['brand'=>'Microsoft','sku'=>'FQC-08909','name'=>'Microsoft Windows 10 Pro '.$generic.' Russian 1pk DSP OEI DVD FQC-08909']);
            $this->assertNotContains($generic,CatalogProductIdentity::codes($p));
            $source=['official'=>true,'text'=>'Windows Embedded 8.1 Industry '.$generic.' evaluation lasts 180 days.'];
            $this->assertNull((new CatalogModelEvidence)->bindCatalogModel($p,$source,$generic));
            $legacy=[...$source,'evidence_version'=>4,'identity_basis'=>'catalog_identifier_in_manufacturer_document','model_name'=>$generic,'verified_identifier'=>'FQC-08909'];
            $this->assertFalse(CatalogModelEvidence::validBridge($p,$legacy));
        }
    }
}
