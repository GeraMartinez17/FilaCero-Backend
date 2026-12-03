# FilaCero – Requerimientos (cierre de la Fase 1)

**Versión:** 3.1 · **Fecha:** 2026-12-01 · **Estado:** diseñado, **pendiente de validación mediante implementación y pruebas reales**. Nada de lo descrito está implementado.

Convenciones: **MVP** = indispensable para la primera versión; **V2** = posterior. Documentos relacionados: `FilaCero_Arquitectura_Definitiva.md`, `API_Contracts_FilaCero.md`, `Modelo_Datos_FilaCero.md`, `Decisiones_Tecnicas_FilaCero.md`.

## 1. Alcance

FilaCero administra las filas de espera de pequeños establecimientos (consultorios, barberías, tiendas, oficinas). El cliente toma turno desde una app móvil, ve su posición y recibe un correo cuando se acerca su turno; el negocio opera la fila desde una página web.

| Actor | Plataforma | Qué hace |
|---|---|---|
| Administrador | Web | Dueño del negocio: crea establecimientos, servicios y cuentas de empleados; consulta estadísticas e historial; también puede operar la fila. |
| Empleado | Web | Ve la fila de sus establecimientos, llama al siguiente, inicia y finaliza la atención, marca ausentes y cancela turnos. |
| Cliente | Móvil | Se registra, elige establecimiento y servicio, toma turno, ve su posición, cancela y consulta su historial. |
| Sistema | Backend | Numera turnos, calcula posiciones, vence turnos y envía correos. |

**Fuera de alcance:** inteligencia artificial, pagos, citas con hora reservada, chat, publicación en tiendas de aplicaciones, varios idiomas, reportes avanzados, push, recuperación de contraseña por correo.

## 2. Requerimientos funcionales

| ID | Requerimiento | Actor | Prioridad |
|---|---|---|---|
| RF-01 | Registro de usuarios: la app registra clientes; la web registra administradores. Los empleados los crea el administrador. | Cliente, Admin | MVP |
| RF-02 | Inicio y cierre de sesión con renovación de sesión (refresh token). Web: administrador y empleado; móvil: cliente. | Todos | MVP |
| RF-03 | Ver y editar perfil (nombre y teléfono) y cambiar la contraseña. | Todos | MVP |
| RF-04 | Control de acceso por rol (administrador, empleado, cliente) y por pertenencia. | Sistema | MVP |
| RF-05 | Crear cuentas de empleados, activar o desactivar usuarios y establecer una contraseña nueva a un empleado propio (D-28, aprobada); la operación revoca las sesiones del empleado. | Admin | MVP |
| RF-06 | Crear, editar, consultar y desactivar establecimientos (nombre, dirección, teléfono, zona horaria). | Admin | MVP |
| RF-07 | Asignar y quitar empleados de un establecimiento. | Admin | MVP |
| RF-08 | Crear, editar y desactivar servicios (nombre, descripción, duración estimada). | Admin | MVP |
| RF-09 | Listar establecimientos activos y sus servicios. | Cliente | MVP |
| RF-10 | Solicitar turno para un servicio de un establecimiento. Regla: un solo turno activo por cliente y establecimiento, garantizado en la base de datos. | Cliente | MVP |
| RF-11 | Generar automáticamente el número de turno (consecutivo por establecimiento y día). | Sistema | MVP |
| RF-12 | Ver posición en la fila, personas delante y tiempo estimado de espera. | Cliente | MVP |
| RF-13 | Llamar al siguiente cliente de la fila. | Empleado, Admin | MVP |
| RF-14 | Iniciar y finalizar la atención de un turno. | Empleado, Admin | MVP |
| RF-15 | Marcar un turno como ausente (no_show). Los turnos pendientes se marcan como vencidos (expired) al cierre del día. | Empleado, Admin, Sistema | MVP |
| RF-16 | Cancelar un turno (el cliente el suyo; el personal cualquiera de su establecimiento). | Cliente, Personal | MVP |
| RF-17 | Historial de turnos: del cliente (propio) y del establecimiento (filtros por fecha, estado y servicio). | Cliente, Personal | MVP |
| RF-18 | Correos: confirmación de turno, turno próximo (posición 3) y turno llamado. | Sistema | MVP |
| RF-19 | Panel con estadísticas: turnos por día, por servicio y por estado, tiempo promedio de espera y de atención. | Admin | MVP |
| RF-20 | Abrir o cerrar la recepción de turnos de un establecimiento. | Admin, Empleado | MVP |
| RF-21 | Notificaciones push con Expo. | Cliente | V2 |
| RF-22 | Recuperación de contraseña y verificación de correo por correo electrónico. | Todos | V2 |
| RF-23 | Turno manual para clientes sin la app (walk-in). | Empleado | V2 |
| RF-24 | Actualización en tiempo real con WebSockets. | Todos | V2 |
| RF-25 | Correo de cancelación, código QR, horarios por día, exportar a CSV o PDF, calificación de la atención, superadministrador. | Varios | V2 |

**Si el tiempo académico no alcanza**, la prioridad de recorte dentro del MVP, sin cambiar la arquitectura, es: primero RF-19 (estadísticas), luego RF-20 (abrir y cerrar recepción) y RF-17 en su parte de filtros del establecimiento.

## 3. Reglas de negocio

| ID | Regla |
|---|---|
| RN-01 | Hay una fila FIFO por establecimiento y por día. El servicio solo describe qué se atiende y su duración. |
| RN-02 | El número es consecutivo por establecimiento y día; el código mostrado es el número con ceros a la izquierda (por ejemplo `012`). Un turno cancelado conserva su número. |
| RN-03 | Un cliente solo puede tener un turno activo (`waiting`, `called` o `in_service`) por establecimiento. |
| RN-04 | Un empleado (o administrador) solo puede tener un turno activo (`called` o `in_service`) a la vez. |
| RN-05 | Estados: `waiting` → `called` → `in_service` → `completed`; `waiting` o `called` → `cancelled`; `called` → `no_show`; `waiting`, `called` o `in_service` → `expired` (cierre del día). |
| RN-06 | Posición = turnos `waiting` del mismo establecimiento y día con número menor, más uno. Tiempo estimado = suma de las duraciones promedio de los turnos que están delante. |
| RN-07 | El aviso de turno próximo se envía una sola vez cuando el turno llega a la posición 3 (dos personas delante). El umbral es configurable. |
| RN-08 | Con la recepción cerrada no se aceptan turnos nuevos; los turnos existentes continúan. |
| RN-09 | El administrador opera solo sus establecimientos; el empleado, los que tiene asignados; el cliente, sus turnos. |
| RN-10 | Los empleados los crea un administrador y quedan ligados a él; un empleado puede asignarse a varios establecimientos del mismo administrador. |
| RN-11 | Al cierre del día local del establecimiento, los turnos activos pasan a `expired`; además, al solicitar turno se vencen los turnos activos anteriores del cliente. |
| RN-12 | Un establecimiento con turnos activos no puede desactivarse. Un servicio inactivo no puede solicitarse. |
| RN-13 | `POST /tickets` exige que el servicio pertenezca al establecimiento y esté activo. |
| RN-14 | El correo de un usuario no se puede cambiar en el MVP. Política de contraseñas (registro, cambio propio y restablecimiento por el administrador): de 8 a 64 caracteres, al menos una letra y un número, distinta del correo del usuario y, en un cambio o restablecimiento, distinta de la contraseña actual (D-29). |
| RN-15 | Un empleado desactivado no puede iniciar sesión ni renovar la sesión; su acceso termina como máximo al expirar su access token (60 min). |
| RN-16 | Tipos de aviso del MVP: `ticket_created` (vigencia 2 h), `ticket_near` y `ticket_called` (vigencia 15 min). Un aviso vencido no se envía. |
| RN-17 | El administrador puede establecer una contraseña nueva a un empleado que él creó (D-28). La operación valida RN-14, guarda solo el hash, revoca todos los refresh tokens del empleado (web y móvil), no devuelve ni registra la contraseña y deja un registro de auditoría (administrador, empleado y fecha). Los access tokens ya emitidos expiran como máximo a los 60 min. El administrador entrega la contraseña por un canal propio y se recomienda que el empleado la cambie al iniciar sesión (el cambio forzado queda para la V2). |
| RN-18 | La familia de login (web o móvil) solo restringe dónde puede iniciarse sesión; **no sustituye la autorización**. Cada endpoint protegido valida en el backend el rol del JWT y la pertenencia (dueño, empleado asignado o propietario del turno). |

## 4. Requerimientos no funcionales

| ID | Categoría | Requisito |
|---|---|---|
| RNF-01 | Seguridad | Contraseñas con hash de Laravel; nunca en texto plano ni en logs. |
| RNF-02 | Seguridad | Todo el tráfico público por HTTPS; los pools de PHP-FPM solo escuchan en sockets Unix y el listener interno solo en 127.0.0.1. |
| RNF-03 | Seguridad | JWT RS256 de 60 min y refresh token rotativo guardado como hash; en la web, el refresh viaja solo en cookie HttpOnly, Secure y SameSite=Strict con protección CSRF. |
| RNF-04 | Seguridad | Autorización en cada endpoint por rol y por pertenencia (dueño, asignado, propietario del turno); la separación de login web y móvil no la sustituye (matriz en `API_Contracts_FilaCero.md`, sección 11). |
| RNF-05 | Seguridad | Validación en servidor, mismo origen entre web y API (sin CORS abierto) y límite de intentos en login, registro y refresh. |
| RNF-06 | Seguridad | Secretos solo en `.env`; usuarios MySQL distintos con privilegios mínimos; `/internal/*` inaccesible desde Internet y protegido con una clave distinta por pareja de servicios. |
| RNF-07 | Rendimiento | Meta académica: lecturas con p95 menor a 500 ms con 50 usuarios concurrentes; paginación e índices en las consultas de la fila. |
| RNF-08 | Rendimiento | Turnos no llama a Notificaciones durante la petición del usuario: encola el aviso en su cola local y responde. |
| RNF-09 | Disponibilidad | Meta de 95 % a 99 %; reinicio automático de procesos; ruta interna de salud por servicio. |
| RNF-10 | Disponibilidad | Si Notificaciones o Resend fallan, crear y administrar turnos sigue funcionando. |
| RNF-11 | Disponibilidad | Respaldo diario de las bases de datos con mysqldump, conservando 7 días. |
| RNF-12 | Mantenibilidad | Estilo automatizado (Pint, ESLint, Prettier), pruebas de las reglas críticas, migraciones versionadas y README por repositorio. |
| RNF-13 | Mantenibilidad | Contrato OpenAPI y formato uniforme de respuestas y errores. |
| RNF-14 | Escalabilidad | Servicios sin estado (JWT); cada servicio puede migrar a su propio servidor sin cambiar el contrato. Meta de recursos: operar en 2 GB de RAM. |
| RNF-15 | Usabilidad | Interfaz en español; tomar turno en no más de 3 pasos; estados de carga y mensajes de error comprensibles; contraste y tamaños accesibles. |
| RNF-16 | Observabilidad | Cada petición lleva un identificador generado por Nginx y propagado en los logs; las llamadas internas envían `X-Parent-Request-Id`. |

## 5. Limitaciones conocidas del MVP

- No hay recuperación de contraseña por correo; un cliente que la olvide no puede recuperarla hasta la V2. El administrador sí puede establecer una nueva a un empleado (D-28, aprobada).
- Sin push: la app no avisa con la app cerrada; el aviso llega por correo.
- Los nombres copiados en turnos históricos no se actualizan si el usuario cambia su nombre.
- El tiempo estimado es una aproximación (no considera empleados en paralelo).
- El plan gratuito de Resend admite 100 correos al día en toda la cuenta (unos 33 turnos diarios con tres correos por turno); superar el límite retrasa o vence avisos (ver `FilaCero_Arquitectura_Definitiva.md`, 11.9).
- Un turno puede perderse solo si el proceso cae justo entre el *commit* y el despacho del aviso (ventana mínima aceptada).

## 6. Viabilidad con el alcance y el presupuesto académicos

- **Costo:** servidor de 4 a 6 USD al mes o equivalente, dominio propio (10 a 15 USD al año, a confirmar con el registrador) y el resto en planes gratuitos (GitHub, Figma, Expo Go, Let's Encrypt, Resend con límites).
- **Alcance:** 20 requerimientos MVP, 3 servicios casi idénticos, 42 endpoints públicos y 5 internos y 12 tablas de negocio y de cola. Es realizable por un equipo pequeño siguiendo las fases del documento de arquitectura; la mayor complejidad está en la concurrencia (turnos) y en la autenticación web.
- **Infraestructura (D-10):** la evaluación documental de `FilaCero_Arquitectura_Definitiva.md`, 11.8, concluye que un VPS de 2 GB es **viable con condiciones y poco margen en picos** (2 vCPU recomendados, swap y límites de procesos). **No está verificada**: las cifras son estimaciones y deben medirse en F8.
- **Correo (D-16):** el plan gratuito de Resend admite 100 correos al día y 3.000 al mes, y exige un dominio propio verificado para enviar a terceros. Con tres correos por turno alcanza para unos 33 turnos al día en toda la cuenta: suficiente para una demostración académica, insuficiente para un negocio real con más volumen (11.9).
- **Estimación de carga (no medida):** 100 clientes con polling cada 10 s y 20 empleados cada 5 s equivalen a unas 14 peticiones por segundo; con 30 a 60 ms por petición, supone entre 0,4 y 0,85 vCPU.

## 7. Trazabilidad: requerimientos, endpoints y tablas

| RF | Endpoints (ver `API_Contracts_FilaCero.md`) | Tablas (ver `Modelo_Datos_FilaCero.md`) |
|---|---|---|
| RF-01 | `POST /auth/register`, `POST /auth/web/register`, `POST /users` | users |
| RF-02 | `POST /auth/login`, `/auth/refresh`, `/auth/logout`, `POST /auth/web/login`, `/auth/web/refresh`, `/auth/web/logout`, `GET /auth/me` | users, refresh_tokens |
| RF-03 | `PUT /users/me`, `PUT /users/me/password` | users |
| RF-04 | Middleware de rol en todos los servicios (JWT) | users |
| RF-05 | `POST /users`, `GET /users`, `GET /users/{id}`, `PATCH /users/{id}`, `PUT /users/{id}/password` | users, refresh_tokens |
| RF-06 | `GET/POST /establishments`, `GET/PUT/DELETE /establishments/{id}` | establishments |
| RF-07 | `GET/POST /establishments/{id}/staff`, `DELETE /establishments/{id}/staff/{userId}`, `GET /internal/users/{id}` | establishment_staff |
| RF-08 | `GET/POST /establishments/{id}/services`, `PUT/DELETE /services/{id}` | services |
| RF-09 | `GET /establishments`, `GET /establishments/{id}`, `GET /establishments/{id}/services` | establishments, services |
| RF-10 | `POST /tickets` | tickets, ticket_counters |
| RF-11 | `POST /tickets` | ticket_counters, tickets |
| RF-12 | `GET /tickets/{id}`, `GET /tickets/me/active` | tickets |
| RF-13 | `POST /establishments/{id}/queue/call-next`, `GET /establishments/{id}/queue` | tickets |
| RF-14 | `POST /tickets/{id}/start`, `POST /tickets/{id}/complete` | tickets |
| RF-15 | `POST /tickets/{id}/no-show`; tarea programada de vencimiento | tickets |
| RF-16 | `PATCH /tickets/{id}/cancel` | tickets |
| RF-17 | `GET /tickets/me`, `GET /establishments/{id}/tickets` | tickets |
| RF-18 | `POST /internal/notifications`, `GET /notifications/me` | notifications, jobs, failed_jobs |
| RF-19 | `GET /establishments/{id}/stats` | tickets, services |
| RF-20 | `PATCH /establishments/{id}/accepting` | establishments |
