<?php

namespace Tests\Unit;

use App\Services\AliasExp\AliasMailboxFactory;
use Tests\TestCase;

class AliasDomainRampTest extends TestCase
{
    public function test_new_domain_gets_few_mailboxes_a_day(): void
    {
        $q = fn (float $age) => AliasMailboxFactory::rampQuota($age, '3:1,7:2,14:3');
        $this->assertSame([1, 1, 2, 2, 3, 3, null, null], array_map($q, [0.1, 2.9, 3, 6.5, 7, 13.9, 14, 60]));
        $this->assertNull(AliasMailboxFactory::rampQuota(0, '')); // разогрев выключен
    }
}