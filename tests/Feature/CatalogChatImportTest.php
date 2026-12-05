<?php
namespace Tests\Feature;

use App\Admin\Ai\CatalogFileImport;
use App\Admin\CatalogDraftImport;
use App\Models\{CatalogConversation,Product,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage};
use Tests\TestCase;

class CatalogChatImportTest extends TestCase
{
    use RefreshDatabase;
    protected string $conversation;
    protected function setUp():void {
        parent::setUp();Storage::fake('local');$this->withoutVite();$this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        \App\Support\CatalogTaxonomy::seed();
        $c=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Import','state'=>[],'history'=>[],'drafts'=>[]]);$this->conversation=$c->id;
    }
    protected function row(string $sku='WIN',string $brand='Microsoft',string $section='Программное обеспечение',string $subcategory='Операционные системы',int $number=2):array {
        return ['row'=>$number,'brand'=>$brand,'sku'=>$sku,'name'=>'Product '.$sku,'source_category'=>$section,'status'=>'include','rule'=>'fixture',
            'section'=>$section,'subcategory'=>$subcategory,'errors'=>[],'stock'=>['5','4','0'],'price'=>'100.00','currency'=>'RUB'];
    }
    protected function upload(array $rows):array {
        $this->partialMock(CatalogFileImport::class,function($mock)use($rows){$mock->shouldReceive('parse')->once()->andReturnUsing(function($dir)use($rows){
            $json=json_encode($rows);Storage::disk('local')->put($dir.'/staged-products.json',$json);
            return ['directory'=>$dir,'file_hash'=>hash_file('sha256',Storage::disk('local')->path($dir.'/source.xlsx')),'staged_hash'=>hash('sha256',$json),
                'profile'=>'altech-price','version'=>'test','categories'=>collect($rows)->groupBy('section')->map(fn($r,$name)=>['name'=>$name,'count'=>$r->count()])->values()->all(),
                'brands'=>collect($rows)->pluck('brand')->unique()->values()->all(),'selected'=>[],'selected_brands'=>[],'total'=>count($rows)];
        });});
        return $this->postJson($this->url(),['file'=>UploadedFile::fake()->createWithContent('price.xlsx',json_encode($rows)),'price_date'=>now('Europe/Moscow')->toDateString()])->assertOk()->json();
    }
    public function test_category_products_are_file_scoped_read_only_and_owned():void {
        $upload=$this->upload([$this->row(),$this->row('POWER','Brand','Электропитание','ИБП',3)]);
        $url=$this->url('/'.$upload['id'].'/products');
        $this->getJson($url.'?'.http_build_query(['category'=>'Электропитание']))->assertOk()->assertJsonPath('total',1)->assertJsonPath('products.0.sku','POWER');
        $this->getJson($this->url())->assertOk()->assertJsonPath('imports.0.selected',[])->assertJsonPath('imports.0.status','uploaded');
        $this->assertDatabaseCount('products',0);
        $this->getJson($url.'?category=Unknown')->assertUnprocessable();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->getJson($url.'?'.http_build_query(['category'=>'Электропитание']))->assertNotFound();
    }
    public function test_category_groups_use_catalog_identity_without_creating_categories():void {
        $before=\App\Models\ProductCategory::count();
        $upload=$this->upload([$this->row(),$this->row('NEW','Brand','Новый раздел поставщика','Новая группа',3)]);
        $this->assertSame('existing',$upload['categories'][0]['catalog_status']);
        $this->assertNotNull($upload['categories'][0]['catalog_category_id']);
        $this->assertSame('new',$upload['categories'][1]['catalog_status']);
        $this->assertNull($upload['categories'][1]['catalog_category_id']);
        $this->assertSame($before,\App\Models\ProductCategory::count());
    }
    public function test_initial_conversation_response_contains_its_files_with_history():void {
        $upload=$this->upload([$this->row()]);
        $this->getJson('/admin/assistant?'.http_build_query(['conversation_id'=>$this->conversation]))->assertOk()
            ->assertJsonPath('conversationId',$this->conversation)->assertJsonPath('turns',[])->assertJsonPath('imports.0.id',$upload['id']);
    }
    public function test_category_products_are_paginated_without_overlapping_rows():void {
        $rows=array_map(fn($number)=>$this->row('SKU-'.$number,'Brand','Программное обеспечение','Операционные системы',$number),range(1,51));
        $upload=$this->upload($rows);$url=$this->url('/'.$upload['id'].'/products');
        $first=$this->getJson($url.'?'.http_build_query(['category'=>'Программное обеспечение','page'=>1]))->assertOk()->assertJsonCount(50,'products')->assertJsonPath('pages',2)->json('products');
        $last=$this->getJson($url.'?'.http_build_query(['category'=>'Программное обеспечение','page'=>2]))->assertOk()->assertJsonCount(1,'products')->assertJsonPath('products.0.sku','SKU-51')->json('products');
        $this->assertSame([],array_intersect(array_column($first,'row'),array_column($last,'row')));
    }
    protected function url(string $suffix=''):string {return '/admin/assistant/conversations/'.$this->conversation.'/imports'.$suffix;}
    public function test_reservation_names_default_conversation_and_preserves_manual_name_on_retry():void {
        CatalogConversation::whereKey($this->conversation)->update(['title'=>'Новый диалог']);
        $id=(string)\Illuminate\Support\Str::uuid();
        $request=['import_id'=>$id,'name'=>'C:\\fakepath\\Прайс  ноябрь.xlsx'];
        $this->postJson($this->url('/reserve'),$request)->assertCreated()->assertJsonPath('conversation_title','Прайс ноябрь.xlsx');
        $this->getJson('/admin/assistant?conversation_id='.$this->conversation)->assertOk()->assertJsonPath('conversations.0.title','Прайс ноябрь.xlsx');
        // First chat-message naming must not overwrite the attachment title either.
        CatalogConversation::findOrFail($this->conversation)->nameIfUntitled('Только Microsoft');
        $this->assertDatabaseHas('catalog_conversations',['id'=>$this->conversation,'title'=>'Прайс ноябрь.xlsx']);
        CatalogConversation::whereKey($this->conversation)->update(['title'=>'Мой рабочий прайс']);
        $this->postJson($this->url('/reserve'),$request)->assertOk()->assertJsonPath('conversation_title','Мой рабочий прайс');
        $this->postJson($this->url('/reserve'),['import_id'=>(string)\Illuminate\Support\Str::uuid(),'name'=>'other.xlsx'])->assertConflict();
        $this->assertDatabaseHas('catalog_conversations',['id'=>$this->conversation,'title'=>'Мой рабочий прайс']);
    }
    public function test_direct_upload_names_empty_conversation_but_preserves_existing_title():void {
        CatalogConversation::whereKey($this->conversation)->update(['title'=>'   ']);
        $this->assertSame('price.xlsx',$this->upload([$this->row()])['conversation_title']);
        $this->newImportConversation();
        $this->assertSame('Next import',$this->upload([$this->row()])['conversation_title']);
    }
    public function test_rejected_upload_does_not_name_or_claim_conversation():void {
        CatalogConversation::whereKey($this->conversation)->update(['title'=>'Новый диалог']);
        $this->postJson($this->url(),['file'=>UploadedFile::fake()->createWithContent('wrong.txt','invalid')])->assertUnprocessable();
        $this->assertDatabaseHas('catalog_conversations',['id'=>$this->conversation,'title'=>'Новый диалог']);
        $this->assertDatabaseCount('catalog_import_sessions',0);
    }
    private function newImportConversation():void {
        $this->conversation=CatalogConversation::create(['user_id'=>auth()->id(),'title'=>'Next import','state'=>[],'history'=>[],'drafts'=>[]])->id;
    }
    public function test_natural_brand_requests_mutate_selection_and_invalidate_preview():void {
        $upload=$this->upload([$this->row(),$this->row('AV','Kaspersky','Программное обеспечение','Антивирусы и защита',3)]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        foreach(['Мне нужен только Microsoft','Мне нужен только микрософт','Только майкрософт'] as $text){
            $this->preview($upload,[]);$drafts=[];
            $state=app(\App\Admin\Ai\CatalogChat::class)->reply($text,['conversation_id'=>$this->conversation,'active_import_id'=>$upload['id']],$drafts);
            $this->assertStringContainsString('Microsoft',$state['turns'][0]['answer']);
            $item=$this->getJson($this->url())->json('imports.0');
            $this->assertSame(['Microsoft'],$item['selected_brands']);$this->assertNull($item['preview']);$this->assertNull($item['token']);
        }
    }
    public function test_two_files_require_explicit_active_id_and_do_not_choose_latest():void {
        $first=$this->upload([$this->row()]);$legacyConversation=$this->conversation;
        $this->newImportConversation();$second=$this->upload([$this->row('SECOND')]);
        DB::table('catalog_price_uploads')->where('id',$second['id'])->update(['conversation_id'=>$legacyConversation]);$this->conversation=$legacyConversation;
        $service=app(CatalogFileImport::class);
        $this->assertStringContainsString('несколько файлов',$service->refineBrand($this->conversation,'Microsoft'));
        $service->refineBrand($this->conversation,'микрософт',$first['id']);
        $items=$this->getJson($this->url())->json('imports');$items=array_column($items,null,'id');
        $this->assertSame(['Microsoft'],$items[$first['id']]['selected_brands']);$this->assertSame([],$items[$second['id']]['selected_brands']);
    }
    public function test_refinement_during_parse_is_retained_and_registry_exists_before_parse():void {
        $this->partialMock(CatalogFileImport::class,function($mock){$mock->shouldReceive('parse')->once()->andReturnUsing(function($dir){
            $u=\App\Models\CatalogPriceUpload::where('conversation_id',$this->conversation)->firstOrFail();
            $this->assertSame('preparing',$u->status);
            app(\App\Admin\CatalogImportOperations::class)->refineBrand($this->conversation,'микрософт',$u->id);
            return ['directory'=>$dir,'categories'=>[['name'=>'Программное обеспечение','count'=>1]],'brands'=>['Microsoft'],'selected'=>[],'selected_brands'=>[],'total'=>1,'profile'=>'altech-price','version'=>'fixture'];
        });});
        $this->postJson($this->url(),['file'=>UploadedFile::fake()->create('pending.xlsx',1),'price_date'=>now('Europe/Moscow')->toDateString()])
            ->assertOk()->assertJsonPath('selected_brands',['Microsoft'])->assertJsonPath('pending_brand',null);
    }
    public function test_mapping_keeps_pending_brand_and_unknown_brand_blocks_preview():void {
        $upload=$this->upload([$this->row()]);
        DB::table('catalog_price_uploads')->where('id',$upload['id'])->update(['status'=>'mapping']);
        $answer=app(CatalogFileImport::class)->refineBrand($this->conversation,'Kaspersky',$upload['id']);
        $this->assertStringContainsString('сохранено ограничение',$answer);
        $u=\App\Models\CatalogPriceUpload::findOrFail($upload['id']);
        $d=app(\App\Admin\CatalogImportOperations::class)->resolveBrand($u->data);
        app(\App\Admin\CatalogImportOperations::class)->save($u->id,$d,'uploaded');
        $this->postJson($this->url('/'.$u->id.'/preview'),['categories'=>['Программное обеспечение'],'brands'=>[]])->assertUnprocessable();
    }
    public function test_shared_registry_duplicate_old_date_and_archived_history_protection():void {
        $upload=$this->upload([$this->row()]);$preview=$this->preview($upload);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertOk();
        $this->deleteJson('/admin/catalog-prices/'.$upload['id'])->assertOk()->assertJsonPath('status','archived');
        $u=\App\Models\CatalogPriceUpload::findOrFail($upload['id']);$this->assertNotNull($u->archived_at);Storage::disk('local')->assertExists($u->directory().'/source.xlsx');
        $this->newImportConversation();$copy=$this->upload([$this->row()]);$duplicate=$this->preview($copy);
        $this->assertNotEmpty($duplicate['safety']['blocked']);
        $this->postJson($this->url('/'.$copy['id'].'/apply'),['token'=>$duplicate['token'],'confirmed'=>true])->assertUnprocessable();
        $this->newImportConversation();$older=$this->upload([$this->row('OTHER')]);
        $this->postJson($this->url('/'.$older['id'].'/selection'),['categories'=>['Программное обеспечение'],'brands'=>['Microsoft'],'price_date'=>now('Europe/Moscow')->subDay()->toDateString()])->assertOk();
        $oldPreview=$this->preview($older);$this->assertNotEmpty($oldPreview['safety']['blocked']);
        $this->postJson($this->url('/'.$older['id'].'/apply'),['token'=>$oldPreview['token'],'confirmed'=>true])->assertUnprocessable();
    }
    public function test_delete_unapplied_and_cancel_during_parse_never_apply_catalog():void {
        $upload=$this->upload([$this->row()]);$u=\App\Models\CatalogPriceUpload::findOrFail($upload['id']);
        $this->deleteJson($this->url('/'.$u->id))->assertOk()->assertJsonPath('status','deleted');
        Storage::disk('local')->assertMissing($u->directory().'/source.xlsx');$this->assertDatabaseMissing('catalog_price_uploads',['id'=>$u->id]);
        $this->newImportConversation();
        $this->partialMock(CatalogFileImport::class,function($mock){$mock->shouldReceive('parse')->once()->andReturnUsing(function($dir){
            $u=\App\Models\CatalogPriceUpload::where('status','preparing')->firstOrFail();
            $this->assertSame('cancel_requested',app(\App\Admin\CatalogImportOperations::class)->remove($u));
            Storage::disk('local')->assertExists($dir.'/source.xlsx');
            return ['categories'=>[],'brands'=>[],'selected'=>[],'total'=>0];
        });});
        $this->postJson($this->url(),['file'=>UploadedFile::fake()->create('cancel.xlsx',1),'price_date'=>now('Europe/Moscow')->toDateString()])->assertOk()->assertJsonPath('status','cancelled');
        $this->assertDatabaseCount('products',0);$this->assertDatabaseCount('catalog_price_uploads',0);
    }
    public function test_date_change_revokes_preview_but_calendar_age_needs_no_ack():void {
        $upload=$this->upload([$this->row()]);$old=$this->preview($upload);
        $this->postJson($this->url('/'.$upload['id'].'/selection'),['categories'=>['Программное обеспечение'],'brands'=>['Microsoft'],'price_date'=>now('Europe/Moscow')->subDays(5)->toDateString()])->assertOk();
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$old['token'],'confirmed'=>true])->assertConflict();
        $preview=$this->preview($upload);$this->assertSame([],$preview['safety']['warnings']);
        $this->assertNull($preview['warning']);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertOk();
    }
    public function test_brand_catalog_and_preview_distinguish_values_from_entities():void {
        Product::create(['name'=>'Existing product','sku'=>'EXISTING','price'=>100,'brand'=>'  MICROSOFT  ']);
        $upload=$this->upload([$this->row('A','Microsoft'),$this->row('B','FreshBrand','Программное обеспечение','Операционные системы',3)]);
        $scoped=$this->postJson($this->url('/'.$upload['id'].'/selection'),['categories'=>['Программное обеспечение'],'brands'=>[]])->assertOk()->json();
        $brands=array_column($scoped['brand_catalog'],null,'name');
        $this->assertSame('existing',$brands['Microsoft']['catalog_status']);$this->assertSame('not_found',$brands['FreshBrand']['catalog_status']);
        $preview=$this->preview($upload,['FreshBrand']);$this->assertSame(1,$preview['preview']['summary']['new_brand_values']);
        $this->assertTrue($preview['preview']['brands'][0]['will_appear_in_catalog']);$this->assertFalse($preview['preview']['brands'][0]['entity_created']);
        $alias=app(\App\Admin\CatalogImportBrands::class)->compare(['микрософт']);$this->assertSame('ambiguous',$alias[0]['catalog_status']);
    }
    public function test_model_has_real_import_tool_and_server_returns_actual_mutation():void {
        $upload=$this->upload([$this->row()]);
        config(['ai.description_provider'=>'reg','ai.reg.api_key'=>'fake','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['ai.reg.cloud/*'=>\Illuminate\Support\Facades\Http::response(['choices'=>[['finish_reason'=>'tool_calls','message'=>['content'=>null,'tool_calls'=>[['id'=>'brand','type'=>'function','function'=>['name'=>'set_import_brand','arguments'=>json_encode(['import_id'=>$upload['id'],'brand'=>'Microsoft'])]]]]]]])]);
        $drafts=[];$state=app(\App\Admin\Ai\CatalogChat::class)->reply('Из этого файла оставим товары бренда Microsoft',['conversation_id'=>$this->conversation,'active_import_id'=>$upload['id']],$drafts);
        $this->assertStringContainsString('выбран только бренд Microsoft',$state['turns'][0]['answer']);
        $this->assertSame(['Microsoft'],\App\Models\CatalogPriceUpload::find($upload['id'])->data['selected_brands']);
        \Illuminate\Support\Facades\Http::assertSent(fn($r)=>str_contains(json_encode($r->data()['messages']),'import_context'));
    }
    public function test_stale_selection_request_cannot_undo_chat_refinement():void {
        $upload=$this->upload([$this->row()]);
        app(CatalogFileImport::class)->refineBrand($this->conversation,'Microsoft',$upload['id']);
        $this->postJson($this->url('/'.$upload['id'].'/selection'),['categories'=>['Программное обеспечение'],'brands'=>[],'selection_version'=>$upload['selection_version']])->assertConflict();
        $this->postJson($this->url('/'.$upload['id'].'/preview'),['categories'=>['Программное обеспечение'],'brands'=>[],'selection_version'=>$upload['selection_version']])->assertConflict();
        $this->assertSame(['Microsoft'],\App\Models\CatalogPriceUpload::find($upload['id'])->data['selected_brands']);
    }
    public function test_chat_upload_is_visible_in_price_registry_and_cannot_use_full_apply_route():void {
        $upload=$this->upload([$this->row()]);$this->preview($upload);
        $this->get('/admin/catalog-prices')->assertOk()->assertInertia(fn($page)=>$page->component('Admin/CatalogPrice')->has('history',1)->where('history.0.id',$upload['id'])->where('history.0.mode','partial'));
        $this->get('/admin/catalog-prices/'.$upload['id'])->assertRedirect('/admin/assistant?'.http_build_query(['conversation_id'=>$this->conversation,'import_id'=>$upload['id']]));
        $this->postJson('/admin/catalog-prices/'.$upload['id'].'/run')->assertConflict();$this->assertDatabaseCount('products',0);
    }
    public function test_different_scope_of_same_file_is_allowed_but_full_applied_file_blocks_partial():void {
        $rows=[$this->row(),$this->row('AV','Kaspersky','Программное обеспечение','Антивирусы и защита',3)];
        $first=$this->upload($rows);$p=$this->preview($first);
        $this->postJson($this->url('/'.$first['id'].'/apply'),['token'=>$p['token'],'confirmed'=>true])->assertOk();
        $this->newImportConversation();$second=$this->upload($rows);$p=$this->preview($second,['Kaspersky']);$this->assertSame([],$p['safety']['blocked']);
        // A full baseline must cover any later partial selection of the identical file.
        DB::table('catalog_price_uploads')->where('id',$first['id'])->update(['mode'=>'full']);
        $p=$this->preview($second,['Kaspersky']);$this->assertNotEmpty($p['safety']['blocked']);
        $this->assertContains('duplicate_applied_scope',array_column($p['safety']['issues'],'code'));
    }
    public function test_parse_failure_preserves_registered_file_for_retry_or_removal():void {
        $this->partialMock(CatalogFileImport::class,fn($m)=>$m->shouldReceive('parse')->once()->andThrow(new \Symfony\Component\HttpKernel\Exception\HttpException(422,'Fixture parse error')));
        $this->postJson($this->url(),['file'=>UploadedFile::fake()->create('failure.xlsx',1),'price_date'=>now('Europe/Moscow')->toDateString()])->assertUnprocessable();
        $u=\App\Models\CatalogPriceUpload::where('conversation_id',$this->conversation)->firstOrFail();
        $this->assertSame('failed',$u->status);Storage::disk('local')->assertExists($u->directory().'/source.xlsx');
        $this->deleteJson($this->url('/'.$u->id))->assertOk();
    }
    public function test_reservation_accepts_brand_before_binary_upload_and_cancel_cannot_resurrect_it():void {
        $id=(string)\Illuminate\Support\Str::uuid();
        $this->postJson($this->url('/reserve'),['import_id'=>$id,'name'=>'reserved.xlsx'])->assertCreated()->assertJsonPath('status','uploading');
        app(CatalogFileImport::class)->refineBrand($this->conversation,'микрософт',$id);
        $this->partialMock(CatalogFileImport::class,fn($m)=>$m->shouldReceive('parse')->once()->andReturn(['categories'=>[],'brands'=>['Microsoft'],'selected'=>[],'selected_brands'=>[],'total'=>1]));
        $this->postJson($this->url(),['import_id'=>$id,'reserved'=>true,'file'=>UploadedFile::fake()->create('reserved.xlsx',1),'price_date'=>now('Europe/Moscow')->toDateString()])->assertOk()->assertJsonPath('selected_brands',['Microsoft']);
        $this->deleteJson($this->url('/'.$id))->assertOk();
        $this->postJson($this->url(),['import_id'=>$id,'reserved'=>true,'file'=>UploadedFile::fake()->create('reserved.xlsx',1),'price_date'=>now('Europe/Moscow')->toDateString()])->assertConflict();
        $this->assertDatabaseMissing('catalog_price_uploads',['id'=>$id]);
    }
    public function test_one_price_session_reservation_is_idempotent_and_survives_removal():void {
        $id=(string)\Illuminate\Support\Str::uuid();$other=(string)\Illuminate\Support\Str::uuid();
        $this->postJson($this->url('/reserve'),['import_id'=>$id,'name'=>'one.xlsx'])->assertCreated()->assertJsonPath('import_session.can_upload_new',false);
        $this->postJson($this->url('/reserve'),['import_id'=>$id,'name'=>'one.xlsx'])->assertOk();
        $this->postJson($this->url('/reserve'),['import_id'=>$other,'name'=>'two.xlsx'])->assertConflict()->assertJsonPath('code','import_session_occupied');
        $this->assertDatabaseCount('catalog_price_uploads',1);
        $this->deleteJson($this->url('/'.$id))->assertOk();
        $this->getJson($this->url())->assertOk()->assertJsonPath('imports',[])->assertJsonPath('import_session.status','removed')->assertJsonPath('import_session.can_upload_new',false);
        $this->postJson($this->url('/reserve'),['import_id'=>$id,'name'=>'one.xlsx'])->assertConflict()->assertJsonPath('code','import_session_closed');
        $this->postJson($this->url('/reserve'),['import_id'=>$other,'name'=>'two.xlsx'])->assertConflict()->assertJsonPath('code','import_session_occupied');
        $this->newImportConversation();
        $this->postJson($this->url('/reserve'),['import_id'=>$other,'name'=>'two.xlsx'])->assertCreated();
    }
    public function test_inflight_upload_replay_does_not_parse_twice_or_allow_second_file():void {
        $id=(string)\Illuminate\Support\Str::uuid();$body='one-price';
        $this->postJson($this->url('/reserve'),['import_id'=>$id,'name'=>'one.xlsx'])->assertCreated();
        $this->partialMock(CatalogFileImport::class,function($mock)use($id,$body){$mock->shouldReceive('parse')->once()->andReturnUsing(function($dir)use($id,$body){
            $this->postJson($this->url('/reserve'),['import_id'=>(string)\Illuminate\Support\Str::uuid(),'name'=>'second.xlsx'])->assertConflict()->assertJsonPath('code','import_session_occupied');
            $this->postJson($this->url(),['import_id'=>$id,'reserved'=>true,'file'=>UploadedFile::fake()->createWithContent('one.xlsx',$body),'price_date'=>now('Europe/Moscow')->toDateString()])->assertStatus(202)->assertJsonPath('status','preparing');
            return ['categories'=>[],'brands'=>['Microsoft'],'selected'=>[],'selected_brands'=>[],'total'=>1];
        });});
        $this->postJson($this->url(),['import_id'=>$id,'reserved'=>true,'file'=>UploadedFile::fake()->createWithContent('one.xlsx',$body),'price_date'=>now('Europe/Moscow')->toDateString()])->assertOk();
        $this->postJson($this->url(),['import_id'=>$id,'file'=>UploadedFile::fake()->createWithContent('one.xlsx',$body),'price_date'=>now('Europe/Moscow')->toDateString()])->assertOk()->assertJsonPath('status','uploaded');
        $this->postJson($this->url(),['file'=>UploadedFile::fake()->createWithContent('other.xlsx','different'),'price_date'=>now('Europe/Moscow')->toDateString()])->assertConflict()->assertJsonPath('code','import_file_mismatch');
        $this->assertDatabaseCount('catalog_price_uploads',1);
    }
    public function test_failed_parse_can_retry_only_same_file_in_same_session():void {
        CatalogConversation::whereKey($this->conversation)->update(['title'=>'Новый диалог']);
        $id=(string)\Illuminate\Support\Str::uuid();$body='retry-price';
        $this->partialMock(CatalogFileImport::class,fn($m)=>$m->shouldReceive('parse')->once()->andThrow(new \Symfony\Component\HttpKernel\Exception\HttpException(422,'Fixture failure')));
        $this->postJson($this->url(),['import_id'=>$id,'file'=>UploadedFile::fake()->createWithContent('retry.xlsx',$body),'price_date'=>now('Europe/Moscow')->toDateString()])->assertUnprocessable();
        $this->getJson($this->url())->assertJsonPath('import_session.can_retry_upload',true)->assertJsonPath('imports.0.conversation_title','retry.xlsx');
        CatalogConversation::whereKey($this->conversation)->update(['title'=>'Ручное название после ошибки']);
        $this->postJson($this->url(),['import_id'=>$id,'file'=>UploadedFile::fake()->createWithContent('retry.xlsx','replacement'),'price_date'=>now('Europe/Moscow')->toDateString()])->assertConflict()->assertJsonPath('code','import_file_mismatch');
        $this->partialMock(CatalogFileImport::class,fn($m)=>$m->shouldReceive('parse')->once()->andReturn(['categories'=>[],'brands'=>['Microsoft'],'selected'=>[],'selected_brands'=>[],'total'=>1]));
        $this->postJson($this->url(),['import_id'=>$id,'file'=>UploadedFile::fake()->createWithContent('retry.xlsx',$body),'price_date'=>now('Europe/Moscow')->toDateString()])->assertOk()->assertJsonPath('id',$id)->assertJsonPath('error',null);
        $this->assertDatabaseCount('catalog_price_uploads',1);
        $this->assertDatabaseHas('catalog_conversations',['id'=>$this->conversation,'title'=>'Ручное название после ошибки']);
    }
    public function test_archival_and_legacy_multiple_files_never_release_session():void {
        $first=$this->upload([$this->row()]);$legacy=$this->conversation;$p=$this->preview($first);
        $this->postJson($this->url('/'.$first['id'].'/apply'),['token'=>$p['token'],'confirmed'=>true])->assertOk();
        $this->deleteJson($this->url('/'.$first['id']))->assertOk()->assertJsonPath('status','archived');
        $this->postJson($this->url('/reserve'),['import_id'=>(string)\Illuminate\Support\Str::uuid(),'name'=>'new.xlsx'])->assertConflict();
        $this->newImportConversation();$second=$this->upload([$this->row('SECOND')]);
        DB::table('catalog_price_uploads')->where('id',$second['id'])->update(['conversation_id'=>$legacy]);$this->conversation=$legacy;
        $this->getJson($this->url())->assertOk()->assertJsonPath('import_session.legacy_multiple',true);
        app(CatalogFileImport::class)->refineBrand($legacy,'Microsoft',$second['id']);
        $this->assertSame(['Microsoft'],\App\Models\CatalogPriceUpload::find($second['id'])->data['selected_brands']);
        $this->postJson($this->url('/reserve'),['import_id'=>(string)\Illuminate\Support\Str::uuid(),'name'=>'third.xlsx'])->assertConflict();
    }
    public function test_brands_and_counts_follow_categories_and_preview():void {
        $software='Программное обеспечение';$power='Электропитание';
        $u=$this->upload([$this->row('A'),$this->row('B','Microsoft',$software,'Операционные системы',3),$this->row('C','Kaspersky',$software,'Антивирусы и защита',4),$this->row('D','PowerBrand',$power,'ИБП',5)]);
        $this->assertSame([],$u['brands']);$this->assertSame(0,$u['category_scope_total']);
        $select=$this->url('/'.$u['id'].'/selection');
        $s=$this->postJson($select,['categories'=>[$software],'brands'=>['Microsoft']])->assertOk()->assertJsonPath('category_scope_total',3)->assertJsonPath('selected_scope_total',2)->json();
        $this->assertSame(['Kaspersky'=>1,'Microsoft'=>2],array_column($s['available_brands'],'count','name'));
        $p=$this->preview($u);$this->assertSame($p['selected_scope_total'],$p['preview']['summary']['rows']);
        $this->postJson($select,['categories'=>[$software],'brands'=>['PowerBrand']])->assertUnprocessable();
        $this->postJson($select,['categories'=>['Unknown'],'brands'=>[]])->assertUnprocessable();
        $this->postJson($select,['categories'=>[$software],'brands'=>['Unknown']])->assertUnprocessable();
        $this->postJson($this->url('/'.$u['id'].'/preview'),['categories'=>[$software],'brands'=>['PowerBrand']])->assertUnprocessable();
        $s=$this->postJson($select,['categories'=>[$software,$power],'brands'=>['Microsoft']])->assertOk()->assertJsonPath('category_scope_total',4)->assertJsonPath('selected_brands',['Microsoft'])->json();
        $this->assertCount(3,$s['available_brands']);
        $next=$this->postJson($select,['categories'=>[$power],'brands'=>['Microsoft'],'selection_version'=>$s['selection_version']])->assertOk()->assertJsonPath('brands',['PowerBrand'])->assertJsonPath('selected_brands',[])->assertJsonPath('selected_scope_total',1)->assertJsonPath('preview',null)->assertJsonPath('token',null)->json();
        $this->assertStringContainsString('Microsoft',$next['selection_notice']);
        $this->assertNotSame($s['selection_version'],$next['selection_version']);
        $this->postJson($select,['categories'=>[],'brands'=>[]])->assertOk()->assertJsonPath('brands',[])->assertJsonPath('available_brands',[])->assertJsonPath('selected_scope_total',0);
    }
    public function test_dialogue_brand_outside_scope_stays_pending_until_matching_category():void {
        $u=$this->upload([$this->row(),$this->row('P','PowerBrand','Электропитание','ИБП',3)]);
        $select=$this->url('/'.$u['id'].'/selection');
        $this->postJson($select,['categories'=>['Электропитание'],'brands'=>[]])->assertOk();
        app(\App\Admin\CatalogImportOperations::class)->refineBrand($this->conversation,'Microsoft',$u['id']);
        $this->getJson($this->url())->assertOk()->assertJsonPath('imports.0.pending_brand','Microsoft')->assertJsonPath('imports.0.selected_brands',[]);
        $this->postJson($this->url('/'.$u['id'].'/preview'),['categories'=>['Электропитание'],'brands'=>[]])->assertUnprocessable();
        $this->postJson($select,['categories'=>['Программное обеспечение'],'brands'=>[]])->assertOk()->assertJsonPath('selected_brands',['Microsoft'])->assertJsonPath('pending_brand',null);
    }
    protected function preview(array $upload,array $brands=['Microsoft']):array {
        return $this->postJson($this->url('/'.$upload['id'].'/preview'),['categories'=>['Программное обеспечение'],'brands'=>$brands])->assertOk()->json();
    }
    public function test_partial_import_preserves_other_categories_brands_missing_products_and_editorial_fields():void {
        $soft=$this->row();$otherBrand=$this->row('AV','Kaspersky','Программное обеспечение','Антивирусы и защита',3);
        $hardware=$this->row('LAP','Microsoft','Компьютеры и ноутбуки','Ноутбуки',4);$missing=$this->row('MISSING','Microsoft','Программное обеспечение','Операционные системы',5);
        app(CatalogDraftImport::class)->run([$soft,$otherBrand,$hardware,$missing],'altech-price',hash('sha256','seed'),'test',true);
        Product::query()->update(['price'=>500,'availability'=>'20','stock_free'=>'19','is_active'=>true,'description'=>'Editorial']);
        $before=Product::orderBy('id')->get()->keyBy('sku')->toArray();$batches=DB::table('catalog_import_batches')->count();
        $upload=$this->upload([$soft,$otherBrand,$hardware,$this->row('NEW','Microsoft','Программное обеспечение','Операционные системы',6)]);
        $preview=$this->preview($upload);
        $this->assertSame(1,$preview['preview']['summary']['updated']);$this->assertSame(1,$preview['preview']['summary']['created_drafts']);
        $this->assertSame($before,Product::orderBy('id')->get()->keyBy('sku')->toArray());$this->assertSame($batches,DB::table('catalog_import_batches')->count());
        $url=$this->url('/'.$upload['id'].'/apply');
        $this->postJson($url,['token'=>$preview['token']])->assertUnprocessable();
        $this->postJson($url,['token'=>$preview['token'],'confirmed'=>true])->assertOk();
        foreach(['AV','LAP','MISSING'] as $sku)$this->assertSame($before[$sku],Product::where('sku',$sku)->first()->toArray());
        $this->assertSame('100.00',Product::where('sku','WIN')->first()->price);$this->assertSame('Editorial',Product::where('sku','WIN')->first()->description);
        $this->assertFalse(Product::where('sku','NEW')->first()->is_active);
        $this->postJson($url,['token'=>$preview['token'],'confirmed'=>true])->assertConflict();
        $this->assertDatabaseCount('catalog_price_uploads',1);
    }
    public function test_changed_catalog_and_tampered_file_reject_apply():void {
        $upload=$this->upload([$this->row()]);$preview=$this->preview($upload);
        DB::table('product_categories')->where('name','Операционные системы')->update(['sort_order'=>500]);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertConflict();
        $preview=$this->preview($upload);
        $data=json_decode(DB::table('catalog_price_uploads')->where('id',$upload['id'])->value('data'),true);
        Storage::disk('local')->put($data['directory'].'/staged-products.json','[]');
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertConflict();
        $this->assertDatabaseCount('products',0);
    }
    public function test_brand_refinement_invalidates_confirmation_and_keeps_categories():void {
        $upload=$this->upload([$this->row(),$this->row('AV','Kaspersky','Программное обеспечение','Антивирусы и защита',3)]);
        $preview=$this->preview($upload,[]);
        $answer=app(CatalogFileImport::class)->refineBrand($this->conversation,'майкрософт');$this->assertStringContainsString('Microsoft',$answer);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertConflict();
        $item=$this->getJson($this->url())->assertOk()->json('imports.0');$this->assertSame(['Microsoft'],$item['selected_brands']);$this->assertSame(['Программное обеспечение'],$item['selected']);
        $this->assertSame(1,$this->preview($upload)['preview']['summary']['rows']);
    }
    public function test_foreign_user_and_unknown_selection_are_rejected():void {
        $upload=$this->upload([$this->row()]);
        $this->postJson($this->url('/'.$upload['id'].'/preview'),['categories'=>['Invalid'],'brands'=>[]])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));
        $this->getJson($this->url())->assertNotFound();
        $this->postJson($this->url('/'.$upload['id'].'/preview'),['categories'=>['Программное обеспечение'],'brands'=>[]])->assertNotFound();
    }
    public function test_source_link_outside_selected_category_is_held():void {
        $row=$this->row();app(CatalogDraftImport::class)->run([$row],'altech-price',hash('sha256','seed'),'test',true);
        Product::query()->update(['catalog_category_id'=>\App\Models\ProductCategory::where('name','Ноутбуки')->value('id'),'price'=>900]);
        $upload=$this->upload([$row]);$preview=$this->preview($upload);
        $this->assertSame(1,$preview['preview']['summary']['held']);$this->assertContains('outside_selected_categories',$preview['preview']['details'][0]['issues']);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertOk();$this->assertSame('900.00',Product::first()->price);
    }
    public function test_non_admin_cannot_upload_and_selection_revokes_old_token():void {
        $upload=$this->upload([$this->row()]);$preview=$this->preview($upload);
        $this->postJson($this->url('/'.$upload['id'].'/selection'),['categories'=>['Программное обеспечение'],'brands'=>[]])->assertOk();
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertConflict();
        $this->actingAs(User::factory()->create(['is_admin'=>false]));
        $this->getJson($this->url())->assertForbidden();
    }
    public function test_ai_mapping_is_only_a_proposal_and_cannot_apply_or_choose_invalid_columns():void {
        $id=(string)\Illuminate\Support\Str::uuid();$d=['directory'=>'test','categories'=>[],'brands'=>[],'selected'=>[],'total'=>0,
            'inspection'=>['sheets'=>[['name'=>'Sheet','columns'=>3,'sample'=>[['Name','Code','Price'],['Product','PN','100']]]]]];
        DB::table('catalog_price_uploads')->insert(['id'=>$id,'user_id'=>auth()->id(),'conversation_id'=>$this->conversation,'file_hash'=>str_repeat('a',64),'mode'=>'partial','name'=>'unknown.xlsx','price_date'=>now('Europe/Moscow')->toDateString(),'status'=>'mapping','data'=>json_encode($d),'created_at'=>now(),'updated_at'=>now()]);
        config(['ai.description_provider'=>'reg','ai.reg.endpoint'=>'https://ai.reg.cloud/v1/chat/completions','ai.reg.api_key'=>'test']);
        $proposal=['sheet'=>'Sheet','header_row'=>1,'mapping'=>['name'=>1,'sku'=>2,'price'=>3],'stock_columns'=>[],'questions'=>['В какой валюте цены?'],'explanation'=>'Проверьте валюту и остатки.'];
        $invalid=$proposal; $invalid['mapping']['price']=55;
        \Illuminate\Support\Facades\Http::fakeSequence()->push(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($proposal)]]]])->push(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($invalid)]]]]);
        $this->postJson($this->url('/'.$id.'/suggest'))->assertOk()->assertJsonPath('status','mapping')->assertJsonPath('mapping_report.mapping.sku',2);
        $this->postJson($this->url('/'.$id.'/apply'),['token'=>str_repeat('a',64),'confirmed'=>true])->assertConflict();
        $proposal['mapping']['price']=55;
        
        $this->postJson($this->url('/'.$id.'/suggest'))->assertOk()->assertJsonPath('mapping_report.retry',true);$this->assertDatabaseCount('products',0);
    }
    public function test_deleting_preview_removes_files_and_creates_no_catalog_records():void {
        $upload=$this->upload([$this->row()]);$this->preview($upload);
        $this->assertDatabaseCount('products',0);$this->assertDatabaseCount('catalog_import_batches',0);$this->assertDatabaseCount('catalog_product_events',0);
        $dir=\App\Models\CatalogPriceUpload::findOrFail($upload['id'])->directory();
        $this->deleteJson('/admin/assistant/conversations/'.$this->conversation)->assertOk();
        $this->assertDatabaseMissing('catalog_price_uploads',['id'=>$upload['id']]);Storage::disk('local')->assertDirectoryEmpty($dir);
        $this->assertDatabaseCount('products',0);$this->assertDatabaseCount('catalog_import_batches',0);
    }
    public function test_deleting_applied_chat_preserves_draft_products_editorial_data_batches_and_events():void {
        $upload=$this->upload([$this->row()]);$preview=$this->preview($upload);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertOk();
        $product=Product::firstOrFail();$product->update(['description'=>'Проверенное описание','specifications'=>[['name'=>'Материал','value'=>'Сталь']]]);
        $this->assertFalse($product->is_active);
        $before=$product->fresh()->getAttributes();$batches=DB::table('catalog_import_batches')->get()->toArray();$events=DB::table('catalog_product_events')->get()->toArray();
        $record=\App\Models\CatalogPriceUpload::findOrFail($upload['id']);$summary=$record->summary;$dir=$record->directory();
        // A persisted batch remains authoritative even if a later status is inconsistent.
        $record->update(['status'=>'failed']);
        $this->deleteJson('/admin/assistant/conversations/'.$this->conversation)->assertOk();
        $this->assertSame($before,$product->fresh()->getAttributes());$this->assertEquals($batches,DB::table('catalog_import_batches')->get()->toArray());$this->assertEquals($events,DB::table('catalog_product_events')->get()->toArray());
        $this->assertSame($summary,$record->fresh()->summary);$this->assertNull($record->fresh()->conversation_id);
        Storage::disk('local')->assertExists($dir.'/source.xlsx');Storage::disk('local')->assertExists($dir.'/staged-products.json');
    }
    public function test_deletion_during_parsing_waits_until_late_files_are_cleaned():void {
        $rows=[$this->row()];$dir=null;
        $this->partialMock(CatalogFileImport::class,function($mock)use($rows,&$dir){$mock->shouldReceive('parse')->once()->andReturnUsing(function($directory)use($rows,&$dir){
            $dir=$directory;
            $this->deleteJson('/admin/assistant/conversations/'.$this->conversation)->assertStatus(202)->assertJsonPath('pending',true);
            Storage::disk('local')->put($dir.'/staged-products.json',json_encode($rows));
            return ['categories'=>[],'brands'=>[],'selected'=>[],'selected_brands'=>[],'total'=>1];
        });});
        $this->postJson($this->url(),['file'=>UploadedFile::fake()->createWithContent('price.xlsx','fixture'),'price_date'=>now('Europe/Moscow')->toDateString()])->assertOk()->assertJsonPath('status','cancelled');
        $this->deleteJson('/admin/assistant/conversations/'.$this->conversation)->assertOk();
        Storage::disk('local')->assertDirectoryEmpty($dir);$this->assertDatabaseCount('catalog_price_uploads',0);$this->assertDatabaseCount('products',0);
    }

    public function test_completed_import_publishes_only_selected_new_drafts_without_photos():void {
        app(CatalogDraftImport::class)->run([$this->row('OLD')],'altech-price',hash('sha256','old'),'test',true);
        $upload=$this->upload([$this->row('OLD'),$this->row('NEW1',number:3),$this->row('NEW2',number:4)]);$preview=$this->preview($upload);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertOk();
        $url=$this->url('/'.$upload['id'].'/publication');
        $p=$this->getJson($url)->assertOk()->assertJsonCount(2,'publish')->json();
        $id=Product::where('sku','NEW1')->value('id');$old=Product::where('sku','OLD')->value('id');
        $this->postJson($url,['token'=>$p['token'],'product_ids'=>[$id]])->assertUnprocessable();
        $this->postJson($url,['confirmed'=>true,'token'=>$p['token'],'product_ids'=>[$old]])->assertUnprocessable();
        $this->postJson($url,['confirmed'=>true,'token'=>$p['token'],'product_ids'=>[$id]])->assertOk()->assertJsonPath('published_count',1);
        $this->assertTrue(Product::find($id)->is_active);$this->assertFalse(Product::find($old)->is_active);$this->assertFalse(Product::where('sku','NEW2')->first()->is_active);
        $this->assertDatabaseCount('catalog_approved_media',0);
        $this->postJson($url,['confirmed'=>true,'token'=>$p['token'],'product_ids'=>[$id]])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['is_admin'=>true]));$this->getJson($url)->assertNotFound();
    }
    public function test_photo_search_is_scoped_idempotent_and_does_not_block_explicit_no_photo_publication():void {
        $upload=$this->upload([$this->row('NEW1'),$this->row('NEW2',number:3)]);$preview=$this->preview($upload);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertOk();
        $id=Product::where('sku','NEW1')->value('id');$second=Product::where('sku','NEW2')->value('id');$url=$this->url('/'.$upload['id']);
        $this->postJson($url.'/photos',['confirmed'=>true,'product_ids'=>[$id]])->assertOk()->assertJsonPath('planned',1);
        $this->postJson($url.'/photos',['confirmed'=>true,'product_ids'=>[$id]])->assertOk()->assertJsonPath('planned',0);
        $this->assertDatabaseCount('catalog_photo_tasks',1);$this->assertDatabaseMissing('catalog_photo_tasks',['product_id'=>$second]);
        $queue=app(\App\Support\CatalogPhotoQueue::class);$task=$queue->claim();$this->assertNotNull($task);
        $queue->finish($task,['status'=>'ready','images'=>[]]);
        $this->assertDatabaseHas('catalog_photo_tasks',['id'=>$task->id,'status'=>'review']);$this->assertDatabaseCount('catalog_approved_media',0);
        $this->getJson('/admin/catalog-photo-queue/progress?upload='.$upload['id'])->assertOk()->assertJsonPath('total',2)->assertJsonPath('counts.not_started',1)->assertJsonPath('completed',1);
        $p=$this->getJson($url.'/publication')->assertOk()->assertJsonCount(2,'publish')->json();
        $this->postJson($url.'/publication',['confirmed'=>true,'token'=>$p['token'],'product_ids'=>[$id]])->assertOk();
        $this->assertTrue(Product::find($id)->is_active);$this->assertFalse(Product::find($second)->is_active);
    }
    public function test_publication_rechecks_product_readiness_and_stale_selection():void {
        $upload=$this->upload([$this->row()]);$preview=$this->preview($upload);
        $this->postJson($this->url('/'.$upload['id'].'/apply'),['token'=>$preview['token'],'confirmed'=>true])->assertOk();
        $url=$this->url('/'.$upload['id'].'/publication');$p=$this->getJson($url)->assertOk()->json();$product=Product::firstOrFail();$product->update(['price'=>0]);
        $this->postJson($url,['confirmed'=>true,'token'=>$p['token'],'product_ids'=>[$product->id]])->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonCount(0,'publish')->assertJsonCount(1,'blocked');$this->assertFalse($product->fresh()->is_active);
    }
    public function test_async_upload_returns_before_parse_and_cancellation_is_acknowledged_by_job():void {
        \Illuminate\Support\Facades\Queue::fake();
        $this->partialMock(CatalogFileImport::class,fn($mock)=>$mock->shouldNotReceive('parse'));
        $upload=$this->postJson($this->url(),['async'=>true,'file'=>UploadedFile::fake()->createWithContent('price.xlsx','fixture'),'price_date'=>now('Europe/Moscow')->toDateString()])->assertStatus(202)->assertJsonPath('status','preparing')->json();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\PrepareCatalogChatImport::class,fn($job)=>$job->id===$upload['id']&&$job->queue==='catalog-ai');
        $record=\App\Models\CatalogPriceUpload::findOrFail($upload['id']);$dir=$record->directory();Storage::disk('local')->assertExists($dir.'/source.xlsx');
        $this->deleteJson('/admin/assistant/conversations/'.$this->conversation)->assertStatus(202);
        (new \App\Jobs\PrepareCatalogChatImport($upload['id']))->handle(app(CatalogFileImport::class));
        $this->deleteJson('/admin/assistant/conversations/'.$this->conversation)->assertOk();Storage::disk('local')->assertDirectoryEmpty($dir);
        $this->assertDatabaseCount('products',0);$this->assertDatabaseCount('catalog_price_uploads',0);
    }

}

