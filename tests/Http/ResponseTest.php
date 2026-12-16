<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Http;

use EnrolmentSync\Http\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testReplacesInvalidUtf8InsteadOfFailing(): void
    {
        $this->expectOutputString("{\"name\":\"Ren\u{FFFD}\",\"city\":\"Ōtaki\"}\n");

        Response::json(200, ['name' => "Ren\xE9", 'city' => 'Ōtaki'])->send();
    }
}
