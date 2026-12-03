<?php

declare(strict_types=1);

use App\Models\Organisation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organisations', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });

        $createdAt = now('UTC');
        DB::table('organisations')->insert([
            'id' => Organisation::DEFAULT_ID,
            'name' => 'Default',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('organisations');
    }
};
