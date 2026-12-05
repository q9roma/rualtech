<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogEvidencePolicy,CatalogEvidenceConsensus,CatalogProductIdentity};
use App\Models\Product;
use Tests\TestCase;

class CatalogEvidencePolicyTest extends TestCase {
    private function product():Product {$p=new Product(['brand'=>'Example','name'=>'Example ZX-120','sku'=>'ZX-120']);$p->id=100;return $p;}
    private function sources(Product $p):array {
        return array_map(fn($host)=>['product_id'=>$p->id,'sku'=>$p->sku,'verified_identifier'=>$p->sku,
            'url'=>'https://'.$host.'/item','title'=>'Example ZX-120','text'=>"Example ZX-120\nCapacity: 16 GB",
            'scope'=>'exact_product','official'=>false,'fetched_at'=>now()->toIso8601String()],['one.example','two.example']);
    }
    public function test_admission_is_idempotent_and_binds_authority_identity_and_exact_excerpt():void {
        $policy=app(CatalogEvidencePolicy::class);$p=$this->product();$accepted=$policy->admit($p,$this->sources($p))['accepted'];
        $this->assertCount(2,$accepted);$this->assertSame($accepted,$policy->admit($p,$accepted)['accepted']);
        foreach(['text'=>"ZX-120\nCapacity: 32 GB",'official'=>true,'scope'=>'model_common','url'=>'https://other.example/item','title'=>'Changed'] as $key=>$value){
            $changed=$accepted;$changed[0][$key]=$value;$result=$policy->admit($p,$changed);
            $this->assertArrayNotHasKey(0,$result['accepted'],$key);$this->assertSame('evidence_changed',$result['rejected'][0],$key);
        }
        $this->travel(7)->hours();$result=$policy->admit($p,$accepted);$this->assertEmpty($result['accepted']);$this->assertSame('expired',$result['rejected'][0]);$this->travelBack();
    }
    public function test_subdomains_bare_values_and_conflicting_units_do_not_corroborate():void {
        $policy=app(CatalogEvidencePolicy::class);$p=$this->product();$sources=$this->sources($p);
        $sources[0]['url']='https://shop.vendor.example/item';$sources[1]['url']='https://www.vendor.example/item';
        $this->assertEmpty($policy->admit($p,$sources)['accepted']);
        $result=CatalogEvidenceConsensus::filter([
            ['url'=>'https://one.example/a','excerpt'=>"WiFi: No\nBluetooth: Yes\nLength: 10 mm"],
            ['url'=>'https://two.example/a','excerpt'=>"WiFi: Yes\nBluetooth: No\nLength: 10 cm"],
        ],'ZX-120');$this->assertSame([],$result);
        $this->assertSame([],CatalogEvidenceConsensus::filter([
            ['url'=>'https://one.example/a','excerpt'=>'Запросить оптовую цену'],
            ['url'=>'https://two.example/a','excerpt'=>'Запросить оптовую цену'],
        ],'ZX-120'));
    }
    public function test_internal_sku_uses_full_catalog_identifier_and_fallback_query_is_distinct():void {
        $p=new Product(['name'=>'Example Desk A50 (13B90028GP), 16GB DDR5','brand'=>'Example','sku'=>'10128926']);
        $this->assertSame('13B90028GP',CatalogProductIdentity::primary($p));
        $this->assertNotContains('16GB',CatalogProductIdentity::codes($p));
        $this->assertNotSame(CatalogProductIdentity::query($p),CatalogProductIdentity::query($p,true));
        $p->sku='ZX-120';$this->assertNotSame(CatalogProductIdentity::query($p),CatalogProductIdentity::query($p,true));
    }
    public function test_missing_receipt_and_different_product_are_rejected():void {
        $policy=app(CatalogEvidencePolicy::class);$p=$this->product();$sources=$this->sources($p);
        unset($sources[0]['fetched_at']);$sources[1]['product_id']=101;
        $result=$policy->admit($p,$sources);$this->assertSame([],$result['accepted']);
        $this->assertSame(['missing_read_receipt','identity_mismatch'],$result['rejected']);
    }
    public function test_document_structure_survives_cleaning_and_empty_table_cells():void {
        $reader=new \App\Admin\Ai\CatalogResearch;
        $method=new \ReflectionMethod($reader,'evidenceText');
        $text="ZX-120\n\nОбъём накопителя\n240 GB\n\n| Interface | SATA |  |\n| Different models | 16 GB | 32 GB |\n## Отзывы\nCustomer says it has WiFi\n## Specifications\nWeight: 20 g";
        $clean=$method->invoke($reader,$text,0,'ZX-120');
        $this->assertStringContainsString("Объём накопителя\n240 GB",$clean);
        $this->assertStringNotContainsString('Customer says',$clean);
        $this->assertStringContainsString('Weight: 20 g',$clean);
        $rows=app(\App\Admin\Ai\CatalogSpecificationSchema::class)->lines($clean);
        $this->assertContains('SATA',array_column($rows,'value'));
        $this->assertNotContains('16 GB',array_column($rows,'value'));
    }
}
