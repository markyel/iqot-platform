<?php

namespace App\Services\Api;

use Illuminate\Support\Facades\Cache;

/**
 * Несрочные задачи ИИ ждут свой шлюз (решение владельца 05.12.2026). Мониторинг (цена со страницы, признаки товара) —
 * ~98% платного расхода, а ~97% платных вызовов были переполнением мест шлюза днём при свободной ночи. Нет места —
 * задача откладывается (jsonCompletion бросает AiDeferredException), а не идёт в RouterAI.
 *
 * Предохранитель: если отложенные задачи 6 ч подряд ни разу не получили место на шлюзе (3090 выключена / занята
 * картинками), они снова могут ходить в резерв — в пределах дневного потолка ₽ (МСК-сутки). Любой их успех на шлюзе
 * обнуляет счёт застоя.
 */
class DeferredAi
{
    private const SINCE_KEY = 'ai:defer:since';

    public static function enabled(): bool
    {
        return (bool) config('services.openai_classifier.defer.enabled', true);
    }

    /** Отложенным задачам сейчас можно в платный резерв (застой дольше порога и потолок дня не выбран). */
    public static function fallbackAllowed(): bool
    {
        $since = Cache::get(self::SINCE_KEY);
        $hours = (float) config('services.openai_classifier.defer.stale_hours', 6);
        if (!$since || now()->timestamp - (int) $since < $hours * 3600) {
            return false;
        }

        return self::spentToday() < (float) config('services.openai_classifier.defer.backup_rub_per_day', 100);
    }

    /** Задачу отложили: начинаем (или продолжаем) счёт застоя. */
    public static function deferred(): void
    {
        Cache::add(self::SINCE_KEY, now()->timestamp, now()->addDays(3));
        $key = 'ai:defer:count:' . self::day();
        Cache::add($key, 0, now()->addDays(3));
        Cache::increment($key);
    }

    /** Отложенная задача получила ответ своего шлюза — застоя нет. */
    public static function localOk(): void
    {
        if (Cache::has(self::SINCE_KEY)) {
            Cache::forget(self::SINCE_KEY);
        }
    }

    public static function addBackupRub(float $rub): void
    {
        if ($rub <= 0) {
            return;
        }
        $key = 'ai:defer:backup_kop:' . self::day();
        Cache::add($key, 0, now()->addDays(3));
        Cache::increment($key, (int) round($rub * 100));
    }

    public static function spentToday(): float
    {
        return (int) Cache::get('ai:defer:backup_kop:' . self::day(), 0) / 100;
    }

    public static function deferredToday(): int
    {
        return (int) Cache::get('ai:defer:count:' . self::day(), 0);
    }

    /**
     * Стоит ли сейчас вообще начинать несрочную работу с ИИ: шлюз недоступен, а резерв закрыт. «Все места заняты в эту
     * секунду» — не повод (06.12.2026): места освобождаются за секунды, вызов подождёт slot_wait_seconds.
     */
    public static function shouldWait(): bool
    {
        if (!self::enabled() || OpenAIClassifierClient::backupConfig() === null || self::fallbackAllowed()) {
            return false;
        }

        return OpenAIClassifierClient::primaryUnavailable();
    }

    private static function day(): string
    {
        return now('Europe/Moscow')->format('Ymd');
    }
}
