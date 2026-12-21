<?php

declare(strict_types=1);

use App\Actions\SaveBrandingFilesAction;
use App\Services\SettingsRepositoryService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Transactional mail headers must show a public HTTPS PNG or JPEG: Gmail, Apple Mail
 * and Outlook skip SVG, WebP, relative URLs and a missing branding file after a reset.
 */
function renderTransactionalMailHtml(): string
{
    return (new MailMessage)->line('Mail logo check')->render()->toHtml();
}

function brandingDiskName(): string
{
    return is_string(config('excubia.files_disk')) && config('excubia.files_disk') !== ''
        ? config('excubia.files_disk')
        : SaveBrandingFilesAction::DEFAULT_DISK;
}

test('transactional mail shows the shipped PNG logo when no logo is stored', function () {
    config(['app.url' => 'http://excubia.test']);

    $html = renderTransactionalMailHtml();

    expect($html)
        ->toContain('class="logo"')
        ->toContain('https://excubia.test/apple-touch-icon.png')
        ->toContain('height: auto')
        ->toContain('max-height: 75px')
        ->toContain('max-width: 180px')
        ->not->toContain('width="75"')
        ->not->toContain('laravel.com/img/notification-logo');
});

test('transactional mail uses an uploaded PNG or JPEG logo that is still on disk', function () {
    config(['app.url' => 'https://excubia.test']);
    URL::forceRootUrl('http://internal.excubia');
    Storage::fake(brandingDiskName());
    Storage::disk(brandingDiskName())->put('branding/logo.png', 'png-bytes');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.png']);

    $html = renderTransactionalMailHtml();

    expect($html)
        ->toContain('class="logo"')
        ->toContain('https://excubia.test/branding/logo')
        ->not->toContain('internal.excubia')
        ->not->toContain('/apple-touch-icon.png');

    Storage::disk(brandingDiskName())->put('branding/logo.jpg', 'jpeg-bytes');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.jpg']);

    expect(renderTransactionalMailHtml())
        ->toContain('https://excubia.test/branding/logo')
        ->not->toContain('internal.excubia')
        ->not->toContain('/apple-touch-icon.png');
});

test('transactional mail falls back to the shipped PNG when the stored logo is WebP, SVG or missing', function () {
    Storage::fake(brandingDiskName());
    Storage::disk(brandingDiskName())->put('branding/logo.webp', 'webp-bytes');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.webp']);

    expect(renderTransactionalMailHtml())->toContain('/apple-touch-icon.png');

    Storage::disk(brandingDiskName())->put('branding/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/logo.svg']);

    expect(renderTransactionalMailHtml())->toContain('/apple-touch-icon.png');

    app(SettingsRepositoryService::class)->setMany(['project_logo' => 'branding/missing.png']);

    expect(renderTransactionalMailHtml())->toContain('/apple-touch-icon.png');
});
