<?php

namespace App\MCP;

use Symfony\Component\HttpFoundation\Request;

final class McpAuditLogger
{
    public function __construct(private readonly string $logDirectory = '')
    {
    }

    public function record(Request $request, string $toolName, array $arguments, string $status): void
    {
        $directory = $this->logDirectory !== '' ? $this->logDirectory : dirname(__DIR__, 2) . '/var/log';
        if (!is_dir($directory)) {
            return;
        }

        $entry = json_encode([
            'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'source' => 'mcp',
            'operator' => $request->getUser()?->getUserIdentifier() ?? 'authenticated-user',
            'tool' => $toolName,
            'arguments' => $arguments,
            'status' => $status,
            'remoteAddress' => $request->getClientIp(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (is_string($entry)) {
            file_put_contents($directory . '/mcp_audit.log', $entry . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
