<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('enrichment_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrichment_run_id')->constrained('enrichment_runs')->cascadeOnDelete();
            $table->bigInteger('artist_id')->nullable()->index();
            $table->string('step');
            $table->string('status')->default('running');
            $table->jsonb('input')->nullable();
            $table->jsonb('output')->nullable();
            $table->text('message')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['enrichment_run_id', 'step']);
            $table->index(['enrichment_run_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrichment_logs');
    }
};
