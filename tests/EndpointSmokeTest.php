<?php

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EndpointSmokeTest extends WebTestCase
{
    public function testProductListEndpoint(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/products');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');
    }

    public function testCreateAndDeleteProduct(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/products', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'name' => 'Producto de prueba',
            'description' => 'Creado desde la prueba automatizada',
            'price' => '19.99',
        ]));

        self::assertResponseStatusCodeSame(201);
        $product = json_decode((string) $client->getResponse()->getContent(), true);

        $client->request('DELETE', '/api/products/' . $product['id']);
        self::assertResponseStatusCodeSame(204);
    }
}
