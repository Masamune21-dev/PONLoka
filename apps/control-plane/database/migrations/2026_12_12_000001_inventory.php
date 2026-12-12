<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->boolean('simulation')->default(false);
        });
        Schema::create('sites', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained();
            $t->string('name');
            $t->unique(['tenant_id', 'id']);
        });
        Schema::create('site_grants', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            $t->foreignUuid('site_id')->constrained();
            $t->string('ability');
            $t->primary(['user_id', 'site_id', 'ability']);
        });
        Schema::create('olts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('site_id');
            $t->foreign(['tenant_id', 'site_id'])->references(['tenant_id', 'id'])->on('sites');
            $t->unique(['tenant_id', 'id']);
            $t->string('name');
            $t->string('vendor');
            $t->string('model');
            $t->timestampTz('last_success_at')->nullable();
        });
        Schema::create('onus', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained();
            $t->unique(['tenant_id', 'id']);
            $t->string('serial')->index();
            $t->unsignedInteger('version')->default(1);
        });
        Schema::create('bindings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            foreach (['olt', 'onu'] as $device) {
                $t->uuid($device.'_id');
                $t->foreign(['tenant_id', $device.'_id'])->references(['tenant_id', 'id'])->on($device.'s');
            }
            $t->unsignedInteger('revision');
            $t->unsignedSmallInteger('slot');
            $t->unsignedSmallInteger('port');
            $t->unsignedSmallInteger('onu_index');
            $t->timestampTz('started_at');
            $t->timestampTz('ended_at')->nullable();
            $t->unique(['onu_id', 'revision']);
            $t->string('oper')->default('unknown');
            $t->decimal('rx_dbm', 6, 3)->nullable();
            $t->timestampTz('observed_at')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX one_active_binding ON bindings (onu_id) WHERE ended_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX one_occupant ON bindings (olt_id,slot,port,onu_index) WHERE ended_at IS NULL');
    }

    public function down(): void
    {
        foreach (['bindings', 'onus', 'olts', 'site_grants', 'sites', 'tenants'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
