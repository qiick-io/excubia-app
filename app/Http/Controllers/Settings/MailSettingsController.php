<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Instance → Mail: SMTP and sender are still read from the install `.env`.
 *
 * The page is required by the fleet settings map; until a writable form lands it
 * shows the shared empty state and the configured from address.
 */
class MailSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/mail', [
            'mailer' => (string) config('mail.default'),
            'fromAddress' => (string) config('mail.from.address'),
            'fromName' => (string) config('mail.from.name'),
        ]);
    }
}
