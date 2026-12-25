<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Briva\BrivaSnapClient;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Support\SnapNotification;

class CustomerNumberTest extends TestCase
{
    public function test_numbers_are_unique_even_with_pending_rows(): void
    {
        BriVaPaymentLog::create(['tenant_id' => 't1', 'customer_no' => '0000000000005', 'status' => 'PENDING']);

        $a = (new BrivaSnapClient('t1'))->generateCustomerNo();
        $b = (new BrivaSnapClient('t1'))->generateCustomerNo();

        $this->assertNotSame($a, $b);
        $this->assertSame('0000000000006', $a);
        $this->assertSame('0000000000007', $b);
    }

    public function test_amount_comparison_uses_exact_decimal_math(): void
    {
        $this->assertTrue(SnapNotification::sameAmount('10000', '10000.00'));
        $this->assertFalse(SnapNotification::sameAmount('10000.01', '10000.00'));
        $this->assertFalse(SnapNotification::sameAmount('1e4', '10000.00'));
        $this->assertFalse(SnapNotification::sameAmount(10000.0, '10000.00'));
    }
}
