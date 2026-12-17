<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Стиль писем ящика: human — «как пишет клиент» (HumanLetter), template — прежний шаблон, null — по умолчанию. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('reports')->hasColumn('senders', 'letter_style')) {
            Schema::connection('reports')->table('senders', function (Blueprint $t) {
                $t->string('letter_style', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('reports')->hasColumn('senders', 'letter_style')) {
            Schema::connection('reports')->table('senders', fn (Blueprint $t) => $t->dropColumn('letter_style'));
        }
    }
};
