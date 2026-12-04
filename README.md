# Sistema de Gestión y Validación de Almuerzos Subsidiados

**SENA — Barbosa, Santander** · Bienestar al Aprendiz

Plataforma web institucional para reservar, pagar y validar almuerzos subsidiados de **$2.000 COP**. Sustituye la fila presencial por una ficha digital con código y QR firmado, controla el cupo diario y deja trazabilidad de cada movimiento.

---

## 1. Descripción del Proyecto

El sistema cubre el ciclo completo del apoyo alimentario:

1. El aprendiz se autentica en `login.php` con su documento y contraseña.
2. En `index.php` consulta los cupos del día y solicita una ficha. `reservar.php` la crea en estado `pendiente` dentro de una transacción que descuenta el cupo y asigna el consecutivo.
3. El pago se realiza desde `pago_efectivo.php` o `pago_nequi.php`. Ambos formularios envían a `procesar_pago.php`, que valida la pertenencia de la ficha, el estado y la ventana de pago de 30 minutos, y la marca como `pagado`.
4. Con la ficha pagada, `index.php` y `pago_nequi.php` muestran el QR firmado y el código visual (`#001`).
5. Cocina o administración ingresan a `admin_panel.php` para validar y canjear el QR o el código de contingencia. El canje es atómico y queda auditado.
6. Si el pago no ocurre dentro de la ventana configurada, `config/reservas.php` libera la ficha de forma perezosa al inicio de las vistas principales.

> **Importante:** el pago es **simulado**. No existe pasarela real de Nequi ni de efectivo: el formulario solo confirma la ficha contra la base de datos. La selección de método es parte de la interfaz.

La **billetera interna** añade saldo a favor en COP. El aprendiz solicita una recarga (Nequi o efectivo en caja), el administrador la aprueba o rechaza, y con saldo suficiente puede reservar y pagar el almuerzo en una sola transacción, recibiendo la ficha pagada y su QR de inmediato.

### 1.1 Roles del sistema

| Rol | Punto de entrada | Funciones implementadas |
|---|---|---|
| **Aprendiz** | `login.php` → `index.php` | Consultar cupos, reservar ficha, pagar (simulado), ver y presentar el QR o el código de ficha. |
| **Cocina** | `login.php` → `admin_panel.php` | Validar QR o código, canjear fichas, consultar métricas del día y el historial de auditoría. |
| **Administrador** | `login.php` → `admin_panel.php` | Las mismas funciones del panel que cocina, más la aprobación o rechazo de recargas de saldo. El rol se controla en la base de datos y en el endpoint `procesar_recarga.php`. |

El autorregistro (`registro.php`) solo está habilitado cuando existe un `codigo_registro` institucional **real** configurado. Si la clave está vacía o conserva el placeholder de plantilla `CAMBIA_ESTE`, el registro público queda cerrado y el formulario no se muestra. El módulo `restablecer.php` existe como vista, pero está marcado **en construcción**: no hay recuperación de contraseña implementada.

---

## 2. Arquitectura y Stack Tecnológico

| Capa | Tecnología | Detalle |
|---|---|---|
| Backend | **PHP 8.1+** nativo | Sin framework ni Composer; módulos propios en `config/` y `models/`. |
| Base de datos | **MariaDB 10.4+ / MySQL 8.0+** (InnoDB) | Acceso exclusivo mediante **PDO** con sentencias preparadas. |
| Frontend | **CSS3 nativo modular + Vanilla JS (IIFE)** | Módulos en `assets/css/modules/` compilados a `assets/css/estilos.css`; JS por pantalla en `assets/js/`. Sin framework, sin CDNs y sin paso de build de JS. |
| Servidor web | **Apache 2.4** | `.htaccess` en la raíz y en `uploads/` para seguridad, rewrite y caché. |
| QR | **PHP puro + zlib** | Codificador propio en `config/qr_generator.php`; sin GD, sin APIs externas y sin dependencias de terceros. |
| Sesiones | Sesiones nativas de PHP | Cookies `HttpOnly`, `SameSite=Lax` y `Secure` automático sobre HTTPS. |

La aplicación combina dos modos de entrega:

- **Vistas PHP renderizadas en servidor** para el flujo institucional (login, reserva, pago, panel administrativo).
- **API REST JSON v1** (`api/v1/`) para el flujo institucional: `csrf.php`, `sesion.php`, `reservar.php` y `canjear.php`. La API reutiliza la misma sesión y el mismo token CSRF.

### 2.1 Estructura del repositorio

```text
sistema_almuerzos/
├── index.php                 # Panel del aprendiz: cupos, ficha y QR
├── login.php                 # Autenticación y rate limiting
├── registro.php              # Autorregistro con código institucional
├── restablecer.php           # Vista de recuperación (en construcción)
├── reservar.php              # Creación transaccional de la reserva
├── solicitar_recarga.php     # POST: solicitud de recarga de saldo (aprendiz)
├── procesar_recarga.php      # POST: aprobar/rechazar recarga (administrador)
├── ver_comprobante.php       # Visor privado: sesión, rol/propiedad y anti-traversal
├── uploads/                  # Comprobantes privados; .htaccess niega acceso directo
├── pago_efectivo.php         # Formulario de pago en efectivo (simulado)
├── pago_nequi.php            # Formulario de pago Nequi (simulado)
├── procesar_pago.php         # Confirma el pago y aplica expiración
├── ficha_liberada.php        # Aviso de ficha vencida
├── admin_panel.php           # Panel de cocina/administración
├── logout.php
├── menu.php                  # Vista "Menú del Día"
├── views/partials/
│   ├── sidebar.php           # Navegación compartida (require_once en todas las vistas)
│   └── flash.php             # Banner de alertas desde $_SESSION['flash']
├── assets/
│   ├── css/
│   │   ├── estilos.css       # GENERADO: no editar a mano
│   │   └── modules/
│   │       ├── 01-tokens.css
│   │       ├── 02-components.css
│   │       ├── 03-auth.css
│   │       ├── 04-aprendiz.css
│   │       └── 05-admin.css
│   └── img/cuchara.png
├── scripts/
│   └── build_css.php         # Concatena módulos -> estilos.css (sin BOM, LOCK_EX)
├── api/v1/
│   ├── csrf.php              # Bootstrap del token CSRF
│   ├── sesion.php            # Estado de la sesión para el JS
│   ├── reservar.php          # POST: crear reserva (solo aprendiz)
│   └── canjear.php           # POST: canjear QR (cocina/administrador)
├── config/
│   ├── seguridad.php         # Sesión segura, CSRF y cabeceras de origen
│   ├── database.php          # Conexión PDO y zona horaria
│   ├── reservas.php          # Expiración perezosa de fichas
│   ├── auditoria.php         # Registro no bloqueante de acciones
│   ├── qr.php                # Token y firma HMAC-SHA256
│   ├── qr_generator.php      # Codificador QR y PNG nativo
│   ├── rate_limit.php        # Rate limiting anti-fuerza bruta
│   └── config.example.php    # Plantilla de configuración local
├── models/ReservaModel.php   # Persistencia transaccional de reservas
├── models/BilleteraModel.php # Saldo, recargas y cobro atómico del almuerzo
├── migrations/               # 001 a 009 (ver sección 2.3)
├── tests/                    # Suites CLI y E2E (incluye test_billetera.php)
├── database.sql              # Esquema base: usuarios, reservas y recargas_saldo
├── .htaccess                 # Blindaje Apache de la raíz
└── README.md
```

### 2.2 Modelo de datos

- **`usuarios`**: documento único, nombre, ficha, programa, jornada, `password_hash`, `saldo_cop` (entero COP, nunca negativo), rol (`aprendiz`, `cocina`, `administrador`) y estado (`activo`/`inactivo`).
- **`reservas`**: usuario, fecha, estado (`pendiente`, `pagado`, `entregado`, `cancelado`, `liberado`), código de ficha, `qr_token_hash` y marcas de creación. La columna generada `usuario_reserva_activa` impide dos reservas activas del mismo usuario en la misma fecha.
- **`recargas_saldo`**: solicitud de recarga con monto, método (`nequi`/`efectivo`), referencia opcional, `comprobante_ruta` opcional, `comprobante_hash` SHA-256 opcional, estado (`pendiente`/`aprobada`/`rechazada`), administrador aprobador y marcas de creación/procesamiento. Los estados y montos se validan en el modelo; la aprobación se ejecuta con bloqueo `FOR UPDATE`; el hash evita reutilizar el mismo comprobante en solicitudes pendientes/aprobadas.
- **`cupos_dia`**: cupos disponibles y último consecutivo por fecha; es la fila que se bloquea con `FOR UPDATE` al reservar.
- **`auditoria`**: usuario u operador, acción, detalle, IP y fecha.

### 2.3 Migraciones

| Archivo | Propósito |
|---|---|
| `001_cupos_dia_y_unicidad.sql` | Crea `cupos_dia`, la columna generada de reserva activa y los índices únicos por fecha/código y fecha/usuario. |
| `002_indice_expiracion.sql` | Índice `idx_estado_fecha_creacion` para la expiración perezosa. |
| `003_auditoria.sql` | Crea la tabla `auditoria` (usuario, acción, detalle, IP, fecha). |
| `004_qr_tokens.sql` | Incorporación histórica de `qr_token_hash`. **`database.sql` ya crea esta columna**; aplica 004 solo sobre bases antiguas que aún no la tengan. |
| `005_refactor_schema.sql` | Alinea el esquema con `consecutivo`, `created_at` y columnas de auditoría; es idempotente. |
| `006_fix_enum_liberado.sql` | Reconciliación del `ENUM` de estado para incluir `liberado`. |
| `007_billetera_interna.sql` | Agrega `usuarios.saldo_cop` y crea `recargas_saldo` con sus índices y llaves foráneas. Es idempotente. |
| `008_comprobantes_recarga.sql` | Agrega `recargas_saldo.comprobante_ruta` para el pantallazo privado. Es idempotente y no incluye `USE`. |
| `009_hash_comprobantes.sql` | Agrega `recargas_saldo.comprobante_hash CHAR(64)` con índice único para deduplicar comprobantes reutilizados. Es idempotente y no incluye `USE`. |

---

## 3. Controles de Seguridad Implementados (AppSec)

### 3.1 Tokens QR firmados y almacenamiento del hash

- `reservar.php` genera un token opaco de **32 bytes** con `random_bytes(32)` (64 caracteres hexadecimales).
- El token se firma con **HMAC-SHA256** usando `qr_secret`, que vive únicamente en `config/config.local.php`. El valor del QR es `<token>.<firma>`.
- En la base de datos **nunca** se guarda el token ni el QR: solo `hash('sha256', $token)` en `qr_token_hash` (columna `UNIQUE`).
- La validación recalcula la firma y la compara con `hash_equals()`, en tiempo constante. Un QR manipulado se rechaza antes de consultar la base de datos.
- El PNG se construye **byte a byte** en `config/qr_generator.php` con `zlib`/`gzcompress` y CRC32, sin GD, sin Composer, sin APIs externas y sin librerías de terceros. En `index.php` se renderiza a escala 4, lo que produce **228×228 px** para el QR de versión 8 (49 módulos + borde de 4, a 4 px por módulo). `pago_nequi.php` usa escala 8 para pantalla.
- El valor firmado vive en la sesión del aprendiz y solo mientras la ficha es válida. Si la sesión se pierde, no puede reconstruirse desde la base de datos; en ese caso se usa el **código de contingencia** (`#001`). Las fichas heredadas con hash `LEGACY...` tampoco pueden validarse por QR.

### 3.2 Concurrencia y canje atómico

- La creación de reservas en `models/ReservaModel.php` y el canje en `admin_panel.php` se ejecutan con `beginTransaction()`.
- La fila de `cupos_dia` y la reserva se bloquean con `SELECT ... FOR UPDATE` antes de decidir, lo que serializa dos peticiones simultáneas y evita sobreventa o doble entrega.
- Los índices `UNIQUE` (`qr_token_hash`, `fecha` + `codigo_ficha`, `fecha` + reserva activa) actúan como red de seguridad a nivel de base de datos.
- El canje exige `estado = 'pagado'` en el `UPDATE` y comprueba `rowCount()`. Un segundo intento devuelve el mensaje de doble canje.
- `reservar.php` también soporta la API v1 (`api/v1/reservar.php`), que responde `409 ALREADY_RESERVED` o `409 NO_CUPOS` según el caso.

### 3.3 CSRF, XSS, inyección SQL, IDOR y privilegios

| Control | Implementación |
|---|---|
| **CSRF** | `csrf_verificar()` en `config/seguridad.php` valida `hash_equals()` sobre el token de sesión y además revisa `Sec-Fetch-Site` y `Origin`. Se regenera el token al iniciar sesión. La API acepta `X-CSRF-Token` o el campo del cuerpo. |
| **XSS** | Los datos de usuario (nombres, documentos, códigos de ficha y mensajes flash) se imprimen con `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`. El atributo `value` del panel también se escapa. |
| **Inyección SQL** | PDO con sentencias preparadas y `PDO::ATTR_EMULATE_PREPARES => false`. La búsqueda del panel enlaza sus parámetros, incluido el `LIKE`. |
| **IDOR** | `procesar_pago.php` carga la reserva filtrando por `id` **y** `id_usuario` de la sesión; `index.php` y `admin_panel.php` derivan el usuario de la sesión, nunca de un parámetro. |
| **Escalada de privilegios** | `admin_panel.php` exige rol `cocina` o `administrador`; `api/v1/reservar.php` exige `aprendiz`; `api/v1/canjear.php` exige `cocina` o `administrador`. Las rutas protegidas redirigen a `login.php` sin sesión. |

### 3.4 Blindaje de producción

#### Registro público cerrado por defecto

`registro.php` lee `app.codigo_registro`. Si está vacío, el formulario no se muestra y todo `POST` se rechaza. Si está configurado, el código se compara con `hash_equals()` para evitar fugas por temporización.

#### Rate limiting anti-fuerza bruta

`config/rate_limit.php` implementa un limitador por archivos JSON atómicos:

- Archivos en `sys_get_temp_dir()` con el prefijo `sena_almuerzos_rl_` y un hash SHA-256 de la clave en el nombre (nunca el documento en claro).
- Ciclo leer → modificar → escribir protegido con `fopen(..., 'c+')` y `flock($handle, LOCK_EX)`, lo que elimina la carrera entre peticiones simultáneas.
- Un archivo ausente, vacío o con JSON corrupto se interpreta como **cero intentos** y se sobrescribe; nunca lanza una excepción que rompa el login.
- Si el archivo no puede abrirse o bloquearse, el limitador **deja pasar** la petición (fail-open) y registra el problema en `error_log`: se prioriza no dejar el acceso fuera de servicio.
- Claves: `login` = `REMOTE_ADDR | documento`; `registro` = `REMOTE_ADDR`.
- Umbral: **5 intentos fallidos por ventana de 600 segundos**. Al alcanzarlo, la vista muestra los minutos restantes calculados con `ceil($espera_seg / 60)`.
- Login correcto y registro exitoso limpian el contador.

La IP se toma **siempre** de `$_SERVER['REMOTE_ADDR']`. No se confía en `X-Forwarded-For` porque el cliente puede falsificarla y evadir el bloqueo. Detrás de un proxy inverso se limitaría la IP del proxy; habilitar la IP real exigiría una lista explícita de proxies de confianza.

#### Aislamiento de secretos

- Las credenciales y `qr_secret` viven en `config/config.local.php`, ignorado por Git.
- `config/qr.php` rechaza el placeholder de `config.example.php` y exige una clave de al menos 64 caracteres; registra el problema en el log sin exponer la clave.
- `.htaccess` bloquea por HTTP los directorios `config`, `migrations`, `models`, `tests`, `backups` y `.git`, y la descarga de archivos `.env`, `.ini`, `.log`, `.sql`, `.bak`, `.old`, `.sh`, `.lock`, `.yml`, `.yaml` y `.md`.

#### Cabeceras HTTP y cookies

- `.htaccess` aplica `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN` y `Referrer-Policy: strict-origin-when-cross-origin`.
- Fuerza HTTPS con `mod_rewrite` salvo en `localhost` y `127.0.0.1`, para no romper el entorno local.
- `config/seguridad.php` activa `session.use_strict_mode`, `session.use_only_cookies`, `HttpOnly`, `SameSite=Lax` y `Secure` automático cuando detecta HTTPS.
- Cierre de sesión por 30 minutos de inactividad y rotación del identificador cada 15 minutos en sesiones autenticadas.
- `session_regenerate_id(true)` al iniciar sesión y regeneración del token CSRF.

#### Contraseñas y trazabilidad

- `password_hash()` con `PASSWORD_BCRYPT` en el registro y `password_verify()` en el login.
- Rehash automático con `password_needs_rehash()` cuando cambia el algoritmo o el costo.
- `registrar_auditoria()` guarda acciones sensibles (`INICIO_SESION`, `REGISTRO`, `RESERVA`, `PAGO`, `QR_CANJEADO`, `CIERRE_SESION`, etc.) con IP y detalle. Si el `INSERT` falla, el error se silencia y el flujo del usuario continúa.
- Los errores de conexión y de pago se registran en `error_log`; al usuario se le muestra un mensaje genérico, sin credenciales ni trazas.

### 3.5 Limitaciones conocidas

- No hay recuperación de contraseña: `restablecer.php` es solo una vista informativa.
- El pago es simulado; no se integra con una pasarela real ni concilia transacciones externas.
- El limitador es local al servidor (archivos en el directorio temporal). En un despliegue con varios nodos, cada nodo mantiene su propio contador.
- La aplicación no define CSP ni HSTS; si se requieren, deben configurarse en Apache.
- El QR solo puede mostrarse en la sesión que creó la ficha; la contingencia cubre la pérdida de sesión.

### 3.6 Billetera interna (saldo a favor)

- **Montos:** enteros COP entre `$2.000` y `$100.000`, múltiplos de `$1.000`; máximo **3** solicitudes pendientes por aprendiz. Se validan en `BilleteraModel::validarMonto()` y `solicitarRecarga()`.
- **Solicitud:** `solicitar_recarga.php` exige POST, CSRF y rol `aprendiz`. El usuario sale de la sesión, nunca de un parámetro. La referencia es opcional y se limita a 100 caracteres.
- **Comprobante:** el pantallazo es opcional, máximo **2 MB**, y solo se aceptan JPG, PNG o WebP verificados con `finfo_file()` y `getimagesize()`. Se guarda con nombre aleatorio `bin2hex(random_bytes(16))` en `uploads/comprobantes/`; si falla la inserción en BD, el archivo se elimina. `uploads/.htaccess` niega el acceso directo y desactiva PHP/CGI. Antes de mover el archivo se calcula `hash_file('sha256', ...)`; si el hash ya existe en una recarga `pendiente` o `aprobada`, la solicitud se rechaza con un error genérico de comprobante reutilizado.
- **Visor:** `ver_comprobante.php` exige sesión y permite la imagen solo al rol `administrador` o al propietario de la recarga (anti-IDOR). Valida `basename()`, resuelve `realpath()` dentro de `uploads/comprobantes/` y sirve con `nosniff`, `Content-Disposition: inline` y `Content-Type` detectado.
- **Aprobación:** `procesar_recarga.php` exige POST, CSRF y rol `administrador` (cocina no puede aprobar). `procesarRecarga()` bloquea la recarga con `FOR UPDATE`, exige estado `pendiente`, bloquea la fila del usuario y acredita el saldo con un `UPDATE` explícito; el `UPDATE ... WHERE estado = 'pendiente'` y `rowCount()` impiden la doble aprobación. El rechazo no toca el saldo.
- **Pago del almuerzo:** con `usar_saldo=1`, `reservar.php` descuenta `$2.000` dentro de la misma transacción que bloquea cupos e inserta la reserva. La ficha nace `pagado`, el QR firmado se muestra de inmediato y un saldo insuficiente devuelve `402` sin crear la reserva. La API v1 acepta `usar_saldo` y responde `402 INSUFFICIENT_BALANCE`; `ReservaModel` aplica la misma opción.
- **Saldo negativo:** `descontarSaldoAlmuerzo()` exige transacción activa, bloquea al usuario, calcula el nuevo saldo y ejecuta `UPDATE ... WHERE saldo_cop >= :costo`; si no hay saldo suficiente lanza `402` y no descuenta nada.
- **Auditoría:** `RECARGA_APROBADA`, `RECARGA_RECHAZADA` y `PAGO_CON_SALDO` se registran con `registrar_auditoria()`. Como el resto del sistema, la auditoría no bloquea el flujo si falla.
- **Alcance:** las recargas son un registro interno; no hay pasarela Nequi real ni conciliación bancaria. El administrador verifica el pago antes de aprobar.

---

## 4. Suite de Pruebas Automatizadas

Las pruebas se ejecutan desde la raíz del proyecto, con el CLI de PHP en el `PATH`.

### 4.1 Requisitos

1. `config/config.local.php` con credenciales válidas de MariaDB/MySQL.
2. Base de datos **`sena_almuerzos_test`** creada y con el esquema completo (tablas `usuarios`, `reservas`, `cupos_dia`, `auditoria`, `recargas_saldo` y migraciones aplicadas).
3. Para las suites HTTP, Apache activo y el proyecto accesible en `http://127.0.0.1/sistema_almuerzos`.
4. `qr_secret` configurado: `tests/qr_token.php` firma y valida tokens reales.

Las suites CLI se niegan a ejecutarse si la conexión no apunta a `sena_almuerzos_test`; no tocan la base operativa. La excepción es `tests/test_billetera.php`, que no abre conexión y puede ejecutarse sin MySQL.

### 4.2 Comandos principales

```bash
# Tokens QR firmados, manipulación, PNG, persistencia del hash y canje atómico
php tests/qr_token.php

# Expiración perezosa de reservas pendientes a los 30 minutos
php tests/expiracion.php

# Suite E2E de la API v1 (requiere Apache en el puerto 80)
php tests/test_api_v1.php

# Billetera interna: validaciones, firmas, atomicidad e integración (sin MySQL)
php tests/test_billetera.php
```

- **`tests/qr_token.php`**: **49 aserciones**. Cubre formato y firma HMAC-SHA256, detección de QR manipulado, normalización del código de contingencia, dimensiones y firma del PNG, comprobación de que la base guarda solo el hash, canje atómico con `FOR UPDATE`, bloqueo del doble canje y canje por código.
- **`tests/expiracion.php`**: verifica que una reserva `pendiente` de hace 31 minutos pasa a `liberado` y que una de hace 10 minutos permanece `pendiente`.
- **`tests/test_api_v1.php`**: ejecuta la API real por HTTP con cURL. Comprueba reserva exitosa (`201`), reserva duplicada (`409 ALREADY_RESERVED`), canje por cocina (`200`), doble canje (`409 ALREADY_REDEEMED`) y token manipulado (`422 INVALID_SIGNATURE`). Inyecta sesiones PHP en el directorio de sesiones de Apache y requiere que `app.entorno` sea `local`.
- **`tests/test_billetera.php`**: **13 grupos de aserciones** sin conexión a MySQL. Verifica montos, métodos, estados, saldo insuficiente, prevención de saldo negativo, firmas de los métodos, presencia de transacciones/`FOR UPDATE`/consultas preparadas, integración con `ReservaModel` y `reservar.php`, CSRF y roles de los endpoints, UI de aprendiz/administrador, validación de comprobantes (MIME, tamaño y ruta), anti-IDOR/path traversal del visor, reglas de `uploads/.htaccess`, migraciones 007/008 y `php -l` de los archivos modificados.

### 4.3 Otras suites disponibles

```bash
php tests/concurrencia_reservas.php   # 50 peticiones concurrentes reales
php tests/auditoria.php               # integridad de auditoría y blindaje IDOR
php tests/qr_e2e_http.php             # flujo HTTP completo: login, reserva, QR y canje
```

`concurrencia_reservas.php` y `qr_e2e_http.php` dependen de Apache y de rutas/credenciales locales; revisa sus constantes antes de ejecutarlos. `auditoria.php` prueba además que un fallo de auditoría no interrumpe el flujo.

---

## 5. Guía de Instalación Local (XAMPP) y Despliegue en Producción

### 5.1 Requisitos

- **PHP 8.1+** con extensiones `pdo_mysql`, `mbstring`, `json`, `zlib` y `curl` (esta última para las suites HTTP). No se requiere GD ni Composer.
- **Apache 2.4** con `mod_rewrite` y `mod_headers`.
- **MariaDB 10.4+** o **MySQL 8.0+**.
- **Node.js 18+** solo para ejecutar `tests/ui_guard.mjs` (Playwright). No hay build de frontend.

### 5.2 Instalación local en XAMPP

1. Instala XAMPP e inicia **Apache** y **MySQL** desde el panel de control.
2. Copia el proyecto en:

   ```text
   C:\xampp\htdocs\sistema_almuerzos
   ```

3. Crea la configuración local a partir de la plantilla:

   ```bash
   copy config\config.example.php config\config.local.php
   ```

   Ajusta `db.host`, `db.dbname`, `db.username` y `db.password`. Mantén `app.timezone` en `America/Bogota` y `app.entorno` en `local` para habilitar la base de pruebas. Define `app.tiempo_expiracion_min` (30 por defecto) y `app.codigo_registro` (déjalo vacío para cerrar el autorregistro).

4. Genera la clave de firma QR y cópiala en `qr_secret`:

   ```bash
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   ```

   Debe ser una cadena hexadecimal de 64 caracteres. No uses el placeholder de la plantilla: `config/qr.php` lo rechaza.

5. Importa el esquema base:

   ```bash
   mysql -u root -p < database.sql
   ```

6. Aplica las migraciones que completan el esquema (001, 002, 003, 005 y 006). No apliques 004 sobre una base recién creada con `database.sql`, porque esa columna ya existe:

   ```bash
   mysql -u root -p -D sena_almuerzos < migrations/001_cupos_dia_y_unicidad.sql
   mysql -u root -p -D sena_almuerzos < migrations/002_indice_expiracion.sql
   mysql -u root -p -D sena_almuerzos < migrations/003_auditoria.sql
   mysql -u root -p -D sena_almuerzos < migrations/005_refactor_schema.sql
   mysql -u root -p -D sena_almuerzos < migrations/006_fix_enum_liberado.sql
   mysql -u root -p -D sena_almuerzos < migrations/007_billetera_interna.sql
   mysql -u root -p -D sena_almuerzos < migrations/008_comprobantes_recarga.sql
   mysql -u root -p -D sena_almuerzos < migrations/009_hash_comprobantes.sql
   ```

   La migración 002 también puede aplicarse con `php migrations/apply_002.php sena_almuerzos`.

7. Crea la base de pruebas reutilizando el esquema ya migrado:

   ```bash
   mysql -u root -p -e 'CREATE DATABASE IF NOT EXISTS sena_almuerzos_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
   mysqldump -u root -p --no-data sena_almuerzos > C:\xampp\tmp\esquema.sql
   mysql -u root -p sena_almuerzos_test < C:\xampp\tmp\esquema.sql
   ```

   `database.sql` incluye `USE sena_almuerzos`, por lo que no debe importarse directamente con `-D sena_almuerzos_test`.

8. Crea el primer usuario administrador (no hay usuarios sembrados en el esquema). Genera el hash y ejecuta el `INSERT`:

   ```bash
   php -r "echo password_hash('TuClaveSegura', PASSWORD_BCRYPT), PHP_EOL;"
   ```

   ```sql
   INSERT INTO usuarios (documento, nombre_completo, ficha, programa, jornada, password_hash, rol, estado)
   VALUES ('1000000000', 'Administrador SENA', '0000000', 'Bienestar al Aprendiz', 'manana', '<hash_generado>', 'administrador', 'activo');
   ```

9. Verifica que Apache tenga `AllowOverride All` en `htdocs` para que se apliquen los `.htaccess`, y que el usuario de Apache pueda escribir en `sys_get_temp_dir()` (el rate limiting crea allí sus archivos).

10. Abre `http://localhost/sistema_almuerzos/login.php`.

### 5.3 Estilos: módulos y build

La interfaz usa CSS3 nativo. **`assets/css/estilos.css` es un artefacto generado** y no debe editarse a mano: los cambios se hacen en `assets/css/modules/` y se compilan con:

```bash
php scripts/build_css.php
```

El script concatena `01-tokens.css` → `05-admin.css` en ese orden, escribe el marcador `/* GENERADO DESDE assets/css/modules/*.css ... */` como primera línea y guarda en UTF-8 sin BOM con `LOCK_EX`. No hay paso de build de JS ni de frontend.

### 5.4 Despliegue en producción (Ubuntu + Apache + MariaDB)

1. Instala el stack y habilita los módulos necesarios:

   ```bash
   sudo apt install apache2 mariadb-server php libapache2-mod-php php-mysql php-mbstring php-curl
   sudo a2enmod rewrite headers
   sudo systemctl restart apache2
   ```

2. Publica el código fuera del árbol de ejemplo y configura el `VirtualHost` con `DocumentRoot` al directorio del proyecto. Para que los `.htaccess` se apliquen:

   ```apache
   <Directory /var/www/sistema_almuerzos>
       AllowOverride All
       Require all granted
   </Directory>
   ```

3. Crea la base de datos y un usuario dedicado con permisos mínimos sobre ella (no uses `root`):

   ```sql
   CREATE DATABASE sena_almuerzos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'sena_app'@'localhost' IDENTIFIED BY '<clave_fuerte>';
   GRANT SELECT, INSERT, UPDATE, DELETE ON sena_almuerzos.* TO 'sena_app'@'localhost';
   FLUSH PRIVILEGES;
   ```

4. Importa `database.sql`, aplica las migraciones y crea `config/config.local.php` con `app.entorno = 'produccion'`, un `codigo_registro` real y un `qr_secret` de 64 caracteres generado en el servidor.

5. Protege los permisos: el código propiedad de `root:www-data`, directorios `755`, archivos `644`; `config/config.local.php` en `640` y legible solo por el usuario de Apache. Asegura que `www-data` pueda escribir en el directorio temporal para el rate limiting.

6. Configura TLS en Apache con el certificado de tu infraestructura. El `.htaccess` ya redirige a HTTPS cualquier host que no sea `localhost` ni `127.0.0.1`, y añade las cabeceras de seguridad. La aplicación no incluye CSP ni HSTS; si tu política los exige, añádelos en el servidor.

7. Revisa `error_log` de PHP y los logs de Apache después del despliegue. La aplicación registra allí los fallos de conexión a base de datos, pago, QR y rate limiting, sin exponer secretos al usuario.

> **Alcance del repositorio:** no incluye scripts de respaldo, automatizaciones de Let's Encrypt ni tareas programadas. Esas tareas deben resolverse con las herramientas de la infraestructura (cron, gestor de certificados, política de backups), no con artefactos de este proyecto.

### 5.5 Comprobaciones posteriores

- `http://<host>/login.php` responde y muestra el formulario.
- Un login fallido repetido cinco veces muestra el bloqueo temporal con los minutos restantes.
- El panel administrativo solo abre con rol `cocina` o `administrador`.
- La ficha pagada muestra el QR y el código; el canje desde el panel cambia el estado a `entregado` una sola vez.
- `php tests/qr_token.php`, `php tests/expiracion.php` y `php tests/test_api_v1.php` terminan sin fallos contra `sena_almuerzos_test`.

> **Nota de Arquitectura Vigente (Producción):** La interfaz activa en producción (https://ccm-code.me) opera mediante **PHP 8.1+ SSR + CSS3 Nativo (`assets/css/estilos.css`, generado desde `assets/css/modules/`) + Vanilla JS (IIFE)** bajo CSP 'self'. No hay SPA ni paso de build de JS. Ver AGENTS.md y .agents/skills/sena-frontend-ui/SKILL.md.
