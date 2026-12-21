<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\PurgeLegacyBrandingImagesAction;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/** Runs the shared upgrade cleanup during container startup after the schema is ready. */
#[AsCommand(name: 'excubia:purge-legacy-branding')]
final class PurgeLegacyBrandingImagesCommand extends Command
{
    protected $signature = 'excubia:purge-legacy-branding';

    protected $description = 'Remove legacy SVG branding files and clear their references';

    public function handle(PurgeLegacyBrandingImagesAction $purgeLegacyBranding): int
    {
        $purgeLegacyBranding->execute();

        return self::SUCCESS;
    }
}
