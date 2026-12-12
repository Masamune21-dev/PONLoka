<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('olt_connections', fn (Blueprint $t) => $t->json('serial_conflicts')->nullable());
    }

    public function down(): void
    {
        Schema::table('olt_connections', fn (Blueprint $t) => $t->dropColumn('serial_conflicts'));
    }
};
