<?php

declare(strict_types=1);

namespace App\Tests;

use App\MCP\LogSanitizer;
use App\MCP\QualityCommandRunner;
use PHPUnit\Framework\TestCase;

final class McpQualityCommandSecurityTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = dirname(__DIR__);
    }

    public function testItBlocksQualityToolsInProdEnvironment(): void
    {
        $runner = new QualityCommandRunner(new LogSanitizer(), 'prod', $this->projectDir);

        self::assertFalse($runner->isEnvironmentAllowed());
        $this->expectException(\RuntimeException::class);
        $runner->run(QualityCommandRunner::TOOL_PHPSTAN);
    }

    public function testItRejectsUnknownArguments(): void
    {
        $runner = new QualityCommandRunner(new LogSanitizer(), 'test', $this->projectDir);

        $this->expectException(\InvalidArgumentException::class);
        $runner->run(QualityCommandRunner::TOOL_COMPOSER_AUDIT, ['format' => 'plain']);
    }

    public function testItRejectsPathTraversalAndDisallowedPaths(): void
    {
        $runner = new QualityCommandRunner(new LogSanitizer(), 'test', $this->projectDir);

        foreach (['../composer.json', '/etc/passwd', '-v', 'src/Entity/User.php', 'tests/missing.php'] as $badPath) {
            try {
                $runner->run(QualityCommandRunner::TOOL_PHPUNIT, ['path' => $badPath]);
                self::fail(sprintf('Expected InvalidArgumentException for path: %s', $badPath));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testItRejectsUnsafePhpUnitFilters(): void
    {
        $runner = new QualityCommandRunner(new LogSanitizer(), 'test', $this->projectDir);

        foreach (['--help', 'foo;id', 'foo bar', str_repeat('a', 101)] as $badFilter) {
            try {
                $runner->run(QualityCommandRunner::TOOL_PHPUNIT, ['filter' => $badFilter]);
                self::fail(sprintf('Expected InvalidArgumentException for filter: %s', $badFilter));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testItRunsPhpStanWithStructuredOutput(): void
    {
        $runner = new QualityCommandRunner(new LogSanitizer(), 'test', $this->projectDir);
        $result = $runner->run(QualityCommandRunner::TOOL_PHPSTAN, ['path' => 'src/MCP']);

        self::assertSame(QualityCommandRunner::TOOL_PHPSTAN, $result['tool']);
        self::assertSame('passed', $result['status']);
        self::assertSame(0, $result['exitCode']);
        self::assertSame([], $result['incidents']);
    }

    public function testItRunsPhpUnitOnASingleTestFile(): void
    {
        $runner = new QualityCommandRunner(new LogSanitizer(), 'test', $this->projectDir);
        $result = $runner->run(QualityCommandRunner::TOOL_PHPUNIT, [
            'path' => 'tests/McpLogSecurityTest.php',
            'filter' => 'testItRedactsSensitiveLogData',
        ]);

        self::assertSame(QualityCommandRunner::TOOL_PHPUNIT, $result['tool']);
        self::assertSame('passed', $result['status']);
        self::assertSame(0, $result['exitCode']);
        self::assertSame(1, $result['summary']['tests']);
        self::assertSame([], $result['incidents']);
    }
}
