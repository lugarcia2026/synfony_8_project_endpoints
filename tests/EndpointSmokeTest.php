<?php

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EndpointSmokeTest extends WebTestCase
{
    private const PRODUCTS_URL = '/api/products';
    private const JSON_CONTENT_TYPE = 'application/json';

    public function testProductEndpointRequiresJwt(): void
    {
        $client = static::createClient();
        $client->request('GET', self::PRODUCTS_URL);

        self::assertResponseStatusCodeSame(401);
    }

    public function testCreateAndListProductWithJwt(): void
    {
        $client = static::createClient();
        $email = 'test-' . uniqid() . '@example.com';

        $client->request('POST', '/api/register', [], [], [
            'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
        ], json_encode(['email' => $email, 'password' => 'password123']));
        self::assertResponseStatusCodeSame(201);

        $client->request('POST', '/api/login', [], [], [
            'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
        ], json_encode(['email' => $email, 'password' => 'password123']));
        self::assertResponseIsSuccessful();

        $login = json_decode((string) $client->getResponse()->getContent(), true);
        $authorization = 'Bearer ' . $login['token'];

        $client->request('POST', self::PRODUCTS_URL, [], [], [
            'CONTENT_TYPE' => self::JSON_CONTENT_TYPE,
            'HTTP_AUTHORIZATION' => $authorization,
        ], json_encode([
            'name' => 'Producto JWT',
            'description' => 'Creado desde la prueba JWT',
            'price' => '19.99',
        ]));

        self::assertResponseStatusCodeSame(201);
        $product = json_decode((string) $client->getResponse()->getContent(), true);

        $client->request('GET', self::PRODUCTS_URL, [], [], [
            'HTTP_AUTHORIZATION' => $authorization,
        ]);

        self::assertResponseIsSuccessful();
        $products = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertContains($product['id'], array_column($products, 'id'));

        $client->request('DELETE', self::PRODUCTS_URL . '/' . $product['id'], [], [], [
            'HTTP_AUTHORIZATION' => $authorization,
        ]);
        self::assertResponseStatusCodeSame(204);
    }
}
