<?php

namespace Tests\Feature;

use App\Support\CompanyAge;
use App\Support\CompanyRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AboutCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_brand_links_require_supported_filter_and_available_products(): void
    {
        $brands = ['Lenovo', ' lenovo ', 'HP', '', '   '];
        $this->assertSame([], \App\Support\CatalogBrandLinks::make($brands, '/products', false));
        $this->assertSame([], \App\Support\CatalogBrandLinks::make($brands, null, true));
        $links = \App\Support\CatalogBrandLinks::make($brands, '/products', true);
        $this->assertCount(2, $links);
        $this->assertArrayNotHasKey('supermicro', $links);
        $this->assertSame('/products?brands%5B0%5D=Lenovo', $links['lenovo']);
        $this->assertSame('/products?sort=brand&brands%5B0%5D=HP', \App\Support\CatalogBrandLinks::make(['HP'], '/products?sort=brand', true)['hp']);
    }

    public function test_about_is_a_standalone_page_without_cms_content(): void
    {
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        $this->get('/about')->assertOk()->assertSee('Дата регистрации по ЕГРЮЛ')
            ->assertInertia(fn (Assert $page) => $page->component('about')->has('directions', 8)
                ->where('registry.inn', CompanyRegistry::INN)->where('registry.registeredOn', '09.08.2024')
                ->where('canonicalUrl', url('/about')));
        $this->get('/sitemap.xml')->assertSee(url('/about'), false);
    }

    public function test_about_counts_only_unique_public_catalog_brands(): void
    {
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        foreach ([['Lenovo', true], [' lenovo ', true], ['LENOVO', true], ['HP', true], ['Hidden', false], ['   ', true], [null, true]] as [$brand, $active]) {
            \App\Models\Product::create(['name' => 'Brand fixture', 'brand' => $brand, 'is_active' => $active]);
        }
        $this->get('/about')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('catalogBrands', 2)
            ->has('brandDestinations', 2)
            ->where('brandDestinations.hp', route('products.index').'?brands%5B0%5D=HP')
            ->where('catalogBrands', fn ($brands) => collect($brands)->map(fn ($name) => strtolower(trim($name)))->sort()->values()->all() === ['hp', 'lenovo']));
    }

    public function test_legacy_cms_about_does_not_duplicate_navigation_or_replace_landing(): void
    {
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        \App\Models\Page::create(['title' => 'О компании', 'slug' => 'about', 'is_active' => true, 'content' => 'Legacy CMS copy']);
        $this->get('/about')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('about')->has('navigation.pages', 0)->where('registry.inn', CompanyRegistry::INN));
    }

    public function test_age_changes_on_anniversary_in_moscow_and_uses_russian_plural(): void
    {
        foreach (['2026-08-08' => '1+ год', '2026-08-09' => '2+ года', '2029-08-09' => '5+ лет', '2035-08-09' => '11+ лет', '2045-08-09' => '21+ год', '2046-08-09' => '22+ года'] as $date => $suffix) {
            $this->assertSame('Работаем уже '.$suffix, CompanyAge::label('09.08.2024', CarbonImmutable::parse($date, 'Europe/Moscow')));
        }
        $this->assertSame('Работаем уже 2+ года', CompanyAge::label('09.08.2024', CarbonImmutable::parse('2026-08-08T21:00:00Z')));
        $this->assertNull(CompanyAge::label('09.08.2024', CarbonImmutable::parse('2024-08-08')));
    }

    public function test_captcha_or_wrong_company_never_overwrites_last_good_data(): void
    {
        $registry = new CompanyRegistry;
        $before = $registry->current();
        foreach ([['captchaRequired' => true], ['t' => 'ABC123']] as $search) {
            Http::fake([CompanyRegistry::SOURCE => Http::response($search), CompanyRegistry::SOURCE.'search-result/*' => Http::response(['rows' => [['i' => '0000000000', 'o' => CompanyRegistry::OGRN, 'k' => 'ul']]])]);
            try {
                $registry->refresh();
                $this->fail('Invalid response must be rejected');
            } catch (\RuntimeException $e) {
                $this->assertSame($before, $registry->current());
            }
        }
    }
}
