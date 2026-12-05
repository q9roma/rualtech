<?php
namespace Tests\Feature;
use App\Admin\Ai\CatalogPriceDate;
use Tests\TestCase;

class CatalogPriceDateTest extends TestCase
{
    public function test_dates_in_supplier_filenames_and_ambiguity():void {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-15 12:00:00','Europe/Moscow'));
        foreach(['Алтех Прайс от 27.10.2026.xlsx'=>'2026-10-27','Прайс 11-11-2026 (1).xlsx'=>'2026-11-11','Трейд_2026_11_15T135642.xls'=>'2026-11-15'] as $name=>$date)
            $this->assertSame(['date'=>$date,'source'=>'filename'],CatalogPriceDate::detect($name,'unused'));
        $this->assertNull(CatalogPriceDate::detect('price_01.11.2026_02.11.2026.xlsx','unused'));
        $this->assertNull(CatalogPriceDate::detect('price_20.11.2026.xlsx','unused'));
    }
    public function test_workbook_metadata_precedes_filesystem_date():void {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-15 12:00:00','Europe/Moscow'));
        $path=tempnam(sys_get_temp_dir(),'date');$zip=new \ZipArchive;$zip->open($path,\ZipArchive::OVERWRITE);
        $zip->addFromString('docProps/core.xml','<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dcterms="http://purl.org/dc/terms/"><dcterms:modified>2026-11-10T12:00:00Z</dcterms:modified></cp:coreProperties>');$zip->close();
        try {$this->assertSame(['date'=>'2026-11-10','source'=>'workbook_modified'],CatalogPriceDate::detect('price.xlsx',$path,1794744000000));}
        finally {unlink($path);}
    }
}
