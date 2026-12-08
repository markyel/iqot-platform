<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Отметки заказчика по результатам мониторинга (08.12.2026, решение владельца): оффер — ошибка (другой товар, не та
 * цена, аналог) или верен; позиция — сомнения. Ошибка сразу снимается у этого заказчика, у остальных — только если
 * её подтвердит наша строгая перепроверка. Всё копится со снимком (страница, как сопоставили, итог) — для разбора
 * качества поиска. Бесплатно, писем поставщикам не шлём.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mp_client_feedback')) {
            return;
        }
        Schema::create('mp_client_feedback', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('program_id');
            $t->unsignedBigInteger('program_item_id');
            $t->unsignedBigInteger('api_client_id')->nullable();
            $t->string('source_id', 32)->nullable();
            $t->unsignedBigInteger('listing_id')->nullable();
            $t->unsignedBigInteger('kp_offer_id')->nullable();
            $t->string('verdict', 20);
            $t->string('comment', 1000)->nullable();
            $t->json('snapshot')->nullable();
            // checking — ждём перепроверку; confirmed/not_confirmed — итог по офферу; done — итог «сомнений»;
            // recorded — принято без перепроверки (КП, «верно»); withdrawn — отменено поздней отметкой «верно».
            $t->string('status', 20);
            $t->json('result')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['program_id', 'created_at']);
            $t->index('program_item_id');
            $t->index('listing_id');
            $t->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mp_client_feedback');
    }
};
