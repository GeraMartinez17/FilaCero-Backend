# FilaCero Backend

Backend FilaCero para Windows: tres aplicaciones Laravel 12 independientes, gateway Nginx HTTP y MySQL 8.0.16 o superior. Las cinco especificaciones versión 3.1 están en `docs/`.

## Preparación local

1. Reemplaza los marcadores de contraseña en `deploy\init_mysql.sql` por contraseñas fuertes y únicas; ejecútalo contra MySQL con una cuenta administradora.
2. Desde PowerShell, instala las dependencias y genera una clave de aplicación para cada servicio:

   ```powershell
   foreach ($service in @('usuarios', 'turnos', 'notificaciones')) {
       Copy-Item ".\services\$service\.env.example" ".\services\$service\.env"
       Push-Location ".\services\$service"
       composer install
       php artisan key:generate
       Pop-Location
   }
   ```

3. En cada `.env`, establece la contraseña de su usuario MySQL. Conserva `DB_ISOLATION_LEVEL="READ COMMITTED"` en Turnos y asigna valores distintos a las claves internas de cada pareja de servicios.
4. Genera las claves JWT RS256 desde Usuarios; el comando guarda la privada solo en Usuarios y distribuye la pública a los tres servicios:

   ```powershell
   Push-Location .\services\usuarios
   php artisan jwt:generate-keys
   Pop-Location
   ```

   Los archivos `.pem` son locales y están excluidos de Git.
5. Ejecuta las migraciones de Usuarios y las tablas de cola de Turnos y Notificaciones:

   ```powershell
   foreach ($service in @('usuarios', 'turnos', 'notificaciones')) {
       Push-Location ".\services\$service"
       php artisan migrate --force
       Pop-Location
   }
   ```

6. Instala la versión Windows oficial de Nginx (se verifica SHA-256) y arranca los servidores, gateway y workers desde PowerShell:

   ```powershell
   .\deploy\install-nginx.ps1
   .\deploy\start-local.ps1
   ```

   Los listeners del gateway son `127.0.0.1:8000` (público) y `127.0.0.1:8080` (interno). Los logs y el estado de procesos se guardan en `deploy\.local-runtime\`. Para detener los procesos iniciados por el script:

   ```powershell
   .\deploy\stop-local.ps1
   ```

   Para la web, `FilaCero-Web\vite.config.ts` proxifica `/api/v1` a `http://localhost:8000` y conserva el origen `http://localhost:5173`. En desarrollo HTTP con `COOKIE_SECURE=false`, Usuarios usa la cookie HttpOnly `fc_refresh` (sin el prefijo reservado `__Secure-`) y conserva `SameSite=Strict`; en HTTPS con `COOKIE_SECURE=true` se usa `__Secure-fc_refresh` y el atributo Secure.

   Ejecuta la integración real contra MySQL 8 y las pruebas de concurrencia con:

   ```powershell
   .\deploy\test-e2e-mysql.ps1
   ```

   El script E2E no modifica el esquema ni borra datos: crea cuentas y registros de prueba y reporta cada comprobación. Para preparar una instalación nueva, ejecuta las migraciones indicadas arriba. `migrate:fresh --force` es destructivo y solo debe usarse deliberadamente contra una base de datos descartable. No subas los archivos `.env`.

## Validación

La CI corre en Windows con PHP 8.2 y 8.5, Laravel Pint y PHPUnit para los tres servicios. Localmente, habilita `pdo_sqlite` para las pruebas y ejecuta `vendor\bin\pint --test` y `php artisan test` desde cada carpeta de servicio.

En Turnos, PHPUnit usa SQLite en memoria por defecto. Para ejecutar la misma suite contra MySQL 8, provisiona una base y un usuario de pruebas aislados con permisos para crear y eliminar tablas; las pruebas recrean el esquema. Luego configura las variables en una sesión de PowerShell:

```powershell
$env:DB_CONNECTION = 'mysql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:DB_DATABASE = 'filacero_turnos_test'
$env:DB_USERNAME = 'filacero_turnos_test'
$env:DB_PASSWORD = '<contraseña-de-pruebas>'
php artisan test
```

Inicia los workers desde sus respectivas carpetas:

```powershell
# services\turnos
php artisan queue:work database --queue=avisos --sleep=3 --max-time=3600 --memory=96

# services\notificaciones
php artisan queue:work database --queue=correos --sleep=3 --max-time=3600 --memory=96
```

Inicia `php artisan schedule:work` en Turnos y Notificaciones para vencer turnos, podar contadores y limpiar `failed_jobs`. En producción, configura Notificaciones con `MAIL_MAILER=resend`, `RESEND_API_KEY` y un dominio verificado; localmente conserva `MAIL_MAILER=log`.

## Aviso de versión

Los servicios usan Laravel 12, compatible con el PHP 8.2+ definido para el proyecto y probado en Windows con PHP 8.2 y 8.5. Las dependencias se verifican con `composer audit`.
