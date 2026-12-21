<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Project;
use App\Services\SettingsRepositoryService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Removes obsolete vector uploads, including files still reachable through the public
 * storage symlink after an operator moved the application to a different files disk.
 */
final class PurgeLegacyBrandingImagesAction
{
    /** @var list<string> */
    private const array LEGACY_EXTENSIONS = ['svg', 'svgz'];

    public function __construct(private SettingsRepositoryService $settings) {}

    /** @throws RuntimeException if a legacy asset cannot be deleted */
    public function execute(): void
    {
        $this->purge(SaveProjectLogoAction::DIRECTORY, SaveProjectLogoAction::disk(), SaveProjectLogoAction::DEFAULT_DISK);
        $this->purge(SaveBrandingFilesAction::DIRECTORY, SaveBrandingFilesAction::disk(), SaveBrandingFilesAction::DEFAULT_DISK);

        Project::query()
            ->whereRaw('(LOWER(logo_path) LIKE ? OR LOWER(logo_path) LIKE ?)', ['%.svg', '%.svgz'])
            ->update(['logo_path' => null]);

        $current = $this->settings->all();
        $cleared = [];

        foreach (SettingsRepositoryService::BRANDING_ASSETS as $field) {
            if (self::isLegacyImage($current[$field] ?? null)) {
                $cleared[$field] = null;
            }
        }

        if ($cleared !== []) {
            $this->settings->setMany($cleared);
        }
    }

    private function purge(string $directory, Filesystem $configuredDisk, string $defaultDiskName): void
    {
        $defaultDisk = Storage::disk($defaultDiskName);
        $disks = $configuredDisk === $defaultDisk ? [$defaultDisk] : [$defaultDisk, $configuredDisk];

        foreach ($disks as $disk) {
            foreach ($disk->allFiles($directory) as $path) {
                if (self::isLegacyImage($path) && ! $disk->delete($path)) {
                    throw new RuntimeException("Unable to remove the obsolete SVG branding asset {$path}.");
                }
            }
        }
    }

    private static function isLegacyImage(mixed $path): bool
    {
        return is_string($path) && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::LEGACY_EXTENSIONS, true);
    }
}
