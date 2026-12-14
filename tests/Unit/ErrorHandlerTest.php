<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\ErrorHandler;
use ErrorException;
use PHPUnit\Framework\TestCase;

final class ErrorHandlerTest extends TestCase
{
    private int $errorReporting;

    protected function setUp(): void
    {
        // PHPUnit lowers error_reporting() while its own handler runs; a real entry point has E_ALL.
        $this->errorReporting = error_reporting(E_ALL);
        ErrorHandler::install();
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        error_reporting($this->errorReporting);
    }

    public function testAWarningBecomesAnException(): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('something failed');

        trigger_error('something failed', E_USER_WARNING);
    }

    public function testANoticeBecomesAnException(): void
    {
        $this->expectException(ErrorException::class);

        trigger_error('note this', E_USER_NOTICE);
    }

    public function testAWarningSilencedWithTheAtOperatorIsLeftToTheCaller(): void
    {
        error_clear_last();

        @trigger_error('checked by the caller', E_USER_WARNING);

        self::assertSame('checked by the caller', error_get_last()['message'] ?? null);
    }
}
