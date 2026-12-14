<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Builds the shareable “Ask your AI” prompt for connecting a Laravel project to Excubia.
 *
 * The push token stays on the operator surface and must never appear in this text: the agent
 * installs the package, sets non-secret env keys and the scheduler, then asks the operator to
 * paste `EXCUBIA_APP_TOKEN` from the dialog and to run one push so the project page shows a report.
 */
class ProjectSetupPromptService
{
    public const COMPOSER_REQUIRE = 'composer require qiick/excubia-core:^1.0@beta';

    public const SCHEDULE_LINE = "Schedule::command('excubia:push')->daily();";

    /**
     * @return non-empty-string
     */
    public function forMonitoredProject(string $projectName, string $appUrl): string
    {
        $trimmedUrl = rtrim($appUrl, '/');
        $composerRequire = self::COMPOSER_REQUIRE;
        $scheduleLine = self::SCHEDULE_LINE;

        return <<<PROMPT
Connect the Laravel project “{$projectName}” to this Excubia instance so it can send health reports.

Do this in the project's own repository (not inside Excubia):

1. Install the client: `{$composerRequire}`
2. In the project's `.env`, set `EXCUBIA_APP_URL={$trimmedUrl}`. Set `EXCUBIA_APP_TOKEN` to the push token shown once in the Excubia UI (ask the operator to paste it; never invent or log the token).
3. Optional `excubia.json` at the project root to turn on runtime monitoring and exception capture (see the Excubia docs). Defaults work without visiting Settings.
4. Add this line to `routes/console.php` (or the app's scheduler registration): `{$scheduleLine}`
5. Verify: run `php artisan excubia:push` once in the project. Then open the project page in Excubia (not Settings) and confirm the first report arrived.

Keep secrets out of shared transcripts. Report only whether the push succeeded and the project page shows a report.
PROMPT;
    }
}
