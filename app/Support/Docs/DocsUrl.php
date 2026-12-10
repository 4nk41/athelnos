<?php

namespace App\Support\Docs;

use Illuminate\Support\Facades\Route;

final class DocsUrl
{
    public static function home(): string
    {
        return Route::has('docs.index') ? rtrim(route('docs.index'), '/') : self::base();
    }

    public static function page(string $section, string $page): string
    {
        return Route::has('docs.show')
            ? route('docs.show', [$section, $page])
            : self::base().'/'.rawurlencode($section).'/'.rawurlencode($page);
    }

    private static function base(): string
    {
        $configured = config('athelnos.docs_url');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }

        return rtrim(url('/docs'), '/');
    }
}
