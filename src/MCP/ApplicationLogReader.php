<?php

namespace App\MCP;

final class ApplicationLogReader
{
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const ALLOWED_LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    public function __construct(
        private readonly LogSanitizer $sanitizer,
        private readonly string $logDirectory = '',
    ) {
    }

    public function read(array $arguments = []): array
    {
        $options = $this->normalizeArguments($arguments);
        $directory = $this->logDirectory !== '' ? $this->logDirectory : dirname(__DIR__, 2) . '/var/log';
        $records = [];

        foreach (['dev.log', 'test.log', 'prod.log'] as $fileName) {
            if (count($records) >= $options['limit']) {
                break;
            }

            $this->appendFileRecords($directory, $fileName, $options, $records);
        }

        return [
            'records' => $records,
            'count' => count($records),
            'appliedLimit' => $options['limit'],
            'windowMinutes' => $options['minutes'],
        ];
    }

    private function normalizeArguments(array $arguments): array
    {
        $level = strtolower((string) ($arguments['level'] ?? 'all'));
        if (!in_array($level, [...self::ALLOWED_LEVELS, 'all'], true)) {
            throw new \InvalidArgumentException('Nivel de log no válido');
        }

        $minutes = max(1, min((int) ($arguments['minutes'] ?? 60), 1440));

        return [
            'level' => $level,
            'minutes' => $minutes,
            'limit' => max(1, min((int) ($arguments['limit'] ?? 50), 100)),
            'search' => substr(trim((string) ($arguments['search'] ?? '')), 0, 100),
            'cutoff' => new \DateTimeImmutable(sprintf('-%d minutes', $minutes)),
        ];
    }

    private function appendFileRecords(string $directory, string $fileName, array $options, array &$records): void
    {
        $path = $directory . DIRECTORY_SEPARATOR . $fileName;
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $size = filesize($path);
        $handle = $size === false ? false : fopen($path, 'rb');
        if ($handle === false) {
            return;
        }

        fseek($handle, max(0, $size - self::MAX_BYTES));
        $content = stream_get_contents($handle);
        fclose($handle);

        if (is_string($content)) {
            $this->appendMatchingRecords($content, $fileName, $options, $records);
        }
    }

    private function appendMatchingRecords(string $content, string $fileName, array $options, array &$records): void
    {
        $lines = preg_split('/\R/', $content) ?: [];
        foreach (array_reverse($lines) as $line) {
            if (count($records) >= $options['limit']) {
                return;
            }

            $record = $this->createRecord(trim($line), $fileName, $options);
            if ($record !== null) {
                $records[] = $record;
            }
        }
    }

    private function createRecord(string $line, string $fileName, array $options): ?array
    {
        if ($line === '') {
            return null;
        }

        $lineLevel = $this->extractLevel($line);
        $timestamp = $this->extractTimestamp($line);
        if (
            ($options['level'] !== 'all' && $lineLevel !== $options['level'])
            || ($options['search'] !== '' && !str_contains(strtolower($line), strtolower($options['search'])))
            || ($timestamp !== null && $timestamp < $options['cutoff'])
        ) {
            return null;
        }

        return [
            'source' => $fileName,
            'timestamp' => $timestamp?->format(DATE_ATOM),
            'level' => $lineLevel,
            'message' => $this->sanitizer->sanitize($line),
        ];
    }

    private function extractLevel(string $line): ?string
    {
        if (preg_match('/\.([A-Za-z]+):/', $line, $matches) === 1) {
            $level = strtolower($matches[1]);

            return in_array($level, self::ALLOWED_LEVELS, true) ? $level : null;
        }

        return null;
    }

    private function extractTimestamp(string $line): ?\DateTimeImmutable
    {
        if (preg_match('/^\[([^\]]+)\]/', $line, $matches) !== 1) {
            return null;
        }

        try {
            return new \DateTimeImmutable($matches[1]);
        } catch (\Exception) {
            return null;
        }
    }
}
