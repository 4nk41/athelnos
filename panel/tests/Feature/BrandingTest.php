<?php

test('the app head links the monochrome favicon set and manifest with a cache-busting version', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    expect($html)
        ->toContain('<link rel="icon" href="/favicon.ico?v=8" sizes="any">')
        ->toContain('<link rel="icon" href="/favicon.svg?v=8" type="image/svg+xml">')
        ->toContain('<link rel="icon" href="/favicon.png?v=8" sizes="64x64" type="image/png">')
        ->toContain('<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=8" sizes="180x180">')
        ->toContain('<link rel="manifest" href="/site.webmanifest?v=8">');
});

test('the shipped icon set and manifest use the black-and-white AthelnOS mark', function () {
    $manifest = json_decode((string) file_get_contents(public_path('site.webmanifest')), true);

    expect($manifest)->toBeArray()
        ->and($manifest['theme_color'] ?? null)->toBe('#000000')
        ->and($manifest['background_color'] ?? null)->toBe('#000000')
        ->and($manifest['icons'] ?? [])->toHaveCount(2)
        ->and($manifest['icons'][0]['src'] ?? null)->toBe('/favicon-192x192.png?v=8')
        ->and($manifest['icons'][1]['src'] ?? null)->toBe('/favicon-512x512.png?v=8');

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
            ->toContain('d="M25 8h14l17 48H44L32 18 20 56H8Z"')
            ->not->toContain('#5CE6A0')
            ->not->toContain('#F59E0B');
    }
});

test('the raster icon set is pure black and white with the mark centred on black', function () {
    $files = [
        'favicon.png' => 64,
        'favicon-local.png' => 64,
        'apple-touch-icon.png' => 180,
        'apple-touch-icon-local.png' => 180,
        'favicon-192x192.png' => 192,
        'favicon-512x512.png' => 512,
    ];

    foreach ($files as $file => $size) {
        $image = imagecreatefrompng(public_path($file));

        expect(imagesx($image))->toBe($size)
            ->and(imagesy($image))->toBe($size);

        foreach ([[0, 0], [$size - 1, 0], [0, $size - 1], [$size - 1, $size - 1]] as [$x, $y]) {
            $rgb = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            expect([$rgb['red'], $rgb['green'], $rgb['blue']])->toBe([0, 0, 0]);
        }

        $top = imagecolorsforindex($image, imagecolorat($image, intdiv($size, 2), intdiv($size * 10, 64)));
        expect([$top['red'], $top['green'], $top['blue']])->toBe([255, 255, 255]);

        for ($y = 0; $y < $size; $y += max(1, intdiv($size, 24))) {
            for ($x = 0; $x < $size; $x += max(1, intdiv($size, 24))) {
                $rgb = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                expect($rgb['red'])->toBe($rgb['green'])->toBe($rgb['blue']);
            }
        }
    }

    expect(getimagesize(public_path('favicon.ico')))->toBeArray()
        ->and(getimagesize(public_path('favicon.ico'))[2])->toBe(IMAGETYPE_ICO);
});
