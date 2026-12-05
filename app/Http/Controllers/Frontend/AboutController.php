<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Support\CompanyRegistry;
use App\Support\ServiceDirections;
use Inertia\Inertia;
use Inertia\Response;

class AboutController extends Controller
{
    public function __invoke(CompanyRegistry $registry): Response
    {
        $company = $registry->current();
        $brands = \App\Models\Product::active()->whereNotNull('brand')->where('brand', '!=', '')
                ->distinct()->orderBy('brand')->pluck('brand')
                ->filter(fn ($name) => trim($name) !== '')
                ->unique(fn ($name) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($name))))->values();
        return Inertia::render('about', [
            'title' => 'О компании',
            'description' => 'Алтех — оборудование и программное обеспечение для бизнеса. Направления работы, каталоги и сведения ООО «АЛТЕХ» из ЕГРЮЛ.',
            'canonicalUrl' => route('about'),
            'directions' => ServiceDirections::cards(),
            'catalogBrands' => $brands,
            'brandDestinations' => \App\Support\CatalogBrandLinks::make($brands, route('products.index'), defined(ProductController::class.'::SUPPORTS_BRAND_FILTER') && constant(ProductController::class.'::SUPPORTS_BRAND_FILTER') === true),
            'registry' => $company,
            'companyAge' => $company ? \App\Support\CompanyAge::label($company['registeredOn']) : null,
        ]);
    }
}
