<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\Tests\Unit\Generated;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class DocsExampleTest extends TestCase
{
    public function testExamplesOpenStreamsInTheRightMode(): void
    {
        $docs = __DIR__ . '/../../../docs';

        self::assertStringContainsString("target: Stream::fromFile('path/to/file', 'wb')", (string) file_get_contents("{$docs}/storage/client/download.md"));
        self::assertStringContainsString("contents: Stream::fromFile('path/to/file'))", (string) file_get_contents("{$docs}/storage/client/upload.md"));
    }
}
