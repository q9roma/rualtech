<?php
namespace Tests\Feature;

use App\Admin\Ai\CatalogSourcePresentation;
use App\Models\{CatalogConversation,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogSourceProvenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_read_only_history_recovers_exact_same_answer_provenance_without_rewriting_storage():void
    {
        Http::preventStrayRequests();$this->withoutVite();$user=User::factory()->create(['is_admin'=>true]);$this->actingAs($user);
        $url='https://store.ui.com/us/en/products/u5g-max';
        $history=[['user'=>'Описание','answer'=>'Черновик готов','cards'=>[
            ['kind'=>'sources','sources'=>[['url'=>$url,'search_provider'=>'deepseek']]],
            ['kind'=>'draft','sources'=>[['url'=>$url,'title'=>'U5G Max','quote'=>'Saved quote'],['url'=>'https://unknown.example','retrieval'=>['provider'=>'deepseek']]]],
        ]]];
        $c=CatalogConversation::create(['user_id'=>$user->id,'title'=>'Provenance','history'=>$history,'state'=>[],'drafts'=>[]]);
        $this->getJson('/admin/assistant?read_only=1&conversation_id='.$c->id)->assertOk()
            ->assertJsonPath('turns.0.cards.1.sources.0.search_provider','deepseek')
            ->assertJsonMissingPath('turns.0.cards.1.sources.1.search_provider');
        $this->assertSame($history,$c->fresh()->history);Http::assertNothingSent();
    }

    public function test_no_cross_turn_or_url_guessing_and_existing_metadata_is_preserved():void
    {
        $turn=['cards'=>[
            ['kind'=>'sources','sources'=>[['url'=>'https://a.example','search_provider'=>'deepseek'],['url'=>'https://a.example','search_provider'=>'yandex']]],
            ['kind'=>'draft','sources'=>[['url'=>'https://a.example'],['url'=>'https://a.example/'],['url'=>'https://a.example','search_provider'=>'yandex']]],
        ]];
        $result=CatalogSourcePresentation::turns([$turn,['cards'=>[['kind'=>'draft','sources'=>[['url'=>'https://a.example']]]]]]);
        $this->assertSame(['deepseek','yandex'],$result[0]['cards'][1]['sources'][0]['search_providers']);
        $this->assertArrayNotHasKey('search_provider',$result[0]['cards'][1]['sources'][1]);
        $this->assertSame('yandex',$result[0]['cards'][1]['sources'][2]['search_provider']);
        $this->assertSame(['url'=>'https://a.example'],$result[1]['cards'][0]['sources'][0]);
    }
}
