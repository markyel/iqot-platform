<?php

namespace Tests\Unit;

use App\Services\Taxonomy\TaxonomyCandidates;
use PHPUnit\Framework\TestCase;

class TaxonomyCandidatesTest extends TestCase
{
    public function test_norm_key_groups_same_meaning(): void
    {
        $this->assertSame(TaxonomyCandidates::normKey('Запчасти для сельхозтехники'), TaxonomyCandidates::normKey('Сельхозтехника: запчасти'));
        $this->assertSame(TaxonomyCandidates::normKey('Шины и диски'), TaxonomyCandidates::normKey('Диски и шины'));
        $this->assertNotSame(TaxonomyCandidates::normKey('Шины'), TaxonomyCandidates::normKey('Фильтры'));
        $this->assertSame('', TaxonomyCandidates::normKey('и, для'));
    }
}
