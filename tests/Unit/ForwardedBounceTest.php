<?php

namespace Tests\Unit;

use App\Services\Senders\IncomingEmailRouter;
use Tests\TestCase;

class ForwardedBounceTest extends TestCase
{
    public function test_forwarded_copy_is_not_a_rejection_of_our_letter(): void
    {
        $this->assertTrue(IncomingEmailRouter::isForwardedCopy("The following address(es) failed:\n\n  89150000000@mail.ru\n    (ultimately generated from info@kone.su)\n    host mxs.mail.ru [94.100.180.31]\n    550 spam message rejected."));
        $this->assertTrue(IncomingEmailRouter::isForwardedCopy("  box@mail.ru\n    (generated from info@otis.su)\n"));
        $this->assertFalse(IncomingEmailRouter::isForwardedCopy("  lift-box@mail.ru\n    host mxs.mail.ru [94.100.180.31]\n    550 spam message rejected. This report was generated from our server."));
    }
}