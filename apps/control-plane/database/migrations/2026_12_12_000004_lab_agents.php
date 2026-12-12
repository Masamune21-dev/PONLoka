<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_agents', function (Blueprint $t) {
            $t->foreignUuid('olt_id')->primary()->constrained();
            $t->foreignUuid('site_id')->constrained();
            $t->string('fingerprint', 64)->unique();
            $t->timestampTz('last_seen_at')->nullable();
            $t->timestampTz('observed_at')->nullable();
            $t->string('sys_name')->nullable();
            $t->string('sys_object_id')->nullable();
            $t->bigInteger('uptime_ticks')->nullable();
            $t->string('last_error')->nullable();
            $t->boolean('paused')->default(false);
            $t->unsignedInteger('revision')->default(1);
        });
        Schema::table('poll_attempts', fn (Blueprint $t) => $t->string('agent_pin', 64)->nullable());
        Schema::create('lab_actions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained();
            $t->foreignUuid('olt_id')->constrained();
            $t->string('action');
            $t->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_actions');
        Schema::table('poll_attempts', fn (Blueprint $t) => $t->dropColumn('agent_pin'));
        Schema::dropIfExists('lab_agents');
    }
};
