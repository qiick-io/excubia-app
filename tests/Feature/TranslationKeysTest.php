<?php

declare(strict_types=1);

it('defines every translation key the interface asks for', function () {
    $flatten = function (array $messages, string $prefix = '') use (&$flatten): array {
        $keys = [];

        foreach ($messages as $key => $value) {
            $keys = is_array($value) ? [...$keys, ...$flatten($value, $prefix.$key.'.')] : [...$keys, $prefix.$key];
        }

        return $keys;
    };
    $defined = $flatten(json_decode((string) file_get_contents(resource_path('js/locales/en.json')), true, flags: JSON_THROW_ON_ERROR));
    $missing = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'))) as $file) {
        if (! $file->isFile() || preg_match('/\.tsx?$/', $file->getFilename()) !== 1) {
            continue;
        }

        // Static keys only: t('a.b.c'). Keys built at run time end with a dot and are skipped.
        preg_match_all('/\bt\(\s*[\'"]([A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+)[\'"]/', (string) file_get_contents($file->getPathname()), $matches);

        foreach ($matches[1] as $key) {
            $hasPlural = array_filter($defined, fn (string $known): bool => str_starts_with($known, $key.'_')) !== [];

            if (! in_array($key, $defined, true) && ! $hasPlural) {
                $missing[$key] = str_replace(resource_path('js').'/', '', $file->getPathname());
            }
        }
    }

    expect($missing)->toBe([]);
});
