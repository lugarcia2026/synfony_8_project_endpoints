# Symfony 8 + MySQL + Docker

API REST de ejemplo con CRUD de productos usando Symfony 8, Doctrine ORM y MySQL 8.4.

## Iniciar

```bash
docker compose up -d --build
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

Aplicación: `http://localhost:8080`  
phpMyAdmin: `http://localhost:8081`

Acceso a phpMyAdmin:

- Usuario: `root`
- Contraseña: `root`
- Servidor: `mysql`

MySQL host: `localhost:3307`

## Conexión a MySQL

Parámetros para conectar desde herramientas externas:

- MySQL host: `localhost`
- Puerto: `3307`
- Usuario: `root`
- Contraseña: `root`
- Base de datos: `symfony_db`

También puedes usar el usuario de la aplicación:

- Usuario: `symfony`
- Contraseña: `symfony`

Comando de prueba:

```bash
mysql -h 127.0.0.1 -P 3307 -uroot -proot symfony_db
```

## Estructura para crear endpoints

La API sigue esta estructura:

```text
src/
├── Controller/
│   └── ProductController.php  # Recibe HTTP y devuelve JSON
├── Entity/
│   └── Product.php            # Modelo almacenado en MySQL
└── Migrations/
    └── Version*.php           # Cambios del esquema de la base de datos

tests/
└── EndpointSmokeTest.php      # Pruebas HTTP automatizadas
```

### Crear un nuevo endpoint

1. Añadir la entidad en `src/Entity/` cuando los datos necesiten persistencia.
2. Crear o modificar el controlador en `src/Controller/`.
3. Definir la ruta con `#[Route()]` y el método HTTP permitido.
4. Validar los datos recibidos con el validador de Symfony.
5. Usar `EntityManagerInterface` para consultar, guardar o eliminar registros.
6. Devolver una respuesta JSON con `JsonResponse` y el código HTTP adecuado.

Ejemplo mínimo:

```php
#[Route('/api/products')]
final class ProductController
{
    #[Route('', name: 'product_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        // Leer JSON, validar, guardar con Doctrine y devolver JSON.
    }
}
```

Para cambiar la estructura de MySQL, se debe crear una migración:

```bash
docker compose exec php php bin/console doctrine:migrations:diff --no-interaction
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

## Endpoints

| Método | Ruta | Descripción |
|---|---|---|
| GET | `/api/products` | Lista productos |
| GET | `/api/products/{id}` | Consulta un producto |
| POST | `/api/products` | Crea un producto |
| PATCH | `/api/products/{id}` | Actualiza campos |
| DELETE | `/api/products/{id}` | Elimina un producto |

Ejemplo:

```bash
curl -X POST http://localhost:8080/api/products \
  -H 'Content-Type: application/json' \
  -d '{"name":"Teclado mecánico","description":"Ejemplo","price":"89.50"}'
```

Ejemplos de lectura, actualización y eliminación:

```bash
# Listar productos
curl -i http://localhost:8080/api/products

# Consultar el producto creado
curl -i http://localhost:8080/api/products/1

# Actualizar el precio
curl -i -X PATCH http://localhost:8080/api/products/1 \
  -H 'Content-Type: application/json' \
  -d '{"price":"99.50"}'

# Eliminar el producto
curl -i -X DELETE http://localhost:8080/api/products/1
```

Códigos de respuesta utilizados:

- `200 OK`: consulta o actualización correcta.
- `201 Created`: producto creado.
- `204 No Content`: producto eliminado.
- `404 Not Found`: producto inexistente.
- `422 Unprocessable Entity`: datos inválidos.

## Pruebas

```bash
docker compose exec php php bin/phpunit tests/EndpointSmokeTest.php
```

Las pruebas verifican la consulta de la lista y el ciclo crear/eliminar de un producto.
