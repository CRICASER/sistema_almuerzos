# AGENTS.md — Arquitectura y Reglas Invariantes (Sistema de Almuerzos SENA)

## 1. Stack Real de Producción (https://ccm-code.me)
- **Backend:** PHP 8.1+ puro con PDO preparado (`ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`).
- **Base de datos:** MariaDB / MySQL (`sena_almuerzos` en producción, `qa_test` en QA).
- **Frontend:** HTML5 + PHP server-rendered + CSS3 nativo en `assets/css/estilos.css` + Vanilla JS (IIFE).
- **PROHIBIDO:** No uses clases de Tailwind CSS (`bg-[#...]`, `px-4`, etc.) ni asumas React (`frontend/` es código legado inactivo). Todo estilo va en `assets/css/estilos.css` con versionado `?v=<?= filemtime(...) ?>`.
- **CSP estricto:** `default-src 'self'`. Prohibido cargar CDNs externos de JS, CSS o fuentes.

## 2. Esquema Exacto de Base de Datos (No Inventar Columnas)
- `usuarios`: `(id, documento, nombre_completo, ficha, programa, jornada, rol, password_hash, saldo, estado, created_at)`
- `cupos_dia`: `(id, fecha [PK], cupo_maximo, cupos_disponibles)`
- `reservas`: `(id, id_usuario, fecha, estado, consecutivo, qr_token_hash, created_at)`
  - **PROHIBIDO** consultar `r.hora_reserva`, `r.hora_canje`, `r.codigo_ficha`, `r.usar_saldo` o `u.id_usuario` (no existen y lanzan `SQLSTATE[42S22]`). Para la hora usa `TIME(r.created_at)`.
- `recargas_saldo`: `(id, id_usuario, monto, metodo, referencia, comprobante_ruta, comprobante_hash, estado, aprobado_por, creado_en, procesado_en)`
  - **PROHIBIDO** consultar `recargas_billetera` (no existe).
- `auditoria`: `(id, id_usuario, accion, detalle, ip, fecha)`

## 3. Reglas de Seguridad y Archivos Protegidos
- Toda mutación `POST` exige `csrf_verificar()` y `<input type="hidden">` vía `csrf_field()`. Nunca uses enlaces `GET` (`<a>`) para aprobar, rechazar, canjear o liberar.
- **No modifiques** `models/BilleteraModel.php`, `models/ReservaModel.php`, `config/qr.php`, `ver_comprobante.php` ni `api/v1/canjear.php` salvo que la misión lo pida explícitamente.

## 4. Skill de Frontend y Bucle Obligatorio de Autoverificación
- Antes de editar cualquier archivo `.php`, `.css` o `.js` de interfaz, lee y sigue `.agents/skills/sena-frontend-ui/SKILL.md`.
- Antes de dar cualquier tarea por terminada, ejecuta obligatoriamente:
  1. `C:\xampp\php\php.exe -l <archivos_modificados>`
  2. `C:\xampp\php\php.exe tests\test_billetera.php` (debe dar **16 pruebas ejecutadas, 0 fallos**)
  3. Si modificaste UI/CSS y el servidor local está activo, ejecuta `node tests/ui_guard.mjs` y corrige tú mismo cualquier solapamiento o scroll horizontal detectado antes de responder al usuario.
