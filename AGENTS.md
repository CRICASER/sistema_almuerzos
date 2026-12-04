# AGENTS.md â€” Arquitectura y Reglas Invariantes (Sistema de Almuerzos SENA)

Este archivo es la fuente de verdad del proyecto. Si una instrucciÃ³n de la tarea contradice una regla de seguridad de aquÃ­, detente y pregunta.

## 1. Stack real de producciÃ³n (https://ccm-code.me)
- **Backend:** PHP 8.1+ puro con PDO preparado (`ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`).
- **Base de datos:** MariaDB / MySQL (`sena_almuerzos` en producciÃ³n, `qa_test` en QA).
- **Frontend:** HTML5 + PHP renderizado en servidor + CSS3 nativo en `assets/css/estilos.css` + Vanilla JS (IIFE).
- **No uses** Tailwind (`bg-[#...]`, `px-4`, etc.) ni asumas React: `frontend/` es cÃ³digo legado inactivo. *Motivo: no hay paso de build.*
- **CSP estricta (`default-src 'self'`).** Sin CDNs de JS, CSS, fuentes o iconos, sin `style="..."` ni handlers inline (`onclick="..."`). *Motivo: el navegador los bloquea y la interfaz se rompe solo en producciÃ³n.*
- Versionado de assets con el helper `asset()` (si aÃºn no existe en `config/seguridad.php`, crÃ©alo una sola vez allÃ­ con `function_exists`, `filemtime` y fallback a `time()`).

## 2. Mapa del proyecto
> Verifica contra el repo real y ajusta si cambia. No crees carpetas nuevas sin necesidad.

| Ruta | Contenido |
|---|---|
| `*.php` (raÃ­z) | Vistas server-rendered (`index.php`, `admin_panel.php`, `login.php`, `registro.php`, `restablecer.php`, `menu.php`, `pago_nequi.php`, `pago_efectivo.php`, `solicitar_recarga.php`, `ver_comprobante.php`) |
| `assets/css/estilos.css` | **Ãšnico** archivo de estilos |
| `assets/js/` | Vanilla JS por pantalla (IIFE) |
| `api/v1/` | Endpoints AJAX/JSON (`auditoria_listar.php`, `canjear.php`, `estado_tiempo_real.php`, `reservar.php`, `exportar_reporte.php`, `csrf.php`, `sesion.php`) |
| `models/` | Acceso a datos (`BilleteraModel.php`, `ReservaModel.php`) |
| `config/` | ConfiguraciÃ³n (`database.php`, `seguridad.php`, `auditoria.php`, `rate_limit.php`, `qr.php`, `reservas.php`) |
| `tests/` | `test_billetera.php`, `ui_guard.mjs` |
| `.agents/skills/sena-frontend-ui/SKILL.md` | Skill de frontend |

## 3. Esquema exacto de base de datos (no inventar columnas)
- `usuarios`: `(id, documento, nombre_completo, ficha, programa, jornada, rol, password_hash, saldo, estado, created_at)`
- `cupos_dia`: `(id, fecha [PK], cupo_maximo, cupos_disponibles)`
- `reservas`: `(id, id_usuario, fecha, estado, consecutivo, qr_token_hash, created_at)`
  - **No existen** `r.hora_reserva`, `r.hora_canje`, `r.codigo_ficha`, `r.usar_saldo` ni `u.id_usuario` (lanzan `SQLSTATE[42S22]`). Para la hora usa `TIME(r.created_at)`.
- `recargas_saldo`: `(id, id_usuario, monto, metodo, referencia, comprobante_ruta, comprobante_hash, estado, aprobado_por, creado_en, procesado_en)`
  - **No existe** `recargas_billetera`.
- `auditoria`: `(id, id_usuario, accion, detalle, ip, fecha)`
- Si necesitas un dato que no estÃ¡ en estas tablas, **no lo inventes**: dilo y propÃ³n la migraciÃ³n como sugerencia, sin ejecutarla.

## 4. Seguridad (invariantes)
- Toda mutaciÃ³n `POST` exige `csrf_verificar()` en servidor y `csrf_field()` en el formulario. **Nunca** enlaces `GET` (`<a>`) para aprobar, rechazar, canjear o liberar.
- **Toda salida a HTML pasa por `e()`** (`htmlspecialchars` con `ENT_QUOTES, 'UTF-8'`; si no existe, defÃ­nelo una vez en `config/seguridad.php` con `function_exists`). Nunca `echo $dato` crudo. *Motivo: XSS almacenado vÃ­a nombres, referencias y detalles de auditorÃ­a.*
- Consultas siempre preparadas con parÃ¡metros. `LIMIT/OFFSET` con `bindValue(..., PDO::PARAM_INT)`.
- Control de acceso por `usuarios.rol` en servidor; ocultar con CSS no es seguridad.
- No registres ni muestres `password_hash`, tokens QR ni rutas internas de comprobantes en la interfaz o en logs.
- **Archivos protegidos:** no modifiques `models/BilleteraModel.php`, `models/ReservaModel.php`, `config/qr.php`, `ver_comprobante.php` ni `api/v1/canjear.php` salvo que la misiÃ³n lo pida explÃ­citamente. Si una tarea de UI parece requerirlo, detente y consÃºltalo.

## 5. Alcance y forma de trabajar
- Haz **solo lo que la tarea pide**. No reformatees, renombres ni refactorices cÃ³digo ajeno a la tarea.
- Antes de editar cualquier `.php`, `.css` o `.js` de interfaz, lee y sigue `.agents/skills/sena-frontend-ui/SKILL.md`.
- Reutiliza clases y helpers existentes antes de crear nuevos.
- Si algo es ambiguo y cambia el resultado de forma importante, pregunta. Si es menor, elige lo mÃ¡s conservador y declÃ¡ralo en el reporte.
- Texto de interfaz siempre en espaÃ±ol.

## 6. DefiniciÃ³n de terminado (checklist obligatorio)
Antes de dar una tarea por terminada, ejecuta y reporta:
1. `C:\xampp\php\php.exe -l <archivos_php_modificados>` â†’ sin errores de sintaxis. *(Ruta del entorno local Windows/XAMPP.)*
2. `C:\xampp\php\php.exe tests\test_billetera.php` â†’ **0 fallos y el nÃºmero de pruebas no puede disminuir** respecto a la ejecuciÃ³n previa a tus cambios.
3. Si tocaste UI/CSS/JS y el servidor local estÃ¡ activo: `node tests/ui_guard.mjs` (con `GUARD_USER` y `GUARD_PASS` de una cuenta admin de pruebas; sin ellas las tablas del panel no se revisan y debes reportarlo). Corrige tÃº mismo cualquier solapamiento, desbordamiento o Ã¡rea tÃ¡ctil insuficiente, con **mÃ¡ximo 3 iteraciones** (ver skill).
4. Si el servidor local **no** estÃ¡ activo o el guard no puede correr, **dilo explÃ­citamente**: la UI queda "sin verificar visualmente". Nunca la declares verificada.
5. Revisa que no quedaron `console.log`, cÃ³digo comentado muerto, `style=""` inline ni valores fuera de los tokens CSS.

## 7. Formato del reporte final
Responde de forma breve y concreta con:
- **QuÃ© cambiÃ³** y por quÃ© (una o dos lÃ­neas por archivo).
- **Archivos tocados** (lista).
- **Comandos ejecutados y resultado** (sintaxis, pruebas con conteo, ui_guard con viewports probados).
- **Pendientes o riesgos**: lo que no pudiste verificar, supuestos que tomaste, cosas que notaste y no tocaste.
