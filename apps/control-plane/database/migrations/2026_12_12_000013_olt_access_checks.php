<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('olt_access_checks', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('olt_id')->constrained();
            $t->foreignId('actor_id')->constrained('users');
            $t->timestampTz('checked_at');
            $t->string('cli_status', 32);
            $t->string('write_status', 32);
            $t->index(['olt_id', 'checked_at']);
        });
        Schema::table('olt_access_profiles', fn (Blueprint $t) => $t->unsignedBigInteger('last_check_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('olt_access_profiles', fn (Blueprint $t) => $t->dropColumn('last_check_id'));
        Schema::dropIfExists('olt_access_checks');
    }
};
