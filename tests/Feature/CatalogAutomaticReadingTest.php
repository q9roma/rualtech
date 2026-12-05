<?php
namespace Tests\Feature;

use App\Admin\Ai\{CatalogOfficialReader,CatalogEvidenceTable,CatalogIdentity,CatalogProductIdentity,CatalogResearch};
use App\Models\Product;
use Tests\TestCase;

class CatalogAutomaticReadingTest extends TestCase
{
    public function test_legacy_cyrillic_encoding_and_script_markup_are_not_product_content():void
    {
        $html='<html><head><meta charset="windows-1251"></head><body><h1>Подставка NS-511</h1><p>Шесть вентиляторов</p><script>var x = "<p>Ложные данные</p>";</script></body></html>';
        $text=CatalogOfficialReader::text(mb_convert_encoding($html,'Windows-1251','UTF-8'));
        $this->assertStringContainsString('Шесть вентиляторов',$text);
        $this->assertStringNotContainsString('Ложные данные',$text);
    }
    public function test_html_preserves_ownership_links_headings_and_labelled_specs():void
    {
        $html='<html><body><nav>Other products</nav><main><h1>Example AB-100</h1><p>Official website: <a href="https://manufacturer.example/">Manufacturer</a></p><dl><dt>Capacity</dt><dd>16 GB</dd><dt>Interface</dt><dd>USB 3.0</dd></dl><a href="/products/ab-100">Read product</a></main></body></html>';
        $text=CatalogOfficialReader::text($html,'https://directory.example/company');
        $this->assertStringContainsString('# Example AB-100',$text);
        $this->assertStringContainsString('[Manufacturer](https://manufacturer.example/)',$text);
        $this->assertStringContainsString('| Capacity | 16 GB |',$text);
        $this->assertStringContainsString('[Read product](https://directory.example/products/ab-100)',$text);
        $this->assertStringNotContainsString('Other products',$text);
    }

    public function test_repeated_single_model_heading_does_not_hide_following_specs():void
    {
        $text="#### AB-100\n\n## Specifications\nCapacity: 16 GB\nInterface: USB 3.0";
        $this->assertSame($text,CatalogEvidenceTable::section($text,'AB-100'));
        $variants="### AB-100\nCapacity: 16 GB\n### AB-200\nCapacity: 32 GB";
        $this->assertTrue(CatalogIdentity::hasOtherVariants('AB-100',$variants));
        $this->assertStringNotContainsString('32 GB',CatalogEvidenceTable::section($variants,'AB-100'));
        $cpu="# Core i3-12100\n[Core i3 family](https://example.com/i312100)\n#### Core i3-12100\n## CPU\n| Cores | 4 |\n| Threads | 8 |";
        $this->assertSame($cpu,CatalogEvidenceTable::section($cpu,'i3-12100'));
        $this->assertTrue(CatalogIdentity::hasOtherVariants('i3-12100','i3-12100F'));
    }

    public function test_short_document_keeps_description_before_ordering_code():void
    {
        $text="Module for desktop computers.\nCapacity: 16 GB\nInterface: DDR4\n".str_repeat("\n",300)."Ordering code: ABC12345";
        $method=new \ReflectionMethod(CatalogResearch::class,'evidenceText');
        $excerpt=$method->invoke(new CatalogResearch,$text,mb_strpos($text,'ABC12345'),'ABC12345');
        $this->assertStringContainsString('Capacity: 16 GB',$excerpt);
        $this->assertStringContainsString('Module for desktop computers.',$excerpt);
        $this->assertStringContainsString('ABC12345',$excerpt);
    }

    public function test_manufacturer_search_uses_named_model_without_memory_or_speed_codes():void
    {
        $monitor=new Product(['brand'=>'Example','sku'=>'90LM0BS0-B01E71','name'=>'Монитор Example VG279Q5R 200Hz HDMIx2']);
        $this->assertStringContainsString('"VG279Q5R"',CatalogProductIdentity::query($monitor,false,true));
        $memory=new Product(['brand'=>'Example','sku'=>'KVR32N22D8/16','name'=>'Example DDR4 16GB 3200Mhz PC4-25600 KVR32N22D8/16']);
        $this->assertStringContainsString('"KVR32N22D8/16"',CatalogProductIdentity::query($memory,false,true));
        $this->assertSame([],CatalogProductIdentity::codes(new Product(['sku'=>'ST1000LM049','name'=>'ST1000LM049 7200RPM 128MB'])));
    }

    public function test_datasheet_filename_keeps_exact_capacity_when_slash_is_an_underscore():void
    {
        $this->assertTrue(CatalogIdentity::matches('KVR32N22D8/16','KVR32N22D8_16.ai'));
        $this->assertFalse(CatalogIdentity::hasOtherVariants('KVR32N22D8/16','KVR32N22D8_16.ai'));
        $this->assertFalse(CatalogIdentity::matches('KVR32N22D8/16','KVR32N22D8_8.ai'));
        $this->assertFalse(CatalogIdentity::matches('KVR32N22D8/16','KVR32N22D8_160.ai'));
    }

    public function test_pdf_reader_extracts_single_product_document_without_a_column_sku():void
    {
        $stream='BT /F1 12 Tf 40 700 Td (Example ABC12345 memory module for desktop computers.) Tj 0 -20 Td (Capacity: 16 GB. Interface: DDR4. Voltage: 1.2 V.) Tj ET';
        $objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',"<< /Length ".strlen($stream)." >>\nstream\n".$stream."\nendstream"];
        $pdf="%PDF-1.4\n";$offsets=[];
        foreach($objects as $i=>$object){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$object."\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";
        foreach($offsets as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
        $pdf.="trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
        $text=CatalogOfficialReader::pdfText($pdf);
        $this->assertStringContainsString('ABC12345',$text);
        $this->assertStringContainsString('Capacity: 16 GB',$text);
    }
}
