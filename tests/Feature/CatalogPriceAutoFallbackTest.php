<?php
namespace Tests\Feature;

use App\Admin\Ai\CatalogFileImport;
use App\Admin\CatalogPriceWorkflow;
use App\Models\{CatalogPriceUpload,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogPriceAutoFallbackTest extends TestCase
{
    use RefreshDatabase;
    public function test_unknown_full_price_moves_to_questions_without_catalog_writes(): void
    {
        Storage::fake('local');
        $user=User::factory()->create(['is_admin'=>true]);
        $upload=CatalogPriceUpload::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'name'=>'unknown.xlsx','mode'=>'full','status'=>'preparing','file_hash'=>str_repeat('a',64)]);
        $dir=$upload->directory();Storage::disk('local')->makeDirectory($dir);
        $path=Storage::disk('local')->path($dir.'/source.xlsx');
        $zip=new \ZipArchive;$zip->open($path,\ZipArchive::CREATE);$zip->addFromString('test','test');$zip->close();
        $upload->update(['file_hash'=>hash_file('sha256',$path)]);
        config(['catalog-import.python'=>'missing-catalog-test-python']);
        $this->mock(CatalogFileImport::class)->shouldReceive('parse')->once()->with($dir)->andReturn([
            'directory'=>$dir,'file_hash'=>$upload->file_hash,'categories'=>[],'brands'=>[],'selected'=>[],'selected_brands'=>[],'total'=>0,
            'inspection'=>['sheets'=>[]],'mapping_report'=>['questions'=>['Какую цену использовать?']],
        ]);
        app(CatalogPriceWorkflow::class)->prepare($upload);
        $upload->refresh();
        $this->assertSame('partial',$upload->mode);
        $this->assertSame('mapping',$upload->status);
        $this->assertNotNull($upload->conversation_id);
        $this->assertDatabaseHas('catalog_import_sessions',['import_id'=>$upload->id,'conversation_id'=>$upload->conversation_id]);
        $this->assertDatabaseCount('products',0);
        $this->assertDatabaseCount('catalog_import_batches',0);
    }
}
