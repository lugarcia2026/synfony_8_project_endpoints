<?php

namespace App\Controller;

use App\MCP\ApplicationLogReader;
use App\MCP\McpAuditLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class McpController
{
    public function __construct(
        private readonly ApplicationLogReader $logReader,
        private readonly McpAuditLogger $auditLogger,
    ) {
    }

    #[Route('/mcp', name: 'mcp_endpoint', methods: ['POST'])]
    public function endpoint(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || !isset($body['jsonrpc']) || $body['jsonrpc'] !== '2.0') {
            return $this->error(null, -32600, 'Invalid Request');
        }

        $id = $body['id'] ?? null;
        $method = is_string($body['method'] ?? null) ? $body['method'] : '';

        return match ($method) {
            'initialize' => $this->initialize($id),
            'ping' => $this->result($id, []),
            'tools/list' => $this->toolsList($id),
            'tools/call' => $this->toolsCall($request, $id, $body['params'] ?? []),
            default => $this->error($id, -32601, 'Method not found'),
        };
    }

    private function initialize(string|int|null $id): JsonResponse
    {
        return $this->result($id, [
            'protocolVersion' => '2025-03-26',
            'serverInfo' => ['name' => 'symfony-secure-log-mcp', 'version' => '1.0.0'],
            'capabilities' => ['tools' => ['listChanged' => false]],
        ]);
    }

    private function toolsList(string|int|null $id): JsonResponse
    {
        return $this->result($id, [
            'tools' => [[
                'name' => 'read_application_logs',
                'description' => 'Lee registros sanitizados de los logs locales de Symfony. Solo admite lectura acotada.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'level' => ['type' => 'string', 'enum' => ['all', 'debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency']],
                        'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'default' => 60],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50],
                        'search' => ['type' => 'string', 'maxLength' => 100],
                    ],
                ],
            ]],
        ]);
    }

    private function toolsCall(Request $request, string|int|null $id, mixed $params): JsonResponse
    {
        if (!is_array($params) || !is_string($params['name'] ?? null)) {
            $this->auditLogger->record($request, 'unknown', [], 'invalid_request');

            return $this->error($id, -32602, 'Invalid params');
        }

        $toolName = $params['name'];
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        if (array_diff(array_keys($arguments), ['level', 'minutes', 'limit', 'search']) !== []) {
            $this->auditLogger->record($request, $toolName, $arguments, 'invalid_params');

            return $this->error($id, -32602, 'Argumentos no permitidos');
        }

        if ($toolName !== 'read_application_logs') {
            $this->auditLogger->record($request, $toolName, $arguments, 'tool_not_found');

            return $this->error($id, -32602, 'Tool not found');
        }

        try {
            $data = $this->logReader->read($arguments);
            $this->auditLogger->record($request, $toolName, $arguments, 'success');

            return $this->result($id, [
                'content' => [[
                    'type' => 'text',
                    'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]],
                'isError' => false,
            ]);
        } catch (\InvalidArgumentException $exception) {
            $this->auditLogger->record($request, $toolName, $arguments, 'invalid_params');

            return $this->error($id, -32602, $exception->getMessage());
        }
    }

    private function result(string|int|null $id, array $result): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error(string|int|null $id, int $code, string $message): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }
}
