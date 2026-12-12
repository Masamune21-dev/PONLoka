<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pon_ports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('olt_id')->constrained();
            $t->unsignedSmallInteger('slot');
            $t->unsignedSmallInteger('port');
            $t->unique(['olt_id', 'slot', 'port']);
        });
        foreach (DB::table('bindings')->select('olt_id', 'slot', 'port')->distinct()->get() as $port) {
            DB::table('pon_ports')->insert(['id' => Str::uuid()] + (array) $port);
        }
        Schema::create('los_checks', function (Blueprint $t) {
            $t->foreignUuid('binding_id')->primary()->constrained();
            $t->smallInteger('streak');
            $t->bigInteger('started');
            $t->bigInteger('checked');
        });
        Schema::create('los_alarms', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('binding_id')->constrained();
            $t->string('state', 24);
            $t->bigInteger('first_seen');
            $t->bigInteger('opened_at');
            $t->bigInteger('resolved_at')->nullable();
            $t->foreignId('owner_id')->nullable()->constrained('users');
            $t->bigInteger('silenced_until')->nullable();
            $t->integer('version')->default(1);
            $t->index(['state', 'opened_at']);
        });
        DB::statement('CREATE UNIQUE INDEX active_los_episode ON los_alarms(binding_id) WHERE resolved_at IS NULL');
        Schema::create('alarm_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('alarm_id')->constrained('los_alarms');
            $t->integer('version');
            $t->bigInteger('occurred_at');
            $t->string('action', 24);
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->string('note', 500)->nullable();
            $t->string('request_hash', 64)->nullable();
            $t->unique(['alarm_id', 'version']);
        });
    }

    public function down(): void
    {
        foreach (['alarm_events', 'los_alarms', 'los_checks', 'pon_ports'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
