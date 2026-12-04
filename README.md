# Sistema de Almuerzos Subsidiados SENA

Aplicación web institucional para la reserva, el pago simulado y la validación de almuerzos subsidiados del SENA, sede Barbosa (Santander). El proyecto conserva la lógica de negocio y la seguridad del sistema original, pero adopta una estructura limpia inspirada en [php-pds/skeleton](https://github.com/php-pds/skeleton): un único web root en `public/`, controladores y modelos fuera del alcance HTTP, vistas separadas y configuración privada.

## 1. Características principales

- Login de aprendices, cocina y administración con contraseñas hasheadas (`password_hash` / `password_verify`).
- Reserva diaria de almuerzo con control de cupos y consecutivo por fecha.
- Pago simulado en efectivo o Nequi y generación de ficha con QR firmado (HMAC-SHA256).
- Canje atómico del almuerzo desde el panel administrativo, por QR o por código de contingencia.
- Expiración automática de reservas pendientes a los 30 minutos.
- Billetera interna: solicitud de recarga con comprobante, aprobación o rechazo por administrador y pago del almuerzo con saldo.
- Panel administrativo con pestañas de escáner, caja, recargas, analítica y auditoría.
- Front Controller con pipeline de middlewares (auth -> role -> csrf), manejador global de excepciones y helpers de vista/JSON/redirección.
- Auditoría de acciones sensibles con IP y detalle.
- PWA básica (manifest, service worker y página offline).
- Suite de pruebas sin dependencia de frameworks.

## 2. Stack técnico

| Capa | Tecnología |
|---|---|
| Lenguaje | PHP 8.1+ nativo, sin Composer |
| Base de datos | MariaDB 10.4+ / MySQL 8.0+, PDO con consultas preparadas |
| Servidor | Apache 2.4 con `mod_rewrite` y `mod_headers` (o servidor embebido de PHP) |
| Frontend | HTML5 SSR, CSS3 nativo y JavaScript vanilla (IIFE) |
| Autenticación | Sesiones nativas de PHP, CSRF por token y rate limiting |
| QR | Generador propio en PHP puro con `zlib`, sin GD ni servicios externos |

No hay frameworks de frontend, CDNs ni paso de compilación de JavaScript. El CSS se compila localmente desde módulos.

## 3. Estructura del proyecto

```text
sistema_almuerzos/
├── public/                          # ÚNICO web root
│   ├── index.php                    # Front controller mínimo (BASE_PATH + cli-server)
│   ├── .htaccess                    # HTTPS, cabeceras, CSP, caché y rewrite
│   ├── assets/
│   │   ├── css/
│   │   │   ├── estilos.css          # GENERADO desde los módulos
│   │   │   └── modules/
│   │   │       ├── 01-tokens.css
│   │   │       ├── 02-components.css
│   │   │       ├── 03-auth.css
│   │   │       ├── 04-aprendiz.css
│   │   │       └── 05-admin.css
│   │   ├── img/
│   │   └── js/
│   ├── manifest.json
│   ├── sw.js
│   └── offline.html
├── app/
│   ├── Router.php                   # Front Controller: rutas, middlewares y despacho
│   ├── Middleware/
│   │   ├── AuthMiddleware.php       # Prioridad 1: sesión autenticada
│   │   ├── RoleMiddleware.php       # Prioridad 2: allowlist de roles
│   │   └── CsrfMiddleware.php       # Prioridad 3: token CSRF en POST
│   ├── Support/
│   │   ├── helpers.php              # view(), json(), redirect()
│   │   └── ExceptionHandler.php     # Manejo global de errores no controlados
│   ├── Controllers/
│   │   ├── DashboardController.php
│   │   ├── AdminPanelController.php
│   │   ├── LoginController.php
│   │   ├── RegistroController.php
│   │   ├── RestablecerController.php
│   │   ├── LogoutController.php
│   │   ├── MenuController.php
│   │   ├── PagoNequiController.php
│   │   ├── PagoEfectivoController.php
│   │   ├── FichaLiberadaController.php
│   │   ├── ReservarController.php
│   │   ├── PagarReservaSaldoController.php
│   │   ├── SolicitarRecargaController.php
│   │   ├── ProcesarRecargaController.php
│   │   ├── ProcesarPagoController.php
│   │   ├── VerComprobanteController.php
│   │   └── Api/
│   │       ├── CsrfController.php
│   │       ├── SesionController.php
│   │       ├── ReservarApiController.php
│   │       ├── CanjearController.php
│   │       ├── EstadoTiempoRealController.php
│   │       ├── AuditoriaListarController.php
│   │       └── ExportarReporteController.php
│   └── Models/
│       ├── BilleteraModel.php
│       └── ReservaModel.php
├── views/
│   ├── auth/
│   │   ├── login.php
│   │   ├── registro.php
│   │   └── restablecer.php
│   ├── aprendiz/
│   │   ├── dashboard.php
│   │   ├── menu.php
│   │   ├── pago_nequi.php
│   │   ├── pago_efectivo.php
│   │   └── ficha_liberada.php
│   ├── admin/
│   │   └── panel.php
│   └── partials/
│       ├── flash.php
│       └── sidebar.php
├── config/
│   ├── config.example.php
│   ├── database.php
│   ├── seguridad.php
│   ├── auditoria.php
│   ├── reservas.php
│   ├── qr.php
│   ├── qr_generator.php
│   └── rate_limit.php
├── storage/
│   └── uploads/
│       ├── .htaccess
│       └── comprobantes/
├── migrations/
│   ├── 001_cupos_dia_y_unicidad.sql
│   ├── 002_indice_expiracion.sql
│   ├── 003_auditoria.sql
│   ├── 004_qr_tokens.sql
│   ├── 005_refactor_schema.sql
│   ├── 006_fix_enum_liberado.sql
│   ├── 007_billetera_interna.sql
│   ├── 008_comprobantes_recarga.sql
│   └── 009_hash_comprobantes.sql
├── scripts/
│   └── build_css.php
├── tests/
│   ├── test_billetera.php
│   ├── qr_token.php
│   ├── expiracion.php
│   ├── test_api_v1.php
│   ├── concurrencia_reservas.php
│   ├── auditoria.php
│   ├── qr_e2e_http.php
│   └── ui_guard.mjs
├── database.sql
├── AGENTS.md
└── README.md
```

`config/`, `app/`, `views/`, `storage/`, `migrations/`, `tests/` y `scripts/` nunca deben publicarse por HTTP. El front controller y `public/.htaccess` lo impiden.

## 4. Rutas retrocompatibles

Todas las URL históricas siguen funcionando a través de `public/index.php` y `app/Router.php`:

| Ruta | Controlador / destino |
|---|---|
| `/`, `/index.php` | Panel del aprendiz |
| `/login`, `/login.php` | Login |
| `/registro`, `/registro.php` | Registro de aprendices |
| `/restablecer`, `/restablecer.php` | Vista informativa de recuperación |
| `/logout`, `/logout.php` | Cierre de sesión |
| `/menu.php` | Menú del día |
| `/pago_nequi.php` | Pago por Nequi |
| `/pago_efectivo.php` | Pago en efectivo |
| `/ficha_liberada.php` | Ficha liberada por expiración |
| `/reservar.php` | Crear reserva (POST) |
| `/pagar_reserva_saldo.php` | Pagar reserva con saldo (POST) |
| `/solicitar_recarga.php` | Solicitar recarga (POST) |
| `/procesar_recarga.php` | Aprobar o rechazar recarga (POST) |
| `/procesar_pago.php` | Procesar pago del almuerzo (POST) |
| `/ver_comprobante.php` | Visor privado de comprobantes |
| `/admin`, `/admin_panel.php` | Panel administrativo |
| `/api/v1/csrf.php` | Token CSRF |
| `/api/v1/sesion.php` | Sesión actual |
| `/api/v1/reservar.php` | Reserva vía API |
| `/api/v1/canjear.php` | Canje vía API |
| `/api/v1/estado_tiempo_real.php` | Estado en tiempo real |
| `/api/v1/auditoria_listar.php` | Listado de auditoría |
| `/api/v1/exportar_reporte.php` | Exportación de reportes |

La API v1 también acepta sus variantes sin `.php` (`/api/v1/csrf`, etc.). Cualquier otra ruta devuelve un 404 limpio, sin trazas ni rutas internas.

La URL base se calcula en `public/index.php` como `BASE_PATH`; todas las vistas y controladores resuelven archivos y estáticos con ella.

### 4.1 Pipeline de middlewares (Etapa 2)

Cada ruta de `app/Router.php` declara `['controlador' => ..., 'middlewares' => [...]]`. Antes de incluir el controlador, el Router ordena de forma determinista los middlewares por prioridad, sin importar el orden en que se declaren:

| Prioridad | Middleware | Responsabilidad |
|---|---|---|
| 1 | `AuthMiddleware` | Exige `$_SESSION['id_usuario']`; API responde `401 UNAUTHORIZED`, web redirige a `/login.php` |
| 2 | `RoleMiddleware` | Allowlist de roles (`role:aprendiz`, `role:cocina,administrador`); API responde `403 FORBIDDEN`, web redirige al panel correspondiente |
| 3 | `CsrfMiddleware` | Solo POST; API valida `X-CSRF-Token` o `csrf_token` y responde `403 INVALID_CSRF`; web delega en `csrf_verificar()` |

El orden garantiza que una petición sin sesión reciba `401` antes que un `403` por CSRF. `ExceptionHandler` captura cualquier `Throwable` no controlado: en `/api/v1/*` devuelve JSON `500 SERVER_ERROR` sin detalles internos; en web registra el error, guarda un flash seguro y redirige a `/login.php` o `/index.php`.

Los controladores usan los helpers de `app/Support/helpers.php`: `view()` (render con `EXTR_SKIP`), `json()` (cabecera JSON + código + salida) y `redirect()` (Location + `exit`).

## 5. Seguridad implementada

- **PDO preparado:** `ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`; nunca se concatenan datos en SQL.
- **CSRF:** token por sesión comprobado con `hash_equals` en todas las mutaciones POST. La API acepta `X-CSRF-Token` o el campo del formulario.
- **XSS:** toda salida dinámica pasa por `e()` (`htmlspecialchars` con `ENT_QUOTES` y UTF-8).
- **Sesiones:** `HttpOnly`, `SameSite=Lax` y `Secure` en HTTPS; regeneración de ID al iniciar sesión; cierre por inactividad.
- **Roles:** controles en servidor para aprendiz, cocina y administrador; los endpoints de aprobación exigen rol administrador.
- **Rate limiting:** 5 intentos fallidos por ventana de 10 minutos, por IP y documento, con archivos JSON bloqueados y política fail-open.
- **Uploads privados:** comprobantes en `storage/uploads/comprobantes/`, fuera del web root, validados por MIME real y tamaño; se sirven solo por el visor autenticado.
- **QR:** token aleatorio de 32 bytes firmado con HMAC-SHA256; en la base solo se guarda su hash. El canje bloquea filas con `FOR UPDATE` y exige estado `pagado`.
- **CSP y cabeceras:** `public/.htaccess` aplica `default-src 'self'`, `object-src 'none'`, `frame-ancestors 'self'` y cabeceras anti-sniffing, anti-clickjacking y de referrer. Se conserva `'unsafe-inline'` para los estilos y scripts heredados mientras se migran a clases y `addEventListener`; no hay CDNs.
- **Anti-IDOR:** el visor de comprobantes valida sesión, rol y propiedad de la recarga; las rutas internas se resuelven con `basename` y `realpath`.

## 6. Base de datos

El esquema base está en `database.sql`. Las migraciones completan el esquema en instalaciones existentes:

| Migración | Contenido |
|---|---|
| 001 | Tabla `cupos_dia`, columna generada de reserva activa e índices únicos |
| 002 | Índice de expiración de reservas |
| 003 | Tabla `auditoria` |
| 004 | Columna `qr_token_hash` (histórica) |
| 005 | Alineación del esquema (`consecutivo`, `created_at`, etc.) |
| 006 | Reconciliación del `ENUM` de estado |
| 007 | Billetera interna (`saldo_cop` y `recargas_saldo`) |
| 008 | Ruta del comprobante de recarga |
| 009 | Hash SHA-256 del comprobante |

Las migraciones 007, 008 y 009 son idempotentes.

## 7. Instalación local

### 7.1 Requisitos

- PHP 8.1+ con `pdo_mysql`, `mbstring`, `json`, `zlib` y `curl`.
- MariaDB 10.4+ o MySQL 8.0+.
- Apache 2.4 con `mod_rewrite` y `mod_headers` (opcional si se usa el servidor embebido).
- Node.js 18+ solo para la verificación visual con Playwright.

### 7.2 Pasos

1. Copia la configuración de ejemplo:

   ```bash
   cp config/config.example.php config/config.local.php
   ```

2. Ajusta las credenciales de `db`, la zona horaria y `app.entorno`. En local, `app.entorno` debe ser `local` para habilitar la base de pruebas.

3. Genera la clave de firma QR (64 caracteres hexadecimales) y cópiala en `qr_secret`:

   ```bash
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   ```

4. Crea e importa la base de datos:

   ```bash
   mysql -u root -p < database.sql
   ```

5. En instalaciones existentes aplica las migraciones que falten:

   ```bash
   mysql -u root -p -D sena_almuerzos < migrations/007_billetera_interna.sql
   mysql -u root -p -D sena_almuerzos < migrations/008_comprobantes_recarga.sql
   mysql -u root -p -D sena_almuerzos < migrations/009_hash_comprobantes.sql
   ```

6. Asegura permisos de escritura para el servidor web en:

   - `storage/uploads/comprobantes/`
   - El directorio temporal usado por el rate limiting

7. Arranca el servidor embebido desde la raíz del proyecto:

   ```bash
   php -S 127.0.0.1:8099 -t public public/index.php
   ```

   Abre `http://127.0.0.1:8099/login.php`.

En Apache, el `DocumentRoot` del VirtualHost debe apuntar a `public/` y `AllowOverride` debe permitir las reglas de `.htaccess`. No publiques la raíz del proyecto.

## 8. Compilación del CSS

`public/assets/css/estilos.css` es un archivo generado. No lo edites directamente: modifica los módulos de `public/assets/css/modules/` y ejecuta:

```bash
php scripts/build_css.php
```

El script concatena los módulos en orden y escribe el marcador de generación. Las vistas referencian el CSS con el helper `asset()`, que añade `?v=<filemtime>` para invalidar caché.

## 9. Pruebas

### 9.1 Prueba de la billetera (sin MySQL)

```bash
php tests/test_billetera.php
```

Resultado esperado: **16 pruebas ejecutadas, 0 fallos**. No requiere conexión a la base de datos.

### 9.2 Otras suites

```bash
php tests/qr_token.php
php tests/expiracion.php
php tests/test_api_v1.php
php tests/concurrencia_reservas.php
php tests/auditoria.php
php tests/qr_e2e_http.php
node tests/ui_guard.mjs
```

- `qr_token.php`, `expiracion.php`, `test_api_v1.php`, `concurrencia_reservas.php`, `auditoria.php` y `qr_e2e_http.php` requieren la base de pruebas `sena_almuerzos_test` y, las suites HTTP, un servidor local activo.
- `ui_guard.mjs` revisa las vistas públicas en 5 viewports. Si se definen `GUARD_USER` y `GUARD_PASS` de una cuenta administradora, también audita las tablas del panel.

### 9.3 Base de pruebas

Las suites CLI se niegan a ejecutarse si la conexión no apunta a `sena_almuerzos_test`. Crea la base y carga el esquema sin datos de producción:

```bash
mysql -u root -p -e "CREATE DATABASE sena_almuerzos_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysqldump -u root -p --no-data sena_almuerzos > /tmp/esquema.sql
mysql -u root -p sena_almuerzos_test < /tmp/esquema.sql
```

## 10. Despliegue en producción

1. Publica el proyecto completo en el servidor y configura el VirtualHost con `DocumentRoot` en `public/`.
2. Copia `config/config.example.php` a `config/config.local.php`, define credenciales reales, `app.entorno = 'produccion'`, un `qr_secret` único y `codigo_registro` vacío para cerrar el autorregistro.
3. Importa el esquema y aplica las migraciones pendientes.
4. Habilita `mod_rewrite` y `mod_headers`; el `.htaccess` fuerza HTTPS y aplica la CSP.
5. Verifica que `storage/uploads/comprobantes/` no sea accesible por URL directa y que tenga permisos de escritura solo para el usuario del servidor.
6. Configura HTTPS con un certificado válido y revisa los logs de Apache/PHP.
7. Nunca versiones `config/config.local.php` ni los comprobantes subidos.

## 11. Limitaciones conocidas

- El pago (Nequi y efectivo) es simulado: no se integra con una pasarela real.
- La recuperación de contraseña no está implementada; `/restablecer.php` es una vista informativa.
- El rate limiting usa archivos locales del servidor, no un almacén distribuido.
- La CSP mantiene `'unsafe-inline'` para los estilos y scripts heredados; eliminarlo requiere migrar esos bloques a archivos y clases.
- No se incluye HSTS porque depende del dominio y la configuración TLS de cada despliegue.

## 12. Documentación relacionada

- `AGENTS.md`: reglas invariantes, esquema exacto, rutas y definición de terminado.
- `.agents/skills/sena-frontend-ui/SKILL.md`: convenciones de interfaz, accesibilidad y verificación visual.

