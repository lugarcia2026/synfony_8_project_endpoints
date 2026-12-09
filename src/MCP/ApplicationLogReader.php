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
        $level = strtolower((string) ($arguments['level'] ?? 'all'));
        $minutes = (int) ($arguments['minutes'] ?? 60);
        $limit = (int) ($arguments['limit'] ?? 50);
        $search = substr(trim((string) ($arguments['search'] ?? '')), 0, 100);

        if (!in_array($level, [...self::ALLOWED_LEVELS, 'all'], true)) {
            throw new \InvalidArgumentException('Nivel de log no válido');
        }
        $minutes = max(1, min($minutes, 1440));
        $limit = max(1, min($limit, 100));

        $directory = $this->logDirectory !== '' ? $this->logDirectory : dirname(__DIR__, 2) . '/var/log';
        $cutoff = new \DateTimeImmutable(sprintf('-%d minutes', $minutes));
        $records = [];

        foreach (['dev.log', 'test.log', 'prod.log'] as $fileName) {
            $path = $directory . DIRECTORY_SEPARATOR . $fileName;
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }

            $size = filesize($path);
            if ($size === false) {
                continue;
            }

            $handle = fopen($path, 'rb');
            if ($handle === false) {
                continue;
            }

            $start = max(0, $size - self::MAX_BYTES);
            fseek($handle, $start);
            $content = stream_get_contents($handle);
            fclose($handle);

            if (!is_string($content)) {
                continue;
            }

            $lines = preg_split('/\R/', $content) ?: [];
            foreach (array_reverse($lines) as $line) {
                if (count($records) >= $limit) {
                    break 2;
                }
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                $lineLevel = $this->extractLevel($line);
                if ($level !== 'all' && $lineLevel !== $level) {
                    continue;
                }
                if ($search !== '' && !str_contains(strtolower($line), strtolower($search))) {
                    continue;
                }

                $timestamp = $this->extractTimestamp($line);
                if ($timestamp !== null && $timestamp < $cutoff) {
                    continue;
                }

                $records[] = [
                    'source' => $fileName,
                    'timestamp' => $timestamp?->format(DATE_ATOM),
                    'level' => $lineLevel,
                    'message' => $this->sanitizer->sanitize($line),
                ];
            }
        }

        return [
            'records' => $records,
            'count' => count($records),
            'appliedLimit' => $limit,
            'windowMinutes' => $minutes,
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
