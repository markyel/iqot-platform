<?php

namespace Tests\Unit;

use App\Console\Commands\RelayReport;
use App\Services\Senders\RelayHttpMailer;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RelayReportTest extends TestCase
{
    public function test_bounce_belongs_to_last_letter_before_it(): void
    {
        $l = [['2026-12-17 10:00:00', 'a'], ['2026-12-18 10:00:00', 'b']];
        $this->assertSame('a', RelayReport::relayOf($l, '2026-12-17 10:00:05'));
        $this->assertSame('b', RelayReport::relayOf($l, '2026-12-19 00:00:00'));
        $this->assertNull(RelayReport::relayOf($l, '2026-12-16 00:00:00'));
    }

    public function test_mailer_remembers_relay_after_failover_and_can_be_pinned(): void
    {
        config(['services.email_dispatch.microservice_urls' => [['url' => 'http://10.0.0.1:8000', 'weight' => 3], ['url' => 'http://10.0.0.2:8000', 'weight' => 1]]]);
        Http::fake([
            '10.0.0.1:8000/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('Connection refused'),
            '10.0.0.2:8000/*' => Http::response(['success' => true, 'message_id' => '<x@y>']),
        ]);
        $m = new RelayHttpMailer();
        $this->assertSame('<x@y>', $m->send([], 4));
        $this->assertSame('10.0.0.2', $m->usedRelay);

        $m = new RelayHttpMailer();
        $m->only = 'http://10.0.0.2:8000/';
        $m->send([], 4);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '10.0.0.9'));
        $this->assertSame([['url' => 'http://10.0.0.2:8000', 'weight' => 1]], $m->endpoints());
    }
}