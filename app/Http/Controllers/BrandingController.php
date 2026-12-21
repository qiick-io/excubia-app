<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\SaveBrandingFilesAction;
use App\Rules\BrandingImageRule;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Security\SecurityHeaderBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the uploaded logo, dark logo and favicon (Settings → Appearance). Public: the login
 * page and the favicon need them before sign-in. The URL carries the file name, so browsers
 * may cache it for a long time. Uploads are limited to images by UpdateAppearanceSettingsRequest.
 * The file is streamed from the files disk (#312), so a private bucket works: no bucket URL
 * ever reaches the browser. The type follows the stored extension, never the disk's guess.
 */
class BrandingController extends Controller
{
    public function show(Request $request, string $asset, SettingsRepositoryService $settings): StreamedResponse
    {
        abort_unless(array_key_exists($asset, SettingsRepositoryService::BRANDING_ASSETS), 404);

        $path = $settings->all()[SettingsRepositoryService::BRANDING_ASSETS[$asset]] ?? null;
        $contentType = BrandingImageRule::contentTypeForPath(is_string($path) ? $path : null);
        $disk = SaveBrandingFilesAction::disk();

        abort_unless(is_string($path) && $contentType !== null && $disk->exists($path), 404);

        $request->attributes->set(SecurityHeaderBuilder::KEEP_RESPONSE_CSP_ATTRIBUTE, true);

        return $disk->response($path, null, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => ProjectLogoController::IMAGE_CONTENT_SECURITY_POLICY,
        ]);
    }
}
