<?php

namespace Tests\Unit\Identity;

use App\Modules\Identity\Support\PhoneNumber;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    public function test_local_nigerian_number_is_normalized_to_e164(): void
    {
        $this->assertSame('+2348031234567', PhoneNumber::normalize('08031234567'));
        $this->assertSame('+2348031234567', PhoneNumber::normalize('0803 123 4567'));
    }

    public function test_e164_input_is_kept(): void
    {
        $this->assertSame('+2348031234567', PhoneNumber::normalize('+2348031234567'));
    }

    public function test_invalid_input_returns_null(): void
    {
        $this->assertNull(PhoneNumber::normalize('abc'));
        $this->assertNull(PhoneNumber::normalize('12345'));
        $this->assertNull(PhoneNumber::normalize(''));
    }

    public function test_mask_hides_middle_digits(): void
    {
        $this->assertSame('+234803****567', PhoneNumber::mask('+2348031234567'));
    }
}
