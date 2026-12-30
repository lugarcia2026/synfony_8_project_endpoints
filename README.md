# Symfony 8 + PostgreSQL + Docker

API REST de ejemplo con CRUD de productos usando Symfony 8, Doctrine ORM y PostgreSQL 16.

## Iniciar

PostgreSQL crea automáticamente la base `symfony_db` la primera vez que inicia el volumen `postgres_data`. Después hay que crear el esquema de Symfony con las migraciones:

```bash
docker compose up -d --build
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

El comando aplica todas las migraciones pendientes de `src/Migrations/` y crea las tablas `product` y `app_user`. No es necesario ejecutar `doctrine:database:create` en una instalación nueva, porque PostgreSQL ya crea `symfony_db` desde `compose.yaml`.

Si se necesita comprobar manualmente si la base existe, se puede usar:

```bash
docker compose exec php php bin/console doctrine:database:create --if-not-exists
```

Este comando no produce un error cuando la base ya existe. El mensaje `database "symfony_db" already exists` indica que la base ya fue creada. Para consultar y aplicar las migraciones, usa:

```bash
docker compose exec php php bin/console doctrine:migrations:status
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

Detener los servicios sin eliminar volúmenes ni contenedores:

```bash
docker compose stop
```

Iniciar nuevamente los servicios detenidos:

```bash
docker compose start
```

Eliminar los contenedores y la red creada por Docker Compose:

```bash
docker compose down
```

Eliminar los contenedores, la red y los datos persistidos de PostgreSQL:

```bash
docker compose down -v
```

Consultar el estado de los servicios:

```bash
docker compose ps
```

Aplicación: `http://localhost:8080`  
pgAdmin: `http://localhost:8081`

Acceso a pgAdmin:

- Usuario: `admin@example.com`
- Contraseña: `root`

PostgreSQL host desde el equipo: `localhost`  
Puerto: `5432`

## Conexión a PostgreSQL

Parámetros para conectar desde herramientas externas:

- PostgreSQL host: `localhost`
- Puerto: `5432`
- Usuario: `postgres`
- Contraseña: `postgres`
- Base de datos: `symfony_db`

El usuario administrador de PostgreSQL es `postgres` y su contraseña es `postgres`.

Comando de prueba:

```bash
psql -h 127.0.0.1 -p 5432 -U postgres -d symfony_db
```

Para registrar el servidor desde pgAdmin, usa como host `postgres`, puerto `5432`, usuario `postgres`, contraseña `postgres` y base inicial `symfony_db`.

## Auditoría PostgreSQL con pgAudit y auditd

pgAudit registra sentencias SQL en el log de PostgreSQL. `auditd` es una opción adicional para vigilar cambios en los archivos del volumen, pero funciona en el host Linux, no dentro de Docker Desktop para macOS.

### pgAudit

El servicio `postgres` construye la imagen desde `docker/postgres.Dockerfile`, que instala pgAudit para PostgreSQL 16. Compose precarga la extensión con `shared_preload_libraries=pgaudit`. En una base nueva, `docker/postgres/init/10-pgaudit.sql` crea la extensión en `symfony_db` y activa auditoría de escrituras, DDL y cambios de roles. El prefijo incluye fecha, proceso, usuario y base de datos.

Reconstruir e iniciar PostgreSQL:

```bash
docker compose up -d --build postgres
```

Ver los eventos de auditoría:

```bash
docker compose logs -f postgres
```

Para probar, ejecuta una sentencia DDL y busca líneas `AUDIT:` en los logs:

```bash
docker compose exec postgres psql -U postgres -d symfony_db \
  -c 'CREATE TABLE pgaudit_check (id integer); DROP TABLE pgaudit_check;'
```

La configuración selecciona `write,ddl,role`. Para incluir consultas de lectura, cambia el valor `pgaudit.log` en `docker/postgres/init/10-pgaudit.sql` a `read,write,ddl,role`. pgAudit no activa el registro de parámetros, pero las sentencias SQL podrían contener datos sensibles; protege y limita la retención de los logs.

Los scripts de inicialización solo se ejecutan cuando PostgreSQL crea por primera vez el directorio de datos. Para aplicar pgAudit a un volumen existente, reconstruye e inicia el servicio y ejecuta:

```bash
docker compose exec postgres psql -U postgres -d symfony_db \
  -c 'CREATE EXTENSION IF NOT EXISTS pgaudit;'
docker compose exec postgres psql -U postgres -d symfony_db \
  -c "ALTER SYSTEM SET pgaudit.log = 'write,ddl,role';"
docker compose exec postgres psql -U postgres -d symfony_db \
  -c "ALTER SYSTEM SET log_line_prefix = '%m [%p] user=%u db=%d ';"
docker compose restart postgres
```

La extensión se crea por base de datos. Después de crear `symfony_db_test` para las pruebas, habilítala allí también:

```bash
docker compose exec postgres psql -U postgres -d symfony_db_test \
  -c 'CREATE EXTENSION IF NOT EXISTS pgaudit;'
```

### auditd en un host Linux

En Linux, instala y habilita `auditd` en el host. Obtén el punto de montaje del volumen nombrado de PostgreSQL:

```bash
docker volume ls --format '{{.Name}}' | grep '_postgres_data$'
docker volume inspect NOMBRE_DEL_VOLUMEN --format '{{.Mountpoint}}'
```

Copia `docker/auditd/postgres.rules.example` a `/etc/audit/rules.d/postgres.rules` y reemplaza la ruta de ejemplo por el punto de montaje obtenido. Después carga y comprueba la regla:

```bash
sudo augenrules --load
sudo auditctl -l | grep postgres-data
```

La regla `-p wa` registra escrituras y cambios de atributos del volumen. Para consultar esos eventos:

```bash
sudo ausearch -k postgres-data -i
```

Esta regla observa cambios de archivos, no las sentencias SQL. En macOS con Docker Desktop, usa pgAudit para la auditoría SQL; el archivo de reglas de `auditd` requiere un host Linux.

## Estructura para crear endpoints

La API sigue esta estructura:

```text
src/
├── Controller/
│   └── ProductController.php  # Recibe HTTP y devuelve JSON
├── Entity/
│   └── Product.php            # Modelo almacenado en PostgreSQL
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

Para cambiar la estructura de PostgreSQL, se debe crear una migración:

```bash
docker compose exec php php bin/console doctrine:migrations:diff --no-interaction
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

El comando `migrations:diff` compara las entidades actuales con la estructura de PostgreSQL y genera una clase nueva en `src/Migrations/`. El comando `migrations:migrate` aplica las migraciones pendientes.

Para revisar el estado de las migraciones sin modificarlas:

```bash
docker compose exec php php bin/console doctrine:migrations:status
docker compose exec php php bin/console doctrine:migrations:list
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

## Autenticación JWT

Los endpoints de productos requieren autenticación JWT.

1. Registrar un usuario:

```bash
curl -X POST http://localhost:8080/api/register \
  -H 'Content-Type: application/json' \
  -d '{"email":"demo@example.com","password":"password123"}'
```

2. Obtener el token:

```bash
curl -X POST http://localhost:8080/api/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"demo@example.com","password":"password123"}'
```

La respuesta contiene `token`. Enviar el token en cada petición protegida:

```text
Authorization: Bearer <token>
```

Crear un producto con JWT:

```bash
curl -X POST http://localhost:8080/api/products \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{"name":"Teclado JWT","description":"Creado con autenticación","price":"89.50"}'
```

Consultar productos con JWT:

```bash
curl -H 'Authorization: Bearer <token>' http://localhost:8080/api/products
```

Las peticiones sin token reciben `401 Unauthorized`.

### Paso a paso para crear y renovar el token

1. Registrar el usuario una sola vez:

```bash
curl -i -X POST http://localhost:8080/api/register \
  -H 'Content-Type: application/json' \
  -d '{"email":"demo@example.com","password":"password123"}'
```

Un resultado correcto responde con HTTP `201`.

2. Solicitar el token mediante el login:

```bash
curl -s -X POST http://localhost:8080/api/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"demo@example.com","password":"password123"}'
```

3. Guardar el token recibido en una variable de terminal:

```bash
TOKEN=$(curl -s -X POST http://localhost:8080/api/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"demo@example.com","password":"password123"}' |
  php -r '$data = json_decode(stream_get_contents(STDIN), true); echo $data["token"] ?? "";')

printf '%s\n' "$TOKEN"
```

4. Crear un registro con el token vigente:

```bash
curl -i -X POST http://localhost:8080/api/products \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"name":"Producto renovado","description":"Creado con JWT","price":"50.25"}'
```

5. Consultar registros con el mismo token:

```bash
curl -i -H "Authorization: Bearer $TOKEN" http://localhost:8080/api/products
```

### Renovar el token vencido

El JWT tiene una fecha de expiración. Cuando caduca, Symfony devuelve HTTP `401` con un mensaje similar a `Expired JWT Token`.

No se puede volver a usar el token vencido. Para renovar el acceso, ejecutar nuevamente el login con el mismo usuario:

```bash
TOKEN=$(curl -s -X POST http://localhost:8080/api/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"demo@example.com","password":"password123"}' |
  php -r '$data = json_decode(stream_get_contents(STDIN), true); echo $data["token"] ?? "";')
```

Después, crear nuevos registros con la nueva variable:

```bash
curl -i -X POST http://localhost:8080/api/products \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"name":"Registro nuevo","description":"Creado después de renovar el JWT","price":"75.00"}'
```

El proceso completo para cada sesión es: registrar una vez, iniciar sesión, guardar el token, usar el token y repetir el login cuando expire.

## Pruebas

Las pruebas usan PostgreSQL con la base `symfony_db_test`, configurada por `dbname_suffix` en `config/packages/doctrine.yaml`. Crear la base y aplicar las migraciones una sola vez:

```bash
docker compose exec php php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec php php bin/console doctrine:migrations:migrate --env=test --no-interaction
```

Después ejecutar las pruebas:

```bash
docker compose exec php php bin/phpunit tests/EndpointSmokeTest.php
docker compose exec php php bin/phpunit tests/McpLogSecurityTest.php
docker compose exec php php bin/phpunit tests/McpEndpointTest.php
```

Las pruebas verifican la protección JWT, la consulta de la lista, el ciclo crear/eliminar de un producto y el lector MCP de logs con sanitización y límites.

Para eliminar la base de datos usada por las pruebas:

```bash
docker compose exec php php bin/console doctrine:database:drop --env=test --force
```

## Servidor MCP seguro para logs

La aplicación expone un endpoint compatible con JSON-RPC MCP en `POST /mcp`. Requiere el mismo JWT de usuario usado por `/api`.

La única tool disponible es `read_application_logs`. Lee exclusivamente `var/log/dev.log`, `var/log/test.log` y `var/log/prod.log`, nunca archivos elegidos por el agente. Limita el rango a 1440 minutos y el resultado a 100 registros. Antes de devolverlos, redacta autorizaciones, bearer tokens, JWT, contraseñas, secretos, claves API, correos e IPs.

Ejemplo:

```bash
curl -i -X POST http://localhost:8080/mcp \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"read_application_logs","arguments":{"level":"error","minutes":60,"limit":50}}}'
```

Para descubrir las tools disponibles:

```bash
curl -i -X POST http://localhost:8080/mcp \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'
```

Cada invocación se registra en `var/log/mcp_audit.log` con el tool, los parámetros acotados, el estado y la dirección remota. Los registros de auditoría MCP contienen metadatos operativos y no el texto original de los logs.
