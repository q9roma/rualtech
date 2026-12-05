<?php
namespace Tests\Feature;
use App\Models\{CatalogConversation,Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Storage};
use Illuminate\Support\Str;
use Tests\TestCase;
class CatalogDraftRevisionTest extends TestCase {
    use RefreshDatabase;
    private Product $p;private CatalogConversation $c;private string $token;
    protected function setUp():void {
        parent::setUp();Storage::fake('local');Http::preventStrayRequests();
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','catalog-research.yandex_key'=>'']);
        $u=User::factory()->create(['is_admin'=>true]);$this->actingAs($u);
        $this->p=Product::create(['name'=>'Монитор A','brand'=>'Samsung','sku'=>'MODEL-A','specifications'=>[['name'=>'Матрица','value'=>'IPS']]]);
        $this->token=(string)Str::uuid();
        $this->c=CatalogConversation::create(['user_id'=>$u->id,'title'=>'Правки','state'=>['selection'=>[$this->p->id],'known_ids'=>[$this->p->id],'turns'=>[]], 'history'=>[],
            'drafts'=>[$this->token=>['product_id'=>$this->p->id,'draft'=>'Исходный текст','generation_facts'=>['identity'=>['sku'=>'MODEL-A'],'verified_context'=>[['url'=>'https://example.org/a','official'=>true,'scope'=>'exact_product','excerpt'=>'Samsung MODEL-A IPS']]],'sources'=>[], 'revision_instructions'=>['Без рекламных обещаний']]]]);
    }
    private function respond(bool $facts=false,?array $forced=null):void {
        Http::fake(['ai.reg.cloud/*'=>function($r)use($facts,$forced){
            if(isset($r['tools'])){
                $c=request()->attributes->get('catalog_current_draft');
                $args=$forced??['product_id'=>$c['product_id'],'draft_token'=>$c['draft_token'],'version'=>$c['version'],'check_facts'=>$facts];
                return Http::response(['choices'=>[['finish_reason'=>'tool_calls','message'=>['tool_calls'=>[['id'=>'revision','type'=>'function','function'=>['name'=>'revise_description','arguments'=>json_encode($args)]]]]]]]);
            }
            return Http::response(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Новая версия '.request()->attributes->get('catalog_user_instruction')]]]]);
        }]);
    }
    private function send(string $text,array $extra=[]){return $this->postJson('/admin/assistant/messages',['conversation_id'=>$this->c->id,'message'=>$text,...$extra]);}
    public function test_sequential_short_edits_preserve_text_instructions_and_evidence_without_search():void {
        $this->respond();$this->send('Переделай описание, более человечно')->assertOk()->assertJsonPath('turns.0.cards.0.kind','draft');
        $this->send('Теперь вдвое короче')->assertOk()->assertJsonPath('turns.1.cards.0.kind','draft');
        $drafts=$this->c->fresh()->drafts;$this->assertCount(3,$drafts);$last=end($drafts);
        $this->assertSame(['Без рекламных обещаний','Переделай описание, более человечно','Теперь вдвое короче'],$last['revision_instructions']);
        $requests=Http::recorded();$input=json_decode($requests[4][0]['messages'][1]['content'],true);
        $this->assertSame('Новая версия Переделай описание, более человечно',$input['revision']['previous_text']);
        $this->assertSame('Теперь вдвое короче',$input['revision']['current_instruction']);
        $this->assertStringContainsString('Это размещение пояснений сохраняется и при переработке черновика', $requests[4][0]['messages'][0]['content']);
        $this->assertStringContainsString('сохраняй ограничения совместимости', $requests[4][0]['messages'][0]['content']);
        $this->assertSame('Samsung MODEL-A IPS',$input['verified_context'][0]['excerpt']);
        $this->assertStringContainsString('Исходный текст',$requests[0][0]['messages'][0]['content']);
        $this->assertNull($this->p->fresh()->description);Http::assertSentCount(6);
    }
    public function test_changed_attachment_cannot_revise_previous_product():void {
        $other=Product::create(['name'=>'Другой товар']);
        $this->respond(false,['product_id'=>$this->p->id,'draft_token'=>$this->token,'version'=>hash('sha256','Исходный текст'),'check_facts'=>false]);
        $r=$this->send('Сделай короче',['selected_product_ids'=>[$other->id]])->assertOk();
        $this->assertCount(1,$this->c->fresh()->drafts);$this->assertNull($other->fresh()->description);
        foreach(Http::recorded() as [$req])$this->assertNotNull($req['tools']);
        $this->assertStringNotContainsString('Исходный текст',Http::recorded()[0][0]['messages'][0]['content']);
    }
    public function test_stale_version_never_generates():void {
        $this->respond(false,['product_id'=>$this->p->id,'draft_token'=>$this->token,'version'=>str_repeat('0',64),'check_facts'=>false]);
        $this->send('Перепиши проще')->assertOk();$this->assertCount(1,$this->c->fresh()->drafts);
        foreach(Http::recorded() as [$req])$this->assertNotNull($req['tools']);
    }
    public function test_new_facts_without_verified_research_still_allow_marked_draft():void {
        $this->respond(true);$this->send('Добавь подтверждённую совместимость с новой консолью')->assertOk()->assertJsonPath('turns.0.cards.1.kind','draft')->assertJsonPath('turns.0.cards.1.assessment.claims.0.status','needs_review');
        $this->assertCount(2,$this->c->fresh()->drafts);Http::assertSentCount(3);
    }
    public function test_trimmed_history_keeps_current_version_and_important_instructions():void {
        $state=$this->c->state;$state['turns']=[];$this->c->update(['state'=>$state]);
        $this->respond();$this->send('Попроще')->assertOk();$input=json_decode(Http::recorded()[1][0]['messages'][1]['content'],true);
        $this->assertSame('Исходный текст',$input['revision']['previous_text']);
        $this->assertContains('Без рекламных обещаний',$input['revision']['instructions']);
    }
    public function test_manual_edit_is_next_revision_input_and_unverified_material_survives():void {
        $drafts=$this->c->drafts;
        unset($drafts[$this->token]['generation_facts']['verified_context']);
        $drafts[$this->token]['generation_facts']['unverified_context']=[['url'=>'https://example.org/candidate','excerpt'=>'Samsung MODEL-A IPS','scope'=>'candidate']];
        $drafts[$this->token]['assessment']=['version'=>1,'state'=>'current','text'=>'Исходный текст','claims'=>[]];
        $drafts[(string)Str::uuid()]=['product_id'=>$this->p->id,'draft'=>'Более поздний черновик'];
        $this->c->update(['drafts'=>$drafts]);
        $this->p->update(['specifications'=>[]]);
        $this->patchJson('/admin/assistant/conversations/'.$this->c->id.'/drafts/'.$this->token,['product_id'=>$this->p->id,'original'=>'Исходный текст','draft'=>"Ручная версия редактора\n\n- Первый пункт\n- Второй пункт"])->assertOk();
        $this->assertSame('stale',$this->c->fresh()->drafts[$this->token]['assessment']['state']);
        $this->respond();$this->send('Сделай короче')->assertOk()->assertJsonPath('turns.0.cards.0.kind','draft');
        $input=json_decode(Http::recorded()[1][0]['messages'][1]['content'],true);
        $this->assertSame("Ручная версия редактора\n\n- Первый пункт\n- Второй пункт",$input['revision']['previous_text']);
        $this->assertSame('Samsung MODEL-A IPS',$input['unverified_context'][0]['excerpt']);
        $this->assertStringContainsString('Сохраняй ручное форматирование',Http::recorded()[1][0]['messages'][0]['content']);
        $this->assertNull($this->p->fresh()->description);
    }
}
