<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Briva\BrivaSnapClient;
use ESolution\BriPayments\Exceptions\BriApiException;
use ESolution\BriPayments\Exceptions\BriException;
use ESolution\BriPayments\Exceptions\BriValidationException;
use ESolution\BriPayments\Testing\BriFake;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Typed exceptions: invalid input = BriValidationException, every outbound failure = BriApiException. */
class ExceptionsTest extends TestCase
{
    public function test_invalid_client_input_throws_validation_exception_before_sending(): void
    {
        BriFake::fake();
        BriFake::client('t1');
        Http::preventStrayRequests();

        try {
            (new BrivaSnapClient('t1'))->updateStatus('77777000', 'X');
            $this->fail('expected BriValidationException');
        } catch (BriValidationException $e) {
            $this->assertInstanceOf(BriException::class, $e);
        }
    }

    public function test_connection_errors_are_api_exceptions(): void
    {
        BriFake::fake()->failNext('token', new ConnectionException('timed out'));
        BriFake::client('t1');

        try {
            (new BrivaSnapClient('t1'))->getToken(true);
            $this->fail('expected BriApiException');
        } catch (BriApiException $e) {
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }
    }
}
