<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
});

function activityExportAdmin(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
}

/**
 * @return list<array<string, mixed>>
 */
function activityExportRows($test, string $format = 'json'): array
{
    $body = $test->getJson(route('activity-logs.export', ['format' => $format]))->assertOk()->streamedContent();

    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

it('exports filtered activity as json and keeps every baseline field', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->event('login')->log('export-source');

    signInForConfirmation($this, $admin);
    $rows = activityExportRows($this);

    expect($rows)->not->toBeEmpty();
    $row = $rows[0];
    expect($row)->toHaveKeys([
        'public_id',
        'created_at',
        'log_name',
        'event',
        'description',
        'causer_id',
        'causer_email',
        'subject_type',
        'subject_id',
        'changes',
        'properties',
    ]);
});

it('masks causer ids the index already hides outside the organisation perimeter', function () {
    $admin = activityExportAdmin();
    $outsider = User::factory()->create(['email' => 'outsider@example.test']);
    $foreignOrganisation = (new Organisation)->forceFill(['name' => 'Foreign organisation']);
    $foreignOrganisation->save();
    // Move the principal outside the viewer's organisation so MorphTo perimeter hides the causer.
    DB::table('principals')
        ->where('user_id', $outsider->id)
        ->where('type', 'user')
        ->update(['organisation_id' => $foreignOrganisation->id]);
    $outsider->unsetRelation('principal');

    $masked = activity()->causedBy($outsider)->log('outsider touch');
    DB::table('activity_log')->where('id', $masked->id)->update([
        'organisation_id' => $admin->organisation_id ?? Organisation::DEFAULT_ID,
    ]);
    $masked->refresh();

    signInForConfirmation($this, $admin);

    $indexRows = collect($this->get(route('activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data']);
    $exportRows = collect(activityExportRows($this));
    $indexRow = $indexRows->firstWhere('public_id', $masked->public_id);
    $exportRow = $exportRows->firstWhere('public_id', $masked->public_id);

    expect($indexRow)->not->toBeNull()
        ->and($indexRow['causer'])->toBeNull()
        ->and($exportRow['causer_email'])->toBeNull()
        ->and($exportRow['causer_id'])->toBeNull();
});

it('masks soft-deleted causers the same way the index does', function () {
    $admin = activityExportAdmin();
    $deletedCauser = User::factory()->create(['email' => 'gone@example.test']);
    $logged = activity()->causedBy($deletedCauser)->performedOn($admin)->log('before erase');
    $deletedCauser->delete();

    signInForConfirmation($this, $admin);

    $indexRows = collect($this->get(route('activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data']);
    $exportRows = collect(activityExportRows($this));
    $indexRow = $indexRows->firstWhere('public_id', $logged->public_id);
    $exportRow = $exportRows->firstWhere('public_id', $logged->public_id);

    expect($indexRow)->not->toBeNull()
        ->and($indexRow['causer'])->toBeNull()
        ->and($exportRow['causer_id'])->toBeNull()
        ->and($exportRow['causer_email'])->toBeNull()
        ->and($exportRow['causer_email'])->not->toBe('gone@example.test');
});

it('exports the same public identifiers the index resource exposes', function () {
    $admin = activityExportAdmin();
    $logged = activity()->causedBy($admin)->performedOn($admin)->event('login')
        ->withProperties(['assigned_user_id' => $admin->public_id, 'finding_id' => 999, 'project_ids' => [999], 'revoked_count' => 3])
        ->log('public-ids');

    signInForConfirmation($this, $admin);
    $indexRow = collect($this->get(route('activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data'])
        ->firstWhere('public_id', $logged->public_id);
    $exportRow = collect(activityExportRows($this))->firstWhere('public_id', $logged->public_id);

    expect($indexRow)->not->toBeNull()
        ->and($exportRow)->not->toBeNull()
        ->and($exportRow['causer_id'])->toBe($admin->public_id)
        ->and($exportRow['causer_id'])->toBe($indexRow['causer']['id'])
        ->and($exportRow['causer_email'])->toBe($admin->email)
        ->and($exportRow['subject_type'])->toBe('User')
        ->and($exportRow['subject_type'])->toBe($indexRow['subject']['type'])
        ->and($exportRow['subject_id'])->toBe($admin->public_id)
        ->and($exportRow['subject_id'])->toBe($indexRow['subject']['id'])
        ->and($exportRow['subject_type'])->not->toContain('\\')
        ->and($exportRow['causer_id'])->not->toBe((string) $admin->id)
        ->and($exportRow['subject_id'])->not->toBe((string) $admin->id)
        ->and(collect($indexRow['properties']['meta'])->sortKeys()->all())
        ->toBe(['assigned_user_id' => $admin->public_id, 'project_ids' => [], 'revoked_count' => 3])
        ->and(collect(json_decode($exportRow['properties'], true, flags: JSON_THROW_ON_ERROR)['meta'])->sortKeys()->all())
        ->toBe(collect($indexRow['properties']['meta'])->sortKeys()->all());
});

it('prefixes CSV cells that look like spreadsheet formulas', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->log('=HYPERLINK("http://evil.test")');
    activity()->causedBy($admin)->log('+1-234');
    activity()->causedBy($admin)->log('-SUM(A1)');
    activity()->causedBy($admin)->log('@cmd');
    activity()->causedBy($admin)->log(' =HYPERLINK("http://evil.test","x")');

    signInForConfirmation($this, $admin);

    $csv = $this
        ->getJson(route('activity-logs.export', ['format' => 'csv']))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain("\"'=HYPERLINK(\"\"http://evil.test\"\")\"")
        ->and($csv)->toContain("'+1-234")
        ->and($csv)->toContain("'-SUM(A1)")
        ->and($csv)->toContain("'@cmd")
        ->and($csv)->toContain("' =HYPERLINK")
        ->and($csv)->not->toContain(',=HYPERLINK')
        ->and($csv)->not->toMatch('/(^|,)"?\s+=HYPERLINK/m');
});

it('keeps legacy group audit changes readable in the list and export', function () {
    $admin = activityExportAdmin();
    $group = UserGroup::query()->create(['name' => 'Legacy group']);
    $logged = activity()->causedBy($admin)->performedOn($group)->event('updated')->log('Legacy group activity');
    $storedChanges = ['attributes' => ['id' => $group->id, 'name' => 'Legacy group'], 'old' => ['id' => $group->id, 'name' => 'Old name']];
    DB::table('activity_log')->where('id', $logged->id)->update([
        'attribute_changes' => json_encode($storedChanges, JSON_THROW_ON_ERROR),
        'properties' => '{}',
    ]);

    signInForConfirmation($this, $admin);
    $index = collect($this->get(route('activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data'])
        ->firstWhere('public_id', $logged->public_id);
    $export = collect(activityExportRows($this))->firstWhere('public_id', $logged->public_id);

    expect($index['subject']['id'])->toBe($group->public_id)
        ->and($index['changes'])->toEqual(['attributes' => ['name' => 'Legacy group'], 'old' => ['name' => 'Old name']])
        ->and($export['subject_id'])->toBe($group->public_id)
        ->and(json_decode($export['changes'], true, flags: JSON_THROW_ON_ERROR))->toBe($index['changes'])
        ->and($logged->fresh()->attribute_changes->all())->toEqual($storedChanges);
});

it('defaults an unknown export format to csv', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->log('format-fallback');

    signInForConfirmation($this, $admin);

    $response = $this
        ->getJson(route('activity-logs.export', ['format' => 'xml']))
        ->assertOk();

    expect($response->headers->get('content-disposition'))->toContain('.csv')
        ->and($response->headers->get('content-type'))->toContain('text/csv')
        ->and($response->streamedContent())->toContain('public_id');
});

it('exports a null subject type and id when the activity has no subject', function () {
    $admin = activityExportAdmin();
    $logged = activity()->causedBy($admin)->log('no-subject-row');

    signInForConfirmation($this, $admin);
    $exportRow = collect(activityExportRows($this))->firstWhere('public_id', $logged->public_id);

    expect($exportRow)->not->toBeNull()
        ->and($exportRow['subject_type'])->toBeNull()
        ->and($exportRow['subject_id'])->toBeNull();
});

it('neutralises tab and carriage-return CSV formula prefixes', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->log("\tTABFORMULA");
    activity()->causedBy($admin)->log("\rCRFORMULA");

    signInForConfirmation($this, $admin);

    $csv = $this
        ->getJson(route('activity-logs.export', ['format' => 'csv']))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain("'\tTABFORMULA")
        ->and($csv)->toContain("'\rCRFORMULA");
});

it('neutralises a CSV cell that starts with a line feed then a formula', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->event('login')->log("\n=1+1");

    signInForConfirmation($this, $admin);

    $csv = $this
        ->getJson(route('activity-logs.export', ['format' => 'csv']))
        ->assertOk()
        ->streamedContent();

    expect($csv)->not->toContain("\"\n=1+1\"")
        ->and($csv)->toContain("'\n'=1+1");
});

it('excludes the export audit row from an unfiltered export', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->event('login')->log('keep-me');

    signInForConfirmation($this, $admin);
    $rows = activityExportRows($this);

    expect(collect($rows)->pluck('event')->all())
        ->not->toContain(ActivityEventEnum::ActivityExported->value)
        ->and(collect($rows)->pluck('description')->all())
        ->toContain('keep-me');
});

it('labels a subject that has no name with its public id on the index', function () {
    $admin = activityExportAdmin();
    $group = new UserGroup(['name' => 'blank-label-subject']);
    $group->save();
    // Blank the display name after create so subjectLabel falls through to public_id.
    DB::table('user_groups')->where('id', $group->id)->update(['name' => '']);
    $group->refresh();
    $logged = activity()->causedBy($admin)->performedOn($group)->log('blank-name-subject');

    signInForConfirmation($this, $admin);
    $indexRow = collect($this->get(route('activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data'])
        ->firstWhere('public_id', $logged->public_id);

    expect($indexRow)->not->toBeNull()
        ->and($indexRow['subject']['type'])->toBe('UserGroup')
        ->and($indexRow['subject']['id'])->toBe($group->public_id)
        ->and($indexRow['subject']['label'])->toBe($group->public_id);
});

it('uses a UUID primary key as the subject id when the model has no public_id', function () {
    $admin = activityExportAdmin();
    $organisation = Organisation::query()->findOrFail(Organisation::DEFAULT_ID);
    $logged = activity()->causedBy($admin)->performedOn($organisation)->log('org-subject');

    signInForConfirmation($this, $admin);
    $indexRow = collect($this->get(route('activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data'])
        ->firstWhere('public_id', $logged->public_id);
    $exportRow = collect(activityExportRows($this))->firstWhere('public_id', $logged->public_id);

    expect($indexRow)->not->toBeNull()
        ->and($exportRow)->not->toBeNull()
        ->and($indexRow['subject']['type'])->toBe('Organisation')
        ->and($indexRow['subject']['id'])->toBe($organisation->getKey())
        ->and($exportRow['subject_type'])->toBe('Organisation')
        ->and($exportRow['subject_id'])->toBe($organisation->getKey())
        ->and($indexRow['subject']['label'])->toBe('Default');
});

it('records who exported the activity log with filters and row count', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->event('login')->log('export-audit-source');

    signInForConfirmation($this, $admin);

    $this
        ->getJson(route('activity-logs.export', ['format' => 'json', 'event' => 'login']))
        ->assertOk()
        ->streamedContent();

    $exportAudit = Activity::query()
        ->where('event', ActivityEventEnum::ActivityExported->value)
        ->latest('id')
        ->first();

    expect($exportAudit)->not->toBeNull()
        ->and((string) $exportAudit->causer_id)->toBe((string) $admin->id)
        ->and($exportAudit->properties['format'])->toBe('json')
        ->and($exportAudit->properties['row_count'])->toBeGreaterThan(0)
        ->and($exportAudit->properties['filters']['event'])->toBe('login');
});

it('keeps the newest activity rows when the export hits the row cap', function () {
    $admin = activityExportAdmin();
    $now = now()->toDateTimeString();
    $organisationId = $admin->organisation_id ?? Organisation::DEFAULT_ID;
    $rows = [];

    for ($index = 0; $index < 10_005; $index++) {
        $rows[] = [
            'public_id' => (string) Str::uuid(),
            'log_name' => 'default',
            'description' => 'bulk',
            'organisation_id' => $organisationId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('activity_log')->insert($chunk);
    }

    $newestId = (int) Activity::query()->max('id');
    $newestPublicId = Activity::query()->whereKey($newestId)->value('public_id');

    signInForConfirmation($this, $admin);
    $exported = activityExportRows($this);

    expect($exported)->toHaveCount(10_000)
        ->and(collect($exported)->pluck('public_id')->all())->toContain($newestPublicId);
});

it('writes activity csv exports that hold no formula for a reader with any separator', function (string $separator) {
    $admin = activityExportAdmin();
    signInForConfirmation($this, $admin);
    $payloads = [
        '=1+1', '+1+1', '-1+1', '@SUM(1+1)', "\t=1+1", "\r=1+1", "\n=1+1", "\u{200B}=1+1", "\u{FEFF}=1+1", "\x00=1+1",
        'x;=1+1;y', "x\t=1+1\ty", "x\n=1+1\ny", 'x; "=1+1', 'Mozilla\\",=1+1,"',
    ];

    foreach ($payloads as $payload) {
        activity()->causedBy($admin)->event('login')->withProperties(['user_agent' => $payload])->log($payload);
    }

    $body = $this->getJson(route('activity-logs.export', ['format' => 'csv']))->assertOk()->streamedContent();
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, substr($body, strlen("\u{FEFF}")));
    rewind($stream);
    $rows = [];

    while (($row = fgetcsv($stream, separator: $separator, escape: '')) !== false) {
        $rows[] = $row;
    }

    $formulas = preg_grep('/^[\s"\x00\x{200B}\x{FEFF}]*[=+\-@]/u', array_merge(...$rows));

    expect(count($rows))->toBeGreaterThan(count($payloads))
        ->and($formulas)->toBe([]);

    if ($separator === ',') {
        // The double quote after a backslash stays inside its cell.
        expect(array_unique(array_map(count(...), $rows)))->toBe([count($rows[0])])
            ->and(array_column($rows, array_search('description', $rows[0], true)))->toContain("'=1+1", 'Mozilla\\",=1+1,"');
    }
})->with(['comma' => ',', 'semicolon' => ';', 'tab' => "\t"]);
