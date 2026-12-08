<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ежедневная проверка отправленных ответов поставщикам (08.12.2026, решение владельца): правила без ИИ + оценка ИИ.
 * ReplyAuditor, команда emails:audit-replies.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('reply_audits')) {
            return;
        }
        Schema::create('reply_audits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('outgoing_reply_id')->unique();
            $t->unsignedBigInteger('supplier_question_id')->nullable();
            $t->unsignedBigInteger('supplier_id')->nullable();
            $t->unsignedBigInteger('sender_id')->nullable();
            $t->timestamp('sent_at')->nullable();
            // Кто ответил: auto (ИИ/правило), author (автор заявки), auto_close (нет ответа автора 4 дня).
            $t->string('answered_by', 20)->nullable();
            $t->string('request_source', 20)->nullable();
            // ok / weak (ответ так себе, но не вредит) / wrong (ошибка: выдумка, обещание, раскрытие, не по вопросу).
            $t->string('verdict', 10);
            $t->json('issues')->nullable();
            $t->text('reason')->nullable();
            $t->text('better_answer')->nullable();
            $t->text('question_text')->nullable();
            $t->text('answer_text')->nullable();
            $t->string('judge_model', 60)->nullable();
            $t->timestamps();
            $t->index('sent_at');
            $t->index('verdict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reply_audits');
    }
};
