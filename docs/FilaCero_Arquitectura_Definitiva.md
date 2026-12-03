# FilaCero – Arquitectura definitiva (cierre de la Fase 1)

**Proyecto:** FilaCero – Sistema Inteligente de Turnos · **Versión:** 3.1 · **Fecha:** 2026-12-01

> **Estado:** la arquitectura está **diseñada y pendiente de validación mediante implementación y pruebas reales**. Nada de lo descrito está implementado ni probado; las cifras de recursos son estimaciones.

## Conjunto de documentos

Este documento es la fuente de la arquitectura. Cada tema tiene un único documento de referencia, para que no existan contradicciones:

| Documento | Contenido |
|---|---|
| `FilaCero_Arquitectura_Definitiva.md` (este) | Arquitectura, despliegue, diagramas, plan y revisión final |
| `Requerimientos_FilaCero.md` | Requerimientos funcionales y no funcionales, reglas de negocio, trazabilidad |
| `API_Contracts_FilaCero.md` | Endpoints, errores, cabeceras y ejemplos |
| `Modelo_Datos_FilaCero.md` | Tablas, restricciones, concurrencia y diagrama ER |
| `Decisiones_Tecnicas_FilaCero.md` | Decisiones D-01 a D-28 y ajustes de la revisión |

## 1. Descripción y alcance

FilaCero administra filas de espera de pequeños establecimientos. El cliente toma turno desde una app móvil, ve su posición y recibe un correo cuando se acerca su turno; el administrador y los empleados operan la fila desde una página web. El alcance MVP (20 requerimientos RF-01 a RF-20), lo que queda fuera y las reglas de negocio están en `Requerimientos_FilaCero.md`.

## 2. Objetivos

**General:** diseñar, desarrollar y desplegar un sistema multiplataforma de gestión de turnos que reduzca las esperas físicas en pequeños negocios.

**Específicos:** (1) tres microservicios Laravel detrás de un Nginx único; (2) web administrativa en React + Vite; (3) app móvil en React Native + Expo; (4) correos con Resend; (5) estadísticas básicas; (6) despliegue en Ubuntu + Nginx de bajo costo; (7) control de versiones con tres repositorios.

**Criterios de aceptación del MVP (a comprobar en la implementación):** flujo completo registro, turno, llamado, finalización y correos; dos clientes simultáneos reciben números distintos y consecutivos; un empleado no opera establecimientos que no le fueron asignados; la app funciona contra el backend publicado con HTTPS.

## 3. Requerimientos y 4. Requerimientos no funcionales

Se documentan en `Requerimientos_FilaCero.md` (RF-01 a RF-25, reglas RN-01 a RN-16, RNF-01 a RNF-16, limitaciones y viabilidad). Metas clave: p95 menor a 500 ms con 50 usuarios concurrentes (meta académica), operación en 2 GB de RAM, y que una falla de Notificaciones o de Resend no impida crear ni administrar turnos.

## 5. Arquitectura general

### 5.1 Componentes

| Componente | Tecnología | Función |
|---|---|---|
| Web administrativa | React + Vite | Operación de la fila, administración y estadísticas |
| App móvil | React Native + Expo | Solicitud y seguimiento de turnos |
| Nginx | Nginx en Ubuntu | Único punto de entrada: HTTPS, rutas, límites, archivos estáticos, listener interno |
| Usuarios | Laravel (PHP-FPM) | Registro, autenticación, roles y perfiles |
| Turnos | Laravel (PHP-FPM) | Establecimientos, servicios, turnos y estadísticas |
| Notificaciones | Laravel (PHP-FPM) | Avisos por correo |
| MySQL 8 | Tres esquemas | Datos y colas |
| Workers | `queue:work` bajo Supervisor | Envío de avisos |
| Resend | API externa | Envío de correo |

La versión de Laravel y PHP será la estable vigente compatible con PHP 8.2 o superior, confirmada al crear los proyectos.

### 5.2 API Gateway: Nginx con FastCGI

PHP-FPM no es un servidor HTTP: habla FastCGI. Por eso **no existen puertos 8001, 8002 y 8003**. Un solo Nginx entrega cada ruta, con `fastcgi_pass`, al pool de PHP-FPM de la aplicación correspondiente por un socket Unix, siempre al `public/index.php` de esa aplicación.

| Ruta pública | Destino |
|---|---|
| `/api/v1/auth/*`, `/api/v1/users*` | Usuarios (`/run/php/filacero-usuarios.sock`) |
| `/api/v1/establishments*`, `/api/v1/services*`, `/api/v1/tickets*` | Turnos (`/run/php/filacero-turnos.sock`) |
| `/api/v1/notifications*` | Notificaciones (`/run/php/filacero-notificaciones.sock`) |
| `/internal/*` | `404` en el listener público |
| `/` | Web estática con *fallback* a `index.html` |
| Cualquier otra ruta bajo `/api/` | `404` en JSON |

Las alternativas (una cuarta aplicación Laravel o Kong/Traefik) se descartaron por añadir componentes innecesarios (D-01).

### 5.3 Autenticación: web y móvil

| Aspecto | Web | Móvil |
|---|---|---|
| Quién | Administrador y empleado | Cliente |
| Endpoints | `/auth/web/*` | `/auth/*` |
| Access token (JWT RS256, 60 min) | En memoria de React | En `expo-secure-store` |
| Refresh token (14 días, rotativo) | Cookie `__Secure-fc_refresh`: HttpOnly, Secure, SameSite=Strict, `Path=/api/v1/auth/web` | Cuerpo JSON; en `expo-secure-store` |
| CSRF | Cookie `fc_csrf` + `X-CSRF-Token` + validación de `Origin` en refresh y logout | No aplica |
| Misma API | Sí; mismo JWT y mismos roles | Sí |

Reglas comunes:

- Usuarios firma el JWT con la clave privada (encabezado `kid`); Turnos y Notificaciones lo validan localmente con la clave pública.
- Los refresh tokens se guardan como hash SHA-256, rotan en cada uso y forman familias; reutilizar un token ya rotado fuera de una ventana de 10 s revoca la familia.
- Un token solo se acepta en la familia con que se emitió, para que un script en la web no obtenga un refresh token en un cuerpo de respuesta.
- La web y la API comparten origen (mismo dominio), por lo que no se necesita CORS en producción; en desarrollo, el proxy de Vite lo conserva.
- Desactivar a un usuario revoca sus refresh tokens al instante; su access token vigente expira en un máximo de 60 min.

**La familia de login no sustituye la autorización.** Separar `/auth/web/*` y `/auth/*` solo ordena el acceso por plataforma (administrador y empleado en la web, cliente en el móvil). Un JWT es válido en cualquier endpoint sin importar con qué familia se obtuvo, así que cada endpoint protegido valida en el backend (1) el rol del claim `role` y (2) la pertenencia consultada en la base del servicio con el `sub` del token (dueño del establecimiento, empleado asignado, propietario del turno). Un cliente que presente su JWT ante un endpoint de administración recibe `403`; un recurso fuera de su alcance, `404`. La matriz completa y las pruebas negativas obligatorias están en `API_Contracts_FilaCero.md`, sección 11.

**Restablecimiento de contraseña de un empleado (D-28):** el administrador llama a `PUT /users/{id}/password` sobre un empleado que él creó. Usuarios valida la política de contraseñas (D-29), guarda el hash, revoca todos los refresh tokens del empleado (web y móvil) y registra la auditoría; los access tokens ya emitidos expiran en 60 min como máximo.

**Flujo web:** (1) al cargar la página, `POST /auth/web/refresh` con la cookie y `X-CSRF-Token`; (2) con `200`, el access token queda en memoria; con `401`, se muestra el login; (3) un temporizador renueva 2 min antes de la expiración y un `401 TOKEN_EXPIRED` dispara una sola renovación compartida entre pestañas (Web Locks) y un único reintento; (4) si el refresh falla, se limpia todo y se va al login; (5) el cierre de sesión llama a `POST /auth/web/logout` y borra las cookies.

**Flujo móvil:** (1) al iniciar se leen los tokens de SecureStore; (2) `POST /auth/refresh` con el refresh token; se guarda primero el refresh nuevo y luego el access token; un `401` borra SecureStore y lleva al login; (3) el interceptor hace una sola renovación compartida y un único reintento; (4) al volver del segundo plano renueva si faltan menos de 2 min; (5) el cierre de sesión llama a `POST /auth/logout` y borra SecureStore.

### 5.4 Comunicación entre servicios

- **Cliente a backend:** REST/JSON síncrono por el Nginx público.
- **Turnos a Notificaciones (asíncrono):** después del *commit*, Turnos encola un job en su propia cola (`jobs` y `failed_jobs` en `filacero_turnos`). Su worker llama `POST /internal/notifications` por el listener interno. Notificaciones guarda el aviso y su job de envío en una sola transacción y responde `202` (D-04, D-23).
- **Turnos a Usuarios (síncrono, único caso):** `GET /internal/users/{id}` solo al asignar un empleado. Si Usuarios no responde, solo falla esa asignación.
- **Canal interno:** un segundo bloque `server` del **mismo** Nginx, escuchando solo en `127.0.0.1:8080`, que entrega `/internal/*` por FastCGI. Exige `X-Internal-Key` (clave distinta por pareja de servicios). El listener público responde `404` en `/internal/*` y rechaza con `403` cualquier cabecera `X-Internal-Key` entrante (D-21).
- **Reentrada de pools:** cada servicio llama a otro por Nginx, que lo entrega a un pool distinto; ninguna llamada vuelve al mismo pool, por lo que no hay bloqueo circular.
- **Sin acoplamiento de datos:** cada servicio guarda copias mínimas (nombre y correo del cliente, nombre del empleado); Notificaciones no consulta a Usuarios ni a Turnos.
- Sin broker de mensajes ni Redis.

### 5.5 Gestión de errores

Formato único en los tres servicios y en Nginx (`{ error: { code, message, details }, request_id }`); catálogo de códigos en `API_Contracts_FilaCero.md`.

- **Laravel:** el manejador de excepciones de cada aplicación debe devolver siempre JSON, con el `request_id` tomado de `X-Filacero-Request-Id`.
- **Nginx:** páginas de error JSON para `429` (límite de peticiones) y `502`, `503`, `504` (PHP-FPM caído o sin respuesta, que se devuelven como `503 SERVICE_UNAVAILABLE`).
- **Notificaciones:** no participa en la petición del usuario; los reintentos, la vigencia y los fallos se describen en `Modelo_Datos_FilaCero.md` y en 6.4.
- **Usuarios no disponible al asignar un empleado:** `503 USERS_UNAVAILABLE`; nada se guarda.

### 5.6 Bases de datos

Un servidor MySQL 8 con tres esquemas independientes y tres usuarios con permisos mínimos; sin claves foráneas entre esquemas. Detalle en `Modelo_Datos_FilaCero.md`.

| Esquema | Dueño | Tablas |
|---|---|---|
| `filacero_usuarios` | Usuarios | users, refresh_tokens |
| `filacero_turnos` | Turnos | establishments, establishment_staff, services, ticket_counters, tickets, jobs, failed_jobs |
| `filacero_notificaciones` | Notificaciones | notifications, jobs, failed_jobs |

## 6. Microservicios

| Servicio | Responsabilidad | Depende de | Expone |
|---|---|---|---|
| Usuarios | Registro, autenticación (web y móvil), perfiles, roles, tokens, restablecimiento de contraseña de empleados, consulta interna de usuarios | Nada | `/auth`, `/auth/web`, `/users`, `GET /internal/users/{id}` |
| Turnos | Establecimientos, servicios, personal, ciclo de vida de turnos, posición, historial, estadísticas | Usuarios (solo al asignar empleados) y Notificaciones (asíncrono por cola) | `/establishments`, `/services`, `/tickets` |
| Notificaciones | Registro y envío de avisos por correo con Resend | Resend | `/notifications/me`, `POST /internal/notifications` |

**Independencia:** cada servicio tiene su propio esquema, sus migraciones y sus variables de entorno. Usuarios y Notificaciones no dependen de ningún otro servicio. Turnos solo necesita a Usuarios en la asignación de empleados; crear y operar turnos no depende de ninguno.

### 6.4 Colas, workers y reintentos

| Parámetro | Worker de Turnos | Worker de Notificaciones |
|---|---|---|
| Cola | `avisos` | `correos` |
| Comando | `queue:work --queue=avisos --sleep=3 --max-time=3600 --memory=96` | `queue:work --queue=correos --sleep=3 --max-time=3600 --memory=96` |
| Intentos | 10 | 5 |
| Espera entre reintentos | 10 s, 30 s, 2 min, 10 min, 30 min | 30 s, 2 min, 10 min, 30 min |
| Timeout del job | 10 s | 20 s |
| `retry_after` | 60 s | 90 s (mayor que el timeout) |
| Fallos definitivos | `failed_jobs` | `failed_jobs` y `notifications.status = failed` |

- **Persistencia:** los jobs viven en MySQL; sobreviven a reinicios y un job reservado por un worker caído vuelve a la cola al vencer `retry_after`.
- **Reintentos:** errores de red, `429` y `5xx` se reintentan con espera creciente; un `4xx` de validación (correo inválido) falla sin reintentos.
- **Vigencia:** `ticket_near` y `ticket_called` vencen a los 15 min; `ticket_created`, a las 2 h; un aviso vencido pasa a `expired` sin enviarse.
- **Idempotencia:** índice único `(ticket_id, type)` y comprobación de `status = sent` antes de enviar; clave de idempotencia de Resend si la documentación vigente la soporta.
- **Garantía de diseño:** la petición del usuario nunca espera a Notificaciones ni a Resend; una falla ahí no impide crear ni administrar turnos. **Debe comprobarse con pruebas.**

| Falla | Efecto en turnos | Comportamiento |
|---|---|---|
| Resend caído, `429` o `5xx` | Ninguno | Reintentos; el aviso termina `sent` o `failed` |
| Resend rechaza el correo | Ninguno | Sin reintentos; `failed` |
| Servicio Notificaciones caído | Ninguno | Los jobs de Turnos reintentan; los urgentes pueden vencer |
| Worker detenido | Ninguno | Avisos retrasados hasta que Supervisor lo reinicie |
| Caída entre el *commit* y el despacho | Ninguno | Puede perderse un aviso (ventana mínima aceptada) |

## 7. Modelo de datos

12 tablas en tres esquemas, con restricciones de concurrencia (numeración, turno activo único por cliente y por empleado, llamado simultáneo). Detalle completo, DDL de especificación y diagrama ER en `Modelo_Datos_FilaCero.md`.

## 8. Diseño de endpoints

42 endpoints públicos y 5 internos, documentados con solicitud, respuesta y códigos en `API_Contracts_FilaCero.md`. Las rutas se asignan a servicios como en 5.2.

## 9. Arquitectura web y móvil

**Web (FilaCero-Web):** React + Vite con TypeScript, React Router, TanStack Query, Axios con interceptor de renovación, React Hook Form + Zod, Tailwind CSS y Recharts. Módulos: autenticación, panel, establecimientos, servicios, personal (crear, activar o desactivar y restablecer la contraseña de empleados), fila del día (polling cada 5 s), historial y estadísticas. Solo administrador y empleado (la web usa `/auth/web/*`).

**Móvil (FilaCero-Mobile):** React Native + Expo (Expo Router), TanStack Query, Axios y `expo-secure-store`. Pantallas: registro e inicio de sesión, establecimientos, detalle y servicios, solicitar turno, seguimiento (polling cada 10 a 15 s en primer plano), cancelación, avisos, historial y perfil. Si hay un turno activo (`GET /tickets/me/active`), abre directamente el seguimiento.

**Mismos servicios:** ambas consumen el mismo gateway y el mismo prefijo `/api/v1`, con el mismo JWT y los mismos roles; difieren solo en la familia de autenticación (5.3). El contrato OpenAPI es único y de él se generan los tipos de ambos clientes. La matriz de uso está en `API_Contracts_FilaCero.md`, sección 10.

## 10. Organización de GitHub

- **FilaCero-Backend:** `services/usuarios`, `services/turnos`, `services/notificaciones` (tres aplicaciones Laravel independientes), `gateway/nginx/`, `deploy/` (scripts, Supervisor, cron, respaldos), `docs/` (arquitectura, OpenAPI), `.github/` y README.
- **FilaCero-Web:** `src/` por funcionalidades, `public/`, `.env.example`, `.github/`, README.
- **FilaCero-Mobile:** `app/` y `src/`, `assets/`, `app.json`, `.env.example`, `.github/`, README.
- **Ramas (D-17):** `main` (estable y protegida), `develop` (integración), `feature/<n.º>-descripcion`, `fix/...` y `hotfix/...`; PR con CI en verde y *squash merge*; versiones semánticas al cerrar hitos.
- **Commits:** Conventional Commits en español, `tipo(alcance): descripción`, con tipos `feat`, `fix`, `docs`, `style`, `refactor`, `test`, `chore`, `ci`.
- **Flujo:** issue, rama desde `develop`, commits pequeños, PR con plantilla, CI (lint y pruebas), revisión, merge, y despliegue manual desde `main` con el script de `deploy/`.
- **Contrato:** los cambios de API se registran primero en `docs/openapi.yaml`; los cambios incompatibles exigen issues enlazados en Web y Mobile.

## 11. Plan de despliegue

### 11.1 Alojamiento y dominio

VPS económico con Ubuntu y 2 GB de RAM más swap, sujeto a disponibilidad (D-10). Dominio propio verificado en Resend (D-16); un subdominio gratuito con Let's Encrypt sirve para HTTPS, pero no para verificar el dominio de Resend. Costo estimado: 4 a 6 USD al mes más 10 a 15 USD al año del dominio.

### 11.2 Organización en el servidor

```text
/var/www/filacero/
├── usuarios/ · turnos/ · notificaciones/   # aplicaciones Laravel (index.php en public/)
└── web/dist/                              # build estático de React
/etc/nginx/sites-available/filacero        # listener público y listener interno
/etc/nginx/snippets/                       # parámetros FastCGI por servicio
/etc/php/8.x/fpm/pool.d/                   # un pool por servicio
/etc/supervisor/conf.d/filacero-workers.conf
```

### 11.3 Configuración propuesta de Nginx

Configuración **sin probar**; debe validarse con `nginx -t` y las pruebas de humo de 11.7.

```nginx
# /etc/nginx/conf.d/filacero-http.conf (contexto http)
limit_req_zone $binary_remote_addr zone=filacero_auth:10m rate=10r/m;
limit_req_zone $binary_remote_addr zone=filacero_api:10m  rate=20r/s;
limit_req_status 429;

# /etc/nginx/snippets/filacero-fastcgi-common.conf
fastcgi_param QUERY_STRING       $query_string;
fastcgi_param REQUEST_METHOD     $request_method;
fastcgi_param CONTENT_TYPE       $content_type;
fastcgi_param CONTENT_LENGTH     $content_length;
fastcgi_param SCRIPT_NAME        /index.php;
fastcgi_param DOCUMENT_URI       /index.php;
fastcgi_param REQUEST_URI        $request_uri;
fastcgi_param SERVER_PROTOCOL    $server_protocol;
fastcgi_param REQUEST_SCHEME     $scheme;
fastcgi_param HTTPS              $https if_not_empty;
fastcgi_param GATEWAY_INTERFACE  CGI/1.1;
fastcgi_param REMOTE_ADDR        $remote_addr;
fastcgi_param REMOTE_PORT        $remote_port;
fastcgi_param SERVER_ADDR        $server_addr;
fastcgi_param SERVER_PORT        $server_port;
fastcgi_param SERVER_NAME        $server_name;
fastcgi_param REDIRECT_STATUS    200;
fastcgi_param HTTP_PROXY         '';
fastcgi_param HTTP_X_FILACERO_REQUEST_ID $request_id;
fastcgi_connect_timeout 2s;
fastcgi_send_timeout    30s;
fastcgi_read_timeout    30s;

# /etc/nginx/snippets/filacero-usuarios.conf (repetir para turnos y notificaciones)
include snippets/filacero-fastcgi-common.conf;
fastcgi_param SCRIPT_FILENAME /var/www/filacero/usuarios/public/index.php;
fastcgi_param DOCUMENT_ROOT   /var/www/filacero/usuarios/public;
fastcgi_pass  unix:/run/php/filacero-usuarios.sock;

# /etc/nginx/sites-available/filacero: listener público
server {
    listen 80;
    server_name filacero.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;            # con Nginx 1.25.1 o superior: listen 443 ssl; http2 on;
    server_name filacero.example.com;
    ssl_certificate     /etc/letsencrypt/live/filacero.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/filacero.example.com/privkey.pem;

    client_max_body_size 1m;
    add_header X-Request-Id $request_id always;
    add_header Strict-Transport-Security 'max-age=31536000' always;
    add_header X-Content-Type-Options nosniff always;
    limit_req zone=filacero_api burst=40 nodelay;

    # La clave interna nunca se acepta desde Internet
    if ($http_x_internal_key != '') { return 403; }

    error_page 429 = @err_429;
    error_page 413 = @err_413;
    error_page 502 503 504 = @err_upstream;

    location @err_429 {
        default_type application/json;
        return 429 '{"error":{"code":"TOO_MANY_REQUESTS","message":"Demasiadas peticiones. Intenta de nuevo en un momento.","details":null},"request_id":"$request_id"}';
    }
    location @err_413 {
        default_type application/json;
        return 413 '{"error":{"code":"PAYLOAD_TOO_LARGE","message":"La solicitud es demasiado grande.","details":null},"request_id":"$request_id"}';
    }
    location @err_upstream {
        default_type application/json;
        return 503 '{"error":{"code":"SERVICE_UNAVAILABLE","message":"Servicio no disponible. Intenta de nuevo en un momento.","details":null},"request_id":"$request_id"}';
    }

    location ^~ /internal/ { return 404; }
    location = /health { access_log off; default_type text/plain; return 200 'ok'; }

    # Usuarios
    location /api/v1/auth/ { include snippets/filacero-usuarios.conf; }
    location ~ ^/api/v1/auth/(web/)?(login|register|refresh)$ {
        limit_req zone=filacero_auth burst=5 nodelay;
        include snippets/filacero-usuarios.conf;
    }
    location /api/v1/users { include snippets/filacero-usuarios.conf; }

    # Turnos
    location ~ ^/api/v1/(establishments|services|tickets)(/|$) {
        include snippets/filacero-turnos.conf;
    }

    # Notificaciones
    location /api/v1/notifications { include snippets/filacero-notificaciones.conf; }

    # Otras rutas de la API
    location /api/ {
        default_type application/json;
        return 404 '{"error":{"code":"NOT_FOUND","message":"Ruta no encontrada.","details":null},"request_id":"$request_id"}';
    }

    # Web estática (SPA)
    location / {
        root /var/www/filacero/web/dist;
        try_files $uri /index.html;
    }
}

# Listener interno: mismo Nginx, solo loopback
server {
    listen 127.0.0.1:8080;
    server_name _;
    allow 127.0.0.1;
    deny all;

    location ^~ /internal/users/        { include snippets/filacero-usuarios.conf; }
    location ^~ /internal/notifications { include snippets/filacero-notificaciones.conf; }
    location = /internal/health/usuarios        { include snippets/filacero-usuarios.conf; }
    location = /internal/health/turnos          { include snippets/filacero-turnos.conf; }
    location = /internal/health/notificaciones  { include snippets/filacero-notificaciones.conf; }
    location / { return 404; }
}
```

Puntos revisados (cabeceras FastCGI, rutas y errores):

- **Cabeceras del cliente:** Nginx pasa todas las cabeceras a PHP como `HTTP_*` (incluidas `Authorization`, `Cookie`, `Origin` y `X-CSRF-Token`). Por eso el identificador de petición usa un nombre propio (`HTTP_X_FILACERO_REQUEST_ID`) que el cliente no controla, y `X-Internal-Key` se rechaza a nivel de `server`.
- **FastCGI sin duplicados:** no se incluye `fastcgi_params` de la distribución; el fragmento común define cada parámetro una sola vez (incluido `SCRIPT_NAME` fijo en `/index.php`) y `HTTP_PROXY` vacío evita el ataque httpoxy. `REMOTE_ADDR` y `HTTPS` llegan correctos porque Nginx es el primer salto; no se usan cabeceras `X-Forwarded-*`.
- **Prioridad de rutas:** para `/api/v1/auth/login` gana la expresión regular sobre el prefijo `/api/v1/auth/`; el resto de `/auth/*` (por ejemplo `/auth/me`) usa el prefijo sin el límite estricto. Las rutas de Turnos usan una expresión regular; Usuarios y Notificaciones, prefijos. Ninguna ruta pública llega a `/internal/*`.
- **Límites:** el límite del servidor (`filacero_api`) no se aplica en las ubicaciones que definen el suyo (`filacero_auth`).
- **Errores:** los errores generados por Nginx devuelven el mismo formato JSON que la API; PHP-FPM caído produce `503 SERVICE_UNAVAILABLE`.

```ini
; /etc/php/8.x/fpm/pool.d/filacero-usuarios.conf (repetir para turnos y notificaciones)
[filacero-usuarios]
user = filacero-usuarios
group = filacero-usuarios
listen = /run/php/filacero-usuarios.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 3
pm.process_idle_timeout = 10s
pm.max_requests = 500
request_terminate_timeout = 30s
php_admin_value[memory_limit] = 128M
```

```ini
; /etc/supervisor/conf.d/filacero-workers.conf (uno por servicio con cola; cambian cola y usuario)
[program:filacero-turnos-worker]
command=php /var/www/filacero/turnos/artisan queue:work --queue=avisos --sleep=3 --max-time=3600 --memory=96
user=filacero-turnos
autostart=true
autorestart=true
stopwaitsecs=30
```

Cron por servicio (usuario del servicio): `* * * * * php /var/www/filacero/turnos/artisan schedule:run` (Turnos: vencer turnos, podar contadores; Notificaciones: podar fallos antiguos).

### 11.4 Variables de entorno

| Componente | Variables principales |
|---|---|
| Usuarios | APP_ENV=production, APP_DEBUG=false, APP_KEY, DB_*, JWT_PRIVATE_KEY_PATH, JWT_PUBLIC_KEY_PATH, JWT_KID, JWT_TTL_MINUTES=60, REFRESH_TTL_DAYS=14, REFRESH_REUSE_GRACE_SECONDS=10, WEB_ORIGIN=https://dominio, COOKIE_SECURE=true, INTERNAL_KEY_TURNOS_USUARIOS, CACHE_STORE=file, SESSION_DRIVER=array |
| Turnos | APP_*, DB_*, JWT_PUBLIC_KEY_PATH, INTERNAL_BASE_URL=http://127.0.0.1:8080, INTERNAL_KEY_TURNOS_USUARIOS, INTERNAL_KEY_TURNOS_NOTIFICACIONES, QUEUE_CONNECTION=database, DB_QUEUE_RETRY_AFTER=60, NEAR_TURN_POSITION=3, DEFAULT_TIMEZONE, CACHE_STORE=file |
| Notificaciones | APP_*, DB_*, JWT_PUBLIC_KEY_PATH, INTERNAL_KEY_TURNOS_NOTIFICACIONES, QUEUE_CONNECTION=database, DB_QUEUE_RETRY_AFTER=90, RESEND_API_KEY, MAIL_FROM_ADDRESS, MAIL_FROM_NAME, NOTIF_URGENT_TTL_MINUTES=15, NOTIF_INFO_TTL_MINUTES=120, CACHE_STORE=file |
| Web | VITE_API_URL (vacío en producción: mismo origen), VITE_DEV_PROXY_TARGET (solo desarrollo) |
| Móvil | EXPO_PUBLIC_API_URL |

Los `.env` reales nunca se suben a Git; cada repositorio incluye `.env.example` sin valores reales; permisos `640`; los valores `VITE_` y `EXPO_PUBLIC_` son públicos y no llevan secretos.

### 11.5 HTTPS

Certbot con Let's Encrypt, redirección de 80 a 443 y renovación automática. Las cookies Secure del refresh token y las apps móviles en producción exigen HTTPS; HTTP o IP solo en desarrollo.

### 11.6 Conexión de la app móvil

La URL base se define en `EXPO_PUBLIC_API_URL` (por ejemplo `https://tu-dominio/api/v1`). Desarrollo con Expo Go; distribución de pruebas con APK de EAS Build o compilación local. Publicar en tiendas queda fuera de alcance.

### 11.7 Pasos de despliegue

1. Crear el servidor, un usuario sin privilegios de root, llave SSH y `ufw` con solo los puertos 22, 80 y 443.
2. Instalar Nginx, PHP-FPM 8.2 o superior con extensiones de Laravel y OPcache, Composer, MySQL 8.0.16 o superior, Supervisor y Certbot.
3. Configurar MySQL con `bind-address=127.0.0.1`, los parámetros de 11.8 y los tres esquemas con sus usuarios.
4. Clonar `FilaCero-Backend`; en cada servicio crear `.env`, `composer install --no-dev --optimize-autoloader`, `key:generate`, `migrate --force` y cachear configuración y rutas.
5. Generar el par de llaves RSA (privada solo en Usuarios, pública en los otros dos, fuera del repositorio) y definir el `kid`.
6. Crear los tres pools de PHP-FPM.
7. Configurar Nginx según 11.3, validar con `nginx -t` y recargar.
8. Configurar Supervisor (dos workers) y cron.
9. Publicar la web en `/var/www/filacero/web/dist`.
10. Apuntar el DNS y obtener el certificado con Certbot.
11. Pruebas de humo: login web (cookies) y móvil; crear establecimiento; asignar empleado; restablecer su contraseña y comprobar que su refresh token anterior ya no renueva; tomar turno; llamar; recibir el correo; comprobar que `/internal/*` da `404` desde Internet, que una clave interna inválida da `401` y que una cabecera `X-Internal-Key` pública da `403`; detener los workers y confirmar que los turnos siguen funcionando.
12. Programar respaldos diarios con `mysqldump`.
13. Apuntar la app móvil al backend publicado.

### 11.8 Evaluación de viabilidad de infraestructura (D-10)

**Alcance:** estimación **documental**. No se midió ni se probó nada en ningún servidor; las cifras son hipótesis de orden de magnitud y deben sustituirse por mediciones en la fase de despliegue (F8). **Carga supuesta:** unos 100 clientes con polling cada 10 s y 20 empleados cada 5 s (unas 14 peticiones por segundo) y avisos por correo esporádicos.

**Memoria estimada**

| Componente | Reposo | Carga moderada | Pico | Notas |
|---|---|---|---|---|
| Sistema y Nginx | 150–250 MB | 150–250 MB | 150–250 MB | Ubuntu Server mínimo, sin entorno gráfico |
| MySQL 8 | 250–450 MB | 300–500 MB | 350–550 MB | Con `innodb_buffer_pool_size=128M` y `performance_schema=OFF` |
| Dos workers de cola | 120–200 MB | 120–200 MB | 150–250 MB | Procesos PHP persistentes de 60–100 MB |
| Procesos PHP-FPM | 0 | 6 × 40–60 MB | 9 × 40–70 MB | `ondemand`, máximo 3 por pool |
| Tareas puntuales | 0 | 0 | 100–300 MB | `mysqldump`, despliegue, Composer |
| **Total estimado** | **0,5–0,9 GB** | **0,8–1,3 GB** | **1,1–2,0 GB** | |

**CPU estimada:** 14 peticiones por segundo con 30 a 60 ms por petición equivalen a 0,4 a 0,85 vCPU.

**Conclusión:** ejecutar las tres aplicaciones, MySQL, Nginx, PHP-FPM, Supervisor y las colas en 2 GB es **plausible pero con poco margen**: el pico puede rozar los 2 GB, por lo que se necesita swap, límites de procesos y no compilar en el servidor. Con 1 vCPU la CPU quedaría cerca del límite. **No está verificado.**

**Requisitos mínimos propuestos**

| Recurso | Mínimo | Recomendado |
|---|---|---|
| RAM | 2 GB | 2 GB más 1 a 2 GB de swap |
| vCPU | 1 (solo demostración) | 2 |
| Disco | 20 GB SSD | 25 GB o más (sistema, MySQL, logs y 7 días de respaldos) |
| Sistema | Ubuntu Server LTS con MySQL 8.0.16 o superior y PHP 8.2 o superior disponibles | Igual |
| Red | IP pública, puertos 80 y 443, acceso al DNS del dominio | Igual |

**Riesgos de infraestructura**

| Riesgo | Efecto | Mitigación |
|---|---|---|
| Presión de memoria en picos | El sistema mata procesos (OOM) o usa swap en exceso | `max_children=3` por pool, `--memory=96` en workers, MySQL acotado y swap |
| Compilar la web o instalar dependencias en el servidor | Consumo de memoria de cientos de MB | Compilar la web en GitHub Actions o en local y subir `dist`; `composer install --no-dev` con cuidado en horarios de poco uso |
| CPU saturada con 1 vCPU | Latencia alta | 2 vCPU, `route:cache` y `config:cache`, OPcache y polling más espaciado si hace falta |
| Disco lleno por logs o respaldos | Caída de MySQL | `logrotate`, rotación de respaldos y alerta de espacio |
| Despliegue con el sistema en uso | Errores momentáneos | `queue:restart` y recarga de PHP-FPM fuera de horas pico |
| Un solo servidor | Sin redundancia | Respaldos diarios; aceptado para el alcance académico |

**Optimizaciones propuestas**

- PHP-FPM `ondemand`, `pm.max_children=3`, `pm.max_requests=500`, `memory_limit=128M`, OPcache de 64 MB con `validate_timestamps=0` (recargar PHP-FPM en cada despliegue).
- MySQL: `innodb_buffer_pool_size=128M`, `max_connections=50`, `performance_schema=OFF`.
- Laravel: `config:cache`, `route:cache`, `composer install --no-dev --optimize-autoloader`, `CACHE_STORE=file` y `SESSION_DRIVER=array`.
- Workers: `--memory=96`, `--max-time=3600` y reinicio por Supervisor; alternativa de menor consumo: `queue:work --stop-when-empty` por cron cada minuto, con hasta 60 s de retraso en los avisos [D-27].
- Polling: 5 s en la web y 10 a 15 s en el móvil, en pausa con la pestaña o la app en segundo plano.
- Swap de 1 a 2 GB y `vm.swappiness` bajo.

**Criterios de aceptación propuestos para F8:** memoria disponible de al menos 300 MB bajo la carga simulada; uso de swap estable y sin crecimiento sostenido; p95 de lecturas menor a 500 ms; CPU por debajo de 70 % sostenido; ningún proceso terminado por falta de memoria (revisar el registro del sistema) y workers estables durante 24 horas. **Plan B si no se cumplen:** reducir procesos de PHP-FPM, usar workers por cron, espaciar el polling o subir a un servidor de 4 GB.

### 11.9 Resend: requisitos, límites y alternativas (D-16)

Datos consultados en la documentación y la página de precios de Resend el 2026-12-01. «Confirmado» significa que aparece en la documentación de Resend; «dato de terceros» proviene de artículos que citan su página de precios y debe verificarse al contratar.

**Qué se necesita**

1. Una cuenta de Resend y una API key con permiso de envío.
2. **Un dominio propio** y acceso al panel DNS de su registrador. Sin dominio verificado, el remitente `onboarding@resend.dev` solo puede enviar al correo de la propia cuenta de Resend y cualquier otro destinatario produce un error `403` (confirmado).
3. Verificar el dominio en el panel de Resend: se añade el dominio, se copian los registros DNS que genera Resend en el registrador y se pulsa Verificar.
4. Enviar siempre desde una dirección de ese dominio (`MAIL_FROM_ADDRESS`). Si solo se verifica un subdominio, el remitente debe ser de ese subdominio y debe coincidir exactamente con el verificado (confirmado). Un dominio solo puede estar activo en un equipo de Resend a la vez (confirmado).

**Registros DNS**

| Tipo | Nombre (host) | Función | Notas |
|---|---|---|---|
| TXT | `send` (subdominio de envío por defecto) | SPF | Valor generado por Resend |
| MX | `send` | Rebotes y quejas (Return-Path) | Se pone en el subdominio, así no interfiere con el correo del dominio principal |
| TXT | `resend._domainkey` | DKIM (clave pública) | Valor generado por Resend |
| CNAME | Según el panel | Sustituto del SPF en TXT y MX | Resend indica que en dominios creados después de agosto de 2026 puede generar CNAME en lugar de TXT y MX; usar exactamente lo que muestre el panel |
| TXT | `_dmarc` | DMARC | Recomendado; Resend muestra los parámetros; empezar con una política permisiva y confirmar en el panel si es obligatorio |

Reglas prácticas: copiar los valores exactos del panel; en muchos proveedores de DNS el nombre se escribe sin el dominio (por ejemplo, `send`); la verificación suele tardar unos 15 minutos y puede llegar a 72 horas; Resend ofrece una herramienta pública (dns.email) para comprobar que los registros son visibles.

**Límites del plan gratuito**

| Dato | Valor | Estado |
|---|---|---|
| Correos por día | 100 | Confirmado |
| Correos por mes | 3.000, contando enviados y recibidos | Confirmado |
| Tarjeta requerida | No | Dato de terceros |
| Dominios | 1 | Dato de terceros |
| Al alcanzar el límite | El envío se detiene hasta que se renueva la cuota; no hay cobro automático | Dato de terceros |
| Plan de pago de entrada | Desde 20 USD al mes con 50.000 correos, sin límite diario | Dato de terceros |

**Impacto en FilaCero:** con tres correos por turno (creación, turno próximo y turno llamado), 100 correos diarios equivalen a unos **33 turnos al día en toda la cuenta de Resend**, aunque haya varios establecimientos. Es suficiente para una demostración académica; un negocio con más volumen necesitaría un plan de pago, otro proveedor o reducir los correos (por ejemplo, omitir el de creación para llegar a unos 50 turnos al día, lo que cambiaría RF-18 y requiere aprobación). Si se supera la cuota, el worker de Notificaciones trata el error como reintentable y los avisos urgentes vencen a los 15 minutos (6.4): los turnos no se ven afectados. El código de error exacto de cuota debe confirmarse en la implementación.

**Alternativas de bajo costo (sin cambiar la arquitectura)**

| Alternativa | Requiere dominio propio | Costo | Estado de la información |
|---|---|---|---|
| Resend con dominio propio (recomendada, D-16) | Sí | Dominio de 10 a 15 USD al año; plan gratuito | Confirmado en lo esencial |
| Resend sin dominio, solo para pruebas | No | 0 | Confirmado: solo envía al correo de la cuenta |
| SMTP de otro proveedor con plan gratuito (por ejemplo, Mailtrap o Mailfully) | Normalmente sí | 0 con límites propios (según terceros, de 4.000 a 5.000 correos al mes y de 150 a 200 al día) | Dato de terceros; verificar condiciones y requisitos de dominio |
| SMTP de una cuenta de correo personal | No | 0 | No verificado en esta revisión; los límites y las políticas de seguridad del proveedor cambian y el remitente es la cuenta personal; solo para demostraciones |
| Desarrollo y pruebas locales | No | 0 | Controlador de correo de registro (log) o un servidor SMTP local de pruebas, sin enviar a terceros |

**Por qué la arquitectura no cambia:** el worker de Notificaciones envía por el mailer de Laravel; cambiar de Resend a SMTP u otro proveedor modifica solo la configuración del transporte (variables de entorno) y, en su caso, el cliente del envío, no los endpoints, las tablas ni las colas. La clave de idempotencia de Resend es opcional y, si no existe en el transporte alterno, se mantiene la protección por `(ticket_id, type)` y `status = sent`.

## 12. Diagramas

### 12.1 Arquitectura general

```mermaid
flowchart LR
  subgraph Clientes
    WEB[Web administrativa React + Vite]
    MOB[App móvil React Native + Expo]
  end
  subgraph Servidor[Servidor Ubuntu]
    NG[Nginx único con listener público 443 y listener interno 127.0.0.1 8080]
    subgraph FPM[PHP-FPM tres pools por socket Unix]
      US[Usuarios Laravel]
      TU[Turnos Laravel]
      NO[Notificaciones Laravel]
    end
    WT[Worker de cola de Turnos]
    WN[Worker de cola de Notificaciones]
    DB1[(MySQL filacero_usuarios)]
    DB2[(MySQL filacero_turnos)]
    DB3[(MySQL filacero_notificaciones)]
  end
  RS[Resend API de correo]
  WEB -->|HTTPS REST| NG
  MOB -->|HTTPS REST| NG
  NG -->|FastCGI auth y users| US
  NG -->|FastCGI establishments services tickets| TU
  NG -->|FastCGI notifications| NO
  US --> DB1
  TU --> DB2
  NO --> DB3
  DB2 -.->|jobs| WT
  WT -->|HTTP interno loopback| NG
  TU -->|HTTP interno loopback validar empleado| NG
  DB3 -.->|jobs| WN
  WN -->|HTTPS| RS
```

### 12.2 Comunicación entre microservicios

```mermaid
sequenceDiagram
  participant C as Cliente app
  participant N as Nginx
  participant U as Usuarios
  participant T as Turnos
  participant W as Worker de Turnos
  participant O as Notificaciones
  participant K as Worker de Notificaciones
  participant R as Resend
  C->>N: POST /api/v1/auth/login
  N->>U: FastCGI
  U-->>C: access token JWT y refresh token
  C->>N: POST /api/v1/tickets con Bearer JWT
  N->>T: FastCGI
  T->>T: valida el JWT con la clave pública
  T->>T: transacción con número y turno
  T->>T: despacha el job de aviso tras el commit
  T-->>C: 201 turno con posición
  W->>W: toma el job de la cola de Turnos
  W->>N: POST /internal/notifications por el listener 127.0.0.1 8080
  N->>O: FastCGI
  O->>O: guarda aviso y job en una transacción
  O-->>W: 202 Accepted
  K->>K: toma el job de la cola de Notificaciones
  K->>R: envía el correo
  R-->>K: id del mensaje o error
  K->>K: actualiza el estado y reintenta si falla
```

### 12.3 Entidad-relación

El diagrama ER completo y vigente está en `Modelo_Datos_FilaCero.md`, sección 9 (se mantiene un único original para evitar divergencias). Resumen de relaciones:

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
```

### 12.4 Flujo para solicitar un turno

```mermaid
flowchart TD
  A[Cliente abre la app] --> B{Tiene sesión activa}
  B -- No --> C[Inicia sesión o se registra]
  C --> D[Elige establecimiento]
  B -- Sí --> D
  D --> E[Elige servicio]
  E --> F[Pulsa Solicitar turno]
  F --> G[Nginx entrega POST tickets a Turnos por FastCGI]
  G --> H{JWT válido}
  H -- No --> H1[401 y la app renueva con el refresh token o pide login]
  H -- Sí --> I{Establecimiento activo y recibiendo turnos}
  I -- No --> I1[409 recepción cerrada]
  I -- Sí --> J[Vencer turnos viejos del cliente y revisar turno activo]
  J --> J2{Existe un turno activo}
  J2 -- Sí --> J1[409 ACTIVE_TICKET_EXISTS]
  J2 -- No --> K[Iniciar transacción]
  K --> K1[Incrementar contador diario con bloqueo de fila]
  K1 --> L[Insertar turno en estado waiting]
  L --> L1{Error de clave única de turno activo}
  L1 -- Sí --> L2[Rollback y 409 ACTIVE_TICKET_EXISTS]
  L1 -- No --> M[Commit]
  M --> N[Despachar job de aviso en la cola de Turnos]
  N --> O[Calcular posición y tiempo estimado]
  O --> P[Responder 201 al cliente]
  P --> Q[La app muestra el seguimiento]
  N -.-> R[Worker de Turnos llama a Notificaciones]
  R --> S{Respuesta 202}
  S -- Sí --> T[Worker de Notificaciones envía el correo con Resend]
  S -- No --> U[Reintento con espera creciente sin afectar el turno]
```

### 12.5 Despliegue

```mermaid
flowchart TB
  subgraph Internet
    NAV[Navegador de administrador o empleado]
    APP[App móvil Expo]
    RES[Resend API]
    LE[Certbot y Lets Encrypt]
  end
  subgraph Servidor[Servidor Ubuntu Server]
    subgraph NG[Nginx único]
      PUB[Listener público 80 y 443]
      INT[Listener interno 127.0.0.1 8080]
    end
    STATIC[Web estática React dist]
    subgraph FPM[PHP-FPM tres pools ondemand]
      U[Pool usuarios socket Unix]
      T[Pool turnos socket Unix]
      N[Pool notificaciones socket Unix]
    end
    SUP[Supervisor con dos workers de cola]
    CRON[Cron planificador y respaldos]
    DB[(MySQL 8 con tres esquemas)]
  end
  NAV -->|HTTPS| PUB
  APP -->|HTTPS| PUB
  PUB --> STATIC
  PUB -->|FastCGI auth y users| U
  PUB -->|FastCGI establishments services tickets| T
  PUB -->|FastCGI notifications| N
  T -->|HTTP loopback| INT
  SUP -->|HTTP loopback| INT
  INT -->|FastCGI internal users| U
  INT -->|FastCGI internal notifications| N
  U --> DB
  T --> DB
  N --> DB
  SUP --> DB
  CRON --> T
  CRON --> N
  SUP -->|HTTPS| RES
  LE -.->|certificado| PUB
```

## 13. Plan de desarrollo

| Fase | Contenido | Depende de | Criterio de salida |
|---|---|---|---|
| F0 Preparación | Repositorios, GitHub Projects, CI base, esqueleto OpenAPI, wireframes en Figma, validar Nginx y PHP-FPM en un servidor de prueba | Cierre de la Fase 1 | Repositorios con estructura y contrato OpenAPI en borrador |
| F1 Usuarios y gateway | Servicio Usuarios, JWT RS256, flujos web y móvil, Nginx local con FastCGI | F0 | Login y renovación funcionando con pruebas |
| F2 Turnos: catálogo | Establecimientos, personal, servicios, validación interna de empleados | F1 | CRUD protegido y probado por rol |
| F3 Turnos: fila | Contador, solicitud, posición, llamar, iniciar, finalizar, ausente, cancelar, historial, vencimiento | F2 | Pruebas de concurrencia definidas y ejecutadas |
| F4 Notificaciones | Servicio, colas, Resend, integración desde Turnos | F3 y dominio verificado | Llegan los tres correos y las fallas se comportan como se diseñó |
| F5 Web | Login, establecimientos, servicios, personal, fila, historial | F1, F2, F3 | Un empleado opera una jornada completa |
| F6 Estadísticas | Endpoint y panel | F3 | Panel con totales y filtro de fechas |
| F7 Móvil | Registro, login, establecimientos, solicitud, seguimiento, avisos | F1, F2, F3, F4 | Un cliente completa el flujo en un dispositivo real |
| F8 Despliegue e integración | Servidor, Nginx, HTTPS, pruebas de humo y de extremo a extremo, medición de recursos | F4 a F7 | Sistema accesible por HTTPS y app apuntando a producción |
| F9 Cierre | Documentación final, manual y demostración | F8 | Entrega |

## 14. Riesgos técnicos y soluciones propuestas

| # | Riesgo | Solución propuesta |
|---|---|---|
| 1 | Resend solo envía a terceros con dominio verificado | Verificar un dominio propio con tiempo; plan B: SMTP por el mailer de Laravel |
| 2 | La app en producción exige HTTPS | HTTPS desde el primer despliegue |
| 3 | Numeración duplicada con solicitudes simultáneas | Contador atómico, índice único y pruebas de concurrencia |
| 4 | Dos empleados llaman al mismo cliente o uno toma dos turnos | `SKIP LOCKED`, actualizaciones condicionales y `uq_active_staff` |
| 5 | Aviso perdido o retrasado entre servicios | Colas persistentes con reintentos y vigencia; ventana mínima aceptada (D-23) |
| 6 | Correos duplicados | Índice único, comprobación de `sent` e idempotencia |
| 7 | Rotación de claves JWT | `kid` y procedimiento documentado |
| 8 | Usuario desactivado conserva acceso hasta 60 min | Bloqueo inmediato del refresh; reducir el TTL si hace falta |
| 9 | Alta de empleado en dos pasos puede quedar a medias | Reintento de asignación en la web y validación interna |
| 10 | Zonas horarias y cambio de día | `queue_date` por zona del establecimiento y vencimiento por establecimiento |
| 11 | Poca memoria en el servidor | Presupuesto de 11.8, `ondemand`, 2 GB mínimo recomendado y medición real |
| 12 | Consultas de posición lentas | Índice `idx_queue` y polling de 10 a 15 s |
| 13 | Complejidad de microservicios para un equipo pequeño | Sin broker, sin Docker obligatorio, tres apps casi idénticas y un único Nginx |
| 14 | `/internal/*` expuesto o clave falsificada | Listener loopback, `404` público, rechazo de `X-Internal-Key` y clave por pareja de servicios |
| 15 | Límites de Resend o EAS Build | Medir el volumen, tres avisos esenciales y compilación local como alternativa |
| 16 | Cliente que abandona la fila | Ausente, cancelación por personal y vencimiento diario |
| 17 | Desfase entre contrato y clientes | OpenAPI único y cambios compatibles |
| 18 | Cookies Secure y SameSite en desarrollo y en distintos navegadores | Proxy de Vite, dominio HTTPS en pruebas y verificación en navegadores objetivo |
| 19 | Renovación simultánea en varias pestañas | Web Locks, ventana de gracia de 10 s y pruebas |
| 20 | Deadlocks en contador o llamado | `READ COMMITTED`, transacciones cortas y reintento |
| 21 | Versión de MySQL sin columnas generadas o `SKIP LOCKED` | MySQL 8.0.16 o superior en todos los entornos |
| 22 | `retry_after` menor que el timeout o worker detenido | `retry_after` mayor, Supervisor y `queue:restart` al desplegar |
| 23 | Tablas de caché y sesión por defecto de Laravel | `CACHE_STORE=file` y `SESSION_DRIVER=array` |
| 24 | Límite de Nginx afecta a usuarios tras una misma IP | Ajustar `rate` y `burst` tras las pruebas |
| 25 | Configuración de Nginx incorrecta (rutas, FastCGI, errores) | Validar con `nginx -t` y pruebas de humo en un servidor de prueba durante F0 |
| 26 | Cuota diaria del plan gratuito de Resend (100 correos al día) | Avisos retrasados o vencidos; unos 33 turnos al día con tres correos por turno | Dominio y plan según el volumen real, plan de pago o SMTP alterno; los turnos no se afectan (11.9) |
| 27 | Memoria o CPU al límite en el VPS de 2 GB | Lentitud o procesos terminados por falta de memoria | Evaluación y optimizaciones de 11.8; medir en F8 y aplicar el plan B |
| 28 | Contraseña de empleado conocida por el administrador y access tokens residuales tras un restablecimiento | Acceso residual de hasta 60 min; contraseña compartida | Revocación inmediata de los refresh tokens, recomendar el cambio al primer inicio de sesión, reducir el TTL (D-22) si hace falta; cambio forzado en V2 |

## 15. Revisión final

Revisión **documental** de coherencia entre los cinco documentos. No se ejecutó código ni se probó ninguna configuración.

| Comprobación | Resultado | Observación |
|---|---|---|
| Microservicios separados | Coherente | Cada servicio tiene su esquema y su responsabilidad; Usuarios y Notificaciones no dependen de otros; Turnos solo consulta a Usuarios al asignar empleados |
| Endpoints y funcionalidades | Coherente | La matriz de `Requerimientos_FilaCero.md` (sección 7) cubre RF-01 a RF-20 con endpoints y tablas |
| Entidades y relaciones | Coherente | Las 12 tablas de `Modelo_Datos_FilaCero.md` coinciden con el ER y con las columnas citadas en la API |
| Diagramas | Coherente | Los diagramas 12.1, 12.2, 12.4 y 12.5 representan Nginx único con FastCGI, canal interno y colas; el ER está en `Modelo_Datos_FilaCero.md` |
| Mismos servicios para web y móvil | Coherente | Mismo gateway, mismo `/api/v1`, mismo JWT; solo cambia la familia de autenticación |
| Autorización por rol y pertenencia | Coherente | La matriz de `API_Contracts_FilaCero.md` (sección 11) exige rol y pertenencia en cada endpoint; separar el login web y el móvil no la sustituye |
| Autenticación diferenciada | Coherente | Web en `/auth/web/*` con cookie y CSRF para administrador y empleado; móvil en `/auth/*` con SecureStore para cliente |
| Despliegue | Coherente, sin probar | Se corrigieron las cabeceras FastCGI (R1), las páginas de error (R2) y la prioridad de rutas; falta validar con `nginx -t` y pruebas de humo |
| Realizable con alcance y presupuesto | Plausible | Detalle y recorte de prioridades en `Requerimientos_FilaCero.md`, sección 6; los recursos son estimaciones |

Inconsistencias encontradas y corregidas en esta revisión (R1 a R15, detalladas en `Decisiones_Tecnicas_FilaCero.md`): identificador de petición duplicado en FastCGI, errores de Nginx sin formato JSON, aviso de cancelación fuera del MVP, roles por familia de autenticación, definición de las estadísticas, restablecimiento de contraseña de empleados (D-28, aprobada), validaciones de `POST /tickets` y Oracle como opción principal.

## 16. Estado y siguiente fase

**La arquitectura está diseñada y pendiente de validación mediante implementación y pruebas reales.**

**¿Está lista la Fase 1 para aprobarse?** Sí, como diseño documental: los cinco documentos son coherentes entre sí y todas las decisiones están cerradas, salvo la confirmación de los valores de la política de contraseñas (D-29). Siguen pendientes estas **condiciones externas**:

1. Disponibilidad de un VPS con 2 GB de RAM (y 2 vCPU recomendados) y con MySQL 8.0.16 o superior disponible (D-10).
2. Un dominio propio, su verificación en Resend y la confirmación de los límites del plan vigentes al contratar (D-16).
3. Confirmar D-29 y tener la validación de Nginx, de concurrencia, de colas y de autorización en la Fase 2.

### Tareas para la segunda conversación: desarrollo backend (no iniciadas)

| # | Tarea | Contenido | Depende de |
|---|---|---|---|
| 1 | Preparación del repositorio | Crear `FilaCero-Backend` con la estructura de 10, CI base, plantillas de issues y PR, `.gitignore`, protección de ramas | Aprobación de la Fase 1 |
| 2 | Creación de las tres aplicaciones Laravel | `services/usuarios`, `services/turnos` y `services/notificaciones`, cada una con `.env.example`, manejador JSON de errores y middleware de `request_id` | 1 |
| 3 | Configuración de MySQL | Tres esquemas y tres usuarios con permisos mínimos; MySQL 8.0.16 o superior; aislamiento `READ COMMITTED` para Turnos | 2 |
| 4 | Implementación de Usuarios | Modelos, migraciones, registro, login, perfiles, empleados y `GET /internal/users/{id}` | 3 |
| 5 | Implementación de autenticación | JWT RS256 con `kid`, refresh rotativo con familias, endpoints `/auth/web/*` con cookie y CSRF y `/auth/*` móvil; validación del JWT en Turnos y Notificaciones | 4 |
| 6 | Configuración de Nginx como gateway | Listener público y listener interno, snippets FastCGI, pools de PHP-FPM, errores JSON y límites | 2 |
| 7 | Implementación de Turnos | Establecimientos, servicios, personal, turnos, concurrencia, estadísticas y vencimiento diario | 3, 5 |
| 8 | Implementación de Notificaciones | `POST /internal/notifications`, colas, Resend, vigencia, reintentos y `GET /notifications/me`; cola de avisos en Turnos | 7 |
| 9 | Pruebas de endpoints | Pruebas de autorización, de concurrencia, de colas y de seguridad de Nginx (sección 4 de `Decisiones_Tecnicas_FilaCero.md`) | 4 a 8 |
| 10 | Documentación OpenAPI | `docs/openapi.yaml` a partir de `API_Contracts_FilaCero.md`, verificado contra las rutas implementadas | 9 |

Orden recomendado: 1, 2, 3, 6, 4, 5, 7, 8, 9, 10 (el gateway se prepara antes de la autenticación porque las cookies dependen de las rutas y del origen).

No se debe agregar ninguna funcionalidad fuera del MVP definido en `Requerimientos_FilaCero.md`.
