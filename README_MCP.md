# Pruebas del servidor MCP seguro

Esta guía verifica la autenticación, los parámetros permitidos, la sanitización de logs, los límites de lectura y el registro de auditoría del MCP.

## 1. Iniciar la aplicación

Desde la carpeta del proyecto:

```bash
docker compose up -d --build
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

Comprueba que los contenedores están activos:

```bash
docker compose ps
```

La aplicación debe estar disponible en `http://localhost:8080`.

## 2. Registrar un usuario de prueba

```bash
curl -i -X POST http://localhost:8080/api/register \
  -H 'Content-Type: application/json' \
  -d '{"email":"mcp-test@example.com","password":"password123"}'
```

El resultado esperado es HTTP `201`.

Si el usuario ya existe, continúa con el siguiente paso.

## 3. Obtener un token JWT

```bash
TOKEN=$(curl -s -X POST http://localhost:8080/api/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"mcp-test@example.com","password":"password123"}' |
  php -r '$data = json_decode(stream_get_contents(STDIN), true); echo $data["token"] ?? "";')

printf '%s\n' "$TOKEN"
```

Comprueba que el token no está vacío:

```bash
test -n "$TOKEN" && echo "Token obtenido"
```

## 4. Verificar que el MCP rechaza una llamada sin autenticación

```bash
curl -i -X POST http://localhost:8080/mcp \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'
```

El resultado esperado es HTTP `401 Unauthorized`.

## 5. Consultar las tools disponibles

```bash
curl -i -X POST http://localhost:8080/mcp \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'
```

La respuesta debe incluir la tool:

```text
read_application_logs
```

## 6. Solicitar logs sanitizados

```bash
curl -i -X POST http://localhost:8080/mcp \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"read_application_logs","arguments":{"level":"all","minutes":60,"limit":50}}}'
```

La respuesta JSON-RPC debe contener un resultado con:

- `count`: número de registros devueltos.
- `appliedLimit`: límite aplicado.
- `windowMinutes`: ventana temporal aplicada.
- `records`: registros sanitizados.

Comprueba que la salida no muestra valores sensibles sin redactar.

## 7. Verificar el límite máximo

Solicita deliberadamente un límite excesivo:

```bash
curl -s -X POST http://localhost:8080/mcp \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"read_application_logs","arguments":{"level":"all","minutes":60,"limit":1000}}}' |
  php -r '$data = json_decode(stream_get_contents(STDIN), true); echo $data["result"]["content"][0]["text"] ?? json_encode($data);'
```

El resultado debe mostrar:

```text
"appliedLimit":100
```

Aunque se haya solicitado `1000`, el servidor debe aplicar el máximo permitido de `100` registros.

## 8. Verificar argumentos no permitidos

No se permite pasar rutas de archivo ni otros argumentos adicionales:

```bash
curl -i -X POST http://localhost:8080/mcp \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"read_application_logs","arguments":{"file":"../../etc/passwd","limit":10}}}'
```

El servidor debe devolver un error JSON-RPC con código `-32602`.

## 9. Verificar filtros de nivel y texto

Prueba un nivel permitido:

```bash
curl -s -X POST http://localhost:8080/mcp \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"read_application_logs","arguments":{"level":"error","minutes":1440,"limit":20}}}'
```

Prueba un nivel no permitido:

```bash
curl -i -X POST http://localhost:8080/mcp \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"read_application_logs","arguments":{"level":"invalid","minutes":60,"limit":20}}}'
```

Debe devolver un error JSON-RPC porque `invalid` no pertenece a los niveles permitidos.

## 10. Comprobar el registro de auditoría

Después de las llamadas anteriores, consulta el registro MCP:

```bash
docker compose exec php sh -c 'tail -n 20 var/log/mcp_audit.log'
```
creas este archivo en esta ruta: var/log/mcp_audit.log

Debe existir una entrada por invocación. Cada entrada debe incluir:

- Marca de tiempo.
- Identificador del usuario autenticado.
- Nombre del tool.
- Parámetros recibidos.
- Estado de la llamada.
- Dirección remota.

Los registros de auditoría no deben contener el texto original ni datos sensibles de los logs sanitizados.

## 11. Ejecutar las pruebas automatizadas

Crea la base de datos de prueba y aplica las migraciones:

```bash
docker compose exec php php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec php php bin/console doctrine:migrations:migrate --env=test --no-interaction
```

Ejecuta las pruebas de sanitización y límites:

```bash
docker compose exec php php bin/phpunit tests/McpLogSecurityTest.php
```

Ejecuta las pruebas del endpoint MCP con JWT:

```bash
docker compose exec php php bin/phpunit tests/McpEndpointTest.php
```

## 12. Resultado esperado

Las pruebas automatizadas deben finalizar con:

```text
OK (N tests, M assertions)
```

La prueba manual se considera correcta si:

- Sin JWT, el endpoint devuelve `401`.
- Con JWT válido, `tools/list` devuelve la tool disponible.
- Solo se puede llamar a `read_application_logs`.
- Un límite de `1000` queda limitado a `100`.
- Los archivos y parámetros no permitidos son rechazados.
- Los datos sensibles aparecen redactados.
- Cada invocación queda registrada en `mcp_audit.log`.
