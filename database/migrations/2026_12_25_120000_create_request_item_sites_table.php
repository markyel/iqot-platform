<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сайты, найденные поиском под позицию заявки (план дня, «дожим»), и итог проверки каждого (25.12.2026) — чтобы в
 * карточке заявки было видно, сколько поставщиков нашли под позицию и почему остальные не подошли.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('request_item_sites')) {
            return;
        }
        Schema::create('request_item_sites', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('request_id');
            $t->unsignedInteger('request_item_id');
            $t->integer('product_type_id')->nullable();
            $t->string('host', 190);
            $t->string('url', 1000);
            $t->string('source', 12)->default('plan'); // plan | boost
            // queued | limit | created | extended | rejected | skip | failed; NULL — проверка не назначалась
            $t->string('check_status', 12)->nullable();
            $t->string('check_reason', 300)->nullable();
            $t->unsignedInteger('supplier_id')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['request_item_id', 'host']);
            $t->index('request_id');
            $t->index(['host', 'product_type_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_item_sites');
    }
};
