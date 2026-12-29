<?php

declare(strict_types=1);

namespace App\MCP;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

final class QualityCommandRunner
{
    public const TOOL_PHPUNIT = 'run_phpunit';
    public const TOOL_PHPSTAN = 'run_phpstan';
    public const TOOL_COMPOSER_AUDIT = 'run_composer_audit';

    public const ALLOWED_TOOLS = [
        self::TOOL_PHPUNIT,
        self::TOOL_PHPSTAN,
        self::TOOL_COMPOSER_AUDIT,
    ];

    public const REQUIRED_ROLE = 'ROLE_MCP_OPERATOR';

    private const ALLOWED_ENVIRONMENTS = ['dev', 'test'];
    private const MAX_OUTPUT_BYTES = 65536;
    private const MAX_INCIDENTS = 100;
    private const MAX_FILTER_LENGTH = 100;
    private const MAX_PATH_LENGTH = 200;

    private const PHPUNIT_TIMEOUT = 60;
    private const PHPSTAN_TIMEOUT = 60;
    private const AUDIT_TIMEOUT = 30;

    public function __construct(
        private readonly LogSanitizer $sanitizer,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly int $phpunitTimeout = self::PHPUNIT_TIMEOUT,
        private readonly int $phpstanTimeout = self::PHPSTAN_TIMEOUT,
        private readonly int $auditTimeout = self::AUDIT_TIMEOUT,
    ) {
    }

    public function isEnvironmentAllowed(): bool
    {
        return in_array($this->environment, self::ALLOWED_ENVIRONMENTS, true);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function run(string $toolName, array $arguments = []): array
    {
        if (!$this->isEnvironmentAllowed()) {
            throw new \RuntimeException('Herramienta no disponible en este entorno');
        }

        return match ($toolName) {
            self::TOOL_PHPUNIT => $this->runPhpUnit($arguments),
            self::TOOL_PHPSTAN => $this->runPhpStan($arguments),
            self::TOOL_COMPOSER_AUDIT => $this->runComposerAudit($arguments),
            default => throw new \InvalidArgumentException('Tool not found'),
        };
    }

    /**
     * @return list<string>
     */
    public static function allowedArgumentsFor(string $toolName): array
    {
        return match ($toolName) {
            self::TOOL_PHPUNIT => ['path', 'filter'],
            self::TOOL_PHPSTAN => ['path'],
            self::TOOL_COMPOSER_AUDIT => [],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function runPhpUnit(array $arguments): array
    {
        $this->assertAllowedArgumentKeys($arguments, self::allowedArgumentsFor(self::TOOL_PHPUNIT));

        $binary = $this->resolvePhpBinary();
        $phpunitScript = $this->projectDir . '/bin/phpunit';
        if (!is_file($phpunitScript)) {
            return $this->missingBinaryResult(self::TOOL_PHPUNIT, 'bin/phpunit no encontrado');
        }

        $junitFile = tempnam(sys_get_temp_dir(), 'mcp-phpunit-');
        $command = [$binary, 'bin/phpunit', '--colors=never', '--do-not-cache-result'];
        if (is_string($junitFile)) {
            $command[] = '--log-junit=' . $junitFile;
        }

        if (isset($arguments['filter'])) {
            $command[] = '--filter';
            $command[] = $this->validateFilter($arguments['filter']);
        }

        if (isset($arguments['path'])) {
            $command[] = $this->validateRelativePath($arguments['path'], ['tests'], true);
        }

        try {
            $execution = $this->execute($command, $this->phpunitTimeout, ['APP_ENV' => 'test']);
            $parsed = is_string($junitFile) && is_file($junitFile) ? $this->parseJUnit($junitFile) : null;
        } finally {
            if (is_string($junitFile) && is_file($junitFile)) {
                unlink($junitFile);
            }
        }

        $rawOutput = trim($execution['stdout'] . ($execution['stderr'] !== '' ? "\n" . $execution['stderr'] : ''));
        $sanitized = $this->sanitizeAndTruncate($rawOutput);

        if ($execution['timedOut']) {
            return [
                'tool' => self::TOOL_PHPUNIT,
                'status' => 'timeout',
                'exitCode' => $execution['exitCode'],
                'durationMs' => $execution['durationMs'],
                'summary' => ['timeoutSeconds' => $this->phpunitTimeout],
                'incidents' => [],
                'output' => $sanitized['text'],
                'truncated' => $sanitized['truncated'],
            ];
        }

        $status = $execution['exitCode'] === 0 ? 'passed' : 'failed';
        $summary = $parsed['summary'] ?? ['exitCode' => $execution['exitCode']];
        $incidents = $parsed['incidents'] ?? [];

        return [
            'tool' => self::TOOL_PHPUNIT,
            'status' => $status,
            'exitCode' => $execution['exitCode'],
            'durationMs' => $execution['durationMs'],
            'summary' => $summary,
            'incidents' => array_slice($incidents, 0, self::MAX_INCIDENTS),
            'incidentsTruncated' => count($incidents) > self::MAX_INCIDENTS,
            'output' => $sanitized['text'],
            'truncated' => $sanitized['truncated'],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function runPhpStan(array $arguments): array
    {
        $this->assertAllowedArgumentKeys($arguments, self::allowedArgumentsFor(self::TOOL_PHPSTAN));

        $binary = $this->resolvePhpBinary();
        $phpstanScript = $this->projectDir . '/vendor/bin/phpstan';
        if (!is_file($phpstanScript)) {
            return $this->missingBinaryResult(self::TOOL_PHPSTAN, 'vendor/bin/phpstan no instalado');
        }

        $command = [$binary, 'vendor/bin/phpstan', 'analyze', '--error-format=json', '--no-progress', '--no-interaction'];
        if (isset($arguments['path'])) {
            $command[] = $this->validateRelativePath($arguments['path'], ['src', 'tests'], false);
        }

        $execution = $this->execute($command, $this->phpstanTimeout);
        if ($execution['timedOut']) {
            $sanitized = $this->sanitizeAndTruncate($execution['stdout'] . "\n" . $execution['stderr']);

            return [
                'tool' => self::TOOL_PHPSTAN,
                'status' => 'timeout',
                'exitCode' => $execution['exitCode'],
                'durationMs' => $execution['durationMs'],
                'summary' => ['timeoutSeconds' => $this->phpstanTimeout],
                'incidents' => [],
                'output' => $sanitized['text'],
                'truncated' => $sanitized['truncated'],
            ];
        }

        $decoded = json_decode($execution['stdout'], true);
        if (!is_array($decoded)) {
            $rawOutput = trim($execution['stdout'] . ($execution['stderr'] !== '' ? "\n" . $execution['stderr'] : ''));
            $sanitized = $this->sanitizeAndTruncate($rawOutput);

            return [
                'tool' => self::TOOL_PHPSTAN,
                'status' => $execution['exitCode'] === 0 ? 'passed' : 'error',
                'exitCode' => $execution['exitCode'],
                'durationMs' => $execution['durationMs'],
                'summary' => [],
                'incidents' => [],
                'output' => $sanitized['text'],
                'truncated' => $sanitized['truncated'],
            ];
        }

        $incidents = [];
        $files = is_array($decoded['files'] ?? null) ? $decoded['files'] : [];
        foreach ($files as $filePath => $fileData) {
            if (!is_array($fileData) || !is_array($fileData['messages'] ?? null)) {
                continue;
            }

            $relativeFile = $this->toRelativePath((string) $filePath);
            foreach ($fileData['messages'] as $message) {
                if (!is_array($message)) {
                    continue;
                }

                $incidents[] = [
                    'file' => $this->sanitizer->sanitize($relativeFile),
                    'line' => isset($message['line']) ? (int) $message['line'] : null,
                    'message' => $this->sanitizer->sanitize((string) ($message['message'] ?? '')),
                    'identifier' => isset($message['identifier']) ? $this->sanitizer->sanitize((string) $message['identifier']) : null,
                    'ignorable' => (bool) ($message['ignorable'] ?? false),
                ];
            }
        }

        $generalErrors = is_array($decoded['errors'] ?? null) ? $decoded['errors'] : [];
        foreach ($generalErrors as $generalError) {
            $incidents[] = [
                'file' => null,
                'line' => null,
                'message' => $this->sanitizer->sanitize((string) $generalError),
                'identifier' => 'phpstan.general',
                'ignorable' => false,
            ];
        }

        $totals = is_array($decoded['totals'] ?? null) ? $decoded['totals'] : [];
        $status = ($execution['exitCode'] === 0 && $incidents === []) ? 'passed' : 'issues_found';

        return [
            'tool' => self::TOOL_PHPSTAN,
            'status' => $status,
            'exitCode' => $execution['exitCode'],
            'durationMs' => $execution['durationMs'],
            'summary' => [
                'errors' => (int) ($totals['errors'] ?? count($generalErrors)),
                'fileErrors' => (int) ($totals['file_errors'] ?? 0),
                'incidentCount' => count($incidents),
            ],
            'incidents' => array_slice($incidents, 0, self::MAX_INCIDENTS),
            'incidentsTruncated' => count($incidents) > self::MAX_INCIDENTS,
            'output' => '',
            'truncated' => false,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function runComposerAudit(array $arguments): array
    {
        $this->assertAllowedArgumentKeys($arguments, self::allowedArgumentsFor(self::TOOL_COMPOSER_AUDIT));

        $composerBinary = $this->resolveComposerBinary();
        $command = [$composerBinary, 'audit', '--format=json', '--no-interaction'];
        $execution = $this->execute($command, $this->auditTimeout, ['COMPOSER_NO_INTERACTION' => '1']);

        if ($execution['timedOut']) {
            $sanitized = $this->sanitizeAndTruncate($execution['stdout'] . "\n" . $execution['stderr']);

            return [
                'tool' => self::TOOL_COMPOSER_AUDIT,
                'status' => 'timeout',
                'exitCode' => $execution['exitCode'],
                'durationMs' => $execution['durationMs'],
                'summary' => ['timeoutSeconds' => $this->auditTimeout],
                'incidents' => [],
                'output' => $sanitized['text'],
                'truncated' => $sanitized['truncated'],
            ];
        }

        $decoded = json_decode($execution['stdout'], true);
        if (!is_array($decoded)) {
            $rawOutput = trim($execution['stdout'] . ($execution['stderr'] !== '' ? "\n" . $execution['stderr'] : ''));
            $sanitized = $this->sanitizeAndTruncate($rawOutput);

            return [
                'tool' => self::TOOL_COMPOSER_AUDIT,
                'status' => $execution['exitCode'] === 0 ? 'passed' : 'error',
                'exitCode' => $execution['exitCode'],
                'durationMs' => $execution['durationMs'],
                'summary' => [],
                'incidents' => [],
                'output' => $sanitized['text'],
                'truncated' => $sanitized['truncated'],
            ];
        }

        $incidents = [];
        $advisoryCount = 0;
        $abandonedCount = 0;
        $affectedPackages = [];

        $advisories = is_array($decoded['advisories'] ?? null) ? $decoded['advisories'] : [];
        foreach ($advisories as $package => $packageAdvisories) {
            if (!is_array($packageAdvisories)) {
                continue;
            }

            $packageName = (string) $package;
            $affectedPackages[$packageName] = true;
            foreach ($packageAdvisories as $advisory) {
                if (!is_array($advisory)) {
                    continue;
                }

                ++$advisoryCount;
                $incidents[] = [
                    'type' => 'advisory',
                    'package' => $this->sanitizer->sanitize($packageName),
                    'advisoryId' => isset($advisory['advisoryId']) ? $this->sanitizer->sanitize((string) $advisory['advisoryId']) : null,
                    'cve' => isset($advisory['cve']) ? $this->sanitizer->sanitize((string) $advisory['cve']) : null,
                    'title' => $this->sanitizer->sanitize((string) ($advisory['title'] ?? '')),
                    'severity' => isset($advisory['severity']) ? $this->sanitizer->sanitize((string) $advisory['severity']) : null,
                    'affectedVersions' => isset($advisory['affectedVersions']) ? $this->sanitizer->sanitize((string) $advisory['affectedVersions']) : null,
                    'link' => isset($advisory['link']) ? $this->sanitizer->sanitize((string) $advisory['link']) : null,
                    'suggestedAction' => $this->buildSuggestedUpdateCommand($packageName),
                ];
            }
        }

        $abandoned = is_array($decoded['abandoned'] ?? null) ? $decoded['abandoned'] : [];
        foreach ($abandoned as $package => $replacement) {
            $packageName = (string) $package;
            ++$abandonedCount;
            $affectedPackages[$packageName] = true;
            $incidents[] = [
                'type' => 'abandoned',
                'package' => $this->sanitizer->sanitize($packageName),
                'replacement' => is_string($replacement) ? $this->sanitizer->sanitize($replacement) : null,
                'suggestedAction' => is_string($replacement)
                    ? sprintf('Evaluar reemplazo por %s', $this->sanitizer->sanitize($replacement))
                    : 'Revisar mantenimiento de la dependencia',
            ];
        }

        $status = ($execution['exitCode'] === 0 && $incidents === []) ? 'passed' : 'issues_found';

        return [
            'tool' => self::TOOL_COMPOSER_AUDIT,
            'status' => $status,
            'exitCode' => $execution['exitCode'],
            'durationMs' => $execution['durationMs'],
            'summary' => [
                'advisoryCount' => $advisoryCount,
                'abandonedCount' => $abandonedCount,
                'affectedPackageCount' => count($affectedPackages),
            ],
            'incidents' => array_slice($incidents, 0, self::MAX_INCIDENTS),
            'incidentsTruncated' => count($incidents) > self::MAX_INCIDENTS,
            'output' => '',
            'truncated' => false,
        ];
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     *
     * @return array{stdout: string, stderr: string, exitCode: ?int, durationMs: int, timedOut: bool}
     */
    private function execute(array $command, int $timeoutSeconds, array $env = []): array
    {
        $process = new Process($command, $this->projectDir, $env !== [] ? $env : null, null, (float) $timeoutSeconds);
        $startedAt = hrtime(true);
        $timedOut = false;

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        } catch (ProcessFailedException) {
            // run() does not throw ProcessFailedException; guarded for completeness.
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return [
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
            'exitCode' => $process->getExitCode(),
            'durationMs' => $durationMs,
            'timedOut' => $timedOut,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $allowedKeys
     */
    private function assertAllowedArgumentKeys(array $arguments, array $allowedKeys): void
    {
        if (array_diff(array_keys($arguments), $allowedKeys) !== []) {
            throw new \InvalidArgumentException('Argumentos no permitidos');
        }
    }

    private function validateFilter(mixed $filter): string
    {
        if (!is_string($filter)) {
            throw new \InvalidArgumentException('El parámetro filter debe ser una cadena');
        }

        $filter = trim($filter);
        if (
            $filter === ''
            || strlen($filter) > self::MAX_FILTER_LENGTH
            || preg_match('/^[A-Za-z0-9_:\\\\]+$/', $filter) !== 1
        ) {
            throw new \InvalidArgumentException('El parámetro filter contiene caracteres no permitidos');
        }

        return $filter;
    }

    /**
     * @param list<string> $allowedRoots
     */
    private function validateRelativePath(mixed $path, array $allowedRoots, bool $requirePhpFile): string
    {
        if (!is_string($path)) {
            throw new \InvalidArgumentException('El parámetro path debe ser una cadena');
        }

        $normalized = str_replace('\\', '/', trim($path));
        if (
            $normalized === ''
            || strlen($normalized) > self::MAX_PATH_LENGTH
            || str_contains($normalized, "\0")
            || str_starts_with($normalized, '/')
            || str_starts_with($normalized, '-')
            || str_contains($normalized, '..')
        ) {
            throw new \InvalidArgumentException('Ruta no permitida');
        }

        if ($requirePhpFile && !str_ends_with($normalized, '.php')) {
            throw new \InvalidArgumentException('El archivo de prueba debe terminar en .php');
        }

        $targetReal = realpath($this->projectDir . '/' . $normalized);
        if ($targetReal === false) {
            throw new \InvalidArgumentException('La ruta indicada no existe');
        }

        $projectReal = realpath($this->projectDir);
        if ($projectReal === false) {
            throw new \RuntimeException('Directorio de proyecto inválido');
        }

        foreach ($allowedRoots as $root) {
            $rootReal = realpath($projectReal . '/' . $root);
            if ($rootReal === false) {
                continue;
            }

            if ($targetReal === $rootReal || str_starts_with($targetReal, $rootReal . DIRECTORY_SEPARATOR)) {
                return ltrim(substr($targetReal, strlen($projectReal)), DIRECTORY_SEPARATOR);
            }
        }

        throw new \InvalidArgumentException('La ruta debe permanecer dentro de los directorios permitidos');
    }

    /**
     * @return array{summary: array<string, int>, incidents: list<array<string, mixed>>}|null
     */
    private function parseJUnit(string $junitFile): ?array
    {
        $content = file_get_contents($junitFile);
        if (!is_string($content) || trim($content) === '') {
            return null;
        }

        $previousUseErrors = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);

        if (!$xml instanceof \SimpleXMLElement) {
            return null;
        }

        $suite = $xml->testsuite[0] ?? $xml;
        $attributes = $suite->attributes();
        $summary = [
            'tests' => (int) ($attributes['tests'] ?? 0),
            'assertions' => (int) ($attributes['assertions'] ?? 0),
            'errors' => (int) ($attributes['errors'] ?? 0),
            'failures' => (int) ($attributes['failures'] ?? 0),
            'skipped' => (int) ($attributes['skipped'] ?? 0),
        ];

        $incidents = [];
        $testCases = $xml->xpath('//testcase[failure or error]') ?: [];
        foreach ($testCases as $testCase) {
            $tcAttrs = $testCase->attributes();
            $file = isset($tcAttrs['file']) ? $this->toRelativePath((string) $tcAttrs['file']) : null;
            $line = isset($tcAttrs['line']) ? (int) $tcAttrs['line'] : null;

            foreach (['failure', 'error'] as $nodeName) {
                foreach ($testCase->{$nodeName} as $node) {
                    $nodeAttrs = $node->attributes();
                    $incidents[] = [
                        'type' => $nodeName,
                        'class' => isset($tcAttrs['class']) ? $this->sanitizer->sanitize((string) $tcAttrs['class']) : null,
                        'test' => isset($tcAttrs['name']) ? $this->sanitizer->sanitize((string) $tcAttrs['name']) : null,
                        'file' => $file !== null ? $this->sanitizer->sanitize($file) : null,
                        'line' => $line,
                        'exceptionType' => isset($nodeAttrs['type']) ? $this->sanitizer->sanitize((string) $nodeAttrs['type']) : null,
                        'message' => $this->sanitizer->sanitize(mb_substr(trim((string) $node), 0, 2000)),
                    ];
                }
            }
        }

        return [
            'summary' => $summary,
            'incidents' => $incidents,
        ];
    }

    /**
     * @return array{text: string, truncated: bool}
     */
    private function sanitizeAndTruncate(string $text): array
    {
        $sanitized = $this->sanitizer->sanitize($text);
        if (strlen($sanitized) <= self::MAX_OUTPUT_BYTES) {
            return ['text' => $sanitized, 'truncated' => false];
        }

        return [
            'text' => substr($sanitized, 0, self::MAX_OUTPUT_BYTES),
            'truncated' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function missingBinaryResult(string $toolName, string $message): array
    {
        return [
            'tool' => $toolName,
            'status' => 'error',
            'exitCode' => null,
            'durationMs' => 0,
            'summary' => [],
            'incidents' => [],
            'output' => $message,
            'truncated' => false,
        ];
    }

    private function buildSuggestedUpdateCommand(string $packageName): ?string
    {
        if (preg_match('/^[a-z0-9_.-]+\/[a-z0-9_.-]+$/i', $packageName) !== 1) {
            return null;
        }

        return sprintf('composer update %s --with-all-dependencies', $packageName);
    }

    private function toRelativePath(string $path): string
    {
        $projectReal = realpath($this->projectDir);
        if ($projectReal !== false && str_starts_with($path, $projectReal . DIRECTORY_SEPARATOR)) {
            return substr($path, strlen($projectReal) + 1);
        }

        return $path;
    }

    private function resolvePhpBinary(): string
    {
        $finder = new PhpExecutableFinder();
        $found = $finder->find(false);

        return $found !== false ? $found : 'php';
    }

    private function resolveComposerBinary(): string
    {
        return is_file('/usr/bin/composer') ? '/usr/bin/composer' : 'composer';
    }
}
