<?php

use Illuminate\Support\Facades\File;

/**
 * Every third-party script or stylesheet in a Blade view, as [view, tag].
 *
 * @return list<array{0: string, 1: string}>
 */
function cdnAssetTags(): array
{
    $tags = [];

    foreach (File::allFiles(resource_path('views')) as $file) {
        preg_match_all('/<(?:script|link)\b[^>]*\b(?:src|href)="https?:\/\/[^"]+"[^>]*>/s', $file->getContents(), $matches);

        foreach ($matches[0] as $tag) {
            $tags[] = [$file->getRelativePathname(), preg_replace('/\s+/', ' ', $tag)];
        }
    }

    return $tags;
}

it('loads every CDN script and stylesheet at an exact version with subresource integrity', function () {
    $checked = 0;

    foreach (cdnAssetTags() as [$view, $tag]) {
        // Breeze's font stylesheet differs per browser, so it cannot carry a fixed hash; it runs no script.
        if (str_contains($tag, 'fonts.bunny.net')) {
            continue;
        }

        preg_match('/(?:src|href)="([^"]+)"/', $tag, $url);

        expect($url[1])->toMatch('/@\d+\.\d+\.\d+\/|\/xlsx-\d+\.\d+\.\d+\//', "{$view}: unpinned {$url[1]}")
            ->and($tag)->toMatch('/integrity="sha384-[A-Za-z0-9+\/]{64}"/', "{$view}: no integrity on {$url[1]}")
            ->and($tag)->toContain('crossorigin="anonymous"');
        $checked++;
    }

    expect($checked)->toBeGreaterThan(30);
});

it('uses only the reviewed export library versions', function () {
    $urls = collect(cdnAssetTags())->map(fn (array $asset): string => $asset[1]);

    expect($urls->filter(fn (string $tag): bool => str_contains($tag, 'jspdf')))
        ->each->toMatch('/jspdf@4\.2\.1\/|jspdf-autotable@5\.0\.9\//')
        ->and($urls->filter(fn (string $tag): bool => str_contains($tag, 'xlsx')))
        ->each->toContain('https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js')
        ->and($urls->filter(fn (string $tag): bool => str_contains($tag, 'unpkg.com/@phosphor-icons')))->toBeEmpty();
});
