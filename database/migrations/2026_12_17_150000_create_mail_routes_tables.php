<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Автомат «домен ящиков → почтовая служба получателя» (App\Services\Senders\MailRoutes). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mail_routes')) {
            Schema::create('mail_routes', function (Blueprint $t) {
                $t->id();
                $t->string('sender_domain', 190);
                $t->string('service', 100);
                $t->string('status', 10)->default('active'); // active | paused | trial
                $t->unsignedSmallInteger('strikes')->default(0);
                $t->dateTime('paused_until')->nullable();
                $t->dateTime('trial_started_at')->nullable();
                $t->date('stats_from')->nullable(); // прежние письма в оценку не входят (после возврата — с чистого листа)
                $t->string('reason', 255)->nullable();
                $t->dateTime('changed_at')->nullable();
                $t->timestamps();
                $t->unique(['sender_domain', 'service']);
            });
        }
        if (!Schema::hasTable('mail_route_probes')) {
            Schema::create('mail_route_probes', function (Blueprint $t) {
                $t->id();
                $t->string('sender_domain', 190);
                $t->string('service', 100);
                $t->unsignedInteger('sender_id');
                $t->string('message_id', 190)->index();
                $t->string('relay', 100)->nullable();
                $t->string('result', 10)->default('sent'); // sent | inbox | spam | missing | error
                $t->string('note', 255)->nullable();
                $t->dateTime('sent_at');
                $t->timestamps();
                $t->index(['sender_domain', 'service', 'sent_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_route_probes');
        Schema::dropIfExists('mail_routes');
    }
};
