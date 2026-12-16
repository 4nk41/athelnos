<?php

test('the app head links the monochrome favicon set and manifest with a cache-busting version', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    expect($html)
        ->toContain('<link rel="icon" href="/favicon.ico?v=7" sizes="any">')
        ->toContain('<link rel="icon" href="/favicon.svg?v=7" type="image/svg+xml">')
        ->toContain('<link rel="icon" href="/favicon.png?v=7" sizes="64x64" type="image/png">')
        ->toContain('<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=7" sizes="180x180">')
        ->toContain('<link rel="manifest" href="/site.webmanifest?v=7">');
});

test('the shipped icon set and manifest use the black-and-white AthelnOS mark', function () {
    $manifest = json_decode((string) file_get_contents(public_path('site.webmanifest')), true);

    expect($manifest)->toBeArray()
        ->and($manifest['theme_color'] ?? null)->toBe('#000000')
        ->and($manifest['background_color'] ?? null)->toBe('#000000')
        ->and($manifest['icons'] ?? [])->toHaveCount(2);

    foreach ([
        'favicon.ico',
        'favicon.svg',
        'favicon.png',
        'favicon-local.svg',
        'favicon-local.png',
        'apple-touch-icon.png',
        'apple-touch-icon-local.png',
        'favicon-192x192.png',
        'favicon-512x512.png',
        'site.webmanifest',
    ] as $file) {
        expect(public_path($file))->toBeFile();
    }

    foreach (['favicon.svg', 'favicon-local.svg'] as $svg) {
        $contents = (string) file_get_contents(public_path($svg));

        expect($contents)->toContain('fill="#000000"')
            ->toContain('fill="#ffffff"')
            ->not->toContain('#5CE6A0')
            ->not->toContain('#F59E0B');
    }
});
