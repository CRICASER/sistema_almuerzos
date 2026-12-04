# AGENTS.md — Arquitectura y Reglas Invariantes (Sistema de Almuerzos SENA)

Este archivo es la fuente de verdad del proyecto. Si una instrucción de la tarea contradice una regla de seguridad de aquí, detente y pregunta.

## 1. Stack real de producción (https://ccm-code.me)
- **Backend:** PHP 8.1+ puro con PDO preparado (`ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`).
- **Base de datos:** MariaDB / MySQL (`sena_almuerzos` en producción, `qa_test` en QA).
- **Frontend:** HTML5 + PHP renderizado en servidor + CSS3 nativo en `assets/css/estilos.css` + Vanilla JS (IIFE).
- **No uses** Tailwind (`bg-[#...]`, `px-4`, etc.) ni asumas React: `frontend/` es código legado inactivo. *Motivo: no hay paso de build.*
- **CSP estricta (`default-src 'self'`).** Sin CDNs de JS, CSS, fuentes o iconos, sin `style="..."` ni handlers inline (`onclick="..."`). *Motivo: el navegador los bloquea y la interfaz se rompe solo en producción.*
- Versionado de assets con el helper `asset()` (si aún no existe en `config/seguridad.php`, créalo una sola vez allí con `function_exists`, `filemtime` y fallback a `time()`).

## 2. Mapa del proyecto
> Verifica contra el repo real y ajusta si cambia. No crees carpetas nuevas sin necesidad.

| Ruta | Contenido |
|---|---|
| `*.php` (raíz) | Vistas server-rendered (`index.php`, `admin_panel.php`, `login.php`, `registro.php`, `restablecer.php`, `menu.php`, `pago_nequi.php`, `pago_efectivo.php`, `solicitar_recarga.php`, `ver_comprobante.php`) |
| `assets/css/estilos.css` | **Único** archivo de estilos |
| `assets/js/` | Vanilla JS por pantalla (IIFE) |
| `api/v1/` | Endpoints AJAX/JSON (`auditoria_listar.php`, `canjear.php`, `estado_tiempo_real.php`, `reservar.php`, `exportar_reporte.php`, `csrf.php`, `sesion.php`) |
| `models/` | Acceso a datos (`BilleteraModel.php`, `ReservaModel.php`) |
| `config/` | Configuración (`database.php`, `seguridad.php`, `auditoria.php`, `rate_limit.php`, `qr.php`, `reservas.php`) |
| `tests/` | `test_billetera.php`, `ui_guard.mjs` |
| `.agents/skills/sena-frontend-ui/SKILL.md` | Skill de frontend |
| `frontend/` | **Legado inactivo. No tocar ni usar como referencia.** |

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
- Toda mutación `POST` exige `csrf_verificar()` en servidor y `csrf_field()` en el formulario. **Nunca** enlaces `GET` (`<a>`) para aprobar, rechazar, canjear o liberar.
- **Toda salida a HTML pasa por `e()`** (`htmlspecialchars` con `ENT_QUOTES, 'UTF-8'`; si no existe, defínelo una vez en `config/seguridad.php` con `function_exists`). Nunca `echo $dato` crudo. *Motivo: XSS almacenado vía nombres, referencias y detalles de auditoría.*
- Consultas siempre preparadas con parámetros. `LIMIT/OFFSET` con `bindValue(..., PDO::PARAM_INT)`.
- Control de acceso por `usuarios.rol` en servidor; ocultar con CSS no es seguridad.
- No registres ni muestres `password_hash`, tokens QR ni rutas internas de comprobantes en la interfaz o en logs.
- **Archivos protegidos:** no modifiques `models/BilleteraModel.php`, `models/ReservaModel.php`, `config/qr.php`, `ver_comprobante.php` ni `api/v1/canjear.php` salvo que la misión lo pida explícitamente. Si una tarea de UI parece requerirlo, detente y consúltalo.

## 5. Alcance y forma de trabajar
- Haz **solo lo que la tarea pide**. No reformatees, renombres ni refactorices código ajeno a la tarea.
- Antes de editar cualquier `.php`, `.css` o `.js` de interfaz, lee y sigue `.agents/skills/sena-frontend-ui/SKILL.md`.
- Reutiliza clases y helpers existentes antes de crear nuevos.
- Si algo es ambiguo y cambia el resultado de forma importante, pregunta. Si es menor, elige lo más conservador y decláralo en el reporte.
- Texto de interfaz siempre en español.

## 6. Definición de terminado (checklist obligatorio)
Antes de dar una tarea por terminada, ejecuta y reporta:
1. `C:\xampp\php\php.exe -l <archivos_php_modificados>` → sin errores de sintaxis. *(Ruta del entorno local Windows/XAMPP.)*
2. `C:\xampp\php\php.exe tests\test_billetera.php` → **0 fallos y el número de pruebas no puede disminuir** respecto a la ejecución previa a tus cambios.
3. Si tocaste UI/CSS/JS y el servidor local está activo: `node tests/ui_guard.mjs` (con `GUARD_USER` y `GUARD_PASS` de una cuenta admin de pruebas; sin ellas las tablas del panel no se revisan y debes reportarlo). Corrige tú mismo cualquier solapamiento, desbordamiento o área táctil insuficiente, con **máximo 3 iteraciones** (ver skill).
4. Si el servidor local **no** está activo o el guard no puede correr, **dilo explícitamente**: la UI queda "sin verificar visualmente". Nunca la declares verificada.
5. Revisa que no quedaron `console.log`, código comentado muerto, `style=""` inline ni valores fuera de los tokens CSS.

## 7. Formato del reporte final
Responde de forma breve y concreta con:
- **Qué cambió** y por qué (una o dos líneas por archivo).
- **Archivos tocados** (lista).
- **Comandos ejecutados y resultado** (sintaxis, pruebas con conteo, ui_guard con viewports probados).
- **Pendientes o riesgos**: lo que no pudiste verificar, supuestos que tomaste, cosas que notaste y no tocaste.
