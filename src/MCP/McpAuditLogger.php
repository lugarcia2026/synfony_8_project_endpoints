<?php

declare(strict_types=1);

namespace App\MCP;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

final class McpAuditLogger
{
    public function __construct(
        private readonly Security $security,
        private readonly LogSanitizer $sanitizer,
        private readonly string $logDirectory = '',
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function record(Request $request, string $toolName, array $arguments, string $status): void
    {
        $directory = $this->logDirectory !== '' ? $this->logDirectory : dirname(__DIR__, 2) . '/var/log';
        if (!is_dir($directory)) {
            return;
        }

        $operator = $this->security->getUser()?->getUserIdentifier() ?? 'authenticated-user';

        $entry = json_encode([
            'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'source' => 'mcp',
            'operator' => $this->sanitizer->sanitize($operator),
            'tool' => $toolName,
            'arguments' => $this->sanitizeArguments($arguments),
            'status' => $status,
            'remoteAddress' => $request->getClientIp(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (is_string($entry)) {
            file_put_contents($directory . '/mcp_audit.log', $entry . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function sanitizeArguments(array $arguments): array
    {
        $sanitized = [];
        foreach ($arguments as $key => $value) {
            if (is_string($value)) {
                $sanitized[(string) $key] = $this->sanitizer->sanitize($value);
            } elseif (is_array($value)) {
                $sanitized[(string) $key] = $this->sanitizeArguments($value);
            } else {
                $sanitized[(string) $key] = $value;
            }
        }

        return $sanitized;
    }
}
