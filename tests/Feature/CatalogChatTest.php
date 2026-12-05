<?php

namespace Tests\Feature;

use App\Models\{Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use Tests\Support\CatalogYandexFixtures as Yandex;

class CatalogChatTest extends TestCase
{
    use RefreshDatabase;
    private const URL='/admin/assistant/messages';
    protected function setUp():void
    {
        parent::setUp();Yandex::configure();config(['catalog-research.manufacturer_check'=>false]);Http::preventStrayRequests();$this->withoutVite();
        config(['inertia.ssr.enabled'=>false,'ai.description_provider'=>'reg','ai.reg.api_key'=>'test-not-real','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions','ai.reg.model'=>'deepseek-v4.1-flash']);
    }
    private function staff():User {$user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);return $user;}
    private function answer(string $text='Готово'):array {return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>$text]]]];}
    private function toolReply(string $name,array $args):array {return ['choices'=>[['finish_reason'=>'tool_calls','message'=>['content'=>null,'tool_calls'=>[['id'=>'call_1','type'=>'function','function'=>['name'=>$name,'arguments'=>json_encode($args)]]]]]]];}

    public function test_find_then_describe_second_uses_session_ids_and_hands_off_unsaved_draft():void
    {
        $this->staff();
        $first=Product::create(['name'=>'Кабель A','description'=>null,'specifications'=>[['name'=>'Длина','value'=>'1 м']]]);
        $second=Product::create(['name'=>'Кабель B','description'=>'','brand'=>'Example','specifications'=>[['name'=>'Длина','value'=>'2 м']]]);
        Product::create(['name'=>'Готовый товар','description'=>'Уже заполнено']);
        $before=$second->refresh()->getAttributes();
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()
            ->push($this->toolReply('search_products',['without_description'=>true,'limit'=>5]))->push($this->answer('Найдены два товара.'))
            ->push($this->toolReply('prepare_description',['product_id'=>$second->id]))->push($this->answer('Кабель B Example длиной 2 м.'))->push($this->answer('Черновик готов.'))]);
        $this->postJson(self::URL,['message'=>'Найди товары без описаний'])->assertOk()->assertJsonCount(2,'turns.0.cards.0.products')->assertJsonPath('turns.0.cards.0.products.1.id',$second->id);
        $response=$this->postJson(self::URL,['message'=>'Подготовь описание для второго'])->assertOk()->assertJsonCount(2,'turns')->assertJsonPath('turns.1.cards.0.kind','draft')->assertJsonPath('turns.1.cards.0.product.id',$second->id);
        $this->assertNotEmpty($response->json('turns.1.answered_at'));
        $draft=$response->json('turns.1.cards.0');
        $this->assertSame($before,$second->fresh()->getAttributes());
        $this->get($draft['url'])->assertOk()->assertInertia(fn(Assert $page)=>$page->where('descriptionAssistantDraft.draft','Кабель B Example длиной 2 м.')->where('record.description',''));
        Http::assertSentCount(5); // Generation is followed by an independent claim assessment.
        $requests=Http::recorded();$context=json_encode($requests[2][0]->data()['messages'],JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Последний список ID в порядке показа: ['.$first->id.','.$second->id.']',$context);
        $this->assertStringContainsString('Найди товары без описаний',$context);
        $this->assertSame($before,$second->fresh()->getAttributes());
    }

    public function test_new_dialog_text_request_cannot_skip_research_before_generation():void {
        $this->staff();config(['catalog-research.yandex_key'=>'fake','catalog-research.adaptive'=>false,'catalog-research.official_domains.samsung'=>['samsung.com']]);
        $p=Product::create(['name'=>'Samsung TEST-100 monitor','brand'=>'Samsung','sku'=>'TEST-100','specifications'=>[]]);
        Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('search_products',['query'=>'TEST-100']))->push($this->answer('Монитор Samsung с IPS.')),
            'search'=>Http::response(['results'=>[['url'=>'https://www.samsung.com/TEST-100','title'=>'Samsung TEST-100 monitor']]]),
            'pages'=>Http::response(['results'=>[['url'=>'https://www.samsung.com/TEST-100','raw_content'=>'Samsung TEST-100 monitor with IPS panel and confirmed descriptive material.']]])]);
        $this->postJson(self::URL,['message'=>'Напиши описание Samsung TEST-100 monitor'])->assertOk()->assertJsonCount(2,'turns.0.cards')->assertJsonPath('turns.0.cards.0.kind','sources')->assertJsonPath('turns.0.cards.1.kind','draft');
        Http::assertSentCount(3);$this->assertNull($p->fresh()->description);
        Http::assertSent(fn($req)=>!isset($req['tools'])&&str_contains(json_encode($req['messages']??[]),'confirmed descriptive material'));
    }
    public function test_auth_validation_and_no_provider_without_configuration():void
    {
        $this->postJson(self::URL,['message'=>'Найди товары'])->assertRedirect('/admin/login');
        $this->get('/admin/assistant')->assertRedirect('/admin/login');
        $this->actingAs(User::factory()->create(['is_admin'=>false]))->postJson(self::URL,['message'=>'Найди товары'])->assertForbidden();
        $this->staff();$this->postJson(self::URL,['message'=>str_repeat('a',1001)])->assertUnprocessable();
        config(['ai.reg.api_key'=>'']);$this->postJson(self::URL,['message'=>'Найди товары'])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_history_and_drafts_are_isolated_between_users_and_clearable():void
    {
        $first=$this->staff();Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Yandex::fake(['ai.reg.cloud/*'=>Http::response($this->answer('Первый диалог'))]);
        $this->postJson(self::URL,['message'=>'Помоги с товарами'])->assertOk()->assertJsonCount(1,'turns');
        $this->staff();$this->get('/admin/assistant')->assertInertia(fn(Assert $page)=>$page->has('turns',0));
        $this->postJson(self::URL,['message'=>'Другой запрос'])->assertOk()->assertJsonCount(1,'turns');
        $this->actingAs($first)->get('/admin/assistant')->assertInertia(fn(Assert $page)=>$page->where('turns.0.user','Помоги с товарами'));
        $this->deleteJson('/admin/assistant/history')->assertOk()->assertJsonCount(0,'turns');
        $this->get('/admin/assistant')->assertInertia(fn(Assert $page)=>$page->has('turns',0));
    }

    public function test_unlisted_products_unknown_tools_and_invalid_args_never_mutate():void
    {
        $this->staff();$product=Product::create(['name'=>'Закрытый выбор','description'=>'Original']);
        foreach([['prepare_description',['product_id'=>$product->id]],['delete_product',['product_id'=>$product->id]],['search_products',['limit'=>1000]],['search_products',['sql'=>'DELETE FROM products']]] as [$tool,$args]) {
            Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply($tool,$args))->push($this->answer('Уточните запрос.'))]);
            $response=$this->postJson(self::URL,['message'=>'Подготовь описание товара'])->assertOk();
            if($tool==='search_products'){
                $card=collect($response->json('turns'))->last()['cards'][0];
                $this->assertSame('unsupported',$card['status']);$this->assertFalse($card['executed']);
                Http::assertSentCount(1);
            }else Http::assertSentCount(2);
            $this->assertSame('Original',$product->fresh()->description);
        }
        $this->assertSame('Original',$product->fresh()->description);
    }

    public function test_description_requires_explicit_request_even_for_known_product():void
    {
        $user=$this->staff();$p=Product::create(['name'=>'Кабель','specifications'=>[['name'=>'Длина','value'=>'1 м']]]);
        $this->withSession(['catalog_chat.'.$user->id=>['known_ids'=>[$p->id],'selection'=>[$p->id],'turns'=>[]]]);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('prepare_description',['product_id'=>$p->id]))->push($this->answer('Уточните действие.'))]);
        $this->postJson(self::URL,['message'=>'Найди товары без описаний'])->assertOk()->assertJsonCount(0,'turns.0.cards');Http::assertSentCount(2);
        $this->assertNull($p->fresh()->description);
    }

    public function test_round_limit_and_failed_summary_keep_successful_tool_result():void
    {
        $this->staff();Product::create(['name'=>'Keyboard']);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('search_products',[]))->push(['error'=>'private'],500)]);
        $this->postJson(self::URL,['message'=>'Найди товары'])->assertOk()->assertJsonCount(1,'turns.0.cards.0.products');Http::assertSentCount(2);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('search_products',[]))->push($this->toolReply('search_products',[]))]);
        $this->postJson(self::URL,['message'=>'Найди товары ещё раз'])->assertOk();Http::assertSentCount(2);
    }

    public function test_selection_and_yes_continue_user_requested_description_with_exact_product_id():void
    {
        $user=$this->staff();
        $p=Product::create(['name'=>'Клавиатура','specifications'=>[['name'=>'Цвет','value'=>'Чёрный']]]);
        $other=Product::create(['name'=>'Другая клавиатура']);
        $old=['user'=>'Хорошо. Напиши описание одному товару','answer'=>'Выберите товар','cards'=>[],'messages'=>[['role'=>'user','content'=>'Хорошо. Напиши описание одному товару'],['role'=>'assistant','content'=>'Выберите товар']]];
        $this->withSession(['catalog_chat.'.$user->id=>['known_ids'=>[$p->id,$other->id],'selection'=>[$p->id,$other->id],'turns'=>[$old]]]);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
        Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('read_product',['product_id'=>$p->id]))->push($this->answer('Подготовить описание?'))
            ->push($this->toolReply('prepare_description',['product_id'=>$p->id]))->push($this->answer('Клавиатура чёрного цвета.'))->push($this->answer('Черновик готов.'))]);
        $this->postJson(self::URL,['message'=>'Номер 1. ID '.$p->id])->assertOk();
        $this->postJson(self::URL,['message'=>'Да'])->assertOk()->assertJsonPath('turns.2.cards.0.kind','draft')->assertJsonPath('turns.2.cards.0.product.id',$p->id);
        $this->assertNull($p->fresh()->description);Http::assertSentCount(5);
    }

    public function test_confirmation_cannot_change_selected_product_or_invent_intent():void
    {
        $user=$this->staff();$p=Product::create(['name'=>'A']);$other=Product::create(['name'=>'B']);
        foreach([null,['product_id'=>$p->id]] as $intent) {
            $this->withSession(['catalog_chat.'.$user->id=>['pending_description'=>$intent,'known_ids'=>[$p->id,$other->id],'turns'=>[]]]);
            Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
            Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('prepare_description',['product_id'=>$other->id]))->push($this->answer('Уточните запрос.'))]);
            $this->postJson(self::URL,['message'=>'Да'])->assertOk()->assertJsonCount(0,'turns.0.cards');Http::assertSentCount(2);
        }
    }

    public function test_empty_specs_do_not_masquerade_as_a_ready_description():void
    {
        $user=$this->staff();config(['catalog-research.yandex_key'=>'']);$p=Product::create(['name'=>'Razer BlackWidow V4 75%','brand'=>'Razer','sku'=>'RZ03-05000100-R3M1','specifications'=>[]]);
        $this->withSession(['catalog_chat.'.$user->id=>['pending_description'=>['product_id'=>$p->id],'known_ids'=>[$p->id],'turns'=>[]]]);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
        Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('prepare_description',['product_id'=>$p->id]))->push($this->answer('Razer BlackWidow V4 75%, артикул RZ03-05000100-R3M1.'))->push($this->answer('Короткий черновик готов.'))]);
        $this->postJson(self::URL,['message'=>'Да'])->assertOk()->assertJsonPath('turns.0.cards.1.kind','insufficient_data')->assertJsonPath('turns.0.cards.1.product.id',$p->id);
        $this->assertNull($p->fresh()->description);Http::assertSentCount(1);
        $this->assertCount(0, \App\Models\CatalogConversation::first()->drafts);
    }

    public function test_research_sources_feed_a_draft_with_citations_without_writing_product():void
    {
        $user=$this->staff();$p=Product::create(['name'=>'Razer Keyboard','brand'=>'Razer','sku'=>'RZ03-05000100-R3M1','specifications'=>[]]);
        $this->withSession(['catalog_chat.'.$user->id=>['known_ids'=>[$p->id],'selection'=>[$p->id],'turns'=>[]]]);
        config(['catalog-research.yandex_key'=>'fake','catalog-research.official_domains'=>['razer'=>['razer.com']]]);
        $url='https://www.razer.com/test';$quote='Razer RZ03-05000100-R3M1 Color: Black.';$sourceId=substr(hash('sha256',$url),0,16);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
        Yandex::fake(['search'=>Http::response(['results'=>[['url'=>$url,'title'=>'Official keyboard']]]),
            'pages'=>Http::response(['results'=>[['url'=>$url,'raw_content'=>$quote]]]),
            'ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('search_product_sources',['product_id'=>$p->id]))
                ->push($this->answer('Клавиатура Razer чёрного цвета.'))]);
        $response=$this->postJson(self::URL,['message'=>'Найди источники и напиши описание товара'])->assertOk()
            ->assertJsonPath('turns.0.cards.0.kind','sources')->assertJsonPath('turns.0.cards.1.kind','draft')->assertJsonPath('turns.0.cards.1.sources.0.url',$url);
        $this->get($response->json('turns.0.cards.1.url'))->assertOk()->assertInertia(fn(Assert $page)=>$page->where('descriptionAssistantDraft.draft','Клавиатура Razer чёрного цвета.'));
        $this->assertNull($p->fresh()->description);$this->assertSame([],$p->fresh()->specifications);Http::assertSentCount(3);
    }

    public function test_three_actions_and_duplicate_read_complete_one_draft_without_repeating_paid_work():void
    {
        $user=$this->staff();$p=Product::create(['name'=>'Клавиатура','brand'=>'Example','specifications'=>[['name'=>'Тип','value'=>'Проводная']]]);
        config(['catalog-research.yandex_key'=>'']);
        $this->withSession(['catalog_chat.'.$user->id=>['known_ids'=>[$p->id],'selection'=>[$p->id],'turns'=>[]]]);
        $batch=$this->toolReply('read_product',['product_id'=>$p->id]);
        $batch['choices'][0]['message']['tool_calls'][]=['id'=>'call_2','type'=>'function','function'=>['name'=>'search_product_sources','arguments'=>json_encode(['product_id'=>$p->id])]];
        $next=$this->toolReply('read_product',['product_id'=>$p->id]);
        $next['choices'][0]['message']['tool_calls'][]=['id'=>'call_3','type'=>'function','function'=>['name'=>'prepare_description','arguments'=>json_encode(['product_id'=>$p->id])]];
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
        Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($batch)->push($next)->push($this->answer('Клавиатура Example.'))]);
        $this->postJson(self::URL,['message'=>'Подготовь описание для первого товара'])->assertOk()->assertJsonCount(2,'turns.0.cards')->assertJsonPath('turns.0.cards.1.kind','draft');
        Http::assertSentCount(3);$this->assertNull($p->fresh()->description);
    }

    public function test_repeated_search_stops_with_existing_results_without_another_planning_call():void
    {
        $this->staff();Product::create(['name'=>'Клавиатура']);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
        Yandex::fake(['ai.reg.cloud/*'=>Http::sequence()->push($this->toolReply('search_products',['limit'=>1]))->push($this->toolReply('search_products',['limit'=>1]))]);
        $this->postJson(self::URL,['message'=>'Найди клавиатуру'])->assertOk()->assertJsonCount(1,'turns.0.cards');
        Http::assertSentCount(2);
    }

    public function test_history_is_bounded_and_provider_prompt_uses_safe_writing_rules():void
    {
        $user=$this->staff();$turn=['user'=>'Old','answer'=>'Old','cards'=>[],'messages'=>[['role'=>'user','content'=>'Old'],['role'=>'assistant','content'=>'Old']]];
        $this->withSession(['catalog_chat.'.$user->id=>['turns'=>array_fill(0,6,$turn)]]);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Yandex::fake(['ai.reg.cloud/*'=>Http::response($this->answer('Новый ответ'))]);
        $this->postJson(self::URL,['message'=>'Новый вопрос'])->assertOk()->assertJsonCount(7,'turns');
        Http::assertSent(fn($request)=>$request['thinking']===['type'=>'disabled']);
        $this->assertCount(6,\App\Models\CatalogConversation::firstOrFail()->state['turns']);
    }

    public function test_empty_facts_after_research_produce_limited_draft():void {
        $this->staff();$p=Product::create(['name'=>'Huntsman','brand'=>'Razer','sku'=>'RZ03-04980100-R3M1','specifications'=>[]]);
        $before=$p->refresh()->getAttributes();$drafts=[];$state=['known_ids'=>[$p->id],'research_attempts'=>[$p->id=>['status'=>'candidates']],'research_sources'=>[]];
        request()->attributes->set('catalog_user_instruction','Кратко только из названия');
        Yandex::fake(['ai.reg.cloud/*'=>Http::response($this->answer('Razer Huntsman.'))]);
        $result=app(\App\Admin\Ai\CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('draft',$result['kind']);$this->assertCount(1,$drafts);
        $this->assertSame('Huntsman.',$result['draft']);$this->assertStringContainsString('только из названия',$result['notice']);
        Http::assertNothingSent();$this->assertSame($before,$p->fresh()->getAttributes());
    }

    public function test_verified_narrative_context_reaches_generator_and_unsaved_draft():void {
        $this->staff();$p=Product::create(['name'=>'Keyboard','brand'=>'Razer','sku'=>'RZ03-04980100-R3M1','specifications'=>[]]);$before=$p->refresh()->getAttributes();$drafts=[];
        config(['catalog-research.official_domains.razer'=>['razer.com']]);
        $state=['known_ids'=>[$p->id],'research_attempts'=>[$p->id=>['status'=>'matched']],'research_sources'=>['source'=>['product_id'=>$p->id,'sku'=>$p->sku,'verified_identifier'=>$p->sku,'fetched_at'=>now()->toIso8601String(),'official'=>true,'scope'=>'exact_product','url'=>'https://www.razer.com/test','title'=>'Keyboard','text'=>$p->sku."\nCompact form gives more room for mouse movement."]]];
        Yandex::fake(['ai.reg.cloud/*'=>Http::response($this->answer('Compact keyboard for gaming.'))]);
        $result=app(\App\Admin\Ai\CatalogChatTools::class)->execute('prepare_description',['product_id'=>$p->id],$state,$drafts);
        $this->assertSame('draft',$result['kind']);$this->assertCount(1,$result['sources']);$this->assertCount(1,array_values($drafts)[0]['generation_facts']['verified_context']);
        Http::assertSent(function($r){$input=json_decode($r['messages'][1]['content'],true);return count($input['verified_context']??[])===1 && str_contains($input['verified_context'][0]['excerpt'],'mouse movement');});
        Http::assertSentCount(2);$this->assertSame($before,$p->fresh()->getAttributes());
    }

    public function test_attached_description_uses_one_generation_without_planning():void {
        $this->staff();$p=Product::create(['name'=>'Card','brand'=>'Kingston','sku'=>'SDCS3/64GB','specifications'=>[]]);$before=$p->refresh()->getAttributes();$drafts=[];$state=['known_ids'=>[$p->id],'turns'=>[],'research_sources'=>['source'=>['product_id'=>$p->id,'scope'=>'exact_product','official'=>true,'url'=>'https://www.kingston.com/test','title'=>'Card','text'=>'For everyday storage. 64GB: 100MB/s read.']]];
        config(['catalog-research.official_domains.kingston'=>['kingston.com']]);
        $state['research_sources']['source']+=['sku'=>$p->sku,'verified_identifier'=>$p->sku,'fetched_at'=>now()->toIso8601String()];
        $state['research_sources']['source']['text']=$p->sku."\n".$state['research_sources']['source']['text'];
        $card=app(\App\Admin\Ai\CatalogChatTools::class)->execute('read_product',['product_id'=>$p->id],$state,$drafts);
        Yandex::fake(['ai.reg.cloud/*'=>Http::response($this->answer('Карта памяти для повседневного хранения файлов.'))]);
        $result=app(\App\Admin\Ai\CatalogChat::class)->reply('Напиши описание по подтверждённым источникам. Не ищи заново.',$state,$drafts,[$card]);
        $this->assertSame('draft',$result['turns'][0]['cards'][0]['kind']);Http::assertSentCount(2);Http::assertNotSent(fn($r)=>isset($r['tools']));Http::assertSent(fn($r)=>!isset($r['tools'])&&$r['max_tokens']===16384);$this->assertSame($before,$p->fresh()->getAttributes());
    }
}
