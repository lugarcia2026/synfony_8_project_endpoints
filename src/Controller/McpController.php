<?php

declare(strict_types=1);

namespace App\Controller;

use App\MCP\ApplicationLogReader;
use App\MCP\McpAuditLogger;
use App\MCP\QualityCommandRunner;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class McpController
{
    private const TOOL_READ_LOGS = 'read_application_logs';

    public function __construct(
        private readonly ApplicationLogReader $logReader,
        private readonly QualityCommandRunner $commandRunner,
        private readonly McpAuditLogger $auditLogger,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[Route('/mcp', name: 'mcp_endpoint', methods: ['POST'])]
    public function endpoint(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || ($body['jsonrpc'] ?? null) !== '2.0') {
            return $this->error(null, -32600, 'Invalid Request');
        }

        $id = $body['id'] ?? null;
        if (!is_string($id) && !is_int($id) && $id !== null) {
            return $this->error(null, -32600, 'Invalid Request');
        }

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
            'serverInfo' => ['name' => 'symfony-secure-log-mcp', 'version' => '1.1.0'],
            'capabilities' => ['tools' => ['listChanged' => false]],
        ]);
    }

    private function toolsList(string|int|null $id): JsonResponse
    {
        $tools = [[
            'name' => self::TOOL_READ_LOGS,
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
        ]];

        if ($this->canUseQualityTools()) {
            $tools[] = [
                'name' => QualityCommandRunner::TOOL_PHPUNIT,
                'description' => 'Ejecuta PHPUnit con timeout y salida sanitizada. Solo disponible en dev/test para ROLE_MCP_OPERATOR.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'path' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Archivo .php relativo dentro de tests/.'],
                        'filter' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Filtro de clase o método de prueba (solo alfanumérico, _, : y \\).'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => QualityCommandRunner::TOOL_PHPSTAN,
                'description' => 'Ejecuta PHPStan en formato JSON con timeout y salida sanitizada. Solo disponible en dev/test para ROLE_MCP_OPERATOR.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'path' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Archivo o directorio relativo dentro de src/ o tests/.'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => QualityCommandRunner::TOOL_COMPOSER_AUDIT,
                'description' => 'Ejecuta composer audit en formato JSON con timeout y salida sanitizada. Solo disponible en dev/test para ROLE_MCP_OPERATOR.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => new \stdClass(),
                ],
            ];
        }

        return $this->result($id, ['tools' => $tools]);
    }

    private function toolsCall(Request $request, string|int|null $id, mixed $params): JsonResponse
    {
        $call = $this->validateToolCall($request, $params);
        if ($call['errorCode'] !== null) {
            return $this->error($id, $call['errorCode'], $call['errorMessage']);
        }

        $toolName = $call['toolName'];
        $arguments = $call['arguments'];

        if ($toolName === self::TOOL_READ_LOGS) {
            return $this->executeLogTool($request, $id, $arguments);
        }

        return $this->executeQualityTool($request, $id, $toolName, $arguments);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function executeLogTool(Request $request, string|int|null $id, array $arguments): JsonResponse
    {
        try {
            $data = $this->logReader->read($arguments);
        } catch (\InvalidArgumentException $exception) {
            $this->auditLogger->record($request, self::TOOL_READ_LOGS, $arguments, 'invalid_params');

            return $this->error($id, -32602, $exception->getMessage());
        }

        $this->auditLogger->record($request, self::TOOL_READ_LOGS, $arguments, 'success');

        return $this->toolResult($id, $data, false);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function executeQualityTool(Request $request, string|int|null $id, string $toolName, array $arguments): JsonResponse
    {
        if (!$this->commandRunner->isEnvironmentAllowed()) {
            $this->auditLogger->record($request, $toolName, $arguments, 'forbidden_env');

            return $this->error($id, -32003, 'Herramienta no disponible en este entorno');
        }

        if (!$this->authorizationChecker->isGranted(QualityCommandRunner::REQUIRED_ROLE)) {
            $this->auditLogger->record($request, $toolName, $arguments, 'forbidden_role');

            return $this->error($id, -32003, 'Permisos insuficientes');
        }

        try {
            $data = $this->commandRunner->run($toolName, $arguments);
        } catch (\InvalidArgumentException $exception) {
            $this->auditLogger->record($request, $toolName, $arguments, 'invalid_params');

            return $this->error($id, -32602, $exception->getMessage());
        } catch (\RuntimeException $exception) {
            $this->auditLogger->record($request, $toolName, $arguments, 'forbidden_env');

            return $this->error($id, -32003, $exception->getMessage());
        }

        $status = is_string($data['status'] ?? null) ? $data['status'] : 'error';
        $isError = in_array($status, ['error', 'timeout'], true);
        $this->auditLogger->record($request, $toolName, $arguments, $status);

        return $this->toolResult($id, $data, $isError);
    }

    /**
     * @return array{toolName: string, arguments: array<string, mixed>, errorCode: ?int, errorMessage: string}
     */
    private function validateToolCall(Request $request, mixed $params): array
    {
        if (!is_array($params) || !is_string($params['name'] ?? null)) {
            $this->auditLogger->record($request, 'unknown', [], 'invalid_request');

            return [
                'toolName' => 'unknown',
                'arguments' => [],
                'errorCode' => -32602,
                'errorMessage' => 'Invalid params',
            ];
        }

        $toolName = $params['name'];
        $rawArguments = $params['arguments'] ?? [];
        if (!is_array($rawArguments) || ($rawArguments !== [] && array_is_list($rawArguments))) {
            $this->auditLogger->record($request, $toolName, [], 'invalid_params');

            return [
                'toolName' => $toolName,
                'arguments' => [],
                'errorCode' => -32602,
                'errorMessage' => 'Argumentos no permitidos',
            ];
        }

        /** @var array<string, mixed> $arguments */
        $arguments = $rawArguments;
        $allowedArguments = match ($toolName) {
            self::TOOL_READ_LOGS => ['level', 'minutes', 'limit', 'search'],
            QualityCommandRunner::TOOL_PHPUNIT,
            QualityCommandRunner::TOOL_PHPSTAN,
            QualityCommandRunner::TOOL_COMPOSER_AUDIT => QualityCommandRunner::allowedArgumentsFor($toolName),
            default => null,
        };

        if ($allowedArguments === null) {
            $this->auditLogger->record($request, $toolName, $arguments, 'tool_not_found');

            return [
                'toolName' => $toolName,
                'arguments' => $arguments,
                'errorCode' => -32602,
                'errorMessage' => 'Tool not found',
            ];
        }

        if (array_diff(array_keys($arguments), $allowedArguments) !== []) {
            $this->auditLogger->record($request, $toolName, $arguments, 'invalid_params');

            return [
                'toolName' => $toolName,
                'arguments' => $arguments,
                'errorCode' => -32602,
                'errorMessage' => 'Argumentos no permitidos',
            ];
        }

        return [
            'toolName' => $toolName,
            'arguments' => $arguments,
            'errorCode' => null,
            'errorMessage' => '',
        ];
    }

    private function canUseQualityTools(): bool
    {
        return $this->commandRunner->isEnvironmentAllowed()
            && $this->authorizationChecker->isGranted(QualityCommandRunner::REQUIRED_ROLE);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function toolResult(string|int|null $id, array $data, bool $isError): JsonResponse
    {
        return $this->result($id, [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]],
            'isError' => $isError,
        ]);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function result(string|int|null $id, array $result): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error(string|int|null $id, int $code, string $message): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }
}
