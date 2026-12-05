<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @unless(request()->is('admin', 'admin/*'))
        @foreach(['regular', 'medium', 'semibold'] as $weight)
            <link rel="preload" href="{{ asset('fonts/geist/'.$weight.'.ttf') }}" as="font" type="font/ttf" crossorigin>
        @endforeach
    @endunless
    <link rel="stylesheet" href="{{ asset('css/storefront-fonts.css') }}?v={{ filemtime(public_path('css/storefront-fonts.css')) }}">
    @viteReactRefresh
    @vite(['resources/css/storefront-entry.css', 'resources/js/storefront.tsx'])
    @unless(request()->is('admin', 'admin/*'))
        @include('components.storefront-backdrop')
    @endunless
    @inertiaHead
    @if(!$__inertiaSsrResponse && in_array($page['component'] ?? '', ['home', 'catalog/index', 'products/show', 'services/index', 'services/directions', 'services/direction', 'services/category', 'services/show', 'blog/index', 'blog/show', 'page', 'delivery', 'about']))
        <title data-inertia="">{{ $page['props']['seoTitle'] ?? $page['props']['title'] ?? 'Алтех' }} — Алтех</title>
        <meta data-inertia="" name="description" content="{{ $page['props']['description'] ?? '' }}">
        <meta data-inertia="" property="og:type" content="website">
        <meta data-inertia="" property="og:site_name" content="Алтех">
        <meta data-inertia="" property="og:title" content="{{ $page['props']['seoTitle'] ?? $page['props']['title'] ?? 'Алтех' }}">
        <meta data-inertia="" property="og:description" content="{{ $page['props']['description'] ?? '' }}">
        <meta data-inertia="" property="og:url" content="{{ $page['props']['canonicalUrl'] }}">
        <link data-inertia="" rel="canonical" href="{{ $page['props']['canonicalUrl'] }}">
        @if(!empty($page['props']['structuredData']))
        <script data-inertia="" type="application/ld+json">{!! json_encode($page['props']['structuredData'] ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
        @endif
    @endif
    <script defer src="{{ asset('js/legal-navigation.js') }}?v={{ filemtime(public_path('js/legal-navigation.js')) }}"></script>
</head>
<body @unless(request()->is('admin', 'admin/*')) class="storefront-public-page" @endunless>
    @if(!$__inertiaSsrResponse && in_array($page['component'] ?? '', ['home', 'catalog/index', 'products/show', 'services/index', 'services/directions', 'services/direction', 'services/category', 'services/show', 'blog/index', 'blog/show', 'page', 'delivery', 'about']))
        <script data-page="app" type="application/json">{!! json_encode($page, JSON_HEX_TAG) !!}</script>
        <div id="app" data-server-fallback>
            <div data-fallback-content class="storefront-fallback">
            @if($page['component'] === 'products/show')
                <main>@include('frontend.products.content', ['item' => $page['props']['product']])</main>
            @else
                @include('frontend.search-content')
            @endif
            </div>
        </div>
    @else
        @inertia
    @endif
    @production
        @include('components.storefront-analytics')
    @endproduction
</body>
</html>


