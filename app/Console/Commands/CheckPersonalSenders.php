<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Senders\PersonalSenders;
use Illuminate\Console\Command;

/**
 * Личные ящики клиентов: у пользователя в личном режиме с организацией — исправный ящик. Нет или отключён гвардами
 * (is_active=0 / sending_disabled=1) — выдаём новый из резерва (PersonalSenders::ensure). Берём тех, у кого ящик уже
 * был, и тех, у кого есть открытые заявки (новая заявка ждёт ящик, если резерв был пуст).
 */
class CheckPersonalSenders extends Command
{
    protected $signature = 'senders:personal-check {--user= : Только этот пользователь}';

    protected $description = 'Личные ящики клиентов: выдать отсутствующие, заменить отключённые';

    public function handle(PersonalSenders $personal): int
    {
        $withOpen = PersonalSenders::ownersWaiting();
        // Переведённые в анонимный режим, но с открытыми личными заявками — их ящик тоже держим исправным (08.12.2026).
        $openPersonal = PersonalSenders::ownersWithOpenPersonal();
        $users = User::query()
            ->when($this->option('user'), fn ($q, $id) => $q->where('id', (int) $id))
            ->where(fn ($q) => $q->whereNull('send_mode')->orWhere('send_mode', PersonalSenders::MODE_PERSONAL)->orWhereIn('id', $openPersonal))
            ->whereNotNull('client_organization_id')
            ->where(fn ($q) => $q->whereNotNull('sender_id')->orWhereIn('id', $withOpen))
            ->get();
        $n = ['ok' => 0, 'issued' => 0, 'replaced' => 0, 'fail' => 0];
        foreach ($users as $u) {
            $before = (int) $u->sender_id;
            $r = $personal->ensure($u, in_array((int) $u->id, $openPersonal, true));
            if ($r['status'] !== 'ok') {
                $n['fail']++;
                $this->warn("#{$u->id} {$u->email}: {$r['status']} " . ($r['message'] ?? ''));
                continue;
            }
            if (isset($r['replaced'])) {
                $n['replaced']++;
                $this->line("#{$u->id}: ящик #{$r['replaced']} заменён на #{$r['sender_id']}");
            } elseif ($before !== (int) $r['sender_id']) {
                $n['issued']++;
                $this->line("#{$u->id}: выдан ящик #{$r['sender_id']}");
            } else {
                $n['ok']++;
            }
        }
        $this->info("Исправны {$n['ok']}, выдано {$n['issued']}, заменено {$n['replaced']}, не удалось {$n['fail']}");

        return self::SUCCESS;
    }
}
