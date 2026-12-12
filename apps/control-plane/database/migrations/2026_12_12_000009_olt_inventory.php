<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('olts', function (Blueprint $t) {
            $t->boolean('inventory_only')->default(false);
            $t->string('chassis_serial', 80)->nullable();
            $t->string('firmware', 100)->nullable();
            $t->string('rack', 100)->nullable();
            $t->unsignedInteger('inventory_revision')->default(0);
        });
        Schema::table('pon_ports', function (Blueprint $t) {
            $t->string('description', 160)->nullable();
            $t->unsignedInteger('inventory_revision')->default(0);
        });
        Schema::create('inventory_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('olt_id')->constrained();
            $t->foreignId('actor_id')->constrained('users');
            $t->string('action', 32);
            $t->json('changes');
            $t->timestampTz('created_at');
            $t->index(['olt_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_changes');
        Schema::table('pon_ports', fn (Blueprint $t) => $t->dropColumn(['description', 'inventory_revision']));
        Schema::table('olts', fn (Blueprint $t) => $t->dropColumn(['inventory_only', 'chassis_serial', 'firmware', 'rack', 'inventory_revision']));
    }
};
