<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Шаг 0 по заявке клиента (07.12.2026): письма поставщикам, на чьих сайтах мониторинг нашёл запрошенную позицию
 * (emails:site-rfq). Учёт — чтобы дневной прогон плана не считал их «первыми письмами» заявки и чтобы сравнить
 * отклик писем со ссылкой на страницу поставщика и без неё.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('site_rfq_sends')) {
            return;
        }
        Schema::create('site_rfq_sends', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('request_id');
            $t->unsignedInteger('request_item_id');
            $t->unsignedInteger('supplier_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('listing_id')->nullable();
            $t->boolean('with_link')->default(false);
            $t->unsignedInteger('sender_id');
            $t->unsignedInteger('batch_id')->nullable();
            $t->unsignedInteger('email_queue_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['request_item_id', 'supplier_id']);
            $t->index('email_queue_id');
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_rfq_sends');
    }
};
