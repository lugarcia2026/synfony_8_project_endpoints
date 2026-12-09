<?php

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class McpEndpointTest extends WebTestCase
{
    private const JSON_CONTENT_TYPE = 'application/json';

    public function testMcpRequiresJwt(): void
    {
        $client = static::createClient();
        $client->request('POST', '/mcp', [], [], ['CONTENT_TYPE' => self::JSON_CONTENT_TYPE], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ]));

        self::assertResponseStatusCodeSame(401);
    }

    public function testMcpListsAndCallsTheRestrictedLogToolWithJwt(): void
    {
        $client = static::createClient();
        $email = 'mcp-' . uniqid() . '@example.com';

        $client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => self::JSON_CONTENT_TYPE], json_encode([
            'email' => $email,
            'password' => 'password123',
        ]));
        self::assertResponseStatusCodeSame(201);

        $client->request('POST', '/api/login', [], [], ['CONTENT_TYPE' => self::JSON_CONTENT_TYPE], json_encode([
            'email' => $email,
            'password' => 'password123',
        ]));
        self::assertResponseIsSuccessful();
        $login = json_decode((string) $client->getResponse()->getContent(), true);

        $client->request('POST', '/mcp', [], [], [
            'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
            'HTTP_AUTHORIZATION' => 'Bearer ' . $login['token'],
        ], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'read_application_logs',
                'arguments' => ['level' => 'all', 'minutes' => 60, 'limit' => 1000],
            ],
        ]));

        self::assertResponseIsSuccessful();
        $response = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayHasKey('result', $response);
        self::assertFalse($response['result']['isError']);

        $payload = json_decode($response['result']['content'][0]['text'], true);
        self::assertSame(100, $payload['appliedLimit']);
    }
}
