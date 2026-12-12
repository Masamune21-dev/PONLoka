<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('olt_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('olt_id')->constrained('olts');
            $t->foreignId('actor_id')->constrained('users');
            $t->string('action', 24);
            $t->string('target', 160);
            $t->string('status', 24);
            $t->foreignUuid('source_id')->nullable()->constrained('bindings');
            $t->timestamp('created_at');
            $t->index(['olt_id', 'action', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('olt_changes');
    }
};
