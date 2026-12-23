<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mooring_changes')) {
            return;
        }

        Schema::create('mooring_changes', function (Blueprint $table): void {
            $table->bigIncrements('seq');
            $table->string('table_name', 120)->index();
            $table->string('record_id', 64)->index();
            $table->string('operation', 16);
            $table->json('payload')->nullable();
            $table->json('field_timestamps')->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['table_name', 'seq']);
            $table->index(['table_name', 'record_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mooring_changes');
    }
};
