-- Replace each placeholder with a unique, strong password before running this file.
-- MySQL applies transaction isolation per session, not per schema. Turnos sets
-- READ COMMITTED on every Laravel connection through DB_ISOLATION_LEVEL.

CREATE DATABASE IF NOT EXISTS filacero_usuarios
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_0900_ai_ci;

CREATE DATABASE IF NOT EXISTS filacero_turnos
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_0900_ai_ci;

CREATE DATABASE IF NOT EXISTS filacero_notificaciones
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_0900_ai_ci;

CREATE USER IF NOT EXISTS 'filacero_usuarios'@'127.0.0.1'
    IDENTIFIED BY 'REPLACE_WITH_STRONG_USERS_PASSWORD';
CREATE USER IF NOT EXISTS 'filacero_turnos'@'127.0.0.1'
    IDENTIFIED BY 'REPLACE_WITH_STRONG_TURNOS_PASSWORD';
CREATE USER IF NOT EXISTS 'filacero_notificaciones'@'127.0.0.1'
    IDENTIFIED BY 'REPLACE_WITH_STRONG_NOTIFICACIONES_PASSWORD';

GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP
    ON filacero_usuarios.* TO 'filacero_usuarios'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP
    ON filacero_turnos.* TO 'filacero_turnos'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP
    ON filacero_notificaciones.* TO 'filacero_notificaciones'@'127.0.0.1';

FLUSH PRIVILEGES;
