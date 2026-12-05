<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    {{-- Keep font URLs on the application origin, including while Vite serves CSS. --}}
    <link rel="preload" href="/fonts/geist/regular.ttf" as="font" type="font/ttf" crossorigin>
    <link rel="preload" href="/fonts/geist/medium.ttf" as="font" type="font/ttf" crossorigin>
    <link rel="preload" href="/fonts/geist/semibold.ttf" as="font" type="font/ttf" crossorigin>
    <link rel="stylesheet" href="/css/admin-fonts.css">
    <script>try { if (localStorage.getItem('admin-theme') === 'dark') document.documentElement.classList.add('dark'); } catch (e) {}</script>
    @viteReactRefresh
    @vite(['resources/css/admin.css', 'resources/js/admin.tsx'])
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
