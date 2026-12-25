<?php

declare(strict_types=1);

namespace App\Support;

use Throwable;

class HardBounceDetector
{
    public static function matches(Throwable $exception): bool
    {
        $current = $exception;

        while ($current !== null) {
            if (preg_match('/\b(550|551|553)\b/', $current->getMessage()) === 1) {
                return true;
            }

            $current = $current->getPrevious();
        }

        return false;
    }
}
