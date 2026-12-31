<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\PreserveLegacyMcpOAuthOptOutsAction;
use App\Actions\PurgeLegacyBrandingImagesAction;
use App\Services\SystemHealthService;
use App\Services\Upgrade\LegacyAuditChainCheckpointService;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use App\Services\Upgrade\UpgradeGitService;
use App\Services\UserIdentifierDatesService;
use App\Traits\EnsuresFreshConfigurationForUpgradeTrait;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Safe automated subset of an Excubia upgrade (migrate, permission and system project sync,
 * the qiick packages' checks, cache clear, queue restart), as externa-core's `externa:upgrade`.
 *
 * Clears any on-disk configuration cache first (fleet F35 / app-ui #301) and never rebuilds
 * `config:cache` — the deploy pipeline's `optimize` / `config:cache` does that. Optionally
 * opt-in to git sync from the official upstream remote before those steps. Does not run
 * composer/npm — operators still install deps after code lands. See /docs/upgrade.
 */
#[AsCommand(name: 'excubia:upgrade')]
class UpgradeCommand extends Command
{
    use EnsuresFreshConfigurationForUpgradeTrait;

    public const UPSTREAM_REMOTE = 'upstream';

    public const UPSTREAM_URL = 'https://github.com/qiick-io/excubia-app.git';

    /**
     * The qiick packages' deploy checks (fleet convention F2), run after the migrations: each
     * validates its config and schema and exits non-zero on a broken deploy. The Docker
     * entrypoint runs the same list. Outbound validates after its separate data cutover.
     */
    public const PACKAGE_CHECKS = ['access:check', 'api-keys:check', 'oidc:check', 'http-basics:check', 'audit:check', 'settings:check', 'ai-conversations:check', 'mcp-oauth:check'];

    protected $signature = 'excubia:upgrade
        {--force : Allow production APP_ENV and/or a dirty git working tree}
        {--no-migrate : Skip php artisan migrate --force}
        {--no-permissions : Skip the permission and system project sync}
        {--sync-upstream= : Opt-in: fetch official upstream and merge a release tag (e.g. v1.0.0). WARNING: may overwrite customized files}
        {--dry-run : With --sync-upstream: list files that would change; do not merge or migrate}
        {--yes : Skip confirmation when applying --sync-upstream}';

    protected $description = 'Run post-fetch upgrade steps (migrate, permission sync, package checks, queue restart); optional opt-in --sync-upstream';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $syncTag = $this->normalizedSyncTag();
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun && $syncTag === null) {
            $this->error('--dry-run requires --sync-upstream=vX.Y.Z.');

            return self::FAILURE;
        }

        if ($this->syncFlagPresentWithoutTag()) {
            $this->error('Pass a release tag: --sync-upstream=vX.Y.Z');

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $force) {
            $this->error('Refusing to run in production without --force.');

            return self::FAILURE;
        }

        if ($syncTag !== null) {
            $sync = $this->syncFromUpstream($syncTag, $dryRun, $force);
            if ($sync !== self::SUCCESS) {
                return $sync;
            }
            if ($dryRun) {
                return self::SUCCESS;
            }
        } elseif ($this->gitTreeIsDirty() && ! $force) {
            $this->error('Git working tree is dirty. Commit/stash changes, or pass --force.');

            return self::FAILURE;
        }

        // After the code is final (--sync-upstream may change configuration files): never trust
        // a config cache this process did not build (F35). Caching stays with the deploy pipeline.
        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            return $exitCode;
        }

        $this->warn('excubia:upgrade does not run composer or npm.');
        $this->line('After code is on the target release:');
        $this->line('  composer install --no-dev --optimize-autoloader');
        $this->line('  npm ci && npm run build');
        $this->newLine();

        if (! $this->option('no-migrate')) {
            if ($this->hasLegacySettingsData()) {
                $this->error('This release adopts qiick/laravel-settings and reshapes the settings table (pre-1.0).');
                $this->error('A database that still has the old settings rows cannot be upgraded in place.');
                $this->line('Back up, note the settings you will re-enter, and start on a fresh empty database.');
                $this->line('See CHANGELOG.md and docs/self-hosting.md (Upgrades, before 1.0.0).');

                return self::FAILURE;
            }

            $this->info('Running migrate --force…');
            $code = $this->call('migrate', ['--force' => true]);
            if ($code !== self::SUCCESS) {
                return $code;
            }
        }

        $legacyVariables = LegacyMcpOAuthEnvironmentService::presentVariables();

        if ($legacyVariables !== []) {
            app(PreserveLegacyMcpOAuthOptOutsAction::class)->execute(LegacyMcpOAuthEnvironmentService::optOuts());
            $this->info('Legacy MCP OAuth opt-outs are preserved in Settings. Remove '.implode(', ', $legacyVariables).' before booting the application.');
        }

        // Settings secrets move to the v3 envelope (OIDC client secret, notifier tokens).
        $this->info('Running settings:reencrypt…');
        $code = $this->call('settings:reencrypt');
        if ($code !== self::SUCCESS) {
            return $code;
        }

        // The rc.1 migration already wrote legacy_chain_checkpoint when it cleared seals;
        // this step reseals and verifies (and checkpoints only if migrate was skipped).
        $this->info('Resealing the audit chain after the legacy checkpoint…');

        try {
            $pendingAuditReviews = app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand();
            app(PurgeLegacyBrandingImagesAction::class)->execute();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        // New permissions and the built-in roles' defaults (SyncPermissionsAction), and the
        // system project if it is missing; both seeders are idempotent.
        if (! $this->option('no-permissions')) {
            foreach (['PermissionSeeder', 'SystemProjectSeeder'] as $seeder) {
                $this->info("Running db:seed --class={$seeder}…");
                $code = $this->call('db:seed', ['--class' => $seeder, '--force' => true]);
                if ($code !== self::SUCCESS) {
                    return $code;
                }
            }
        }

        // Before the package checks: mcp-oauth:check stops here when its own trigger was refused.
        $this->keepUserIdentifierDates(app(UserIdentifierDatesService::class));

        foreach (self::PACKAGE_CHECKS as $packageCheck) {
            $this->info("Running {$packageCheck}…");
            $code = $this->call($packageCheck);
            if ($code !== self::SUCCESS) {
                return $code;
            }
        }

        $code = $this->call('excubia:upgrade-outbound');
        if ($code !== self::SUCCESS) {
            return $code;
        }

        $this->warnAboutUntrustedHttpsProxy();

        $this->info('Clearing caches…');
        $this->call('optimize:clear');

        // Workers keep the old code in memory until they restart.
        $this->call('queue:restart');

        $this->newLine();
        $this->info('Automated subset done. Smoke: sign in, open the dashboard and one project.');
        $this->line('Full checklist: docs/self-hosting.md#upgrades');
        $this->printAuditReviewStep($pendingAuditReviews['reviews']);
        $this->printAuditInitialisationStep($pendingAuditReviews['initialisations']);

        return self::SUCCESS;
    }

    /**
     * Gaps left by purges of earlier releases verify only after a trusted review, which the
     * upgrade cannot do for the operator.
     *
     * @param  array<string, list<array{organisation_id: ?string, first_position: int, last_position: int, predates_retention_floors: bool}>>  $reviews
     */
    private function printAuditReviewStep(array $reviews): void
    {
        if ($reviews === []) {
            return;
        }

        $this->newLine();
        $this->warn('Review step: the audit chain has historical gaps that await review, and audit:verify fails until they are acknowledged.');

        foreach ($reviews as $chainName => $gaps) {
            foreach ($gaps as $gap) {
                $this->line("- chain {$chainName}: seal positions {$gap['first_position']}-{$gap['last_position']}");
            }
        }

        $this->line('1. Compare each range with the database snapshot, exports or purge records from before the upgrade.');
        $this->line('2. For each confirmed chain, acknowledge its gaps. Write the reason for your review between the first pair of empty quotes and your stored user ID between the second. The call is refused while the reason is empty:');

        foreach ($reviews as $gaps) {
            $organisationId = $gaps[0]['organisation_id'] ?? null;
            $organisationArgument = $organisationId === null ? 'null' : "'{$organisationId}'";
            $firstPositions = implode(', ', array_map(static fn (array $gap): int => $gap['first_position'], $gaps));
            $this->line("   php artisan tinker --execute=\"Qiick\\Audit\\Audit::acknowledgeHistoricalGaps({$organisationArgument}, [{$firstPositions}], '', App\\Models\\User::findOrFail(''));\"");
        }

        $this->line('3. Run php artisan audit:verify --json again: it must exit 0.');
    }

    /**
     * laravel-audit rc.17 records each chain the evidence migration or a late first seal signed,
     * and audit:verify exits 2 until a trusted review acknowledges it.
     *
     * @param  array<string, list<array{organisation_id: ?string, sequence: int, created_at: string}>>  $initialisations
     */
    private function printAuditInitialisationStep(array $initialisations): void
    {
        if ($initialisations === []) {
            return;
        }

        $this->newLine();
        $this->warn('Review step: audit chain initialisations await review, and audit:verify exits 2 until they are acknowledged.');

        foreach ($initialisations as $chainName => $records) {
            foreach ($records as $record) {
                $this->line("- chain {$chainName}: initialisation {$record['sequence']} recorded at {$record['created_at']}");
            }
        }

        $this->line('1. Compare each chain with the protected backups or exports from before the upgrade. Acknowledge only initialisations dated at this upgrade; treat any other as an incident.');
        $this->line('2. Acknowledge each one. Write the reason for your review between the first pair of empty quotes and your stored user ID between the second. The call is refused while the reason is empty:');

        foreach ($initialisations as $records) {
            foreach ($records as $record) {
                $organisationArgument = $record['organisation_id'] === null ? 'null' : "'{$record['organisation_id']}'";
                $this->line("   php artisan tinker --execute=\"Qiick\\Audit\\Audit::acknowledgeChainInitialisation({$organisationArgument}, {$record['sequence']}, '', App\\Models\\User::findOrFail(''));\"");
            }
        }

        $this->line('3. Run php artisan audit:verify --json again: it must exit 0.');
    }

    protected function upgradeCommandName(): string
    {
        return 'excubia:upgrade';
    }

    /**
     * @return list<string>
     */
    protected function upgradeRerunOptionNames(): array
    {
        return ['force', 'no-migrate', 'no-permissions'];
    }

    /**
     * qiick/laravel-http-basics sends HSTS only on requests the app sees as https. Behind a TLS
     * proxy that is only true when the proxy is trusted, so an https APP_URL without
     * TRUSTED_PROXIES (outside Laravel Cloud, whose load balancer the framework trusts) would
     * silently drop the header. A warning, not a failure: a proxy may send HSTS itself.
     */
    private function warnAboutUntrustedHttpsProxy(): void
    {
        $isHttpsSite = str_starts_with((string) config('app.url'), 'https://');
        $hasTrustedProxy = trim((string) config('excubia.trusted_proxies')) !== '' || laravel_cloud();

        if ($isHttpsSite && ! $hasTrustedProxy && (int) config('http-basics.security.hsts.max_age_seconds') > 0) {
            $this->warn('APP_URL is https but TRUSTED_PROXIES is empty: behind a TLS proxy requests look like http, so no Strict-Transport-Security is sent. Set TRUSTED_PROXIES to the proxy.');
        }
    }

    /**
     * Tries again after the migration was refused or interrupted. A warning, not a failure: the export
     * then leaves the entries out. With --no-migrate the columns and table can still be missing.
     */
    private function keepUserIdentifierDates(UserIdentifierDatesService $dates): void
    {
        if (Schema::hasTable(UserIdentifierDatesService::INSTALLATIONS_TABLE) && ! $dates->isKept() && ! $dates->install()) {
            $this->warn(UserIdentifierDatesService::DENIED_MESSAGE);
        }
    }

    /**
     * @return self::SUCCESS|self::FAILURE
     */
    private function syncFromUpstream(string $tag, bool $dryRun, bool $force): int
    {
        $this->warn('WARNING: --sync-upstream may overwrite customized app files and can fail on heavy forks.');
        $this->line('Prefer a clean tree, backup first, and resolve conflicts manually if merge stops.');
        $this->newLine();

        if (! $this->isGitRepo()) {
            $this->error('Refusing --sync-upstream: not a git repository. Clone or init git, or merge upstream by hand.');

            return self::FAILURE;
        }

        if ($this->gitTreeIsDirty() && ! $force) {
            $this->error('Git working tree is dirty. Commit/stash changes, or pass --force (not recommended with --sync-upstream).');

            return self::FAILURE;
        }

        if (! $this->ensureUpstreamRemote()) {
            return self::FAILURE;
        }

        $fetch = $this->git(['fetch', '--tags', self::UPSTREAM_REMOTE]);
        if (! $fetch->successful()) {
            $this->error('git fetch failed: '.trim($fetch->errorOutput() ?: $fetch->output()));

            return self::FAILURE;
        }

        $verify = $this->git(['rev-parse', '--verify', 'refs/tags/'.$tag]);
        if (! $verify->successful()) {
            $this->error("Tag not found after fetch: {$tag} (expected refs/tags/{$tag} on ".self::UPSTREAM_REMOTE.').');

            return self::FAILURE;
        }

        $mergeBase = $this->git(['merge-base', 'HEAD', $tag]);
        $hasSharedHistory = $mergeBase->successful() && trim($mergeBase->output()) !== '';

        if (! $hasSharedHistory && $mergeBase->exitCode() !== 1) {
            $this->error('Could not compute the merge base of HEAD and '.$tag.': '.trim($mergeBase->errorOutput() ?: $mergeBase->output()));

            return self::FAILURE;
        }

        $installedTag = null;

        if (! $hasSharedHistory) {
            $installedTag = $this->installedVersionTag();

            if ($installedTag === null) {
                return self::FAILURE;
            }

            $this->explainHistoryLink($installedTag, $dryRun);
        }

        // Once the histories are linked at the installed tag, the merge brings exactly what
        // upstream changed between that tag and the target, so that is the diff to preview.
        $diffBase = $installedTag ?? 'HEAD';
        $diff = $this->git(['diff', '--name-status', $diffBase, $tag]);
        if (! $diff->successful()) {
            $this->error('Could not diff '.$diffBase.'..'.$tag.': '.trim($diff->errorOutput() ?: $diff->output()));

            return self::FAILURE;
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", $diff->output()))));
        $count = count($lines);

        if ($count === 0) {
            $this->info("No file differences between {$diffBase} and {$tag}.");
        } else {
            $this->info("{$count} file(s) would change relative to {$tag}:");
            foreach ($lines as $line) {
                $this->line('  '.$line);
            }
        }

        if ($dryRun) {
            $this->newLine();
            $this->info('Dry-run only — no merge, no migrate. Re-run without --dry-run to apply.');

            return self::SUCCESS;
        }

        if ($count > 0 && ! $this->option('yes')) {
            if (! $this->confirm("{$count} files will be overwritten / changed — proceed with caution?", false)) {
                $this->warn('Aborted — left working tree untouched.');

                return self::FAILURE;
            }
        }

        if ($installedTag !== null && ! $this->linkUpstreamHistory($installedTag)) {
            return self::FAILURE;
        }

        $merge = $this->git(['merge', '--no-edit', $tag]);
        if (! $merge->successful()) {
            $this->error('Merge failed (conflicts or other git error). Resolve manually; do not migrate until the tree is clean.');
            $detail = trim($merge->errorOutput() ?: $merge->output());
            if ($detail !== '') {
                $this->line($detail);
            }

            return self::FAILURE;
        }

        $this->info('Synced from '.self::UPSTREAM_REMOTE." tag {$tag}.");

        return self::SUCCESS;
    }

    /**
     * The upstream tag of the installed version (`SystemHealthService::appVersion()`, the
     * composer.json `version` the System page shows), checked to exist locally.
     *
     * A `composer create-project` tree was created from exactly that tag, so it is the only
     * honest ancestor to record. A dev build or an unreadable version has no tag: the command
     * stops instead of guessing one, because a wrong ancestor would silently drop upstream changes.
     */
    private function installedVersionTag(): ?string
    {
        $installedVersion = SystemHealthService::appVersion();
        $installedTag = str_starts_with($installedVersion, 'v') ? $installedVersion : 'v'.$installedVersion;
        $verify = $this->git(['rev-parse', '--verify', '--quiet', 'refs/tags/'.$installedTag]);

        if ($verify->successful()) {
            return $installedTag;
        }

        $this->error("This repository shares no history with upstream, and the installed version ({$installedVersion}) has no matching tag {$installedTag}.");
        $this->line('Link the histories by hand at the release tag this tree was created from, then re-run:');
        $this->line('  git merge -s ours --allow-unrelated-histories -m "chore: link upstream history at vA.B.C" vA.B.C');
        $this->line('Or start from a clone of '.self::UPSTREAM_URL.' at a release tag.');

        return null;
    }

    private function explainHistoryLink(string $installedTag, bool $dryRun): void
    {
        $this->warn('This repository shares no history with upstream (typical after composer create-project).');
        $this->line(($dryRun ? 'Would first link' : 'First linking').' the histories at the installed version, without changing any file:');
        $this->line("  git merge -s ours --allow-unrelated-histories -m \"chore: link upstream history at {$installedTag}\" {$installedTag}");
        $this->line('Later syncs merge normally from that point.');
        $this->newLine();
    }

    /**
     * Records the installed tag as an ancestor of HEAD with the `ours` strategy (no file
     * changes), so the following merge is a three-way merge instead of add/add conflicts.
     *
     * Side effect: creates one merge commit in the working repository.
     */
    private function linkUpstreamHistory(string $installedTag): bool
    {
        $link = $this->git($this->historyLinkArguments($installedTag));

        if (! $link->successful()) {
            $this->error('Could not link the upstream history at '.$installedTag.': '.trim($link->errorOutput() ?: $link->output()));

            return false;
        }

        $this->info("Linked upstream history at {$installedTag}.");

        return true;
    }

    /**
     * @return list<string>
     */
    private function historyLinkArguments(string $installedTag): array
    {
        return [
            'merge', '-s', 'ours', '--allow-unrelated-histories',
            '-m', "chore: link upstream history at {$installedTag}", $installedTag,
        ];
    }

    private function ensureUpstreamRemote(): bool
    {
        $remotes = $this->git(['remote']);
        if (! $remotes->successful()) {
            $this->error('Could not list git remotes.');

            return false;
        }

        $names = array_filter(array_map('trim', explode("\n", $remotes->output())));
        if (in_array(self::UPSTREAM_REMOTE, $names, true)) {
            return true;
        }

        $this->line('Adding remote '.self::UPSTREAM_REMOTE.' → '.self::UPSTREAM_URL);
        $add = $this->git(['remote', 'add', self::UPSTREAM_REMOTE, self::UPSTREAM_URL]);
        if (! $add->successful()) {
            $this->error('Failed to add upstream remote: '.trim($add->errorOutput() ?: $add->output()));

            return false;
        }

        return true;
    }

    private function normalizedSyncTag(): ?string
    {
        $raw = $this->option('sync-upstream');
        if ($raw === null) {
            return null;
        }

        $tag = trim((string) $raw);

        return $tag === '' ? null : $tag;
    }

    private function syncFlagPresentWithoutTag(): bool
    {
        if ($this->normalizedSyncTag() !== null) {
            return false;
        }

        return $this->input->hasParameterOption('--sync-upstream', true);
    }

    /**
     * Pre-adoption `settings` (no `encryption` column) with at least one row: migrate would
     * collide, and there is no in-place converter before 1.0 — operators must start empty.
     */
    private function hasLegacySettingsData(): bool
    {
        if (! Schema::hasTable('settings') || Schema::hasColumn('settings', 'encryption')) {
            return false;
        }

        return DB::table('settings')->exists();
    }

    private function isGitRepo(): bool
    {
        $result = $this->git(['rev-parse', '--is-inside-work-tree']);

        return $result->successful() && trim($result->output()) === 'true';
    }

    private function gitTreeIsDirty(): bool
    {
        if (! $this->isGitRepo()) {
            return false;
        }

        $result = $this->git(['status', '--porcelain']);

        return $result->successful() && trim($result->output()) !== '';
    }

    /**
     * @param  list<string>  $args
     */
    private function git(array $args): ProcessResult
    {
        return app(UpgradeGitService::class)->run($args);
    }
}
