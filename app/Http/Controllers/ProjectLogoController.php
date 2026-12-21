<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\SaveProjectLogoAction;
use App\Models\Project;
use App\Rules\BrandingImageRule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Qiick\HttpBasics\Security\SecurityHeaderBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a project's uploaded logo (#287) to the people who may see the project. The type follows
 * the validated stored extension. The file is streamed from the files disk
 * (#312), so a private bucket works: no bucket URL ever reaches the browser.
 */
class ProjectLogoController extends Controller
{
    public const string IMAGE_CONTENT_SECURITY_POLICY = "default-src 'none'; style-src 'unsafe-inline'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; sandbox";

    public function show(Request $request, Project $project): StreamedResponse
    {
        Gate::authorize('view', $project);

        $path = $project->logo_path;
        $contentType = BrandingImageRule::contentTypeForPath($path);
        $disk = SaveProjectLogoAction::disk();
        abort_unless($path !== null && $contentType !== null && $disk->exists($path), 404);

        $request->attributes->set(SecurityHeaderBuilder::KEEP_RESPONSE_CSP_ATTRIBUTE, true);

        return $disk->response($path, null, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::IMAGE_CONTENT_SECURITY_POLICY,
        ]);
    }
}
