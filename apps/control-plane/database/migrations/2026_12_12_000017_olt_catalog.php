<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('olt_access_checks', fn (Blueprint $t) => $t->boolean('catalog_request')->default(false));
        Schema::table('olt_access_profiles', function (Blueprint $t) {
            $t->json('catalog')->nullable();
            $t->timestampTz('catalog_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('olt_access_profiles', fn (Blueprint $t) => $t->dropColumn(['catalog', 'catalog_at']));
        Schema::table('olt_access_checks', fn (Blueprint $t) => $t->dropColumn('catalog_request'));
    }
};
