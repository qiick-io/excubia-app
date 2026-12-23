<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PersonalDataExportService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The operator's answer to an access or portability request (#608, GDPR Art. 15 / 20) for a
 * person who cannot sign in: the same document as Settings → Profile → Export my data, printed
 * as JSON on stdout for the operator to redirect into a file. Audited like the profile export.
 */
class ExportPersonalDataCommand extends Command
{
    protected $signature = 'excubia:export-personal-data {user : The email or public id of the user}';

    protected $description = 'Export one user\'s personal data as JSON (GDPR access and portability)';

    public function handle(PersonalDataExportService $exports): int
    {
        $identifier = (string) $this->argument('user');
        $user = User::query()->where(Str::isUuid($identifier) ? 'public_id' : 'email', $identifier)->first();

        if (! $user instanceof User) {
            $this->components->error('No such user.');

            return self::FAILURE;
        }

        $this->output->writeln(json_encode($exports->export($user, 'cli'), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
