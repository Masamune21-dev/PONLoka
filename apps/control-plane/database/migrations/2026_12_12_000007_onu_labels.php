<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onus', function (Blueprint $t) {
            $t->string('name', 100)->nullable();
            $t->string('description', 255)->nullable();
            $t->unsignedInteger('label_revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('onus', fn (Blueprint $t) => $t->dropColumn(['name', 'description', 'label_revision']));
    }
};
