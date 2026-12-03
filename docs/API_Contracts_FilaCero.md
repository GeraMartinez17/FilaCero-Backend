# FilaCero – Contratos de API (cierre de la Fase 1)

**Versión:** 3.1 · **Fecha:** 2026-12-01 · **Estado:** contrato de diseño, **pendiente de validación mediante implementación y pruebas reales**. Ningún endpoint está implementado; este documento es la base del OpenAPI de la siguiente fase.

Documentos relacionados: `FilaCero_Arquitectura_Definitiva.md`, `Requerimientos_FilaCero.md`, `Modelo_Datos_FilaCero.md`, `Decisiones_Tecnicas_FilaCero.md`.

Resumen: **42 endpoints públicos** (16 de Usuarios, 25 de Turnos y 1 de Notificaciones) y **5 internos**.

## 1. Convenciones

- Base: `/api/v1`. JSON en UTF-8. Todas las fechas en ISO-8601; las de turnos con la zona del establecimiento en las respuestas.
- Cabecera `Authorization: Bearer <access_token>` en los endpoints autenticados. La API fuerza respuestas JSON.
- Éxito: `{ "data": ... , "meta": ... }`. Listados paginados con `?page=` y `?per_page=` (máximo 50); `meta` incluye `page`, `per_page`, `total` y `last_page`.
- Acceso: **P** público · **U** usuario autenticado · **C** cliente · **E** empleado · **A** administrador · **Cookie** requiere la cookie de refresh y `X-CSRF-Token` · **I** interno.
- Las rutas son `/api/v1/...`; en las tablas se omite el prefijo. Las rutas internas son `/internal/...` (sin prefijo).
- Parámetros opcionales se marcan con `?`.
- **Política de contraseñas** (registro, cambio propio y restablecimiento por el administrador, D-29): de 8 a 64 caracteres, al menos una letra y un número, distinta del correo del usuario y, en un cambio o restablecimiento, distinta de la contraseña actual. Se valida siempre en el servidor y un incumplimiento devuelve `422 VALIDATION_ERROR` con el detalle por campo.

## 2. Autenticación: web y móvil

| Aspecto | Web (administrador y empleado) | Móvil (cliente) |
|---|---|---|
| Endpoints | `/auth/web/*` | `/auth/*` |
| Roles admitidos al iniciar sesión | `admin`, `employee` | `client` |
| Rol no admitido | `403 ROLE_NOT_ALLOWED` | `403 ROLE_NOT_ALLOWED` |
| Access token | JWT en el cuerpo; se guarda solo en memoria | JWT en el cuerpo; se guarda en `expo-secure-store` |
| Refresh token | Cookie `__Secure-fc_refresh` (HttpOnly, Secure, SameSite=Strict, `Path=/api/v1/auth/web`); nunca aparece en el cuerpo | En el cuerpo JSON; se guarda en `expo-secure-store` |
| CSRF | Cookie `fc_csrf` + cabecera `X-CSRF-Token` + validación de `Origin` en refresh y logout | No aplica (no usa cookies) |
| Vida | Access 60 min; refresh 14 días, rotativo con familias | Igual |
| Acceso entre familias | Un refresh token solo se acepta en la familia con que se emitió | Igual |

**La familia de login no es autorización.** Un JWT es válido en cualquier endpoint sin importar con qué familia se obtuvo; la restricción de roles al iniciar sesión (`ROLE_NOT_ALLOWED`) solo ordena el acceso por plataforma. Cada endpoint protegido valida en el backend el rol del token y la pertenencia al establecimiento o al recurso (sección 11).

JWT RS256: encabezado con `kid`; claims `sub`, `role`, `name`, `email`, `iss`, `aud`, `iat`, `exp`, `jti`.

## 3. Formato de errores y catálogo

```json
{
  "error": { "code": "ACTIVE_TICKET_EXISTS", "message": "Ya tienes un turno activo en este establecimiento.", "details": { "ticket_id": 1203 } },
  "request_id": "7f3c9a1e-2b64-4d08-9a55-0c1e8d2b7a10"
}
```

Los errores generados por Nginx (429, 502, 503, 504) usan el mismo formato con `details: null`.

| HTTP | `code` | Cuándo |
|---|---|---|
| 400 | `BAD_REQUEST` | Petición mal formada |
| 401 | `UNAUTHENTICATED`, `TOKEN_EXPIRED`, `INVALID_CREDENTIALS`, `REFRESH_INVALID`, `INTERNAL_KEY_INVALID` | Token ausente, expirado o inválido; credenciales erróneas; refresh inválido o reutilizado; clave interna inválida |
| 403 | `FORBIDDEN`, `ROLE_NOT_ALLOWED`, `ACCOUNT_DISABLED`, `CSRF_MISMATCH` | Sin permiso por rol o pertenencia; rol no admitido en la familia; cuenta desactivada; CSRF |
| 404 | `NOT_FOUND`, `EMPLOYEE_NOT_FOUND` | Recurso inexistente o fuera del alcance del usuario |
| 409 | `EMAIL_TAKEN`, `ACTIVE_TICKET_EXISTS`, `RECEPTION_CLOSED`, `INVALID_STATE`, `QUEUE_EMPTY`, `STAFF_ALREADY_ATTENDING`, `STAFF_ALREADY_ASSIGNED`, `ESTABLISHMENT_HAS_ACTIVE_TICKETS` | Conflictos de negocio |
| 413 | `PAYLOAD_TOO_LARGE` | Cuerpo mayor a 1 MB |
| 422 | `VALIDATION_ERROR`, `EMPLOYEE_NOT_ELIGIBLE` | Datos inválidos (con detalle por campo); empleado no elegible |
| 429 | `TOO_MANY_REQUESTS` | Límite de peticiones |
| 500 | `SERVER_ERROR` | Error interno |
| 503 | `SERVICE_UNAVAILABLE`, `USERS_UNAVAILABLE` | Servicio sin respuesta (Nginx) o Usuarios no disponible al asignar un empleado |

## 4. Objetos principales

```json
{ "user": { "id": 15, "name": "Ana López", "email": "ana@example.com", "role": "client", "phone": null, "is_active": true, "created_at": "2026-11-27T09:00:00-06:00" } }
```

```json
{ "establishment": { "id": 4, "name": "Barbería El Corte", "description": null, "address": "Av. Juárez 120", "phone": "9510000000", "timezone": "America/Mexico_City", "accepting_tickets": true, "is_active": true, "services": [ { "id": 9, "name": "Corte de cabello", "avg_duration_min": 25 } ] } }
```

```json
{ "ticket": { "id": 1203, "number": 12, "code": "012", "status": "waiting", "queue_date": "2026-11-27",
  "establishment": { "id": 4, "name": "Barbería El Corte" },
  "service": { "id": 9, "name": "Corte de cabello", "avg_duration_min": 25 },
  "position": 3, "people_ahead": 2, "estimated_wait_min": 50,
  "created_at": "2026-11-27T10:15:00-06:00", "called_at": null, "started_at": null, "finished_at": null, "cancelled_at": null,
  "attended_by_name": null } }
```

Reglas del turno: `position`, `people_ahead` y `estimated_wait_min` solo son números mientras `status = waiting`; con `called` o `in_service`, `position` vale 0; en estados finales valen `null`. En las vistas del personal se agrega `client_name`.

## 5. Servicio Usuarios

| Método y ruta | Descripción | Acceso | Solicitud | Respuesta | Códigos |
|---|---|---|---|---|---|
| `POST /auth/web/register` | Registro de administrador | P | name, email, password, password_confirmation, phone? | `user`, `access_token`, `token_type`, `expires_in`; cookies de refresh y CSRF | 201, 409 (EMAIL_TAKEN), 422, 429 |
| `POST /auth/web/login` | Inicio de sesión web | P | email, password | igual que el registro web | 200, 401, 403 (ACCOUNT_DISABLED, ROLE_NOT_ALLOWED), 422, 429 |
| `POST /auth/web/refresh` | Renovar sesión web; rota las cookies | Cookie | sin cuerpo; cabeceras `Origin` y `X-CSRF-Token` | `access_token`, `token_type`, `expires_in`; cookies nuevas | 200, 401 (REFRESH_INVALID), 403 (CSRF_MISMATCH), 429 |
| `POST /auth/web/logout` | Cerrar sesión web; revoca la familia y borra cookies | Cookie | sin cuerpo; `Origin` y `X-CSRF-Token` | sin cuerpo | 204, 403 |
| `POST /auth/register` | Registro de cliente | P | name, email, password, password_confirmation, phone? | `user`, `access_token`, `refresh_token`, `token_type`, `expires_in` | 201, 409, 422, 429 |
| `POST /auth/login` | Inicio de sesión móvil | P | email, password | igual que el registro móvil | 200, 401, 403 (ACCOUNT_DISABLED, ROLE_NOT_ALLOWED), 422, 429 |
| `POST /auth/refresh` | Renovar tokens móvil; rota el refresh token | P | refresh_token | tokens nuevos | 200, 401 (REFRESH_INVALID), 422, 429 |
| `POST /auth/logout` | Cerrar sesión móvil; revoca la familia | U | refresh_token | sin cuerpo | 204, 401 |
| `GET /auth/me` | Usuario autenticado | U | — | `user` | 200, 401 |
| `PUT /users/me` | Editar perfil (nombre y teléfono; el correo no cambia) | U | name, phone | `user` | 200, 401, 422 |
| `PUT /users/me/password` | Cambiar contraseña; revoca las demás sesiones | U | current_password, new_password, new_password_confirmation | sin cuerpo | 204, 401, 422 |
| `POST /users` | Crear empleado ligado al administrador | A | name, email, password, phone? | `user` (role employee) | 201, 401, 403, 409, 422 |
| `GET /users` | Empleados creados por el administrador. Filtros: ids, is_active, q, page | A | query | lista paginada | 200, 401, 403 |
| `GET /users/{id}` | Detalle de un empleado propio | A | — | `user` | 200, 401, 403, 404 |
| `PATCH /users/{id}` | Activar o desactivar y editar el nombre de un empleado propio; desactivar revoca sus sesiones | A | is_active?, name? | `user` | 200, 401, 403, 404, 422 |
| `PUT /users/{id}/password` | Establecer una contraseña nueva a un empleado propio (D-28); revoca todos sus refresh tokens | A | new_password, new_password_confirmation | sin cuerpo | 204, 401, 403, 404, 422, 429 |

Notas: el access token del móvil y de la web es el mismo tipo de JWT. `POST /auth/web/login` y `POST /auth/web/register` no usan cookie para autenticar, por lo que no requieren CSRF; sí establecen las cookies.

### Restablecimiento de contraseña de un empleado (D-28)

`PUT /users/{id}/password`, solo para el administrador, sobre un empleado que él creó (`role = employee` y `created_by_user_id` = `sub` del administrador). Un empleado de otro administrador, un cliente o el propio administrador responden `404 NOT_FOUND`; un token que no es de administrador responde `403 FORBIDDEN`.

1. Se valida la política de contraseñas (sección 1). Un incumplimiento, o una contraseña igual a la actual, responde `422 VALIDATION_ERROR`.
2. Se guarda solo el hash de la contraseña nueva.
3. **Se revocan todos los refresh tokens del empleado** (todas las familias, web y móvil): ninguna sesión anterior puede renovarse y el empleado debe iniciar sesión con la contraseña nueva.
4. Los access tokens ya emitidos siguen siendo válidos hasta expirar (máximo 60 min, D-22).
5. La respuesta es `204` sin cuerpo; la contraseña nunca se devuelve ni se registra. Se deja un registro de auditoría (id del administrador, id del empleado y fecha).
6. Límite de intentos por administrador (por ejemplo, 5 por minuto) además del límite de Nginx; excederlo responde `429 TOO_MANY_REQUESTS`.

```json
{ "new_password": "NuevaClave2026", "new_password_confirmation": "NuevaClave2026" }
```

Error de validación (`422`):

```json
{ "error": { "code": "VALIDATION_ERROR", "message": "Los datos enviados no son válidos.", "details": { "new_password": ["Debe tener entre 8 y 64 caracteres, al menos una letra y un número."] } }, "request_id": "7f3c9a1e-2b64-4d08-9a55-0c1e8d2b7a10" }
```

```http
POST /api/v1/auth/web/login
Content-Type: application/json

{ "email": "admin@example.com", "password": "Secreta123" }

HTTP/1.1 200 OK
Set-Cookie: __Secure-fc_refresh=<opaco>; Path=/api/v1/auth/web; Max-Age=1209600; HttpOnly; Secure; SameSite=Strict
Set-Cookie: fc_csrf=<aleatorio>; Path=/; Max-Age=1209600; Secure; SameSite=Strict

{ "data": { "user": { "id": 3, "name": "Marta Díaz", "role": "admin" }, "access_token": "eyJ...", "token_type": "Bearer", "expires_in": 3600 } }
```

```http
POST /api/v1/auth/web/refresh
Origin: https://filacero.example.com
X-CSRF-Token: <valor de la cookie fc_csrf>
Cookie: __Secure-fc_refresh=<opaco>; fc_csrf=<valor>

HTTP/1.1 200 OK
Set-Cookie: __Secure-fc_refresh=<nuevo>; Path=/api/v1/auth/web; Max-Age=1209600; HttpOnly; Secure; SameSite=Strict
Set-Cookie: fc_csrf=<nuevo>; Path=/; Max-Age=1209600; Secure; SameSite=Strict

{ "data": { "access_token": "eyJ...", "token_type": "Bearer", "expires_in": 3600 } }
```

```json
{ "email": "ana@example.com", "password": "Secreta123" }
```

Respuesta `200` de `POST /auth/login` (móvil):

```json
{ "data": { "user": { "id": 15, "name": "Ana López", "role": "client" }, "access_token": "eyJ...", "refresh_token": "b1f6c0e2...", "token_type": "Bearer", "expires_in": 3600 } }
```

## 6. Servicio Turnos

| Método y ruta | Descripción | Acceso | Solicitud | Respuesta | Códigos |
|---|---|---|---|---|---|
| `GET /establishments` | Cliente: activos que reciben turnos; administrador: los propios; empleado: los asignados. Filtros: q, page | C, E, A | query | lista paginada | 200, 401 |
| `GET /establishments/{id}` | Detalle con servicios activos | C, E, A | — | `establishment` | 200, 401, 403, 404 |
| `POST /establishments` | Crear establecimiento | A | name, address, phone?, description?, timezone? | `establishment` | 201, 401, 403, 422 |
| `PUT /establishments/{id}` | Editar (dueño) | A | campos editables | `establishment` | 200, 401, 403, 404, 422 |
| `PATCH /establishments/{id}/accepting` | Abrir o cerrar la recepción de turnos | A, E | accepting_tickets (bool) | `establishment` | 200, 401, 403, 404, 422 |
| `DELETE /establishments/{id}` | Desactivar (no borra historial) | A | — | sin cuerpo | 204, 401, 403, 404, 409 (ESTABLISHMENT_HAS_ACTIVE_TICKETS) |
| `GET /establishments/{id}/staff` | Empleados asignados | A | — | lista de `user_id` y `employee_name` | 200, 401, 403, 404 |
| `POST /establishments/{id}/staff` | Asignar empleado; Turnos lo valida en Usuarios (sección 8) | A | user_id | asignación | 201, 401, 403, 404 (EMPLOYEE_NOT_FOUND), 409 (STAFF_ALREADY_ASSIGNED), 422 (EMPLOYEE_NOT_ELIGIBLE), 503 (USERS_UNAVAILABLE) |
| `DELETE /establishments/{id}/staff/{userId}` | Quitar empleado | A | — | sin cuerpo | 204, 401, 403, 404 |
| `GET /establishments/{id}/services` | Servicios del establecimiento | C, E, A | query: include_inactive? (solo A) | lista | 200, 401, 404 |
| `POST /establishments/{id}/services` | Crear servicio | A | name, description?, avg_duration_min | servicio | 201, 401, 403, 404, 422 |
| `PUT /services/{id}` | Editar servicio | A | name, description, avg_duration_min, is_active | servicio | 200, 401, 403, 404, 422 |
| `DELETE /services/{id}` | Desactivar servicio | A | — | sin cuerpo | 204, 401, 403, 404 |
| `POST /tickets` | Solicitar turno. Exige que el servicio pertenezca al establecimiento y esté activo, que el establecimiento reciba turnos y que no exista un turno activo del cliente | C | establishment_id, service_id | `ticket` | 201, 401, 403, 404, 409 (ACTIVE_TICKET_EXISTS, RECEPTION_CLOSED), 422 |
| `GET /tickets/me` | Historial propio. Filtros: status, page | C | query | lista paginada | 200, 401 |
| `GET /tickets/me/active` | Turnos activos del cliente (waiting, called, in_service) | C | — | lista (vacía si no hay) | 200, 401 |
| `GET /tickets/{id}` | Detalle con posición y tiempo estimado | C dueño, E, A | — | `ticket` | 200, 401, 403, 404 |
| `PATCH /tickets/{id}/cancel` | Cancelar (solo desde waiting o called) | C dueño, E, A | reason? | `ticket` | 200, 401, 403, 404, 409 (INVALID_STATE) |
| `GET /establishments/{id}/queue` | Fila del día: en atención (called e in_service) y en espera | E, A | query: page | fila | 200, 401, 403, 404 |
| `POST /establishments/{id}/queue/call-next` | Llamar al siguiente | E, A | — | `ticket` | 200, 401, 403, 404, 409 (QUEUE_EMPTY, STAFF_ALREADY_ATTENDING) |
| `POST /tickets/{id}/start` | called → in_service | E, A | — | `ticket` | 200, 401, 403, 404, 409 |
| `POST /tickets/{id}/complete` | in_service → completed | E, A | — | `ticket` | 200, 401, 403, 404, 409 |
| `POST /tickets/{id}/no-show` | called → no_show | E, A | — | `ticket` | 200, 401, 403, 404, 409 |
| `GET /establishments/{id}/tickets` | Historial del establecimiento. Filtros: from, to, status, service_id, page | E, A | query | lista paginada | 200, 401, 403, 404 |
| `GET /establishments/{id}/stats` | Estadísticas por rango de fechas (definiciones en `Modelo_Datos_FilaCero.md`, sección 8) | A | query: from, to | estadísticas | 200, 401, 403, 404, 422 |

Pertenencia: el administrador debe ser `owner_user_id`; el empleado debe estar en `establishment_staff`; el cliente solo accede a sus turnos. Un recurso fuera del alcance responde `404` (o `403` si el recurso es visible pero la acción no está permitida).

```json
{ "establishment_id": 4, "service_id": 9 }
```

Fila del establecimiento (`GET /establishments/4/queue`):

```json
{
  "data": {
    "in_attention": [
      { "id": 1199, "code": "009", "status": "in_service", "client_name": "Luis Pérez", "service": "Corte de cabello", "attended_by_user_id": 7, "attended_by_name": "Carlos Ramírez" }
    ],
    "waiting": [
      { "id": 1201, "code": "010", "status": "waiting", "client_name": "María Ruiz", "service": "Barba", "waiting_since": "2026-11-27T10:02:00-06:00" },
      { "id": 1203, "code": "012", "status": "waiting", "client_name": "Ana López", "service": "Corte de cabello", "waiting_since": "2026-11-27T10:15:00-06:00" }
    ],
    "totals": { "waiting": 2, "in_attention": 1 }
  }
}
```

Llamar al siguiente (`200`):

```json
{ "data": { "id": 1201, "code": "010", "status": "called", "called_at": "2026-11-27T10:31:00-06:00", "attended_by_user_id": 7, "attended_by_name": "Carlos Ramírez" } }
```

Estadísticas (`GET /establishments/4/stats?from=2026-11-01&to=2026-11-27`):

```json
{
  "data": {
    "range": { "from": "2026-11-01", "to": "2026-11-27" },
    "totals": { "created": 320, "completed": 280, "cancelled": 25, "no_show": 10, "expired": 5 },
    "avg_wait_min": 18.4,
    "avg_service_min": 22.1,
    "by_day": [ { "date": "2026-11-26", "completed": 14 } ],
    "by_service": [ { "service_id": 9, "name": "Corte de cabello", "completed": 150 } ]
  }
}
```

## 7. Servicio Notificaciones

| Método y ruta | Descripción | Acceso | Solicitud | Respuesta | Códigos |
|---|---|---|---|---|---|
| `GET /notifications/me` | Avisos del cliente (para la pantalla de avisos de la app). Filtros: page | C | query | lista paginada | 200, 401 |

```json
{ "data": [ { "id": 88, "ticket_id": 1203, "type": "ticket_near", "status": "sent", "title": "Tu turno está cerca", "establishment_name": "Barbería El Corte", "code": "012", "created_at": "2026-11-27T10:29:00-06:00" } ], "meta": { "page": 1, "per_page": 20, "total": 1, "last_page": 1 } }
```

El texto del aviso se compone en el servidor a partir de `type` y `payload`; el cliente no recibe el correo ni datos de otros usuarios.

## 8. Endpoints internos

**Protección:** existen solo en el listener interno de Nginx (`127.0.0.1:8080`). En el listener público `/internal/*` responde `404` y cualquier petición pública con la cabecera `X-Internal-Key` recibe `403`. Autenticación con `X-Internal-Key` (una clave distinta por pareja de servicios, comparada en tiempo constante). Cabeceras informativas: `X-Service-Name` y `X-Parent-Request-Id` (id de la petición original para correlación). Clave ausente o inválida: `401 INTERNAL_KEY_INVALID`. No usan el JWT de usuarios ni devuelven correo ni teléfono de usuarios.

| Servicio | Método y ruta | Quién lo llama | Descripción | Respuesta | Códigos |
|---|---|---|---|---|---|
| Usuarios | `GET /internal/users/{id}` | Turnos (solo al asignar empleado) | Existencia, rol, estado y propietario | `{ data: { id, name, role, is_active, created_by_user_id } }` | 200, 401, 404 |
| Notificaciones | `POST /internal/notifications` | Worker de Turnos | Registra un aviso; idempotente por `(ticket_id, type)` | `{ data: { id, status: pending } }` | 202, 200 (ya existía), 401, 422 |
| Usuarios, Turnos y Notificaciones | `GET /internal/health/{usuarios, turnos, notificaciones}` | Monitoreo local (sin clave; solo loopback) | Estado del servicio y de su base de datos | `{ status: ok }` | 200, 503 |

Timeouts de las llamadas: 1 s de conexión y 3 s en total para consultas síncronas; 5 s en el worker de avisos.

**Regla de validación al asignar un empleado:** Turnos acepta solo si Usuarios responde `200` y además `role = employee`, `is_active = true` y `created_by_user_id` es el `sub` del administrador autenticado. `404` en Usuarios se traduce en `404 EMPLOYEE_NOT_FOUND`; rol, estado o propietario incorrectos, en `422 EMPLOYEE_NOT_ELIGIBLE`; si Usuarios no responde, `503 USERS_UNAVAILABLE` y no se guarda nada. Turnos no vuelve a consultar el estado del empleado en cada operación.

Solicitud de aviso (Turnos → Notificaciones):

```json
{
  "ticket_id": 1203,
  "user_id": 15,
  "type": "ticket_near",
  "recipient_email": "ana@example.com",
  "recipient_name": "Ana López",
  "data": { "establishment_name": "Barbería El Corte", "code": "012", "position": 3 },
  "expires_at": "2026-11-27T10:44:00-06:00"
}
```

Respuesta interna de Usuarios:

```json
{ "data": { "id": 7, "name": "Carlos Ramírez", "role": "employee", "is_active": true, "created_by_user_id": 3 } }
```

## 9. Cabeceras HTTP relevantes (Nginx → PHP-FPM)

| Cabecera o parámetro | Origen | Uso |
|---|---|---|
| `Authorization`, `Cookie`, `Origin`, `X-CSRF-Token`, `Content-Type` | Cliente (Nginx las pasa a PHP como `HTTP_*`) | Autenticación, CSRF y negociación |
| `X-Filacero-Request-Id` (`HTTP_X_FILACERO_REQUEST_ID`) | Nginx (`$request_id`), nunca del cliente | Identificador de la petición en logs y en el cuerpo de error |
| `X-Request-Id` (respuesta) | Nginx | Se devuelve al cliente |
| `X-Parent-Request-Id` | Servicio llamante, solo en `/internal/*` | Correlación; se ignora en rutas públicas |
| `X-Internal-Key` | Servicio llamante | Solo en el listener interno; el público la rechaza con 403 |
| `REMOTE_ADDR`, `HTTPS`, `REQUEST_SCHEME` | Nginx (FastCGI) | IP real del cliente y esquema; no se necesitan cabeceras `X-Forwarded-*` |

## 10. Uso por cliente

| Funcionalidad | Web (administrador y empleado) | Móvil (cliente) |
|---|---|---|
| Autenticación | `/auth/web/*`, `GET /auth/me` | `/auth/*`, `GET /auth/me` |
| Perfil | `PUT /users/me`, `PUT /users/me/password` | Igual |
| Empleados | `POST/GET/PATCH /users`, `PUT /users/{id}/password` | — |
| Establecimientos y servicios | CRUD, accepting, staff | `GET /establishments`, `GET /establishments/{id}`, `GET /establishments/{id}/services` |
| Turnos | `queue`, `call-next`, `start`, `complete`, `no-show`, `cancel`, historial del establecimiento | `POST /tickets`, `GET /tickets/me`, `GET /tickets/me/active`, `GET /tickets/{id}`, `cancel` |
| Estadísticas | `GET /establishments/{id}/stats` | — |
| Avisos | — | `GET /notifications/me` |

## 11. Matriz de autorización por endpoint

**Principio:** separar el login web y el móvil no sustituye la autorización por roles. Cada endpoint protegido valida, en el backend del servicio que lo atiende:

1. **Rol:** el claim `role` de un JWT firmado (nunca un dato del cuerpo ni de la ruta).
2. **Pertenencia:** se consulta en la base del servicio con el `sub` del token (`owner_user_id`, `establishment_staff`, `client_user_id`, `created_by_user_id`). Los identificadores que envía el cliente nunca determinan la propiedad.
3. **Respuesta:** un recurso inexistente o fuera del alcance del usuario responde `404`; un recurso visible cuya acción no está permitida, `403`; sin token válido, `401`.

Los endpoints `/internal/*` no aceptan JWT de usuarios: su autorización es la clave interna por pareja de servicios y el listener loopback.

| Endpoint | Rol requerido | Pertenencia validada |
|---|---|---|
| `POST /auth/*`, `POST /auth/web/*` (registro, login, refresh) | Público; el login exige el rol de su familia | Refresh: token de la familia y del usuario; cookie y CSRF en la web |
| `POST /auth/logout`, `GET /auth/me`, `PUT /users/me`, `PUT /users/me/password` | Cualquier usuario autenticado | Solo el propio usuario |
| `POST /users` | A | El empleado queda ligado al administrador del token |
| `GET /users`, `GET /users/{id}`, `PATCH /users/{id}`, `PUT /users/{id}/password` | A | Solo empleados con `created_by_user_id` = `sub` |
| `GET /establishments` | C, E, A | Cliente: activos; empleado: asignados; administrador: propios |
| `GET /establishments/{id}` | C, E, A | Cliente: activo; empleado: asignado; administrador: dueño |
| `POST /establishments` | A | `owner_user_id` = `sub` |
| `PUT /establishments/{id}`, `DELETE /establishments/{id}` | A | Dueño del establecimiento |
| `PATCH /establishments/{id}/accepting` | A, E | Dueño o empleado asignado |
| `GET/POST /establishments/{id}/staff`, `DELETE /establishments/{id}/staff/{userId}` | A | Dueño; el empleado se valida en Usuarios al asignar |
| `GET /establishments/{id}/services` | C, E, A | Cliente: activo; empleado: asignado; administrador: dueño (`include_inactive` solo el dueño) |
| `POST /establishments/{id}/services`, `PUT /services/{id}`, `DELETE /services/{id}` | A | Dueño del establecimiento al que pertenece el servicio |
| `POST /tickets` | C | El cliente es el `sub` del token; el servicio pertenece al establecimiento y está activo |
| `GET /tickets/me`, `GET /tickets/me/active` | C | `client_user_id` = `sub` |
| `GET /tickets/{id}` | C, E, A | Cliente: propietario del turno; empleado: asignado al establecimiento del turno; administrador: dueño |
| `PATCH /tickets/{id}/cancel` | C, E, A | Igual que el anterior; además el estado debe ser `waiting` o `called` |
| `GET /establishments/{id}/queue`, `POST /establishments/{id}/queue/call-next` | E, A | Empleado asignado o dueño |
| `POST /tickets/{id}/start`, `/complete`, `/no-show` | E, A | Empleado asignado o dueño del establecimiento del turno |
| `GET /establishments/{id}/tickets` | E, A | Empleado asignado o dueño |
| `GET /establishments/{id}/stats` | A | Dueño |
| `GET /notifications/me` | C | `user_id` = `sub` |

Pruebas negativas obligatorias en la siguiente fase, por cada fila: token de otro rol, token del rol correcto sin pertenencia (otro administrador, empleado no asignado, otro cliente), token expirado y ausencia de token. En particular: un JWT de cliente contra los endpoints de administración, un JWT de administrador contra `POST /tickets`, y un JWT obtenido por la familia web contra los endpoints de la familia móvil y al revés.
