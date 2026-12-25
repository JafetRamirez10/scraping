<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\HardBounceDetector;
use RuntimeException;
use Tests\TestCase;

class HardBounceDetectorTest extends TestCase
{
    public function test_detects_smtp_550_551_and_553_in_the_exception_chain(): void
    {
        $this->assertTrue(HardBounceDetector::matches(
            new RuntimeException('wrapper', 0, new RuntimeException('Expected response code "250" but got code "550", with message "550 5.1.1 User unknown"')),
        ));
        $this->assertTrue(HardBounceDetector::matches(new RuntimeException('551 User not local')));
        $this->assertTrue(HardBounceDetector::matches(new RuntimeException('553 Mailbox name not allowed')));
        $this->assertFalse(HardBounceDetector::matches(new RuntimeException('smtp down')));
        $this->assertFalse(HardBounceDetector::matches(new RuntimeException('timeout 450')));
    }
}
