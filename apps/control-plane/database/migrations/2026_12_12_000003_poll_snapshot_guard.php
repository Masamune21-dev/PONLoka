<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('poll_attempts', fn (Blueprint $t) => $t->string('snapshot_guard', 64)->nullable());
    }

    public function down(): void
    {
        Schema::table('poll_attempts', fn (Blueprint $t) => $t->dropColumn('snapshot_guard'));
    }
};
