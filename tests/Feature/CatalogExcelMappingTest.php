<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogExcelMapping,CatalogFileImport};
use Illuminate\Support\Facades\{Http,Storage};
use Tests\TestCase;

class CatalogExcelMappingTest extends TestCase
{
    private function input(): array
    {
        return ['inspection'=>['sheets'=>[['name'=>'Прайс','columns'=>5,'sample'=>[['Название','Артикул','Бренд','Цена RUB','Остаток']]]]]];
    }
    private function proposal(array $changes=[]): array
    {
        return array_replace(['sheet'=>'Прайс','header_row'=>1,'mapping'=>['name'=>1,'sku'=>2,'brand'=>3,'price'=>4,'stock_free'=>5,'availability'=>5],
            'stock_columns'=>[],'supplier_name'=>'Поставщик','brand'=>null,'currency'=>'RUB','explanation'=>'Цена в рублях, свободный остаток.','questions'=>[]],$changes);
    }
    private function answer(array $proposal): void
    {
        Storage::fake('local');
        config(['ai.description_provider'=>'reg','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions','ai.reg.api_key'=>'test']);
        Http::fake(['*'=>Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($proposal,JSON_UNESCAPED_UNICODE)]]]])]);
    }
    public function test_unambiguous_mapping_converts_without_manual_confirmation(): void
    {
        $this->answer($this->proposal());
        $this->mock(CatalogFileImport::class)->shouldReceive('adapt')->once()->withArgs(fn($data,$config)=>$config['auto_classify'] && $config['mapping']['price']===4)->andReturn(['inspection'=>[], 'total'=>1]);
        $result=app(CatalogExcelMapping::class)->resolve($this->input());
        $this->assertArrayNotHasKey('inspection',$result);
        $this->assertSame(1,$result['total']);
    }
    public function test_ambiguity_asks_and_preserves_answer_in_followup(): void
    {
        $this->answer($this->proposal(['questions'=>['Какую цену использовать?']]));
        $this->mock(CatalogFileImport::class)->shouldNotReceive('adapt');
        $result=app(CatalogExcelMapping::class)->resolve($this->input(),'С НДС');
        $this->assertSame(['Какую цену использовать?'],$result['mapping_report']['questions']);
        Http::assertSent(fn($request)=>collect($request['messages'])->contains(fn($message)=>$message['content']==='С НДС'));
    }
    public function test_out_of_range_columns_do_not_convert(): void
    {
        $this->answer($this->proposal(['mapping'=>['name'=>1,'sku'=>2,'price'=>6]]));
        $this->mock(CatalogFileImport::class)->shouldNotReceive('adapt');
        $result=app(CatalogExcelMapping::class)->resolve($this->input());
        $this->assertTrue($result['mapping_report']['retry']);
    }
    public function test_missing_currency_and_supplier_force_questions(): void
    {
        $this->answer($this->proposal(['currency'=>null,'supplier_name'=>null]));
        $this->mock(CatalogFileImport::class)->shouldNotReceive('adapt');
        $result=app(CatalogExcelMapping::class)->resolve($this->input());
        $this->assertCount(2,$result['mapping_report']['questions']);
    }
}
