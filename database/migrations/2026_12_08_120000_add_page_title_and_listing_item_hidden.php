<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Чистка сопоставлений (08.12.2026, решение владельца). Заголовок страницы — для «детали, а не товара» и выбора
 * ближайшей позиции (KM652435G16: страницы вкладыша и башмака в сборе на одном товаре). mp_listing_item_hidden —
 * страница скрыта от позиции клиента (part_of / closer_item), пересчитывает ListingItemAffinity.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('mp_listings', 'page_title')) {
            Schema::table('mp_listings', function (Blueprint $t) {
                $t->string('page_title', 500)->nullable()->after('url_hash');
            });
        }
        if (!Schema::hasTable('mp_listing_item_hidden')) {
            Schema::create('mp_listing_item_hidden', function (Blueprint $t) {
                $t->unsignedBigInteger('listing_id');
                $t->unsignedBigInteger('program_item_id');
                $t->string('reason', 40);
                $t->string('detail', 200)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->primary(['listing_id', 'program_item_id']);
                $t->index('program_item_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mp_listing_item_hidden');
        if (Schema::hasColumn('mp_listings', 'page_title')) {
            Schema::table('mp_listings', fn (Blueprint $t) => $t->dropColumn('page_title'));
        }
    }
};
