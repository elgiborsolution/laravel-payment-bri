<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Qris\QrisMultiTenantClient;

class QrisAmountFormatTest extends TestCase
{
    private function format(mixed $value): string
    {
        $client = (new \ReflectionClass(QrisMultiTenantClient::class))->newInstanceWithoutConstructor();

        return (new \ReflectionMethod(QrisMultiTenantClient::class, 'formatAmount'))->invoke($client, $value);
    }

    public function test_normal_amounts_keep_their_format(): void
    {
        $this->assertSame('10000.00', $this->format('10000'));
        $this->assertSame('10000.00', $this->format(10000));
        $this->assertSame('10000.50', $this->format('10000.5'));
        $this->assertSame('10000.25', $this->format('10000.25'));
    }

    public function test_rounds_half_up_exactly(): void
    {
        $this->assertSame('1.01', $this->format('1.005'));
        $this->assertSame('1.00', $this->format('1.00499999999999999999'));
        $this->assertSame('123456789012345678.13', $this->format('123456789012345678.125'));
        $this->assertSame('0.01', $this->format('0.005'));
    }

    public function test_rejects_non_positive_and_non_plain_amounts(): void
    {
        foreach (['-5', '-0.01', '0', '0.004', '1e3', 'abc', ''] as $bad) {
            try {
                $this->format($bad);
                $this->fail("accepted {$bad}");
            } catch (\ESolution\BriPayments\Exceptions\BriValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
