<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Кандидаты в таксономию и еженедельные обзоры (09.12.2026, решение владельца). Позиция легла в тип не точно
 * (приблизительно / никуда) — классификатор сохраняет предложение недостающего типа или области; раз в неделю
 * taxonomy:review сводит кандидатов и другие сигналы в предложения, владелец решает.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('taxonomy_candidates')) {
            Schema::create('taxonomy_candidates', function (Blueprint $t) {
                $t->id();
                $t->string('kind', 10); // type | domain
                $t->string('norm_key', 191);
                $t->string('name', 255);
                $t->string('group_name', 255)->nullable();
                $t->unsignedInteger('hits')->default(0);
                $t->string('status', 20)->default('open'); // open | accepted | rejected | merged
                $t->json('resolution')->nullable();
                $t->timestamp('first_seen_at')->nullable();
                $t->timestamp('last_seen_at')->nullable();
                $t->timestamps();
                $t->unique(['kind', 'norm_key']);
                $t->index(['status', 'last_seen_at']);
            });
        }
        if (!Schema::hasTable('taxonomy_candidate_items')) {
            Schema::create('taxonomy_candidate_items', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('candidate_id');
                $t->string('source', 20); // api | cabinet | parser | monitoring
                $t->string('ref_table', 64)->nullable();
                $t->unsignedBigInteger('ref_id')->nullable();
                $t->string('client', 100)->nullable();
                $t->string('item_name', 500);
                $t->string('brand', 255)->nullable();
                $t->string('article', 255)->nullable();
                $t->string('client_category', 500)->nullable();
                $t->string('fit', 12); // approximate | none
                $t->integer('assigned_type_id')->nullable();
                $t->integer('assigned_domain_id')->nullable();
                $t->decimal('confidence', 4, 2)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index('candidate_id');
                $t->index(['ref_table', 'ref_id']);
            });
        }
        if (!Schema::hasTable('taxonomy_reviews')) {
            Schema::create('taxonomy_reviews', function (Blueprint $t) {
                $t->id();
                $t->timestamp('period_from');
                $t->timestamp('period_to');
                $t->json('signals');
                $t->json('proposals')->nullable();
                $t->text('report')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('taxonomy_reviews');
        Schema::dropIfExists('taxonomy_candidate_items');
        Schema::dropIfExists('taxonomy_candidates');
    }
};
