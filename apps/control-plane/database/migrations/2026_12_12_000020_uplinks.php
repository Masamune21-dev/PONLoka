<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('olt_connections', function (Blueprint $table) {
            $table->text('uplinks')->nullable();
            $table->timestampTz('uplinks_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('olt_connections', fn (Blueprint $table) => $table->dropColumn(['uplinks', 'uplinks_at']));
    }
};
