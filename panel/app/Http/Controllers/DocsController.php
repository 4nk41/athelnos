<?php

namespace App\Http\Controllers;

use App\Support\Docs\DocsLibrary;
use App\Support\Docs\DocsMarkdown;
use Inertia\Inertia;
use Inertia\Response;

final class DocsController extends Controller
{
    public function __construct(private readonly DocsLibrary $docs) {}

    public function index(): Response
    {
        return Inertia::render('docs/Show', [
            'sections' => $this->docs->index(),
            'doc' => null,
        ]);
    }

    public function show(string $section, string $page): Response
    {
        $doc = $this->docs->find($section, $page);

        if ($doc === null) {
            abort(404);
        }

        return Inertia::render('docs/Show', [
            'sections' => $this->docs->index(),
            'doc' => [
                'section' => $section,
                'slug' => $page,
                'title' => $doc['title'],
                'url' => route('docs.show', [$section, $page], false),
                'html' => DocsMarkdown::render($this->rewriteLinks($doc['markdown'], $section)),
            ],
        ]);
    }

    private function rewriteLinks(string $markdown, string $section): string
    {
        return preg_replace_callback(
            '/\]\((?:\.\/)?([a-z0-9]+(?:-[a-z0-9]+)*)\.md(#[^)\s]+)?\)/',
            static function (array $matches) use ($section): string {
                $url = route('docs.show', [$section, (string) $matches[1]], false);

                return ']('.$url.(string) ($matches[2] ?? '').')';
            },
            $markdown,
        ) ?? $markdown;
    }
}
