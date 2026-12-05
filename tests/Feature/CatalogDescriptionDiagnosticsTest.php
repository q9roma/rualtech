<?php
namespace Tests\Feature;
use App\Admin\Ai\CatalogDescriptionDiagnostics as Trace;
use Tests\TestCase;

class CatalogDescriptionDiagnosticsTest extends TestCase
{
    public function test_handled_transport_failure_does_not_hide_the_actual_evidence_gap():void
    {
        Trace::begin();try{Trace::measure('http.website.read',fn()=>throw new \RuntimeException);}catch(\RuntimeException){}
        $trace=Trace::finish(7,['research_results'=>[7=>['counts'=>['found_pages'=>3,'read_pages'=>2]]],
            'research_candidates'=>[['product_id'=>7,'unambiguous_identity'=>true]]],['kind'=>'insufficient_data']);
        $this->assertSame('facts_not_corroborated',$trace['outcome']);
        $this->assertSame('failed',$trace['events'][0]['status']);
    }
    public function test_generation_failure_is_distinguished_from_missing_evidence_and_preserves_exception():void
    {
        Trace::begin();$error=new \RuntimeException('private provider response');
        try{Trace::measure('generation',fn()=>throw $error);}catch(\RuntimeException $caught){$this->assertSame($error,$caught);}
        $trace=Trace::finish(7,['research_results'=>[7=>['counts'=>['usable_sources'=>2]]]],null);
        $this->assertSame('generation_failed',$trace['outcome']);
        $this->assertStringNotContainsString('private provider response',json_encode($trace));
        $this->assertSame('failed',$trace['events'][0]['status']);
        $this->assertFalse($trace['quality_approved']);
    }
    public function test_no_draft_has_stage_specific_reason_and_new_request_resets_events():void
    {
        Trace::begin();Trace::measure('research',fn()=>null);Trace::begin();
        $this->assertCount(1,request()->attributes->get('catalog_description_trace'));
        request()->attributes->remove('catalog_description_trace');Trace::begin();
        foreach([
            [[], 'no_candidates'],
            [['found_pages'=>3],'no_readable_sources'],
            [['found_pages'=>3,'read_pages'=>2],'identity_not_confirmed'],
            [['found_pages'=>3,'read_pages'=>2,'identity_matched_pages'=>2],'facts_not_corroborated'],
        ] as [$counts,$outcome]){
            $trace=Trace::finish(7,['research_results'=>[7=>['counts'=>$counts]]],['kind'=>'insufficient_data']);
            $this->assertSame($outcome,$trace['outcome']);$this->assertSame([],$trace['events']);
        }
    }
    public function test_length_never_marks_a_draft_as_verified_quality():void
    {
        Trace::begin();
        foreach(['Краткий факт.',str_repeat('Общие слова. ',100)] as $text){
            $trace=Trace::finish(7,[],['kind'=>'draft','draft'=>$text]);
            $this->assertSame('draft_requires_review',$trace['outcome']);$this->assertFalse($trace['quality_approved']);
        }
    }
}
