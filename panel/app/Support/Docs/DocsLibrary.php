<?php

namespace App\Support\Docs;

use Illuminate\Support\Str;

final class DocsLibrary
{
    /**
     * @var array<string, array{label: string, directories: list<string>}>
     */
    private const SECTIONS = [
        'guides' => ['label' => 'Guides', 'directories' => ['docs']],
        'reference' => ['label' => 'Reference', 'directories' => ['docs/reference']],
        'daemon' => ['label' => 'Daemon', 'directories' => ['docs/daemon', '../daemon/docs']],
    ];

    /**
     * @return list<array{key: string, label: string, pages: list<array{slug: string, title: string, url: string}>}>
     */
    public function index(): array
    {
        $sections = [];

        foreach (self::SECTIONS as $key => $section) {
            $directory = $this->directory($section['directories']);

            if ($directory === null) {
                continue;
            }

            $pages = [];

            foreach ($this->files($directory) as $file) {
                $slug = basename($file, '.md');

                $pages[] = [
                    'slug' => $slug,
                    'title' => $this->title($file, $slug),
                    'url' => route('docs.show', [$key, $slug], false),
                ];
            }

            $sections[] = [
                'key' => $key,
                'label' => $section['label'],
                'pages' => $pages,
            ];
        }

        return $sections;
    }

    /**
     * @return array{title: string, markdown: string}|null
     */
    public function find(string $section, string $page): ?array
    {
        $definition = self::SECTIONS[$section] ?? null;
        $directory = $definition === null ? null : $this->directory($definition['directories']);

        if ($directory === null) {
            return null;
        }

        $file = realpath($directory.'/'.$page.'.md');

        if ($file === false || dirname($file) !== $directory || ! is_file($file)) {
            return null;
        }

        $markdown = file_get_contents($file);

        if ($markdown === false) {
            return null;
        }

        return [
            'title' => $this->title($file, $page),
            'markdown' => $markdown,
        ];
    }

    /** @param  list<string>  $directories */
    private function directory(array $directories): ?string
    {
        foreach ($directories as $directory) {
            $path = realpath(base_path($directory));

            if ($path !== false && is_dir($path)) {
                return $path;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function files(string $directory): array
    {
        $files = glob($directory.'/*.md') ?: [];
        sort($files);

        return $files;
    }

    private function title(string $file, string $slug): string
    {
        $contents = file_get_contents($file, false, null, 0, 4096);
        $contents = $contents === false ? '' : $contents;

        if (preg_match('/^#\s+(.+?)\s*$/m', $contents, $matches) === 1) {
            return trim($matches[1]);
        }

        return Str::headline($slug);
    }
}
