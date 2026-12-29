<?php

namespace App\Tests;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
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

    public function testRoleUserCannotListOrCallQualityTools(): void
    {
        $client = static::createClient();
        [$user, $token] = $this->createJwtUser($client, []);

        try {
            $client->request('POST', '/mcp', [], [], [
                'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ], json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
            ]));

            self::assertResponseIsSuccessful();
            $listResponse = json_decode((string) $client->getResponse()->getContent(), true);
            $toolNames = array_column($listResponse['result']['tools'], 'name');
            self::assertSame(['read_application_logs'], $toolNames);

            $client->request('POST', '/mcp', [], [], [
                'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ], json_encode([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => ['name' => 'run_phpstan', 'arguments' => []],
            ]));

            self::assertResponseIsSuccessful();
            $callResponse = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertSame(-32003, $callResponse['error']['code']);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testRoleMcpOperatorCanListAndCallQualityTools(): void
    {
        $client = static::createClient();
        [$operator, $token] = $this->createJwtUser($client, ['ROLE_MCP_OPERATOR']);

        try {
            $client->request('POST', '/mcp', [], [], [
                'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ], json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
            ]));

            self::assertResponseIsSuccessful();
            $listResponse = json_decode((string) $client->getResponse()->getContent(), true);
            $toolNames = array_column($listResponse['result']['tools'], 'name');
            self::assertSame([
                'read_application_logs',
                'run_phpunit',
                'run_phpstan',
                'run_composer_audit',
            ], $toolNames);

            $client->request('POST', '/mcp', [], [], [
                'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ], json_encode([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'run_phpstan',
                    'arguments' => ['path' => 'src/MCP'],
                ],
            ]));

            self::assertResponseIsSuccessful();
            $callResponse = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertFalse($callResponse['result']['isError']);

            $payload = json_decode($callResponse['result']['content'][0]['text'], true);
            self::assertSame('passed', $payload['status']);
            self::assertSame([], $payload['incidents']);

            $client->request('POST', '/mcp', [], [], [
                'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ], json_encode([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'run_phpstan',
                    'arguments' => ['path' => '../composer.json'],
                ],
            ]));

            self::assertResponseIsSuccessful();
            $badPathResponse = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertSame(-32602, $badPathResponse['error']['code']);
        } finally {
            $this->removeUser($operator);
        }
    }

    /**
     * @param list<string> $roles
     *
     * @return array{0: User, 1: string}
     */
    private function createJwtUser(KernelBrowser $client, array $roles): array
    {
        $container = $client->getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        /** @var JWTTokenManagerInterface $jwtManager */
        $jwtManager = $container->get(JWTTokenManagerInterface::class);

        $user = (new User())
            ->setEmail('mcp-test-' . uniqid() . '@example.com')
            ->setRoles($roles)
            ->setPassword('unused');

        $em->persist($user);
        $em->flush();

        return [$user, $jwtManager->create($user)];
    }

    private function removeUser(User $user): void
    {
        $container = static::getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $managed = $em->find(User::class, $user->getId());
        if ($managed instanceof User) {
            $em->remove($managed);
            $em->flush();
        }
    }
}
