<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bindings', function (Blueprint $t) {
            $t->string('onu_type', 100)->nullable();
            $t->string('admin_state', 16)->nullable();
            $t->string('phase_name', 64)->nullable();
            $t->string('olt_cause', 64)->nullable();
            $t->integer('olt_cause_code')->nullable();
        });
        Schema::table('olt_connections', function (Blueprint $t) {
            $t->json('cards')->nullable();
            $t->timestampTz('cards_read_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bindings', fn (Blueprint $t) => $t->dropColumn(['onu_type', 'admin_state', 'phase_name', 'olt_cause', 'olt_cause_code']));
        Schema::table('olt_connections', fn (Blueprint $t) => $t->dropColumn(['cards', 'cards_read_at']));
    }
};
