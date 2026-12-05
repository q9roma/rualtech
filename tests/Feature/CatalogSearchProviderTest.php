<?php

namespace Tests\Feature;

use App\Admin\Ai\CatalogResearch;
use App\Admin\Descriptions\DescriptionProviderException;
use App\Models\Product;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogSearchProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['catalog-research.provider'=>'yandex', 'catalog-research.yandex_key'=>'test-key',
            'catalog-research.yandex_folder'=>'provider-test', 'catalog-research.tavily_key'=>'legacy-key']);
    }

    public function test_missing_yandex_credentials_never_uses_existing_tavily_key(): void
    {
        Http::fake();
        foreach (['catalog-research.yandex_key', 'catalog-research.yandex_folder'] as $missing) {
            config(['catalog-research.yandex_key'=>'test-key', 'catalog-research.yandex_folder'=>'provider-test', $missing=>'']);
            $this->assertFalse(CatalogResearch::configured());
            try {
                (new CatalogResearch)->searchImages(new Product(['brand'=>'Example', 'sku'=>'ABC']));
                $this->fail('Missing Yandex settings must fail closed.');
            } catch (DescriptionProviderException $error) {
                $this->assertStringContainsString('Яндекса не настроен', $error->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_stale_or_misspelled_provider_cannot_reactivate_tavily(): void
    {
        Http::fake();
        $post = new \ReflectionMethod(CatalogResearch::class, 'post');
        foreach (['tavily', 'Yandex', '', 'unknown'] as $provider) {
            config(['catalog-research.provider'=>$provider]);
            $this->assertFalse(CatalogResearch::configured());
            foreach (['search', 'extract'] as $operation) {
                try {
                    $post->invoke(new CatalogResearch, $operation, ['query'=>'Example ABC', 'urls'=>['https://example.com/abc']]);
                    $this->fail('Unsupported provider must be rejected.');
                } catch (DescriptionProviderException $error) {
                    $this->assertStringContainsString('только Яндекс', $error->getMessage());
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_yandex_authorization_error_does_not_fall_back_to_tavily(): void
    {
        Http::fake(['searchapi.api.cloud.yandex.net/*'=>Http::response([],403)]);
        try {
            (new \ReflectionMethod(CatalogResearch::class, 'post'))->invoke(new CatalogResearch, 'search', ['query'=>'provider failure unique']);
            $this->fail('Expected Yandex authorization error.');
        } catch (DescriptionProviderException $error) {
            $this->assertSame(403, $error->getCode());
            $this->assertStringContainsString('Яндекса', $error->getMessage());
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn($request)=>str_contains($request->url(),'tavily'));
    }
}
