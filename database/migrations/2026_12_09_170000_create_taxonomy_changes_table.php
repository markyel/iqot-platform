<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Журнал применённых изменений таксономии (taxonomy:apply, 09.12.2026): что сделано, какие позиции и поставщики затронуты. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('taxonomy_changes')) {
            Schema::create('taxonomy_changes', function (Blueprint $t) {
                $t->id();
                $t->string('action', 30);
                $t->json('params');
                $t->json('result')->nullable();
                $t->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('taxonomy_changes');
    }
};
