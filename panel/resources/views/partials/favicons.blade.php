@php($faviconVersion = '8')
@if (app()->environment('local'))
    <link rel="icon" href="/favicon-local.png?v={{ $faviconVersion }}" sizes="64x64" type="image/png">
    <link rel="icon" href="/favicon-local.svg?v={{ $faviconVersion }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon-local.png?v={{ $faviconVersion }}" sizes="180x180">
@else
    <link rel="icon" href="/favicon.ico?v={{ $faviconVersion }}" sizes="any">
    <link rel="icon" href="/favicon.svg?v={{ $faviconVersion }}" type="image/svg+xml">
    <link rel="icon" href="/favicon.png?v={{ $faviconVersion }}" sizes="64x64" type="image/png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png?v={{ $faviconVersion }}" sizes="180x180">
@endif
<link rel="manifest" href="/site.webmanifest?v={{ $faviconVersion }}">
