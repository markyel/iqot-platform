<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Личные и анонимные рассылки (решение владельца 05.12.2026):
 *  - users.send_mode: personal (по умолчанию) — заявки уходят с личного ящика пользователя с его подписью;
 *    anonymous — на каждую заявку один живой ящик пула (включает админ);
 *  - reports.requests.send_mode / sender_id: режим на момент создания и закреплённый ящик заявки
 *    (null — прежний порядок: ящик выбирает план дня по письму).
 * Существующие личные ящики (is_personal=1) уходят в пул `personal` — общий план их больше не раздаёт чужим заявкам.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'send_mode')) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('send_mode', 16)->default('personal')->after('sender_id');
            });
        }
        $r = Schema::connection('reports');
        if (!$r->hasColumn('requests', 'send_mode')) {
            $r->table('requests', function (Blueprint $t) {
                $t->string('send_mode', 16)->nullable()->after('is_customer_request');
                $t->unsignedInteger('sender_id')->nullable()->after('send_mode');
                $t->index('sender_id');
            });
        }
        DB::connection('reports')->table('senders')->where('is_personal', 1)->update(['pool' => 'personal']);
    }

    public function down(): void
    {
        DB::connection('reports')->table('senders')->where('pool', 'personal')->update(['pool' => 'main']);
        $r = Schema::connection('reports');
        if ($r->hasColumn('requests', 'send_mode')) {
            $r->table('requests', function (Blueprint $t) {
                $t->dropIndex(['sender_id']);
                $t->dropColumn(['send_mode', 'sender_id']);
            });
        }
        if (Schema::hasColumn('users', 'send_mode')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('send_mode'));
        }
    }
};
