<?php

namespace Tests\Unit\Monitoring;

use App\Services\Monitoring\ClientFeedback;
use PHPUnit\Framework\TestCase;

class ClientFeedbackTest extends TestCase
{
    public function test_source_id(): void
    {
        $this->assertSame(['L', 189981], ClientFeedback::parseSourceId('L189981'));
        $this->assertSame(['K', 12], ClientFeedback::parseSourceId(' K12 '));
        $this->assertNull(ClientFeedback::parseSourceId('189981'));
        $this->assertNull(ClientFeedback::parseSourceId('X1'));
        $this->assertNull(ClientFeedback::parseSourceId(null));
    }
}
