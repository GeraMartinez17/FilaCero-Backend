# FilaCero – Modelo de datos (cierre de la Fase 1)

**Versión:** 3.1 · **Fecha:** 2026-12-01 · **Estado:** diseño, **pendiente de validación mediante implementación y pruebas reales**.

Documentos relacionados: `FilaCero_Arquitectura_Definitiva.md`, `Requerimientos_FilaCero.md`, `API_Contracts_FilaCero.md`, `Decisiones_Tecnicas_FilaCero.md`.

## 1. Principios

- Un servidor MySQL con **tres esquemas independientes** y tres usuarios de base de datos con permisos solo sobre su esquema: `filacero_usuarios`, `filacero_turnos`, `filacero_notificaciones`.
- **Sin claves foráneas entre esquemas.** Las referencias a otro servicio son *referencias lógicas* (se marcan «ref. lógica») validadas por la aplicación.
- MySQL 8.0.16 o superior, InnoDB, `utf8mb4`. Se requiere `CHECK`, columnas generadas con índice único y `SKIP LOCKED` (no se usa MariaDB).
- Fechas y horas en UTC (`DATETIME`); `queue_date` es la fecha local del establecimiento (`DATE`).
- Identificadores `BIGINT UNSIGNED` autoincrementales. `created_at` y `updated_at` en las tablas de negocio.
- Usuarios no necesita tablas de sesiones, caché ni cola (`SESSION_DRIVER=array`, `CACHE_STORE=file`).

## 2. Esquema `filacero_usuarios`

### `users`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | PK |
| name | VARCHAR(120) | No | |
| email | VARCHAR(190) | No | UNIQUE; no editable en el MVP |
| password | VARCHAR(255) | No | Hash de Laravel |
| role | VARCHAR(10) | No | `admin`, `employee`, `client` (CHECK) |
| phone | VARCHAR(20) | Sí | |
| is_active | TINYINT(1) | No | Por defecto 1 |
| created_by_user_id | BIGINT UNSIGNED | Sí | FK a `users.id`; administrador que creó al empleado |
| last_login_at | DATETIME | Sí | |
| created_at, updated_at | TIMESTAMP | Sí | |

Índices: UNIQUE `email`; INDEX `role`; INDEX `created_by_user_id`.

### `refresh_tokens`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | PK |
| user_id | BIGINT UNSIGNED | No | FK a `users.id`, ON DELETE CASCADE |
| family_id | CHAR(36) | No | Agrupa los tokens encadenados por rotación |
| client_type | VARCHAR(6) | No | `web` o `mobile` (CHECK); solo se acepta en su familia de endpoints |
| token_hash | CHAR(64) | No | SHA-256 del token opaco; UNIQUE |
| user_agent | VARCHAR(255) | Sí | |
| expires_at | DATETIME | No | 14 días |
| rotated_at | DATETIME | Sí | Momento en que se usó y se rotó |
| revoked_at | DATETIME | Sí | |
| replaced_by_id | BIGINT UNSIGNED | Sí | Token que lo sustituyó |
| created_at | TIMESTAMP | Sí | |

Índices: UNIQUE `token_hash`; INDEX `family_id`; INDEX (`user_id`, `revoked_at`).

Regla de reutilización: usar un token con `rotated_at` fuera de la ventana de gracia de 10 s revoca toda la familia.

**Revocación de sesiones de un usuario** (sin columnas nuevas): se asigna `revoked_at = ahora` a todas las filas del usuario con `revoked_at IS NULL` (todas las familias, web y móvil). Se usa al desactivar un usuario, al cambiar la contraseña propia (salvo la sesión actual) y en el restablecimiento de la contraseña de un empleado por el administrador (D-28), que revoca todas. La contraseña nueva solo se guarda como hash en `users.password`; el restablecimiento no requiere cambios de esquema y se registra en el log de auditoría de la aplicación (administrador, empleado y fecha; nunca la contraseña).

## 3. Esquema `filacero_turnos`

### `establishments`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | PK |
| owner_user_id | BIGINT UNSIGNED | No | Ref. lógica a Usuarios (administrador dueño) |
| name | VARCHAR(120) | No | |
| description | VARCHAR(500) | Sí | |
| address | VARCHAR(255) | No | |
| phone | VARCHAR(20) | Sí | |
| timezone | VARCHAR(40) | No | Por defecto `America/Mexico_City` |
| accepting_tickets | TINYINT(1) | No | Por defecto 1 |
| is_active | TINYINT(1) | No | Por defecto 1 (no hay borrado físico) |
| created_at, updated_at | TIMESTAMP | Sí | |

Índices: INDEX `owner_user_id`; INDEX `is_active`.

### `establishment_staff`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | PK |
| establishment_id | BIGINT UNSIGNED | No | FK a `establishments.id` |
| user_id | BIGINT UNSIGNED | No | Ref. lógica a Usuarios (empleado) |
| employee_name | VARCHAR(120) | No | Copia obtenida de `GET /internal/users/{id}` al asignar |
| assigned_by_user_id | BIGINT UNSIGNED | No | Ref. lógica (administrador) |
| created_at | TIMESTAMP | Sí | |

Índices: UNIQUE (`establishment_id`, `user_id`); INDEX `user_id`.

### `services`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | PK |
| establishment_id | BIGINT UNSIGNED | No | FK a `establishments.id` |
| name | VARCHAR(120) | No | |
| description | VARCHAR(500) | Sí | |
| avg_duration_min | SMALLINT UNSIGNED | No | Mayor que 0 |
| is_active | TINYINT(1) | No | Por defecto 1 |
| created_at, updated_at | TIMESTAMP | Sí | |

Índice: (`establishment_id`, `is_active`).

### `ticket_counters`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| establishment_id | BIGINT UNSIGNED | No | PK compuesta; FK a `establishments.id` |
| queue_date | DATE | No | PK compuesta |
| last_number | INT UNSIGNED | No | Último número entregado |

### `tickets`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | PK |
| establishment_id | BIGINT UNSIGNED | No | FK a `establishments.id` |
| service_id | BIGINT UNSIGNED | No | FK a `services.id` |
| client_user_id | BIGINT UNSIGNED | No | Ref. lógica (claim `sub` del JWT) |
| client_name | VARCHAR(120) | No | Copia (claim `name`) |
| client_email | VARCHAR(190) | No | Copia (claim `email`) |
| queue_date | DATE | No | Fecha local del establecimiento |
| number | INT UNSIGNED | No | Consecutivo del día |
| status | VARCHAR(12) | No | Ver CHECK abajo |
| cancel_reason | VARCHAR(255) | Sí | |
| attended_by_user_id | BIGINT UNSIGNED | Sí | Ref. lógica (empleado) |
| attended_by_name | VARCHAR(120) | Sí | Copia (claim `name` del empleado) |
| active_client_key | BIGINT UNSIGNED | Sí | Columna generada y almacenada |
| active_staff_key | BIGINT UNSIGNED | Sí | Columna generada y almacenada |
| created_at | DATETIME | No | |
| called_at, started_at, finished_at, cancelled_at | DATETIME | Sí | |
| updated_at | TIMESTAMP | Sí | |

### Restricciones y límites de concurrencia (especificación de esquema, no código de aplicación)

```sql
ALTER TABLE tickets
  ADD COLUMN active_client_key BIGINT UNSIGNED
    GENERATED ALWAYS AS (CASE WHEN status IN ('waiting','called','in_service') THEN client_user_id END) STORED,
  ADD COLUMN active_staff_key BIGINT UNSIGNED
    GENERATED ALWAYS AS (CASE WHEN status IN ('called','in_service') THEN attended_by_user_id END) STORED,
  ADD CONSTRAINT chk_ticket_status CHECK (status IN
    ('waiting','called','in_service','completed','cancelled','no_show','expired')),
  ADD UNIQUE KEY uq_ticket_number (establishment_id, queue_date, number),
  ADD UNIQUE KEY uq_active_client (establishment_id, active_client_key),
  ADD UNIQUE KEY uq_active_staff (active_staff_key),
  ADD KEY idx_queue (establishment_id, queue_date, status, number),
  ADD KEY idx_client_history (client_user_id, created_at),
  ADD KEY idx_establishment_history (establishment_id, created_at);
```

Como MySQL admite varios `NULL` en un índice único, los turnos terminados (cuyas claves generadas valen `NULL`) no bloquean solicitudes nuevas.

### `jobs` y `failed_jobs`

Tablas estándar del driver `database` de cola de Laravel (se crean con sus migraciones estándar).

| Tabla | Columnas | Índices |
|---|---|---|
| `jobs` | id BIGINT UNSIGNED PK, queue VARCHAR(255), payload LONGTEXT, attempts TINYINT UNSIGNED, reserved_at INT UNSIGNED NULL, available_at INT UNSIGNED, created_at INT UNSIGNED | INDEX `queue` |
| `failed_jobs` | id BIGINT UNSIGNED PK, uuid VARCHAR(255), connection TEXT, queue TEXT, payload LONGTEXT, exception LONGTEXT, failed_at TIMESTAMP | UNIQUE `uuid` |

## 4. Esquema `filacero_notificaciones`

### `notifications`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | PK |
| ticket_id | BIGINT UNSIGNED | No | Ref. lógica a Turnos |
| user_id | BIGINT UNSIGNED | No | Ref. lógica a Usuarios (cliente) |
| type | VARCHAR(30) | No | `ticket_created`, `ticket_near`, `ticket_called` |
| recipient_email | VARCHAR(190) | No | Copia |
| recipient_name | VARCHAR(120) | No | Copia |
| subject | VARCHAR(190) | No | |
| payload | JSON | No | Datos de la plantilla (establecimiento, código, posición) |
| status | VARCHAR(10) | No | `pending`, `sent`, `failed`, `expired` (CHECK) |
| attempts | TINYINT UNSIGNED | No | Por defecto 0 |
| last_attempt_at | DATETIME | Sí | |
| provider_message_id | VARCHAR(100) | Sí | Id del mensaje en Resend |
| error_code | VARCHAR(50) | Sí | |
| error_message | VARCHAR(500) | Sí | |
| expires_at | DATETIME | No | Vigencia del aviso |
| sent_at | DATETIME | Sí | |
| created_at, updated_at | TIMESTAMP | Sí | |

Índices: UNIQUE (`ticket_id`, `type`); INDEX (`user_id`, `created_at`); INDEX (`status`, `created_at`).

`jobs` y `failed_jobs`: misma estructura estándar que en Turnos.

## 5. Relaciones

| Relación | Tipo | Dentro de un esquema |
|---|---|---|
| users → refresh_tokens | 1:N | Sí (FK) |
| users → users (empleados creados) | 1:N | Sí (FK) |
| establishments → services | 1:N | Sí (FK) |
| establishments → establishment_staff | 1:N | Sí (FK) |
| establishments → ticket_counters | 1:N | Sí (FK) |
| establishments → tickets | 1:N | Sí (FK) |
| services → tickets | 1:N | Sí (FK) |
| users (administrador) → establishments | 1:N | No: ref. lógica `owner_user_id` |
| users (empleado) → establishment_staff | 1:N | No: ref. lógica `user_id` |
| users (cliente) → tickets | 1:N | No: ref. lógica `client_user_id` |
| tickets → notifications | 1:N | No: ref. lógica `ticket_id` |

## 6. Qué se copia y qué se consulta

| Dato | Dónde se guarda | Origen | ¿Consulta a otro servicio? |
|---|---|---|---|
| `owner_user_id` | Turnos, `establishments` | `sub` del JWT del administrador | No |
| `user_id` y `employee_name` del empleado | Turnos, `establishment_staff` | `GET /internal/users/{id}` | Sí, solo al asignar |
| `client_user_id`, `client_name`, `client_email` | Turnos, `tickets` | Claims del JWT del cliente | No |
| `attended_by_user_id`, `attended_by_name` | Turnos, `tickets` | Claims del JWT del empleado | No |
| Estado activo del empleado | No se guarda en Turnos | Efecto vía expiración del JWT y bloqueo del refresh | No |
| `ticket_id`, `user_id`, destinatario | Notificaciones | Cuerpo de `POST /internal/notifications` | No |

El correo no cambia en el MVP, por lo que su copia no se desactualiza; los nombres copiados pueden quedar obsoletos en el historial y es aceptable.

## 7. Transacciones, bloqueos y concurrencia

Reglas generales: la conexión de Turnos usa `READ COMMITTED`; toda transición de estado es una actualización condicional (`UPDATE ... WHERE id = ? AND status = <esperado>`; 0 filas afectadas significa `409`); transacciones cortas; reintento de hasta 3 veces ante *deadlock* o *lock wait timeout*; `innodb_lock_wait_timeout` de 5 s.

1. **Numeración:** en una transacción, `INSERT INTO ticket_counters (establishment_id, queue_date, last_number) VALUES (?, ?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)` y `SELECT LAST_INSERT_ID()`; la fila queda bloqueada hasta el *commit*, por lo que dos solicitudes simultáneas se serializan. Después se inserta el turno. Un *rollback* también revierte el incremento (sin huecos por conflictos). `uq_ticket_number` es la red de seguridad.
2. **Turno activo único:** `uq_active_client`. Flujo de `POST /tickets`: vencer los turnos activos anteriores del cliente; comprobación rápida sin bloqueo para responder amigablemente; transacción de numeración; si el `INSERT` falla con error 1062 sobre `uq_active_client`, *rollback* y `409 ACTIVE_TICKET_EXISTS`. La restricción es la autoridad.
3. **Llamado simultáneo:** `SELECT id FROM tickets WHERE establishment_id = ? AND queue_date = ? AND status = 'waiting' ORDER BY number LIMIT 1 FOR UPDATE SKIP LOCKED`; luego `UPDATE ... SET status = 'called' ... WHERE id = ? AND status = 'waiting'`. `uq_active_staff` impide que un empleado tenga dos turnos activos (por ejemplo, un doble clic simultáneo): `409 STAFF_ALREADY_ATTENDING`. Sin filas: `409 QUEUE_EMPTY`.
4. **Cancelar contra llamar:** ambas operaciones son condicionales sobre `status = 'waiting'`; solo una gana y la otra recibe `409`.
5. **Vencimiento diario:** tarea programada por establecimiento; pasa a `expired` los turnos activos con `queue_date` anterior a la fecha local; esto libera las claves únicas.
6. **Mantenimiento:** poda programada de `ticket_counters` (más de 90 días) y de `failed_jobs` (más de 30 días).

## 8. Estadísticas: definiciones

| Métrica | Cálculo |
|---|---|
| Turnos por estado | Conteo por `status` en el rango de `queue_date` |
| Tiempo promedio de espera | Promedio de `called_at − created_at` en turnos con `called_at` |
| Tiempo promedio de atención | Promedio de `finished_at − started_at` en turnos `completed` |
| Por día y por servicio | Conteo de turnos `completed` agrupados por `queue_date` y `service_id` |

## 9. Diagrama entidad-relación

Las líneas punteadas son referencias lógicas entre servicios (sin clave foránea). `TURNOS_JOBS`, `TURNOS_FAILED_JOBS`, `NOTIF_JOBS` y `NOTIF_FAILED_JOBS` representan las tablas `jobs` y `failed_jobs` de cada esquema.

```mermaid
erDiagram
  USERS ||--o{ REFRESH_TOKENS : tiene
  USERS ||--o{ USERS : crea_empleados
  ESTABLISHMENTS ||--o{ SERVICES : ofrece
  ESTABLISHMENTS ||--o{ ESTABLISHMENT_STAFF : emplea
  ESTABLISHMENTS ||--o{ TICKETS : recibe
  ESTABLISHMENTS ||--o{ TICKET_COUNTERS : numera
  SERVICES ||--o{ TICKETS : clasifica
  USERS ||..o{ ESTABLISHMENTS : owner_user_id
  USERS ||..o{ ESTABLISHMENT_STAFF : user_id
  USERS ||..o{ TICKETS : client_user_id
  TICKETS ||..o{ NOTIFICATIONS : ticket_id
  USERS {
    bigint id PK
    string name
    string email UK
    string password
    string role
    string phone
    boolean is_active
    bigint created_by_user_id FK
    datetime last_login_at
  }
  REFRESH_TOKENS {
    bigint id PK
    bigint user_id FK
    string family_id
    string client_type
    string token_hash UK
    string user_agent
    datetime expires_at
    datetime rotated_at
    datetime revoked_at
    bigint replaced_by_id
  }
  ESTABLISHMENTS {
    bigint id PK
    bigint owner_user_id
    string name
    string description
    string address
    string phone
    string timezone
    boolean accepting_tickets
    boolean is_active
  }
  ESTABLISHMENT_STAFF {
    bigint id PK
    bigint establishment_id FK
    bigint user_id
    string employee_name
    bigint assigned_by_user_id
    datetime created_at
  }
  SERVICES {
    bigint id PK
    bigint establishment_id FK
    string name
    string description
    int avg_duration_min
    boolean is_active
  }
  TICKET_COUNTERS {
    bigint establishment_id PK
    date queue_date PK
    int last_number
  }
  TICKETS {
    bigint id PK
    bigint establishment_id FK
    bigint service_id FK
    bigint client_user_id
    string client_name
    string client_email
    date queue_date
    int number
    string status
    string cancel_reason
    bigint attended_by_user_id
    string attended_by_name
    bigint active_client_key
    bigint active_staff_key
    datetime created_at
    datetime called_at
    datetime started_at
    datetime finished_at
    datetime cancelled_at
  }
  TURNOS_JOBS {
    bigint id PK
    string queue
    text payload
    int attempts
    int reserved_at
    int available_at
    int created_at
  }
  TURNOS_FAILED_JOBS {
    bigint id PK
    string uuid UK
    text connection
    text queue
    text payload
    text exception
    datetime failed_at
  }
  NOTIFICATIONS {
    bigint id PK
    bigint ticket_id
    bigint user_id
    string type
    string recipient_email
    string recipient_name
    string subject
    json payload
    string status
    int attempts
    datetime last_attempt_at
    string provider_message_id
    string error_code
    string error_message
    datetime expires_at
    datetime sent_at
  }
  NOTIF_JOBS {
    bigint id PK
    string queue
    text payload
    int attempts
    int reserved_at
    int available_at
    int created_at
  }
  NOTIF_FAILED_JOBS {
    bigint id PK
    string uuid UK
    text connection
    text queue
    text payload
    text exception
    datetime failed_at
  }
```
