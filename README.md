# Sistema de Almuerzos Subsidiados SENA

Plataforma web institucional desarrollada en PHP nativo para la reserva, gestión de pagos y entrega de almuerzos subsidiados para aprendices del SENA.

---

## 1. Requisitos Previos

- **PHP**: 8.1 o superior con extensiones `pdo`, `pdo_mysql`, `curl` y `json` activadas.
- **Base de Datos**: MariaDB 10.4+ o MySQL 8.0+ (disponible en XAMPP).
- **Servidor Web**: Apache (mediante XAMPP en `htdocs/sistema_almuerzos`).

---

## 2. Configuración e Instalación

1. **Clonar o ubicar el proyecto**:
   Asegúrate de que el directorio del proyecto se encuentre en:
   ```text
   C:\xampp\htdocs\sistema_almuerzos
   ```

2. **Configuración de credenciales**:
   Copia el archivo de plantilla a tu configuración local si aún no existe:
   ```bash
   cp config/config.example.php config/config.local.php
   ```
   Ajusta los parámetros de base de datos (`host`, `dbname`, `username`, `password`) en `config/config.local.php`. Este archivo está explícitamente ignorado por Git.

   Además, define la clave secreta de firma de los QR en `config/config.local.php`:
   ```php
   $config['qr_secret'] = 'CADENA_ALEATORIA_DE_64_O_MAS_CARACTERES';
   ```
   Genera una con `bin2hex(random_bytes(32))` (64 caracteres hexadecimales). La clave
   **nunca** debe guardarse en archivos públicos ni subirse al repositorio: `config/qr.php`
   exige un mínimo de 64 caracteres y registra en `error_log` si falta o es débil.

3. **Creación e importación de la base de datos principal**:
   En el cliente de MySQL / phpMyAdmin o terminal:
   ```bash
   mysql -u root -p < database.sql
   ```

4. **Base de datos de pruebas (Obligatoria para tests)**:
   Para ejecutar la suite de pruebas sin alterar datos operativos:
   ```sql
   CREATE DATABASE IF NOT EXISTS `sena_almuerzos_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

---

## 3. Migraciones de Esquema

Las modificaciones estructurales se gestionan de forma idempotente en el directorio `/migrations`:
- Ejecución secuencial en MySQL/MariaDB:
  ```bash
  mysql -u root -p -D sena_almuerzos < migrations/001_cupos_dia_y_unicidad.sql
  mysql -u root -p -D sena_almuerzos < migrations/002_indice_expiracion.sql
  mysql -u root -p -D sena_almuerzos < migrations/003_auditoria.sql
  mysql -u root -p -D sena_almuerzos < migrations/004_qr_tokens.sql
  ```

  Nota: las migraciones `001`, `002`, `003` y `004` no incluyen `USE <base>`; se
  aplican sobre la base seleccionada en el cliente MySQL o con el flag `-D`.

### 3.1 Migracion 004 - Tokens QR firmados

`migrations/004_qr_tokens.sql` agrega a `reservas` la columna
`qr_token_hash VARCHAR(64) UNIQUE NOT NULL`. En la base de datos se almacena
**unicamente el hash SHA-256 del token**; el token firmado jamas se persiste.

La migracion es idempotente y se aplica en cuatro pasos (columna nullable,
indice unico, poblar placeholders `LEGACY`, y finalmente `NOT NULL`). Las fichas
heredadas quedan con hash placeholder y **no pueden validarse por QR**, solo por
el codigo de contingencia (`#001`).

Para aplicacion en ambas bases:
```bash
mysql -u root -p -D sena_almuerzos < migrations/004_qr_tokens.sql
mysql -u root -p -D sena_almuerzos_test < migrations/004_qr_tokens.sql
```

### 3.2 Flujo del QR firmado

1. `reservar.php` genera un token aleatorio de 32 bytes
   (`bin2hex(random_bytes(32))`) y lo firma con HMAC-SHA256 usando `qr_secret`.
2. El valor del QR es `token.firma` y se guarda en `$_SESSION`; en la base de datos
   solo se persiste `hash('sha256', $token)`.
3. El QR se dibuja en `index.php` y `pago_nequi.php` como PNG **Base64 embebido**
   (`data:image/png;base64,...`), generado por un codificador QR propio en PHP
   puro: **no usa APIs externas, ni GD, ni Composer, ni librerias de terceros**.
4. En pantalla se muestra el codigo visual `#001`; el QR contiene el valor
   criptografico, no el codigo numerico.
5. `admin_panel.php` valida el token firmado con `hash_equals()` y bloquea la fila
   con `beginTransaction()` + `SELECT ... FOR UPDATE` antes de validar o canjear.

> **Importante:** como la base de datos solo guarda el hash, el token firmado vive
> unicamente en la sesion del aprendiz. Si se pierde la sesion, el QR no puede
> reconstruirse y solo queda disponible el canje por contingencia (`#001`).


---

## 4. Ejecución de Tests Automatizados (CLI)

Los tests se ejecutan desde la línea de comandos mediante el CLI de PHP y apuntan **estrictamente** a `sena_almuerzos_test`:

```bash
# Validar concurrencia atómica de cupos
php tests/concurrencia_reservas.php

# Validar expiración perezosa a los 30 minutos
php tests/expiracion.php

# Validar el registro de auditoría y que sus fallos no rompen el flujo
php tests/auditoria.php

# Validar tokens QR firmados (HMAC), canje atomico y codigo de contingencia
php tests/qr_token.php

# Validar el flujo completo por HTTP real (login, reserva, QR, canje)
# Requiere Apache activo en XAMPP
php tests/qr_e2e_http.php
```

---

## 5. Roles y Acceso

- **Aprendiz**: Acceso general a `index.php` (reservas, pagos Nequi/Efectivo, consulta de ficha).
- **Administrador / Cocina**: Acceso a `admin_panel.php` (métrica en tiempo real, confirmación de pagos en efectivo, validación y entrega física de almuerzos).
