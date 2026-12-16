<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\Tte\TteVerifySlots;
use PHPUnit\Framework\TestCase;

/**
 * A verification holds a PHP worker for up to 90 s, so only a few may run at
 * once across the app and the admin page (review B2).
 */
class TteVerifySlotsLogicTest extends TestCase
{
    public function test_slot_count_defaults_to_three_and_is_bounded(): void
    {
        $this->assertSame(3, TteVerifySlots::count(null));
        $this->assertSame(3, TteVerifySlots::count('0'));
        $this->assertSame(3, TteVerifySlots::count('x'));
        $this->assertSame(5, TteVerifySlots::count('5'));
        $this->assertSame(TteVerifySlots::MAX_SLOTS, TteVerifySlots::count('500'));
    }

    public function test_slots_are_tried_in_turn_and_the_first_free_one_is_held(): void
    {
        $tried = [];
        $held = TteVerifySlots::acquire(3, function (int $slot) use (&$tried) {
            $tried[] = $slot;

            return $slot === 2 ? 'lock-2' : null;
        });

        $this->assertSame('lock-2', $held);
        $this->assertSame([1, 2], $tried);
    }

    public function test_no_free_slot_gives_null(): void
    {
        $tried = [];
        $this->assertNull(TteVerifySlots::acquire(3, function (int $slot) use (&$tried) {
            $tried[] = $slot;

            return null;
        }));
        $this->assertSame([1, 2, 3], $tried);
    }

    public function test_key_names_a_slot(): void
    {
        $this->assertSame('nawasara-asn-portal:tte-verify-slot-2', TteVerifySlots::key(2));
    }
}
