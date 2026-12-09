<?php

namespace App\Tests;

use App\MCP\ApplicationLogReader;
use App\MCP\LogSanitizer;
use PHPUnit\Framework\TestCase;

final class McpLogSecurityTest extends TestCase
{
    public function testItRedactsSensitiveLogData(): void
    {
        $sanitizer = new LogSanitizer();
        $output = $sanitizer->sanitize('Authorization: Bearer secret-token password="p@ssword" email=user@example.com 10.0.0.1');

        self::assertStringNotContainsString('Bearer', $output);
        self::assertStringNotContainsString('secret-token', $output);
        self::assertStringNotContainsString('p@ssword', $output);
        self::assertStringNotContainsString('user@example.com', $output);
        self::assertStringNotContainsString('10.0.0.1', $output);
    }

    public function testItCapsLimitAndReadsOnlyAllowedLogFiles(): void
    {
        $directory = sys_get_temp_dir() . '/mcp-log-' . uniqid();
        mkdir($directory);
        $now = new \DateTimeImmutable();
        $first = $now->modify('-1 minute')->format(DATE_ATOM);
        $second = $now->modify('-2 minutes')->format(DATE_ATOM);
        file_put_contents($directory . '/dev.log', sprintf("[%s] app.ERROR: primer\n[%s] app.INFO: segundo\n", $first, $second));
        file_put_contents($directory . '/secret.log', sprintf("[%s] app.ERROR: no debe aparecer\n", $now->format(DATE_ATOM)));

        $reader = new ApplicationLogReader(new LogSanitizer(), $directory);
        $data = $reader->read(['limit' => 999, 'level' => 'all']);

        self::assertSame(100, $data['appliedLimit']);
        self::assertSame(2, $data['count']);
        self::assertStringNotContainsString('no debe aparecer', json_encode($data));

        rmdir($directory);
    }
}
