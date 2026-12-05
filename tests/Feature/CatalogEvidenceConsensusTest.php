<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\Admin\Ai\CatalogEvidenceConsensus;
class CatalogEvidenceConsensusTest extends TestCase {
    public function test_printer_label_value_blocks_corroborate_only_shared_properties():void {
        $contexts=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-printer-consensus.json')),true);
        $result=CatalogEvidenceConsensus::filter($contexts,'J8H61A');$this->assertCount(2,$result);
        foreach($result as $source){
            $this->assertMatchesRegularExpression('/[Лл]азерн/u',$source['excerpt']);
            $this->assertMatchesRegularExpression('/[Чч]ерно-бел/u',$source['excerpt']);
            foreach(['USB','Ethernet','256','43','100000','А4'] as $unconfirmed)$this->assertStringNotContainsString($unconfirmed,$source['excerpt']);
        }
    }
    public function test_printer_variants_conflicts_and_same_publisher_do_not_approve_claims():void {
        $base=['url'=>'https://one.example/printer','excerpt'=>"HP J8H61A\nТехнология печати: Лазерный"];
        foreach([
            ['url'=>'https://two.example/printer','excerpt'=>"Технология печати\nЛазерная\nСтруйная"],
            ['url'=>'https://two.example/printer','excerpt'=>'Технология печати: Струйная'],
            ['url'=>'https://shop.one.example/printer','excerpt'=>'Технология печати: Лазерная'],
            ['url'=>'https://two.example/printer','excerpt'=>'Технология печати: Лазерная или струйная'],
        ] as $other)$this->assertSame([],CatalogEvidenceConsensus::filter([$base,$other],'J8H61A'));
    }
    public function test_ssd_capacity_in_table_and_prose_is_corroborated_without_importing_unverified_speed():void {
        $contexts=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-ssd-consensus.json')),true);
        $result=CatalogEvidenceConsensus::filter($contexts,'SNV3S/2000G');
        $this->assertCount(2,$result);
        foreach($result as $source){
            $this->assertStringContainsString('2 TB',$source['excerpt']);
            foreach(['6000','5000','MTBF','Warranty','blue','2280 inches'] as $value)$this->assertStringNotContainsString($value,$source['excerpt']);
        }
    }
    public function test_optional_capacity_and_variant_lists_do_not_corroborate_exact_capacity():void {
        $a=['url'=>'https://one.example/a','excerpt'=>'Digital Storage Capacity: 2 TB'];
        foreach(['Supports up to a 2 TB capacity.','Optional module with a 2 TB capacity.','Not with a 2 TB capacity.','* 2 TB','4 TB capacity'] as $text)
            $this->assertSame([],CatalogEvidenceConsensus::filter([$a,['url'=>'https://two.example/a','excerpt'=>$text]],'SSD-1'));
    }
    public function test_disputed_field_is_omitted_while_other_confirmed_fields_remain_usable():void {
        $result=CatalogEvidenceConsensus::filter([
            ['url'=>'https://one.example/a','excerpt'=>"Color: Red\nInterface: USB"],
            ['url'=>'https://two.example/a','excerpt'=>"Color: Red\nInterface: USB"],
            ['url'=>'https://three.example/a','excerpt'=>'Color: Blue'],
        ],'TEST-1');
        $this->assertCount(2,$result);
        foreach($result as $source){$this->assertStringContainsString('USB',$source['excerpt']);$this->assertStringNotContainsString('Color',$source['excerpt']);}
    }
    public function test_real_cudy_sources_corroborate_nested_fields_without_leaking_other_claims():void {
        $contexts=json_decode(file_get_contents(base_path('tests/Fixtures/catalog-cudy-consensus.json')),true);
        $result=CatalogEvidenceConsensus::filter($contexts,'WE1300');
        $this->assertCount(2,$result);
        foreach($result as $source){
            $this->assertStringContainsString('5 GHz Wi-Fi Speed: 867 Mbps',$source['excerpt']);
            $this->assertStringContainsString('2.4 GHz Wi-Fi Speed: 400 Mbps',$source['excerpt']);
            foreach(['MIMO','Antennas','WPA','Weight','174','Warranty','Windows'] as $unconfirmed)
                $this->assertStringNotContainsString($unconfirmed,$source['excerpt']);
        }
    }
    public function test_nested_fields_keep_band_and_condition_and_require_independent_publishers():void {
        $a=['url'=>'https://one.example/a','excerpt'=>'| Wireless | 5 GHz Wi-Fi Speed: 867 Mbps  2.4 GHz Wi-Fi Speed: 400 Mbps |'];
        foreach([
            ['url'=>'https://two.example/a','excerpt'=>'| Data Rate | 5 GHz Wi-Fi Speed: 400 Mbps  2.4 GHz Wi-Fi Speed: 867 Mbps |'],
            ['url'=>'https://shop.one.example/a','excerpt'=>$a['excerpt']],
            ['url'=>'https://two.example/a','excerpt'=>'| Optional Wireless | 5 GHz Wi-Fi Speed: 867 Mbps  2.4 GHz Wi-Fi Speed: 400 Mbps |'],
        ] as $b)$this->assertSame([],CatalogEvidenceConsensus::filter([$a,$b],'EXAMPLE-1'));
    }
    public function test_shared_port_count_does_not_corroborate_fan_or_unstated_features():void {
        $result=CatalogEvidenceConsensus::filter([
            ['url'=>'https://one.example/a','excerpt'=>"| Количество вентиляторов | 1 |\n| Пылевой фильтр |\n| Длина видеокарты | 280 мм |\n| Высота кулера | 165 мм |\n| USB | 1 |"],
            ['url'=>'https://two.example/a','excerpt'=>"Максимальная длина видеокарты: 280 мм\nВысота кулера: 165 мм\nUSB: 1"]
        ],'EXAMPLE-1');
        $text=implode("\n",array_column($result,'excerpt'));
        $this->assertStringNotContainsString('вентиляторов',$text);$this->assertStringNotContainsString('фильтр',$text);
        $this->assertStringContainsString('280',$text);$this->assertStringContainsString('165',$text);
    }
}
