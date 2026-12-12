<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bindings', function (Blueprint $t) {
            $t->decimal('tx_dbm', 6, 3)->nullable();
            $t->integer('distance_m')->nullable();
        });
        Schema::table('pon_ports', fn (Blueprint $t) => $t->text('traffic')->nullable());
        Schema::table('olt_connections', function (Blueprint $t) {
            $t->json('discovery')->nullable();
            $t->timestampTz('discovery_read_at')->nullable();
            $t->boolean('discovery_ok')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bindings', fn (Blueprint $t) => $t->dropColumn(['tx_dbm', 'distance_m']));
        Schema::table('pon_ports', fn (Blueprint $t) => $t->dropColumn('traffic'));
        Schema::table('olt_connections', fn (Blueprint $t) => $t->dropColumn(['discovery', 'discovery_read_at', 'discovery_ok']));
    }
};
