# FilaCero – Decisiones técnicas (cierre de la Fase 1)

**Versión:** 3.1 · **Fecha:** 2026-12-01 · **Estado:** decisiones adoptadas; arquitectura **diseñada y pendiente de validación mediante implementación y pruebas reales**.

Documentos del conjunto (deben coincidir entre sí): `FilaCero_Arquitectura_Definitiva.md`, `Requerimientos_FilaCero.md`, `API_Contracts_FilaCero.md`, `Modelo_Datos_FilaCero.md` y este documento.

Estados: **Aprobada** = indicada expresamente por el usuario; **Conservada** = se mantiene la recomendación del documento de la Fase 1; **Pendiente de confirmación** = propuesta nueva de esta revisión que requiere visto bueno.

## 1. Registro de decisiones

| ID | Decisión | Estado | Detalle adoptado | Validación pendiente |
|---|---|---|---|---|
| D-01 | API Gateway | Aprobada | Nginx es el único punto de entrada. Entrega las rutas a PHP-FPM por FastCGI mediante un socket Unix por servicio. | Probar la configuración con `nginx -t` y pruebas de humo |
| D-02 | Autenticación | Aprobada | JWT RS256 con `kid` validado localmente por Turnos y Notificaciones; refresh token opaco, rotativo, con familias y detección de reutilización. | Rotación con varias pestañas; rotación de llaves |
| D-03 | Organización del backend | Aprobada | Tres aplicaciones Laravel independientes dentro de `FilaCero-Backend` (cada una con su `composer.json`, `.env` y migraciones). | Que cada app arranque y migre de forma aislada |
| D-04 | Comunicación entre servicios | Aprobada | HTTP interno por el listener `127.0.0.1:8080` y colas persistentes de Laravel (driver `database`) en Turnos y en Notificaciones. Sin Redis ni broker. | Pruebas de caída de Notificaciones, del worker y de Resend |
| D-05 | Copias de datos entre servicios | Conservada | Copias mínimas de nombre y correo en `tickets`, `establishment_staff` y `notifications`. | Revisar que no haya consultas cruzadas |
| D-06 | Roles | Aprobada | Administrador, empleado y cliente. El administrador es dueño de sus establecimientos; no hay superadministrador en V1. | Pruebas de autorización por rol y pertenencia |
| D-07 | Modelo de fila | Aprobada | Una fila FIFO por establecimiento y día; el servicio aporta nombre y duración estimada. | Pruebas de numeración y llamado |
| D-08 | Actualización en vivo | Aprobada | Polling: 5 s en la web y 10 a 15 s en el móvil, en pausa si la pestaña o la app no están visibles. | Medir la carga real |
| D-09 | Notificaciones | Aprobada | Correo con Resend en el MVP más lista de avisos dentro de la app; notificaciones push (Expo) en V2. | Verificar la entrega de correos |
| D-10 | Alojamiento | Aprobada, sujeta a disponibilidad | VPS económico con Ubuntu y 2 GB de RAM (más swap); se recomiendan 2 vCPU. La evaluación documental (`FilaCero_Arquitectura_Definitiva.md`, 11.8) concluye que es viable con condiciones y poco margen en picos. Un servidor propio solo como respaldo de demostración. | Medir memoria, CPU y latencia en F8 (las cifras son estimaciones) |
| D-11 | Tipo de despliegue | Aprobada | Instalación directa en Ubuntu con Nginx, PHP-FPM, Supervisor y cron. Sin Docker obligatorio. | Script de despliegue repetible |
| D-12 | Tokens | Aprobada | Web: access token en memoria y refresh en cookie HttpOnly, Secure y SameSite=Strict con CSRF. Móvil: `expo-secure-store`. Web y API comparten origen. | Cookies en Chrome, Firefox y Safari; CSRF |
| D-13 | Turno activo | Aprobada | Un turno activo por cliente y establecimiento, garantizado en la base de datos (columna generada e índice único). | Prueba de solicitudes simultáneas |
| D-14 | Aviso de turno próximo | Aprobada | Se envía cuando el turno llega a la posición 3 (hay dos personas delante); valor configurable `NEAR_TURN_POSITION=3`. | Confirmar la interpretación de «tres posiciones» |
| D-15 | Tiempo estimado | Conservada | Suma de las duraciones promedio de los servicios de los turnos que están delante. | Comparar con tiempos reales |
| D-16 | Correo | Aprobada, sujeta a verificación | Resend con dominio propio verificado (registros SPF, MX y DKIM en un subdominio de envío). Plan gratuito: 100 correos al día y 3.000 al mes según la documentación de Resend consultada el 2026-12-01, equivalente a unos 33 turnos al día con tres correos por turno. Plan B: SMTP mediante el mailer de Laravel. Requisitos y alternativas en `FilaCero_Arquitectura_Definitiva.md`, 11.9. | Dominio verificado, límites vigentes al contratar y entrega a terceros |
| D-17 | Ramas | Aprobada | `main`, `develop` y ramas de funcionalidad (`feature/*`, `fix/*`, `hotfix/*`), con pull request y *squash merge*. | CI en los tres repositorios |
| D-18 | Documentación de la API | Conservada | OpenAPI en `docs/` del Backend; tipos generados para los clientes. | Que el contrato coincida con las rutas implementadas |
| D-19 | Registro de administradores | Conservada | Registro público de administradores solo en la web (`/auth/web/register`); la app registra clientes. | Prueba de aislamiento entre administradores |
| D-20 | Distribución móvil | Conservada | Expo Go en desarrollo y APK de pruebas con EAS Build o compilación local. | Límites del plan gratuito de EAS |
| D-21 | Canal interno | Aprobada | Segundo bloque `server` del mismo Nginx, solo en `127.0.0.1:8080`, más una clave `X-Internal-Key` distinta por pareja de servicios. | Prueba de que `/internal/*` no es alcanzable desde Internet |
| D-22 | Vida del access token | Conservada | 60 minutos. | Reevaluar a 15 minutos si hace falta |
| D-23 | Entrega de avisos | Conservada | Job de Laravel despachado después del *commit*. Alternativa: *outbox* transaccional. | Medir la ventana de pérdida |
| D-24 | Aislamiento y bloqueos | Conservada | `READ COMMITTED` en Turnos, `FOR UPDATE SKIP LOCKED`, MySQL 8.0.16 o superior (no MariaDB). | Pruebas de concurrencia y de deadlocks |
| D-25 | Vigencia de avisos | Conservada, ajustada | 15 min para `ticket_near` y `ticket_called`; 2 h para `ticket_created`. | Ajustar con datos reales |
| D-26 | Empleado y turnos activos | Conservada | Un empleado solo puede tener un turno activo a la vez en todo el sistema. | Prueba de doble clic simultáneo |
| D-27 | Workers de cola | Conservada | Dos workers permanentes con Supervisor. | Consumo de memoria real |
| D-28 | Restablecer contraseña de empleado | **Aprobada** | El administrador establece una contraseña nueva a un empleado propio mediante `PUT /users/{id}/password`. Valida la política de contraseñas (D-29), guarda solo el hash, **revoca todos los refresh tokens del empleado**, no devuelve ni registra la contraseña y deja un registro de auditoría. Los access tokens vigentes expiran en 60 min como máximo. | Pruebas de revocación, validación y autorización |
| D-29 | Política de contraseñas | Propuesta incluida en D-28; confirmar valores | De 8 a 64 caracteres, al menos una letra y un número, distinta del correo y, en un cambio o restablecimiento, distinta de la actual. Se aplica en registro, cambio propio y restablecimiento. | Confirmar los valores; probar la validación |

## 2. Incompatibilidades técnicas y precisiones

Ninguna decisión aprobada es técnicamente incompatible con las demás. Estas son las condiciones y precisiones que se desprenden de ellas:

1. **D-12 exige mismo origen.** La cookie `SameSite=Strict` y la ausencia de CORS solo funcionan si la web y la API se sirven desde el mismo dominio. La web **no** debe alojarse en un hosting distinto; la sirve el mismo Nginx. En desarrollo, el proxy de Vite mantiene el mismo origen.
2. **D-24 exige MySQL 8.0.16 o superior.** Las columnas generadas con índice único, el `CHECK` y `SKIP LOCKED` dependen de MySQL 8. No se debe sustituir por MariaDB sin repetir el análisis de concurrencia.
3. **D-16 puede limitar a D-09.** Sin un dominio propio verificado, Resend solo entrega a la cuenta del titular (confirmado en su documentación) y el correo no funcionaría con clientes reales. Además, el plan gratuito admite 100 correos al día en toda la cuenta, unos 33 turnos diarios con tres correos por turno. Se resuelve verificando el dominio, aceptando el límite para la demostración, pasando a un plan de pago o aplicando el plan B (SMTP). La arquitectura no cambia: solo cambia el transporte de correo del worker.
4. **D-09 implica que la app no avisa con la app cerrada.** Sin push (V2), el aviso de turno próximo llega por correo; la lista de avisos dentro de la app solo se ve al abrirla.
5. **D-10 está sujeta a disponibilidad y deja poco margen.** La estimación de memoria (de 0,5 a 0,9 GB en reposo y hasta unos 2 GB en picos) y de CPU (0,4 a 0,85 vCPU a 14 peticiones por segundo) no está medida. Se recomiendan 2 GB, swap y 2 vCPU; con menos, aplica la alternativa de D-27 (workers por cron) y se reducen los procesos de PHP-FPM.
6. **D-14 es ambigua.** «Faltan tres posiciones» se interpreta como posición 3 (dos personas delante). Si se desea otra lectura, cambia solo la variable de entorno.
7. **Separar el login web y el móvil (D-12) no es autorización.** Cada endpoint valida rol y pertenencia en el backend (`API_Contracts_FilaCero.md`, sección 11); `ROLE_NOT_ALLOWED` en el login es una restricción adicional.
8. **D-28 y los access tokens:** el restablecimiento revoca los refresh tokens al instante, pero un access token ya emitido sigue válido hasta 60 min; si ese margen es inaceptable, se reduce el TTL (D-22).
9. **D-04 y D-23 aceptan una ventana mínima de pérdida** si el proceso cae entre el *commit* y el despacho del job; se acepta en el MVP.

## 3. Ajustes de la revisión final

| # | Ajuste | Motivo | Documento |
|---|---|---|---|
| R1 | Se sustituyó `HTTP_X_REQUEST_ID` por `HTTP_X_FILACERO_REQUEST_ID` en FastCGI y se añadió `HTTP_PROXY` vacío | Nginx reenvía las cabeceras del cliente; un `X-Request-Id` enviado por el cliente duplicaba el parámetro y podía falsificarse | Arquitectura, API |
| R2 | Páginas de error JSON en Nginx para 429, 502, 503 y 504 | Los errores generados por Nginx no seguían el formato de error de la API | Arquitectura, API |
| R3 | `ticket_cancelled` pasa a V2; el MVP envía tres correos | RF-18 solo contempla confirmación, turno próximo y turno llamado | Requerimientos, API, Datos |
| R4 | Cada familia de login admite roles distintos: web para administrador y empleado; móvil para cliente (`403 ROLE_NOT_ALLOWED`) | Diferenciar claramente la autenticación web y la móvil | API, Requerimientos |
| R5 | Se definió cómo se calculan los tiempos de las estadísticas | Eran ambiguos | API, Datos |
| R6 | Se creó `PUT /users/{id}/password` (D-28, aprobada) y `PATCH /users/{id}` ya no recibe contraseñas | Operación sensible con validación, límite de intentos y revocación de sesiones propios | API, Requerimientos |
| R7 | El HSTS y la nota sobre `http2` según la versión de Nginx | Coherencia con Ubuntu | Arquitectura |
| R8 | Se documentó que `POST /tickets` valida que el servicio pertenezca al establecimiento y esté activo | Regla faltante | API, Requerimientos |
| R9 | Oracle Always Free deja de ser la opción principal; D-10 fija un VPS de 2 GB | Decisión del usuario | Arquitectura |
| R10 | Se documentó la correlación de peticiones internas con `X-Parent-Request-Id` | Trazabilidad entre servicios | Arquitectura, API |
| R11 | Política de contraseñas única (D-29) para registro, cambio propio y restablecimiento | Reglas coherentes y verificables | Requerimientos, API |
| R12 | Matriz de autorización por endpoint y principio «login separado no sustituye autorización» | Requisito de la confirmación final | API, Arquitectura |
| R13 | Evaluación de viabilidad de infraestructura (D-10) con rangos de memoria, CPU, requisitos mínimos y criterios de aceptación | Verificar D-10 sin inventar mediciones | Arquitectura |
| R14 | Requisitos, registros DNS, límites y alternativas de Resend (D-16), con el efecto del límite diario | Verificar D-16 con la documentación vigente | Arquitectura |
| R15 | Se corrigió el rango de memoria del presupuesto (reposo, carga moderada y pico) y se añadió la CPU | La cifra anterior solo cubría carga baja | Arquitectura, Requerimientos |

## 4. Validaciones que dependen de la implementación

Nada de lo siguiente se ha probado; son las comprobaciones que confirmarán o corregirán el diseño:

- Configuración de Nginx y PHP-FPM (rutas, cabeceras FastCGI, páginas de error, límites de peticiones).
- Cookies y CSRF en los navegadores objetivo; rotación de refresh tokens con varias pestañas.
- Concurrencia: numeración, turno activo único, llamado simultáneo, cancelación contra llamado y deadlocks.
- Colas: caída de Notificaciones, del worker y de Resend; vigencia; duplicados.
- Memoria y rendimiento en un servidor de 2 GB.
- Dominio verificado, límites vigentes y entrega real de correos con Resend (incluido el comportamiento al alcanzar la cuota diaria).
- Autorización: pruebas negativas por cada fila de la matriz (rol incorrecto, sin pertenencia, token expirado o ausente, y JWT cruzado entre familias).
- Restablecimiento de contraseña de un empleado: política de contraseñas, revocación de todos sus refresh tokens, intento de renovar con un token anterior, empleado de otro administrador y límite de intentos.
- Capacidad del VPS de 2 GB: memoria disponible, uso de swap, CPU y latencia bajo carga simulada (criterios en la Arquitectura, 11.8).

## 5. Estado de cierre de la Fase 1

**Decisiones cerradas:** D-01 a D-04, D-06 a D-09, D-11 a D-14, D-17 y D-21 (aprobadas por el usuario); D-28 (aprobada); D-05, D-15, D-18 a D-20, D-22 a D-27 (conservadas del documento de la Fase 1).

**Aprobadas con condición externa:** D-10 (disponibilidad de un VPS de 2 GB con 2 vCPU recomendados) y D-16 (dominio propio, verificación en Resend y límites vigentes al contratar).

**Pendiente de confirmar:** D-29 (valores de la política de contraseñas).

**¿Está lista la Fase 1 para aprobarse?** Sí, **como diseño documental**: los cinco documentos son coherentes entre sí y las decisiones están cerradas salvo D-29, que es un ajuste de valores. **No está validada**: la arquitectura está diseñada y pendiente de validación mediante implementación y pruebas reales, y siguen pendientes las condiciones externas de D-10 y D-16, la disponibilidad de MySQL 8.0.16 o superior en el servidor elegido y la confirmación de los límites de Resend al contratar.
