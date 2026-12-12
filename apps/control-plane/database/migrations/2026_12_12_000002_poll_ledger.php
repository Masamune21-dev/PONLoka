<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('poll_jobs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('olt_id')->constrained();
            $t->foreignUuid('site_id')->constrained();
            $t->string('state', 24)->default('queued');
            $t->string('model');
            $t->bigInteger('fence')->default(0);
            $t->smallInteger('attempts')->default(0);
            $t->timestampTz('queued_at');
            $t->timestampTz('finished_at')->nullable();
            $t->unsignedInteger('observations')->nullable();
            $t->string('error_code')->nullable();
            $t->index(['site_id', 'state', 'queued_at']);
            $t->index(['olt_id', 'queued_at']);
        });
        DB::statement("CREATE UNIQUE INDEX one_poll_per_olt ON poll_jobs(olt_id) WHERE state IN ('queued','leased')");
        Schema::create('poll_attempts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('job_id')->constrained('poll_jobs');
            $t->uuid('lease_id')->unique();
            $t->bigInteger('fence');
            $t->timestampTz('leased_at');
            $t->timestampTz('expires_at');
            $t->string('result_hash', 64)->nullable();
            $t->unique(['job_id', 'fence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('poll_attempts');
        Schema::dropIfExists('poll_jobs');
    }
};
