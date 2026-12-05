<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogSpecificationContract,CatalogSpecificationTools,CatalogSpecificationModel};
use App\Models\Product;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogSpecificationContractTest extends TestCase
{
    private function replay(string $sku):array
    {
        Http::preventStrayRequests();
        $fixture=json_decode(file_get_contents(base_path('tests/Fixtures/specification-quality.json')),true)[$sku];
        $p=new Product(['name'=>$sku,'sku'=>$sku]);$p->id=1245;
        $sources=[];foreach($fixture['sources'] as $i=>$s)$sources[]=[...$s,'knowledge_id'=>$i,'title'=>$sku,'fetched_at'=>null];
        return app(CatalogSpecificationTools::class)->preview($p,$sources);
    }
    public function test_saved_rs_prose_recovers_useful_facts_and_expansion_condition():void
    {
        $result=$this->replay('RS4021xs+');
        $rows=collect($result['rows'])->keyBy('name');
        $this->assertSame('16',$rows['Число отсеков']['value']);
        $this->assertSame('3U',$rows['Высота в стойке']['value']);
        $this->assertSame('64 ГБ',$rows['Максимальный объём оперативной памяти']['value']);
        $expanded=$rows['Максимальное число отсеков с расширением'];
        $this->assertStringContainsString('двух RX1217RP/RX1217',$expanded['condition']);
        $this->assertStringContainsString($expanded['condition'],$expanded['value']);
        $this->assertSame('add',$expanded['status']);$this->assertCount(4,$rows);
        foreach($rows as $row){$this->assertSame('candidate',$row['value_status']);$this->assertNotEmpty($row['evidence']);}
        Http::assertNothingSent();
    }
    public function test_ds423_uses_its_local_anchor_and_preserves_original_units():void
    {
        $rows=collect($this->replay('DS423')['rows'])->keyBy('name');
        $this->assertCount(4,$rows);$this->assertSame('4',$rows['Число отсеков']['value']);
        $this->assertSame('более 223 Мбит/с',$rows['Скорость чтения']['value']);
        $this->assertSame('22,9 дБ',$rows['Уровень шума']['value']);
        foreach($rows as $row)$this->assertStringContainsString('DS423',$row['evidence'][0]['quote']);
    }
    public function test_final_gate_deduplicates_model_units_and_rejects_footnotes():void
    {
        $p=new Product(['name'=>'Camera','sku'=>'CAM1']);$p->id=1;
        $sources=[['knowledge_id'=>1,'text'=>'CAM1 Вес: 0.075 кг','url'=>'','title'=>'Fixture','fetched_at'=>null]];
        $base=['name'=>'Масса','value'=>'0.075 кг','evidence'=>[['source_id'=>1,'quote'=>'Вес: 0.075 кг']]];
        $result=app(CatalogSpecificationContract::class)->finalize($p,[$base,[...$base,'value'=>'75 г'],[...$base,'name'=>'Примечания','value'=>'http://example.com']],$sources);
        $this->assertCount(1,$result['rows']);$this->assertSame('75 г',$result['rows'][0]['value']);$this->assertSame('add',$result['rows'][0]['status']);
        $this->assertSame('non_property',$result['rejected'][0]['reason']);
        $model=app(CatalogSpecificationModel::class);$sealed=$model->seal($p,$sources,$result['rows'][0]);
        $this->assertTrue($model->validSeal($p,$sources,$sealed));unset($sealed['validation_version']);$this->assertFalse($model->validSeal($p,$sources,$sealed));
    }
    public function test_reviewed_mapping_wins_over_raw_fallback_and_cpu_family_is_not_cpu_model():void
    {
        $p=new Product(['name'=>'NAS','sku'=>'NAS1']);$p->id=1;
        $text="NAS1\nProcessor Family: Intel Xeon\nProcessor model: D-1541";
        $sources=[['knowledge_id'=>1,'text'=>$text,'url'=>'','title'=>'Fixture','fetched_at'=>null]];
        $fallback=app(CatalogSpecificationTools::class)->preview($p,$sources)['rows'];
        $this->assertSame(['Семейство процессора','Модель процессора'],array_column($fallback,'name'));
        $reviewed=[...$fallback[0],'method'=>'model_reviewed','name'=>'Семейство процессора'];
        $contract=app(CatalogSpecificationContract::class);
        $merged=$contract->finalize($p,$contract->mergeReviewed([$reviewed],$fallback),$sources)['rows'];
        $this->assertCount(2,$merged);$this->assertSame('model_reviewed',$merged[0]['method']);
        $this->assertSame(['add','add'],array_column($merged,'status'));
        $this->assertSame('Семейство процессора',app(\App\Admin\Ai\CatalogSpecificationSchema::class)->rule('процессор family name',[])['name']);
    }
}
