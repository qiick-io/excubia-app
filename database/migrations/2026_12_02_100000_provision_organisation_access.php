<?php

declare(strict_types=1);

use App\Actions\ProvisionOrganisationAccessAction;
use App\Models\Organisation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->setOrganisationForeignKey(true);
        app(ProvisionOrganisationAccessAction::class)->execute(Organisation::DEFAULT_ID);
    }

    public function down(): void
    {
        // The package migration owns teardown of the provisioned grants.
        $this->setOrganisationForeignKey(false);
    }

    /**
     * The package does not assume a product's tenant table. SQLite rebuilds
     * the grant table to change a foreign key, so keep its shape triggers.
     */
    private function setOrganisationForeignKey(bool $hasConstraint): void
    {
        $database = DB::connection();
        $triggers = $database->getDriverName() === 'sqlite'
            ? $database->table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'resource_grants')
                ->whereIn('name', ['access_grant_shape_INSERT', 'access_grant_shape_UPDATE'])->pluck('sql')->all()
            : [];
        Schema::table('resource_grants', function (Blueprint $table) use ($hasConstraint): void {
            if ($hasConstraint) {
                $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            } else {
                $table->dropForeign(['organisation_id']);
            }
        });

        foreach ($triggers as $trigger) {
            $database->getPdo()->exec((string) $trigger);
        }
    }
};
