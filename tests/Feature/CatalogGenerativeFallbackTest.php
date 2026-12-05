<?php
namespace Tests\Feature;
use App\Admin\Ai\{CatalogChatTools,CatalogGenerativeFallback,CatalogOfficialReader};
use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,Http,Storage};
use Tests\TestCase;

class CatalogGenerativeFallbackTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {
        parent::setUp();$this->actingAs(User::factory()->create(['is_admin'=>true]));Cache::flush();Storage::fake('local');Http::preventStrayRequests();
        config(['catalog-research.provider'=>'yandex','catalog-research.yandex_key'=>'fake','catalog-research.yandex_folder'=>'test',
            'catalog-research.generative_fallback'=>true,'catalog-research.official_domains'=>['example'=>['example.com']],
            'catalog-research.adaptive'=>false,'catalog-research.manufacturer_check'=>false,'catalog-research.official_html_fallback'=>false,
            'catalog-knowledge.enabled'=>true,'ai.description_provider'=>'reg','ai.reg.api_key'=>'fake']);
    }
    private function product():Product {return Product::create(['name'=>'Адаптер Example AB-100','brand'=>'Example','sku'=>'AB-100']);}
    private function state(Product $p):array {return ['known_ids'=>[$p->id],'research_access_blocks'=>[$p->id=>[
        ['url'=>'https://shop.example/ab-100-usb-bluetooth-adapter','title'=>'Example AB-100','reason'=>'antibot','detected_at'=>now()->toIso8601String()]]]];}
    private function answer():array {return ['message'=>['content'=>"* Интерфейс подключения адаптера: USB 2.0. [1][2]\n* Версия беспроводной связи: Bluetooth 5.3. [1][2]\n* Радиус действия: 100 метров. [1]\n* Встроено активное шумоподавление без искажений. [1]\n* Для другой модели: 999 ватт. [3]"],
        'sources'=>[['url'=>'https://one.example/ab-100','title'=>'Example AB-100','used'=>true],['url'=>'https://two.example/ab-100','title'=>'Example AB-100','used'=>true],['url'=>'https://third.example/ab-200','title'=>'Example AB-200','used'=>true]]];}
    public function test_block_detection_does_not_treat_http_errors_or_contact_form_captcha_as_antibot():void {
        $this->assertTrue(CatalogOfficialReader::antibot(403,'Access Denied'));
        $this->assertTrue(CatalogOfficialReader::antibot(200,'Please verify you are human'));
        foreach([401,403,404,429,500] as $status)$this->assertFalse(CatalogOfficialReader::antibot($status,'Service unavailable'));
        $this->assertFalse(CatalogOfficialReader::antibot(200,'Product description. Contact us. recaptcha'));
    }
    public function test_empty_results_wrong_identity_timeout_quota_and_usable_sources_do_not_trigger_paid_fallback():void {
        $p=$this->product();$client=new CatalogGenerativeFallback;
        $states=[[],['research_results'=>[$p->id=>['status'=>'candidates']]],$this->state($p),$this->state($p),$this->state($p)];
        $states[2]['research_access_blocks'][$p->id][0]['title']='Another AB-200';$states[2]['research_access_blocks'][$p->id][0]['url']='https://shop.example/ab-200';
        $states[3]['research_results'][$p->id]['diagnostics']=[['message'=>'HTTP 429 quota']];
        $states[4]['research_sources']=[['product_id'=>$p->id,'identity_only'=>false,'text'=>'Existing readable material']];
        foreach($states as $state)$this->assertNull($client->recover($p,$state));
        $state=$this->state($p);request()->attributes->set('catalog_ai_deadline',microtime(true)+10);$this->assertNull($client->recover($p,$state));
        Http::assertNothingSent();
    }
    public function test_summary_has_citations_but_is_not_a_read_receipt_and_is_cached():void {
        $p=$this->product();$state=$this->state($p);
        Http::fake(['searchapi.api.cloud.yandex.net/v2/gen/search'=>Http::response([$this->answer()])]);
        $client=new CatalogGenerativeFallback;$summary=$client->recover($p,$state);
        $this->assertCount(2,$summary['claims']);$this->assertCount(2,$summary['sources']);
        $this->assertStringNotContainsString('100 метров',json_encode($summary,JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('999',json_encode($summary));
        $this->assertArrayNotHasKey('research_sources',$state);$this->assertSame('antibot',$state['generative_research'][$p->id]['reason']);
        $this->assertSame(5.08,$state['generative_research'][$p->id]['estimated_cost_rub']);
        request()->attributes->remove('catalog_generative_attempted.'.$p->id);
        $this->assertSame($summary,$client->recover($p,$state));$this->assertSame(0,$state['generative_research'][$p->id]['requests']);Http::assertSentCount(1);
    }
    public function test_provider_error_is_not_retried_or_converted_to_material():void {
        $p=$this->product();$state=$this->state($p);Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response([],403)]);
        $client=new CatalogGenerativeFallback;$this->assertNull($client->recover($p,$state));
        request()->attributes->remove('catalog_generative_attempted.'.$p->id);$this->assertNull($client->recover($p,$state));Http::assertSentCount(1);
    }
    public function test_two_pages_of_one_publisher_and_explicit_local_only_do_not_qualify():void {
        $p=$this->product();$data=$this->answer();$data['sources'][1]['url']='https://sub.one.example/ab-100';
        $client=new CatalogGenerativeFallback;$this->assertNull($client->parse($p,$data));
        request()->attributes->set('catalog_user_instruction','Создай описание без интернета');
        $state=$this->state($p);$this->assertNull($client->recover($p,$state));Http::assertNothingSent();
    }
    public function test_ordinary_description_flow_uses_summary_only_after_blocked_reads():void {
        $p=$this->product();$state=['known_ids'=>[$p->id]];$drafts=[];
        $reader=new class {public array $urls=[];public function read(string $url):?array {
            $this->urls[]=$url;request()->attributes->set('catalog_read_failure.'.hash('sha256',$url),['reason'=>'antibot','http_status'=>403,'detected_at'=>now()->toIso8601String()]);return null;
        }};app()->instance(CatalogOfficialReader::class,$reader);
        Http::fake(['searchapi.api.cloud.yandex.net/v2/web/search'=>Http::response(['rawData'=>base64_encode('<response><doc><url>https://example.com/ab-100</url><title>Example AB-100</title></doc><doc><url>https://shop.example/ab-100</url><title>Example AB-100</title></doc></response>')]),
            'searchapi.api.cloud.yandex.net/v2/gen/search'=>function()use($reader){$this->assertCount(2,$reader->urls);return Http::response($this->answer());},
            'ai.reg.cloud/*'=>function($r){$facts=json_decode($r['messages'][1]['content'],true);if(request()->attributes->get('catalog_reg_purpose')!=='assessment'){$this->assertArrayHasKey('search_summary',$facts,json_encode($facts));$this->assertArrayNotHasKey('verified_context',$facts);}return Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Адаптер для подключения устройств по Bluetooth 5.3 через USB 2.0.']]]]);}]);
        $result=app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('draft',$result['kind']);$this->assertStringContainsString('генеративный поиск',$result['notice']);
        $this->assertEmpty($state['research_sources']);$this->assertCount(1,$drafts);$this->assertNull($p->fresh()->description);
        Http::assertSentCount(4);
        request()->attributes->remove('catalog_description_research_attempted.'.$p->id);
        request()->attributes->remove('catalog_generative_attempted.'.$p->id);
        $again=['known_ids'=>[$p->id]];$next=[];
        $result=app(CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$again,$next);
        $this->assertSame('draft',$result['kind']);$this->assertSame(0,$again['generative_research'][$p->id]['requests']);
        $this->assertCount(1,Http::recorded(fn($r)=>str_ends_with($r->url(),'/v2/gen/search')));
    }
}
