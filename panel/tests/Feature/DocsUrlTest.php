<?php

use App\Support\Docs\DocsUrl;
use Illuminate\Routing\RouteCollection;

test('docs links use the local docs route, the configured docs base, or a local path', function () {
    $router = app('router');
    $routes = $router->getRoutes();

    if ($router->has('docs.index')) {
        expect(DocsUrl::home())->toBe(route('docs.index'));
    }

    if ($router->has('docs.show')) {
        expect(DocsUrl::page('guides', 'api'))->toBe(route('docs.show', ['guides', 'api']));
    }

    $router->setRoutes(new RouteCollection);
    try {
        config(['athelnos.docs_url' => null]);
        expect(DocsUrl::page('guides', 'api'))->toBe(url('/docs/guides/api'));

        config(['athelnos.docs_url' => 'https://docs.example.test/']);
        expect(DocsUrl::page('guides', 'api'))->toBe('https://docs.example.test/guides/api');
    } finally {
        $router->setRoutes($routes);
    }
});
