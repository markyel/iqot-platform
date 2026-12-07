<?php

namespace Tests\Unit;

use App\Services\Api\AiDeferredException;
use App\Services\Api\DeferredAi;
use App\Services\Api\OpenAIClassifierClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Несрочные задачи ИИ ждут свой шлюз, а не платный резерв (05.12.2026). */
class AiDeferredTest extends TestCase
{
    private const GW = 'https://llm.liftway.ru/v1';

    private const RA = 'https://routerai.ru/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'services.openai_classifier.by_caller' => [],
            'services.openai_classifier.models' => [],
            'services.openai_classifier.default_model' => 'local/qwen3.8-27b',
            'services.openai_classifier.primary_concurrency' => 1,
            'services.openai_classifier.primary_concurrency_night' => 0,
            'services.openai_classifier.defer' => ['enabled' => true, 'stale_hours' => 6, 'backup_rub_per_day' => 100, 'slot_wait_seconds' => 1],
            'services.openai_classifier.backup' => ['enabled' => true, 'base_url' => self::RA, 'api_key' => 'rk',
                'models' => '', 'reasoning_effort' => 'low', 'default_model' => 'qwen/qwen3.8-27b'],
        ]);
        Cache::flush();
    }

    private function client(): OpenAIClassifierClient
    {
        return new OpenAIClassifierClient(self::GW, 'gk', '', 'gpt-4o-mini', 'gpt-4o', 120);
    }

    private static function ok(string $content, float $cost = 0.0): array
    {
        return ['choices' => [['message' => ['content' => $content]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'cost' => $cost]];
    }

    public function test_free_gateway_serves_deferrable_and_clears_stale(): void
    {
        Cache::put('ai:defer:since', now()->subHours(2)->timestamp);
        Http::fake([self::GW . '/*' => Http::response(self::ok('{"a":1}')), self::RA . '/*' => Http::response(self::ok('{"a":2}'))]);

        $this->assertSame(['a' => 1], $this->client()->jsonCompletion('gpt-4o', 's', 'u', 400, 0.0, ['defer' => true]));
        $this->assertNull(Cache::get('ai:defer:since'));
    }

    public function test_busy_gateway_defers_instead_of_routerai(): void
    {
        $held = Cache::lock('ai:primary:slot:0', 300);
        $this->assertTrue($held->get());
        Http::fake([self::GW . '/*' => Http::response(self::ok('{"a":1}')), self::RA . '/*' => Http::response(self::ok('{"a":2}'))]);
        $this->assertFalse(DeferredAi::shouldWait(), 'занято в эту секунду — не повод откладывать до загрузки');

        try {
            $this->client()->jsonCompletion('gpt-4o', 's', 'u', 400, 0.0, ['defer' => true]);
            $this->fail('должно отложиться');
        } catch (AiDeferredException $e) {
            $this->assertStringContainsString('busy', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->assertNotNull(Cache::get('ai:defer:since'));
        $this->assertSame(1, DeferredAi::deferredToday());
        // Срочная задача при этом идёт в резерв, как раньше.
        $this->assertSame(['a' => 2], $this->client()->jsonCompletion('gpt-4o', 's', 'u'));
        $held->release();
    }

    public function test_gateway_down_defers_and_marks_down(): void
    {
        Http::fake([self::GW . '/*' => Http::response('offline', 503), self::RA . '/*' => Http::response(self::ok('{"a":2}'))]);

        $this->expectException(AiDeferredException::class);
        try {
            $this->client()->jsonCompletion('gpt-4o', 's', 'u', 400, 0.0, ['defer' => true]);
        } finally {
            $this->assertTrue(OpenAIClassifierClient::primaryUnavailable());
            $this->assertTrue(DeferredAi::shouldWait());
            Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::RA));
        }
    }

    public function test_after_stale_hours_backup_opens_within_daily_cap(): void
    {
        Cache::put('ai:defer:since', now()->subHours(7)->timestamp);
        Cache::put('ai:primary:down', 1, 300);
        Http::fake([self::GW . '/*' => Http::response('offline', 503), self::RA . '/*' => Http::response(self::ok('{"a":2}', 0.4))]);

        $this->assertTrue(DeferredAi::fallbackAllowed());
        $this->assertFalse(DeferredAi::shouldWait());
        $this->assertSame(['a' => 2], $this->client()->jsonCompletion('gpt-4o', 's', 'u', 400, 0.0, ['defer' => true]));
        $this->assertEqualsWithDelta(0.4, DeferredAi::spentToday(), 0.001);

        DeferredAi::addBackupRub(100);
        $this->assertFalse(DeferredAi::fallbackAllowed(), 'потолок дня выбран');
    }

    public function test_invalid_json_not_retried_via_backup_when_deferred(): void
    {
        Http::fake([self::GW . '/*' => Http::response(self::ok('не json')), self::RA . '/*' => Http::response(self::ok('{"a":2}'))]);

        try {
            $this->client()->jsonCompletion('gpt-4o', 's', 'u', 400, 0.0, ['defer' => true]);
            $this->fail('битый JSON должен бросать');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(AiDeferredException::class, $e);
        }
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::RA));
    }

    public function test_daytime_slot_reserved_for_urgent(): void
    {
        config(['services.openai_classifier.primary_concurrency' => 2, 'services.openai_classifier.primary_night_hours' => '',
            'services.openai_classifier.defer.urgent_reserved_slots' => 1]);
        $this->assertSame(1, OpenAIClassifierClient::urgentReservedSlots());
        $held = Cache::lock('ai:primary:slot:1', 300); // место мониторинга занято, место срочных свободно
        $this->assertTrue($held->get());
        Http::fake([self::GW . '/*' => Http::response(self::ok('{"a":1}')), self::RA . '/*' => Http::response(self::ok('{"a":2}'))]);

        try {
            $this->client()->jsonCompletion('gpt-4o', 's', 'u', 400, 0.0, ['defer' => true]);
            $this->fail('несрочный не должен занять место срочных');
        } catch (AiDeferredException) {
        }
        $this->assertSame(['a' => 1], $this->client()->jsonCompletion('gpt-4o', 's', 'u'), 'срочный идёт на свой шлюз');
        $held->release();
    }

    public function test_no_reservation_at_night(): void
    {
        config(['services.openai_classifier.primary_concurrency' => 2, 'services.openai_classifier.primary_concurrency_night' => 3,
            'services.openai_classifier.primary_night_hours' => '23-7', 'services.openai_classifier.defer.urgent_reserved_slots' => 1]);
        $this->assertSame(0, OpenAIClassifierClient::urgentReservedSlots(new \DateTimeImmutable('2026-12-07 22:30:00', new \DateTimeZone('UTC')))); // 01:30 МСК
        $this->assertSame(1, OpenAIClassifierClient::urgentReservedSlots(new \DateTimeImmutable('2026-12-07 09:00:00', new \DateTimeZone('UTC')))); // 12:00 МСК
        config(['services.openai_classifier.primary_concurrency' => 1]);
        $this->assertSame(0, OpenAIClassifierClient::urgentReservedSlots(new \DateTimeImmutable('2026-12-07 09:00:00', new \DateTimeZone('UTC'))), 'одно место — не резервируем');
    }

    public function test_disabled_behaves_as_before(): void
    {
        config(['services.openai_classifier.defer.enabled' => false]);
        $held = Cache::lock('ai:primary:slot:0', 300);
        $this->assertTrue($held->get());
        Http::fake([self::GW . '/*' => Http::response(self::ok('{"a":1}')), self::RA . '/*' => Http::response(self::ok('{"a":2}'))]);

        $this->assertSame(['a' => 2], $this->client()->jsonCompletion('gpt-4o', 's', 'u', 400, 0.0, ['defer' => true]));
        $this->assertFalse(DeferredAi::shouldWait());
        $held->release();
    }
}
