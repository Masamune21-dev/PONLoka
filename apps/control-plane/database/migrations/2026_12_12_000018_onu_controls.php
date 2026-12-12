<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onu_controls', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('binding_id')->constrained();
            $t->foreignId('actor_id')->constrained('users');
            $t->string('action', 12);
            $t->string('status', 24);
            $t->timestampTz('created_at');
            $t->timestampTz('finished_at')->nullable();
            $t->index(['binding_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onu_controls');
    }
};
