<?php

namespace App\Controller;

use App\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/api/products')]
#[IsGranted('ROLE_USER')]
final class ProductController
{
    private const ITEM_ROUTE = '/{id}';
    private const NOT_FOUND_MESSAGE = 'Producto no encontrado';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SerializerInterface $serializer,
        private readonly ValidatorInterface $validator,
    ) {
    }

    #[Route('', name: 'product_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $products = $this->entityManager->getRepository(Product::class)->findBy([], ['id' => 'DESC']);
        return new JsonResponse($this->serializer->serialize($products, 'json'), Response::HTTP_OK, [], true);
    }

    #[Route('', name: 'product_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);
        $product = (new Product())
            ->setName((string) ($data['name'] ?? ''))
            ->setDescription(isset($data['description']) ? (string) $data['description'] : null)
            ->setPrice((string) ($data['price'] ?? '0.00'));

        $errors = $this->validator->validate($product);
        if (count($errors) > 0) {
            return $this->validationError($errors);
        }

        $this->entityManager->persist($product);
        $this->entityManager->flush();

        return new JsonResponse($this->serializer->serialize($product, 'json'), Response::HTTP_CREATED, [], true);
    }

    #[Route(self::ITEM_ROUTE, name: 'product_show', methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $product = $this->findProduct($id);
        if (!$product) {
            return new JsonResponse(['error' => self::NOT_FOUND_MESSAGE], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($this->serializer->serialize($product, 'json'), Response::HTTP_OK, [], true);
    }

    #[Route(self::ITEM_ROUTE, name: 'product_update', methods: ['PUT', 'PATCH'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $product = $this->findProduct($id);
        if (!$product) {
            return new JsonResponse(['error' => self::NOT_FOUND_MESSAGE], Response::HTTP_NOT_FOUND);
        }

        $data = $this->decodeJson($request);
        if (array_key_exists('name', $data)) {
            $product->setName((string) $data['name']);
        }
        if (array_key_exists('description', $data)) {
            $product->setDescription($data['description'] === null ? null : (string) $data['description']);
        }
        if (array_key_exists('price', $data)) {
            $product->setPrice((string) $data['price']);
        }

        $errors = $this->validator->validate($product);
        if (count($errors) > 0) {
            return $this->validationError($errors);
        }

        $this->entityManager->flush();
        return new JsonResponse($this->serializer->serialize($product, 'json'), Response::HTTP_OK, [], true);
    }

    #[Route(self::ITEM_ROUTE, name: 'product_delete', methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $product = $this->findProduct($id);
        if (!$product) {
            return new JsonResponse(['error' => self::NOT_FOUND_MESSAGE], Response::HTTP_NOT_FOUND);
        }

        $this->entityManager->remove($product);
        $this->entityManager->flush();
        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    private function findProduct(int $id): ?Product
    {
        return $this->entityManager->getRepository(Product::class)->find($id);
    }

    private function decodeJson(Request $request): array
    {
        $data = json_decode($request->getContent(), true);
        return is_array($data) ? $data : [];
    }

    private function validationError(iterable $errors): JsonResponse
    {
        $messages = [];
        foreach ($errors as $error) {
            $messages[$error->getPropertyPath()] = $error->getMessage();
        }
        return new JsonResponse(['error' => 'Datos invalidos', 'details' => $messages], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
