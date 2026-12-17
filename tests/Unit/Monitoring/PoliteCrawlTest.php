<?php

namespace Tests\Unit\Monitoring;

use App\Services\Monitoring\Web\DomainSlots;
use App\Services\Monitoring\Web\PageFetcher;
use App\Services\Monitoring\Web\RobotsTxt;
use App\Services\Monitoring\Web\SiteGuard;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Правила вежливого обхода (16.12.2026, жалоба elevator-shop.ru хостеру). */
class PoliteCrawlTest extends TestCase
{
    /** @var array<int,int> интервалы, с которыми просили слот домена */
    public array $intervals = [];

    private function fetcher(): PageFetcher
    {
        $slots = $this->createMock(DomainSlots::class);
        $slots->method('reserve')->willReturnCallback(function (string $d, int $ms): int {
            $this->intervals[] = $ms;

            return 0;
        });

        return new PageFetcher($slots);
    }

    public function test_robots_delay(): void
    {
        $this->assertSame(10_000, RobotsTxt::parse("User-agent: *\nCrawl-delay: 10")->delayMs());
        // lzpro.ru: две группы «*» — паузы и запреты складываются, берём самую большую паузу.
        $r = RobotsTxt::parse("User-agent: Yandex\nCrawl-delay: 1\n\nUser-agent: *\nDisallow: /cart\nCrawl-delay: 3\nRequest-rate: 1/10\n\nUser-agent: *\nDisallow: /admin");
        $this->assertSame(10_000, $r->delayMs());
        $this->assertFalse($r->isAllowed('/cart'));
        $this->assertFalse($r->isAllowed('/admin'));
        $this->assertTrue($r->isAllowed('/catalog/x'));
        $this->assertSame(0, RobotsTxt::parse("User-agent: msnbot\nCrawl-delay: 10\nUser-agent: *\nDisallow:")->delayMs());
        $this->assertSame(1_500, RobotsTxt::parse("User-agent: *\nCrawl-delay: 1.5")->delayMs());
        $this->assertSame(60_000, RobotsTxt::parse("User-agent: *\nRequest-rate: 5/5m")->delayMs());
    }

    public function test_own_group_wins_over_star(): void
    {
        $r = RobotsTxt::parse("User-agent: *\nAllow: /\n\nUser-agent: IQOTBot\nDisallow: /");
        $this->assertFalse($r->isAllowed('/catalog'));
    }

    public function test_robots_delay_goes_to_domain_slot(): void
    {
        Http::fake(['*/robots.txt' => Http::response("User-agent: *\nCrawl-delay: 10"), '*' => Http::response('<html>ок</html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertTrue($this->fetcher()->fetch('https://a.ru/p', ['rate_ms' => 4000])->ok());
        $this->assertSame([10_000], $this->intervals);
        Http::assertSent(fn ($r) => str_contains($r->header('User-Agent')[0], 'IQOTBot'));
    }

    public function test_unreadable_robots_means_no_visit(): void
    {
        foreach ([500, 403, 429] as $status) {
            \Illuminate\Support\Facades\Cache::flush();
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*/robots.txt' => Http::response('', $status), '*' => Http::response('<html></html>')]);
            $res = $this->fetcher()->fetch('https://b.ru/p');
            $this->assertFalse($res->ok(), (string) $status);
            $this->assertFalse($res->blockedByRobots);
            Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/p'));
        }
    }

    public function test_missing_robots_means_no_limits(): void
    {
        Http::fake(['*/robots.txt' => Http::response('', 404), '*' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertTrue($this->fetcher()->fetch('https://c.ru/p')->ok());
    }

    public function test_daily_site_limit(): void
    {
        config(['monitoring.fetch.site_per_day' => 3, 'monitoring.index.site_per_day' => 2]);
        Http::fake(['*/robots.txt' => Http::response('', 404), '*' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html'])]);
        $f = $this->fetcher();
        $this->assertTrue($f->fetch('https://d.ru/1', ['index' => true])->ok());
        $this->assertTrue($f->fetch('https://www.d.ru/2', ['index' => true])->ok());
        $this->assertTrue($f->fetch('https://d.ru/3', ['index' => true])->siteLimit); // доля индексации выбрана
        $this->assertTrue($f->fetch('https://d.ru/4')->ok()); // проверке цены место осталось
        $this->assertTrue($f->fetch('https://d.ru/5')->siteLimit);
        $this->assertTrue($f->fetch('https://e.ru/1')->ok());
        $this->travel(1)->days();
        $this->assertTrue($f->fetch('https://d.ru/6')->ok());
    }

    public function test_silent_site_is_stopped_with_growing_pause(): void
    {
        $fails = function (int $n): ?int {
            $days = null;
            for ($i = 0; $i < $n; $i++) {
                $this->travel(4)->minutes();
                SiteGuard::success('other.ru', 'direct'); // канал жив — другие сайты открываются
                $days = SiteGuard::failure('shop.ru', 'direct');
            }

            return $days;
        };
        $this->assertNull($fails(4));
        $this->assertSame(1, $fails(1));
        $this->assertSame(3, $fails(5));
        $this->assertSame(7, $fails(5));
        SiteGuard::success('shop.ru', 'direct');
        $this->assertSame(1, $fails(5)); // ответил — счёт сначала
    }

    public function test_our_own_outage_does_not_stop_sites(): void
    {
        SiteGuard::success('other.ru', 'direct');
        for ($i = 0; $i < 20; $i++) {
            $this->travel(4)->minutes();
            $this->assertNull(SiteGuard::failure('shop.ru', 'direct'));
        }
    }

    public function test_closed_site_is_not_visited_by_anyone(): void
    {
        \Illuminate\Support\Facades\Cache::put('mon:sites:closed', ['closed.ru'], 300);
        Http::fake(['*' => Http::response('<html>ок</html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertTrue(SiteGuard::closed('https://www.closed.ru/p'));
        $this->assertFalse(SiteGuard::closed('https://open.ru/p'));
        $this->assertFalse($this->fetcher()->fetch('https://closed.ru/p', ['respect_robots' => false])->ok());
        $this->assertFalse($this->fetcher()->robotsAllow('https://shop.closed.ru/p'));
        $this->assertNull((new \App\Services\Discovery\SupplierPageParser())->fetch('https://closed.ru/p'));
        $this->assertNull((new \App\Services\Analysis\WebPageFetcher(8000, 15))->fetch('https://closed.ru/p'));
        Http::assertNothingSent();
    }

    public function test_supplier_discovery_obeys_robots(): void
    {
        Http::fake(['*/robots.txt' => Http::response("User-agent: *\nDisallow: /private"), '*' => Http::response('<html>контакты</html>', 200, ['Content-Type' => 'text/html'])]);
        $p = new \App\Services\Discovery\SupplierPageParser();
        $this->assertNull($p->fetch('https://b.ru/private/x'));
        $this->assertNotNull($p->fetch('https://b.ru/contacts'));
    }
}
