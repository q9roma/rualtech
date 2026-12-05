<?php
namespace Tests\Feature;
use App\Admin\Ai\{CatalogKnowledge,CatalogChatTools,CatalogSpecificationSchema};
use App\Models\{Product,User,CatalogKnowledgeSource,CatalogSpecificationProposal};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,DB};
use Tests\TestCase;
class CatalogSpecificationProposalTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {parent::setUp();$this->actingAs(User::factory()->create(['is_admin'=>true]));config(['catalog-knowledge.enabled'=>true,'catalog-research.official_domains.accord'=>['accordpc.com']]);Http::preventStrayRequests();request()->attributes->set('catalog_user_instruction','Предложи дополнение характеристик');}
    private function product():Product {return Product::create(['name'=>'Корпус Accord A-531','brand'=>'Accord','sku'=>'A-531','category'=>'Корпуса','description'=>'Сгенерированный текст: USB 3.0 — 99 портов.']);}
    private function evidence(Product $p,string $body,string $suffix=''):void {
        $url='https://accordpc.com/a-531'.$suffix;$source=['product_id'=>$p->id,'sku'=>$p->sku,'verified_identifier'=>$p->sku,'url'=>$url,'title'=>'Accord A-531','text'=>"Accord A-531\n".$body,'official'=>true,'scope'=>'exact_product','fetched_at'=>now()->toIso8601String()];
        app(CatalogKnowledge::class)->remember($p,['research_sources'=>[substr(hash('sha256',$url),0,16)=>$source]],['sources'=>[['url'=>$url,'title'=>$source['title'],'read_status'=>'read']]]);
    }
    private function prepare(Product $p):array {$state=['known_ids'=>[$p->id]];$drafts=[];return app(CatalogChatTools::class)->execute('prepare_specifications',['product_id'=>$p->id],$state,$drafts);}
    public function test_rules_change_marks_existing_proposal_stale_without_rewriting_it():void {
        $p=$this->product();$this->evidence($p,'Motion Sync: Yes');$card=$this->prepare($p);
        $original=CatalogSpecificationProposal::findOrFail($card['proposal_id'])->payload;
        config(['catalog-specifications.evidence_version'=>'next-evidence-version']);
        $this->getJson($card['url'])->assertOk()->assertJsonPath('stale',true);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$card['rows'][0]['id'],'action'=>'add']]])->assertConflict();
        $this->assertEmpty($p->fresh()->specifications);$this->assertSame($original,CatalogSpecificationProposal::findOrFail($card['proposal_id'])->payload);
    }
    public function test_russian_localization_preserves_evidence_qualifiers_and_existing_fields():void {
        $p=$this->product();$p->update(['specifications'=>[['name'=>'Motion Sync','value'=>'Yes']]]);
        $body="| Motion Sync | Yes |\n| Smart Tracking | Yes (Low / Med / High) |\n| DPI Sensitivity Matcher | Yes |";$this->evidence($p,$body);
        $before=$p->fresh()->getRawOriginal();$card=$this->prepare($p);$rows=collect($card['rows'])->keyBy('name');
        $this->assertSame('unchanged',$rows['Синхронизация движения (Motion Sync)']['status']);
        $this->assertSame('Да',$rows['Синхронизация движения (Motion Sync)']['value']);
        $this->assertSame('Да (Низкий / Средний / Высокий)',$rows['Интеллектуальное отслеживание (Smart Tracking)']['value']);
        $matcher=$rows['Сопоставление чувствительности (DPI Sensitivity Matcher)'];$this->assertSame('Да',$matcher['value']);
        $this->assertSame('| DPI Sensitivity Matcher | Yes |',$matcher['evidence'][0]['quote']);
        $this->assertSame($before,$p->fresh()->getRawOriginal());
        $this->getJson($card['url'])->assertOk()->assertJsonPath('rows.0.display_status','unchanged');
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$matcher['id'],'action'=>'add']]])->assertOk();
        $this->assertSame(['name'=>'Motion Sync','value'=>'Yes'],$p->fresh()->specifications[0]);
        $this->assertSame(['name'=>$matcher['name'],'value'=>'Да'],$p->fresh()->specifications[1]);Http::assertNothingSent();
    }
    public function test_localization_other_categories_deduplicates_languages_and_preserves_identifiers():void {
        $p=$this->product();$p->update(['category'=>'Мониторы','specifications'=>[['name'=>'Цвет','value'=>'Черный']]]);
        $this->evidence($p,"Color: Black\nЦвет: Чёрный\nBuilt-in speakers: No\nScreen coating: Matte\nModel: Black\nStandard: DisplayPort 1.4\nTechnology: AMD FreeSync Premium\nSensor: Razer Focus Pro 35K Gen-2");
        $card=$this->prepare($p);$rows=collect($card['rows'])->keyBy('name');$this->assertCount(7,$rows);
        $this->assertSame('unchanged',$rows['Цвет']['status']);$this->assertCount(2,$rows['Цвет']['evidence']);
        $this->assertSame('Нет',$rows['Встроенные динамики']['value']);$this->assertSame('Матовый',$rows['Покрытие экрана']['value']);
        $this->assertSame('Black',$rows['Модель']['value']);$this->assertSame('DisplayPort 1.4',$rows['Стандарт']['value']);
        $this->assertSame('AMD FreeSync Premium',$rows['Технология']['value']);$this->assertSame('Razer Focus Pro 35K Gen-2',$rows['Сенсор']['value']);
        Http::assertNothingSent();
    }
    public function test_universal_pairs_unknown_fields_synonyms_and_units_without_category_whitelist():void {
        $p=$this->product();$p->update(['category'=>'Мыши и трекпады','specifications'=>[['name'=>'DPI','value'=>'35000 DPI'],['name'=>'Вес','value'=>'100 г']]]);
        $this->evidence($p,"| Sensitivity (DPI) | 35,000 |\n| Max Speed (IPS) | 750 |\n| Max Acceleration (G) | 70 |\nWeight (kg): 0.1\nНовый параметр: Новое значение\nОрганы управления: 13\nЦена: 1000 руб\nВентилятор: 120 или 80 мм");
        $before=$p->fresh()->getRawOriginal();$card=$this->prepare($p);$rows=collect($card['rows'])->keyBy('name');
        $this->assertCount(6,$rows);$this->assertSame('unchanged',$rows['Чувствительность (DPI)']['status']);$this->assertSame('unchanged',$rows['Масса']['status']);
        $this->assertSame('750 IPS',$rows['Максимальная скорость (IPS)']['value']);$this->assertSame('IPS',$rows['Максимальная скорость (IPS)']['unit']);
        $this->assertSame('13',$rows['Органы управления']['value']);$this->assertFalse($rows->has('Количество кнопок'));
        $this->assertSame($before,$p->fresh()->getRawOriginal());
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$rows['Новый параметр']['id'],'action'=>'add']]])->assertOk();
        $this->assertCount(3,$p->fresh()->specifications);Http::assertNothingSent();
    }
    public function test_unknown_field_conflicts_and_fabricated_payload_cannot_apply():void {
        $p=$this->product();$p->update(['category'=>'Неизвестная','specifications'=>[['name'=>'Color','value'=>'White']]]);
        $this->evidence($p,"Цвет: Black\nНовый параметр: 5 мм");$card=$this->prepare($p);$rows=collect($card['rows'])->keyBy('name');
        $this->assertSame('conflict',$rows['Цвет']['status']);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$rows['Цвет']['id'],'action'=>'replace']]])->assertOk();
        $this->assertCount(1,$p->fresh()->specifications);$this->assertSame('Чёрный',$p->fresh()->specifications[0]['value']);
        request()->attributes->set('catalog_user_instruction','Добавь характеристики');$next=$this->prepare($p);$proposal=CatalogSpecificationProposal::findOrFail($next['proposal_id']);
        $payload=$proposal->payload;$payload['rows'][1]['value']='999 мм';$proposal->update(['payload'=>$payload]);
        $this->postJson($next['url'].'/apply',['version'=>$next['version'],'selections'=>[['id'=>$payload['rows'][1]['id'],'action'=>'add']]])->assertConflict();
        Http::assertNothingSent();
    }
    public function test_other_categories_use_same_extractor_and_description_is_never_parsed():void {
        foreach(['Мониторы','Процессоры','Новая категория'] as $category){
            $p=$this->product();$p->update(['category'=>$category]);$this->evidence($p,"| Refresh rate | 144 Hz |\nМатериал: Сталь\n| Motion Sync | Yes |\n| Asymmetric Cut-off | Yes (Up to 26 Steps) |");
            $card=$this->prepare($p);$this->assertCount(4,$card['rows']);$this->assertNotContains('99',array_column($card['rows'],'value'));
            $conditional=collect($card['rows'])->first(fn($r)=>str_contains($r['value'],'Up to 26 Steps'));
            $this->assertNotNull($conditional);$this->assertSame($conditional['value'],$conditional['condition']);
        }Http::assertNothingSent();
    }
    public function test_reading_old_proposal_reports_current_values_without_rewriting_proposal():void {
        $p=$this->product();$this->evidence($p,'Front USB 3.0: 1');$card=$this->prepare($p);
        $original=CatalogSpecificationProposal::findOrFail($card['proposal_id'])->payload;
        $this->getJson($card['url'])->assertOk()->assertJsonPath('stale',false)->assertJsonPath('rows.0.display_status','add');
        $p->update(['specifications'=>[['name'=>'Front USB 3.0','value'=>'1']]]);
        $before=$p->fresh()->getRawOriginal();
        $this->getJson($card['url'])->assertOk()->assertJsonPath('stale',true)->assertJsonPath('rows.0.status','add')->assertJsonPath('rows.0.display_status','unchanged')->assertJsonPath('rows.0.current_values',['1']);
        $this->assertSame($before,$p->fresh()->getRawOriginal());
        $this->assertSame($original,CatalogSpecificationProposal::findOrFail($card['proposal_id'])->payload);
        $p->update(['specifications'=>[['name'=>'Front USB 3.0','value'=>'4']]]);
        $this->getJson($card['url'])->assertOk()->assertJsonPath('rows.0.display_status','conflict')->assertJsonPath('rows.0.current_values',['4']);
    }
    public function test_case_dimensions_usb_versions_and_board_formats_are_proposed_without_product_write():void {
        $p=$this->product();$this->evidence($p,"Габариты (ШхВхГ): 20 x 40 x 45 см\nПередние USB 2.0: 2\nFront USB 3.0: 1\nMotherboard support: ATX, MicroATX, Mini-ITX\nЗадний вентилятор: 120 или 80 мм");
        $before=$p->fresh()->getRawOriginal();$card=$this->prepare($p);$rows=collect($card['rows'])->keyBy('key');
        $this->assertCount(4,$rows);$this->assertSame('200 × 400 × 450 мм',$rows['case_dimensions']['value']);
        $this->assertSame('2',$rows['front_usb2']['value']);$this->assertSame('1',$rows['front_usb3']['value']);
        $this->assertSame('ATX, Micro-ATX, Mini-ITX',$rows['motherboard_formats']['value']);$this->assertSame('ambiguous_or_invalid_value',$card['rejected'][0]['reason']);
        $this->assertSame($before,$p->fresh()->getRawOriginal());Http::assertNothingSent();
        $this->getJson($card['url'])->assertOk()->assertJsonCount(4,'rows');
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$rows['front_usb2']['id'],'action'=>'add']]])->assertOk()->assertJsonPath('applied_count',1);
        $this->assertSame([['name'=>'USB 2.0 на панели корпуса','value'=>'2']],$p->fresh()->specifications);
        $this->assertDatabaseHas('catalog_product_events',['product_id'=>$p->id,'kind'=>'specifications_proposal_applied']);
    }
    public function test_conflict_requires_explicit_replace_and_source_conflicts_are_blocked():void {
        $p=$this->product();$p->update(['specifications'=>[['name'=>'Front USB 3.0','value'=>'2']]]);$this->evidence($p,'Front USB 3.0: 1');$card=$this->prepare($p);$row=$card['rows'][0];$this->assertSame('conflict',$row['status']);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$row['id'],'action'=>'add']]])->assertUnprocessable();
        $this->assertSame('2',$p->fresh()->specifications[0]['value']);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$row['id'],'action'=>'replace']]])->assertOk();
        $this->assertSame('1',$p->fresh()->specifications[0]['value']);
        $this->evidence($p,'Front USB 3.0: 4','/second');request()->attributes->set('catalog_user_instruction','Добавь характеристики');$next=$this->prepare($p);$this->assertSame('source_conflict',$next['rows'][0]['status']);
        $this->postJson($next['url'].'/apply',['version'=>$next['version'],'selections'=>[['id'=>$next['rows'][0]['id'],'action'=>'replace']]])->assertUnprocessable();
    }
    public function test_stale_product_or_source_and_other_users_cannot_apply():void {
        $p=$this->product();$this->evidence($p,'Front USB 3.0: 1');$card=$this->prepare($p);$payload=['version'=>$card['version'],'selections'=>[['id'=>$card['rows'][0]['id'],'action'=>'add']]];
        $owner=auth()->user();$this->actingAs(User::factory()->create(['is_admin'=>true]));$this->getJson($card['url'])->assertNotFound();$this->postJson($card['url'].'/apply',$payload)->assertNotFound();
        $this->actingAs(User::factory()->create(['is_admin'=>false]));$this->postJson($card['url'].'/apply',$payload)->assertForbidden();$this->actingAs($owner);
        $p->update(['sku'=>'A-532']);$this->postJson($card['url'].'/apply',$payload)->assertConflict();$p->update(['sku'=>'A-531']);
        CatalogKnowledgeSource::query()->update(['expires_at'=>now()->subMinute()]);$this->postJson($card['url'].'/apply',$payload)->assertConflict();$this->assertEmpty($p->fresh()->specifications);
    }
    public function test_wrong_dimension_order_units_optional_values_and_description_are_not_evidence():void {
        $p=$this->product();$this->evidence($p,"Габариты (ДхШхВ): 400x200x450 мм\nПередние USB 2.0: до 2\nFront USB 3.0: 1 или 2\nШирина: 20\nВентиляторы: optional 120 мм");
        $card=$this->prepare($p);$this->assertCount(2,$card['rows']);$this->assertSame('Габариты (ДхШхВ)',$card['rows'][0]['name']);$this->assertSame('400x200x450 мм',$card['rows'][0]['value']);$this->assertCount(3,$card['rejected']);
        $this->assertSame('optional 120 мм',$card['rows'][1]['value']);$this->assertSame('optional 120 мм',$card['rows'][1]['condition']);
        $p->update(['category'=>'Неизвестная категория']);$unsupported=$this->prepare($p);$this->assertSame('specification_proposal',$unsupported['kind']);$this->assertCount(2,$unsupported['rows']);Http::assertNothingSent();
    }
    public function test_explicit_intent_required_and_replay_is_rejected():void {
        $p=$this->product();$this->evidence($p,'Front USB 3.0: 1');$card=$this->prepare($p);$payload=['version'=>$card['version'],'selections'=>[['id'=>$card['rows'][0]['id'],'action'=>'add']]];
        $this->postJson($card['url'].'/apply',$payload)->assertOk();$this->postJson($card['url'].'/apply',$payload)->assertConflict();
        request()->attributes->set('catalog_user_instruction','Привет');$this->expectException(\InvalidArgumentException::class);$this->prepare($p);
    }
    public function test_button_is_bound_to_unsaved_draft_and_persists_chat_card():void {
        $p=$this->product();$body="Размеры корпуса\n\n347 (Д) x 207 (Ш) x 412 (В) мм\nМатеринские платы\nATX / MATX / ITX\nПорты I/O\nUSB 3.0 x 1, USB 2.0 x 2, HD Audio\nПоддержка вентиляторов – зад\n1 x 120 мм или\n1 x 80 мм (в комплекте)";$this->evidence($p,$body);
        $sources=app(CatalogKnowledge::class)->sources($p);$source=reset($sources);$token=(string)\Illuminate\Support\Str::uuid();
        $draft=['product_id'=>$p->id,'draft'=>'Unsaved description','generation_facts'=>['name'=>$p->name,'brand'=>$p->brand,'identity'=>['sku'=>$p->sku],
            'verified_context'=>[['url'=>$source['url'],'excerpt'=>$source['text'],'scope'=>'exact_product','official'=>true]]]];
        $other=Product::create(['name'=>'Unrelated']);
        $c=\App\Models\CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Fixture','state'=>['selection'=>[$other->id],'research_sources'=>$sources],'history'=>[],'drafts'=>[$token=>$draft]]);
        $endpoint='/admin/assistant/conversations/'.$c->id.'/drafts/'.$token.'/specifications';
        $card=$this->postJson($endpoint,[])->assertOk()->json('card');$rows=collect($card['rows'])->keyBy('key');
        $this->assertSame($p->id,$card['product']['id']);$this->assertSame('207 × 412 × 347 мм',$rows['case_dimensions']['value']);
        $this->assertSame('ATX, ITX, Micro-ATX',$rows['motherboard_formats']['value']);$this->assertCount(4,$rows);
        $this->assertSame('specification_proposal',$c->fresh()->history[0]['cards'][0]['kind']);$this->assertNotSame($draft['draft'],$p->fresh()->description);
        $this->postJson($card['url'].'/apply',['version'=>$card['version'],'selections'=>[['id'=>$rows['case_dimensions']['id'],'action'=>'add'],['id'=>$rows['front_usb3']['id'],'action'=>'add']]])->assertOk()->assertJsonPath('applied_count',2);
        $this->assertCount(2,$p->fresh()->specifications);$this->assertEmpty($other->fresh()->specifications);Http::assertNothingSent();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));$this->postJson($endpoint,[])->assertNotFound();
    }
    public function test_changes_after_preview_and_unselected_rows_never_overwrite_card():void {
        $p=$this->product();$this->evidence($p,"Front USB 3.0: 1\nFront USB 2.0: 2");$card=$this->prepare($p);$payload=['version'=>$card['version'],'selections'=>[['id'=>$card['rows'][0]['id'],'action'=>'add']]];
        $p->update(['specifications'=>[['name'=>'Другой параметр','value'=>'Ручное значение']]]);$this->postJson($card['url'].'/apply',$payload)->assertConflict();
        $p->update(['specifications'=>[]]);$this->evidence($p,'Front USB 3.0: 5','/new');$this->postJson($card['url'].'/apply',$payload)->assertConflict();$this->assertSame([],$p->fresh()->specifications);
    }
    public function test_async_specifications_enqueue_once_and_restore_read_only_activity():void {
        \Illuminate\Support\Facades\Queue::fake();$this->withoutVite();
        $p=$this->product();$this->evidence($p,'Front USB 3.0: 1');$token=(string)\Illuminate\Support\Str::uuid();
        $draft=['product_id'=>$p->id,'draft'=>'Unsaved description','generation_facts'=>['name'=>$p->name,'brand'=>$p->brand,'identity'=>['sku'=>$p->sku]]];
        $c=\App\Models\CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Async','state'=>[],'history'=>[],'drafts'=>[$token=>$draft]]);
        $url='/admin/assistant/conversations/'.$c->id.'/drafts/'.$token.'/specifications';
        $this->postJson($url,['async'=>true])->assertStatus(202)->assertJsonPath('accepted',true);
        $this->postJson($url,['async'=>true])->assertStatus(202);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\PrepareCatalogSpecifications::class,1);
        $this->getJson('/admin/assistant?read_only=1&conversation_id='.$c->id)->assertOk()->assertJsonPath('conversations.0.activity.status','running');
        $user=auth()->user();(new \App\Jobs\PrepareCatalogSpecifications($user->id,$c->id,$token))->handle();$this->actingAs($user);
        $this->assertSame('completed',\App\Admin\Ai\CatalogConversationActivity::state($c->id)['status']);
        $this->assertCount(1,$c->fresh()->history);$this->assertContains($c->fresh()->history[0]['cards'][0]['kind'],['specification_proposal','insufficient_data']);Http::assertNothingSent();
        $this->assertEmpty($p->fresh()->specifications);
    }

}
