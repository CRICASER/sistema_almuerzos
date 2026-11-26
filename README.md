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
  ```

  Nota: las migraciones `001`, `002` y `003` no incluyen `USE <base>`; se aplican
  sobre la base seleccionada en el cliente MySQL o con el flag `-D`.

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
```

---

## 5. Roles y Acceso

- **Aprendiz**: Acceso general a `index.php` (reservas, pagos Nequi/Efectivo, consulta de ficha).
- **Administrador / Cocina**: Acceso a `admin_panel.php` (métrica en tiempo real, confirmación de pagos en efectivo, validación y entrega física de almuerzos).
