# AGENTS.md — Arquitectura y Reglas Invariantes (Sistema de Almuerzos SENA)

Este archivo es la fuente de verdad del proyecto. Si una instrucción de la tarea contradice una regla de seguridad de aquí, detente y pregunta.

## 1. Stack real de producción (https://ccm-code.me)
- **Backend:** PHP 8.1+ puro con PDO preparado (`ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`).
- **Base de datos:** MariaDB / MySQL (`sena_almuerzos` en producción, `qa_test` en QA).
- **Frontend:** HTML5 + PHP renderizado en servidor + CSS3 nativo en `public/assets/css/estilos.css` + Vanilla JS (IIFE).
- **No uses** Tailwind (`bg-[#...]`, `px-4`, etc.) ni asumas React: `frontend/` es código legado inactivo. *Motivo: no hay paso de build.*
- **CSP estricta (`default-src 'self'`).** Sin CDNs de JS, CSS, fuentes o iconos, sin `style="..."` nuevos ni handlers inline (`onclick="..."`). *Motivo: el navegador los bloquea y la interfaz se rompe solo en producción.*
- Versionado de assets con el helper `asset()` en `config/seguridad.php` (`function_exists`, `filemtime` y fallback a `time()`).

## 2. Mapa del proyecto (php-pds/skeleton)
> `public/` es el **único** web root. El resto vive fuera del document root y no es accesible por HTTP.

| Ruta | Contenido |
|---|---|
| `public/index.php` | Front controller mínimo: define `BASE_PATH`, sirve estáticos con `cli-server` y carga `app/Router.php` |
| `app/Router.php` | Front Controller: normaliza la ruta, aplica cabeceras/CSP, ejecuta el pipeline `auth -> role -> csrf`, responde 404 limpio y despacha a `app/Controllers/` |
| `app/Middleware/` | `AuthMiddleware.php` (prioridad 1), `RoleMiddleware.php` (prioridad 2) y `CsrfMiddleware.php` (prioridad 3) |
| `app/Support/` | `helpers.php` (`view()`, `json()`, `redirect()`) y `ExceptionHandler.php` (manejo global de `Throwable`) |
| `public/.htaccess` | HTTPS, cabeceras de seguridad + CSP, bloqueo de rutas internas, caché PWA y `RewriteRule ^ index.php [L]` |
| `public/assets/` | Estáticos públicos: `css/`, `js/`, `img/` |
| `public/{manifest.json,sw.js,offline.html}` | PWA |
| `app/Controllers/` | Controladores de página y de acción: `DashboardController.php`, `AdminPanelController.php`, `LoginController.php`, `RegistroController.php`, `RestablecerController.php`, `LogoutController.php`, `MenuController.php`, `PagoNequiController.php`, `PagoEfectivoController.php`, `FichaLiberadaController.php`, `ReservarController.php`, `PagarReservaSaldoController.php`, `SolicitarRecargaController.php`, `ProcesarRecargaController.php`, `ProcesarPagoController.php`, `VerComprobanteController.php` |
| `app/Controllers/Api/` | Endpoints AJAX/JSON v1: `CsrfController.php`, `SesionController.php`, `ReservarApiController.php`, `CanjearController.php`, `EstadoTiempoRealController.php`, `AuditoriaListarController.php`, `ExportarReporteController.php` |
| `app/Models/` | Acceso a datos: `BilleteraModel.php`, `ReservaModel.php` |
| `views/auth/` | `login.php`, `registro.php`, `restablecer.php` |
| `views/aprendiz/` | `dashboard.php`, `menu.php`, `pago_nequi.php`, `pago_efectivo.php`, `ficha_liberada.php` |
| `views/admin/` | `panel.php` |
| `views/partials/` | `flash.php`, `sidebar.php` |
| `config/` | Configuración (`database.php`, `seguridad.php`, `auditoria.php`, `rate_limit.php`, `qr.php`, `reservas.php`, `config.example.php`) |
| `storage/uploads/comprobantes/` | Comprobantes privados (fuera del web root) |
| `migrations/`, `database.sql` | Esquema y migraciones |
| `scripts/` | Utilidades CLI (`build_css.php`) |
| `tests/` | `test_billetera.php`, `ui_guard.mjs` |
| `.agents/skills/sena-frontend-ui/SKILL.md` | Skill de frontend |

### Rutas públicas retrocompatibles (todas siguen funcionando)
`/`, `/index.php`, `/login(.php)`, `/registro(.php)`, `/restablecer(.php)`, `/logout(.php)`, `/menu.php`, `/pago_nequi.php`, `/pago_efectivo.php`, `/ficha_liberada.php`, `/ver_comprobante.php`, `/reservar.php`, `/pagar_reserva_saldo.php`, `/solicitar_recarga.php`, `/procesar_recarga.php`, `/procesar_pago.php`, `/admin`, `/admin_panel.php`, `/api/v1/{csrf,sesion,reservar,canjear,estado_tiempo_real,auditoria_listar,exportar_reporte}.php`.
Cualquier otra ruta responde 404 limpio (sin trazas, sin rutas internas).

## 3. Esquema exacto de base de datos (no inventar columnas)
- `usuarios`: `(id, documento, nombre_completo, ficha, programa, jornada, rol, password_hash, saldo, estado, created_at)`
- `cupos_dia`: `(id, fecha [PK], cupo_maximo, cupos_disponibles)`
- `reservas`: `(id, id_usuario, fecha, estado, consecutivo, qr_token_hash, created_at)`
  - **No existen** `r.hora_reserva`, `r.hora_canje`, `r.codigo_ficha`, `r.usar_saldo` ni `u.id_usuario` (lanzan `SQLSTATE[42S22]`). Para la hora usa `TIME(r.created_at)`.
- `recargas_saldo`: `(id, id_usuario, monto, metodo, referencia, comprobante_ruta, comprobante_hash, estado, aprobado_por, creado_en, procesado_en)`
  - **No existe** `recargas_billetera`.
- `auditoria`: `(id, id_usuario, accion, detalle, ip, fecha)`
- Si necesitas un dato que no está en estas tablas, **no lo inventes**: dilo y propón la migración como sugerencia, sin ejecutarla.

## 4. Seguridad (invariantes)
- **Pipeline obligatorio:** cada ruta se declara como `['controlador' => ..., 'middlewares' => [...]]`. El Router normaliza el orden a `auth` (1) -> `role` (2) -> `csrf` (3), sin importar el orden de declaración. No invoques middlewares a mano ni dupliques la lógica de autorización en los controladores.
- **Auth antes que CSRF:** una petición API sin sesión debe responder `401 UNAUTHORIZED` antes del `403 INVALID_CSRF`. `ExceptionHandler` responde JSON `500 SERVER_ERROR` sin filtrar rutas ni `getMessage()` para `/api/v1/*`.
- Toda mutación `POST` exige `csrf_verificar()` en servidor (vía `CsrfMiddleware` o controlador cuando el contrato de pruebas lo exige) y `csrf_field()` en el formulario. **Nunca** enlaces `GET` (`<a>`) para aprobar, rechazar, canjear o liberar.
- **Toda salida a HTML pasa por `e()`** (`htmlspecialchars` con `ENT_QUOTES, 'UTF-8'`; definido una vez en `config/seguridad.php` con `function_exists`). Nunca `echo $dato` crudo. *Motivo: XSS almacenado vía nombres, referencias y detalles de auditoría.*
- Consultas siempre preparadas con parámetros. `LIMIT/OFFSET` con `bindValue(..., PDO::PARAM_INT)`.
- Control de acceso por `usuarios.rol` en servidor; ocultar con CSS no es seguridad.
- No registres ni muestres `password_hash`, tokens QR ni rutas internas de comprobantes en la interfaz o en logs.
- **Archivos protegidos:** no modifiques `app/Models/BilleteraModel.php`, `app/Models/ReservaModel.php`, `config/qr.php`, `app/Controllers/VerComprobanteController.php` ni `app/Controllers/Api/CanjearController.php` salvo que la misión lo pida explícitamente. Si una tarea de UI parece requerirlo, detente y consúltalo.
- `config/`, `app/`, `views/`, `storage/`, `migrations/`, `tests/` y `.git/` nunca se sirven por web; `public/.htaccess` y el router lo bloquean explícitamente.

## 5. Alcance y forma de trabajar
- Haz **solo lo que la tarea pide**. No reformatees, renombres ni refactorices código ajeno a la tarea.
- Antes de editar cualquier `.php`, `.css` o `.js` de interfaz, lee y sigue `.agents/skills/sena-frontend-ui/SKILL.md`.
- Reutiliza clases y helpers existentes antes de crear nuevos.
- Usa siempre `BASE_PATH` (definido por `public/index.php`) para rutas absolutas internas y `asset()` para estáticos versionados.
- Si algo es ambiguo y cambia el resultado de forma importante, pregunta. Si es menor, elige lo más conservador y decláralo en el reporte.
- Texto de interfaz siempre en español.

## 6. Definición de terminado (checklist obligatorio)
Antes de dar una tarea por terminada, ejecuta y reporta:
1. `C:\xampp\php\php.exe -l <archivos_php_modificados>` → sin errores de sintaxis. *(Ruta del entorno local Windows/XAMPP.)*
2. `C:\xampp\php\php.exe tests\test_billetera.php` → **0 fallos y el número de pruebas no puede disminuir** respecto a la ejecución previa a tus cambios (16 pruebas).
3. Si tocaste UI/CSS/JS y el servidor local está activo: `node tests/ui_guard.mjs` (con `GUARD_USER` y `GUARD_PASS` de una cuenta admin de pruebas; sin ellas las tablas del panel no se revisan y debes reportarlo). Corrige tú mismo cualquier solapamiento, desbordamiento o área táctil insuficiente, con **máximo 3 iteraciones** (ver skill).
4. Si el servidor local **no** está activo o el guard no puede correr, **dilo explícitamente**: la UI queda "sin verificar visualmente". Nunca la declares verificada.
5. Revisa que no quedaron `console.log`, código comentado muerto, `style=""` inline ni valores fuera de los tokens CSS.

### Servidor local (php-pds/skeleton)
```
C:\xampp\php\php.exe -S 127.0.0.1:8099 -t public public/index.php
```
En Apache el `DocumentRoot` debe apuntar a `public/`; los estáticos se sirven directo y el resto se enruta a `public/index.php`.

## 7. Formato del reporte final
Responde de forma breve y concreta con:
- **Qué cambió** y por qué (una o dos líneas por archivo).
- **Archivos tocados** (lista).
- **Comandos ejecutados y resultado** (sintaxis, pruebas con conteo, ui_guard con viewports probados).
- **Pendientes o riesgos**: lo que no pudiste verificar, supuestos que tomaste, cosas que notaste y no tocaste.

## 8. Protocolo Obligatorio de Autocrítica y Doble Verificación (Antes de Responder)
Ejecuta tú mismo este protocolo en cada tarea (**no delegues la verificación final en subagentes**) antes de escribir tu respuesta al usuario:

1. **Pasada 1 — Prueba directa de lo modificado:**
   - Ejecuta `C:\xampp\php\php.exe -l` en cada `.php` creado o modificado.
   - Si tocaste CSS modular, ejecuta `C:\xampp\php\php.exe scripts\build_css.php`.
   - Ejecuta `C:\xampp\php\php.exe tests\test_billetera.php` (0 fallos, sin disminuir el conteo de pruebas).
   - Si tocaste UI/CSS/JS/vistas, abre un servidor local temporal (`php -S 127.0.0.1:8099`) y verifica en Playwright (`1280×800` y `375×812`) las pantallas afectadas contra `.agents/skills/sena-frontend-ui/SKILL.md` (0 desbordes horizontales, 0 solapamientos de celda/badge, contraste AA y botones >= 44×44 px).
2. **Pasada 2 — Auto-Auditoría Minuciosa de Regresión (Full-Stack + Visual):**
   - Inspecciona tus propios cambios (`git diff` o comparación contra respaldo) buscando efectos secundarios, rutas rotas, archivos temporales olvidados (`_tmp*`, `*.bak`, capturas) o violaciones a `SKILL.md`.
   - Verifica las vistas principales y endpoints críticos (`login.php`, `index.php`, `admin_panel.php`, `api/v1/*`) confirmando 0 errores PHP/JSON y 0 errores de consola/CSP.
   - Si detectas cualquier fallo en Frontend o Backend, corrígelo y vuelve a verificar (**máximo 3 iteraciones**; si persiste, detente y reporta la medición exacta).
3. **Limpieza antes de responder:**
   - Detén el servidor temporal (`8099`), borra scripts/capturas temporales y elimina cualquier fila de prueba creada en BD.
