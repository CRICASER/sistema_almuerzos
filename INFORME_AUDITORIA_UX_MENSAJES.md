# Auditoría UX de mensajes — Sistema de Almuerzos SENA

**Modalidad:** solo lectura (sin cambios de código, CSS, JS ni datos).
**Alcance:** `procesar_recarga.php`, `reservar.php`, `pagar_reserva_saldo.php`, `pago_nequi.php`,
`pago_efectivo.php`, `index.php`, `login.php`, `registro.php`, `restablecer.php`,
`admin_panel.php` y `api/v1/`.

**Verificación base:** `C:\xampp\php\php.exe tests\test_billetera.php` → **16 pruebas, 0 fallos**.
No se creó, modificó ni borró ningún archivo del proyecto en esa pasada; el servidor usado fue un
`php -S 127.0.0.1:8099` temporal (sin dejar archivos) y las escrituras a BD fueron **cero**
(solo GET y un POST a `login.php` con campos vacíos, que no toca la BD).

---

## 0. Excepciones AppSec — NO TOCAR (intencionales, no son defectos)

| Ubicación | Texto | Motivo |
|---|---|---|
| `login.php:31-32` | «Por favor ingresa tu documento y contraseña.» | Validación neutra intencional |
| `login.php:46-51` | «Demasiados intentos fallidos. Por seguridad, espera N minutos…» | Anti-fuerza bruta; mensaje deliberadamente igual para todos los casos |
| `login.php:124` | «Ocurrió un error en el servidor al intentar iniciar sesión.» | Genérico anti-enumeración / anti-fingerprinting |
| `config/seguridad.php:161-168` (`csrf_verificar()`) | «Solicitud no autorizada o sesión caducada. Por favor, intenta de nuevo.» | Genérico intencional de CSRF |
| `restablecer.php:18` | «Los datos institucionales no coinciden. Verifica tu documento, ficha y código de invitación.» | Anti-enumeración de cuentas |
| `restablecer.php:54-62` | Rate-limit con minutos de espera | Anti-fuerza bruta |
| `config/rate_limit.php` (logs `[RATE LIMIT WARN]`) | Solo `error_log`, sin salida al usuario | Correcto: el mensaje lo compone el llamador |

Estos se reportan como **conformes**; cualquier propuesta de este informe los excluye.

---

## 1. Errores de negocio mudos o que culpan al usuario equivocado (`catch` genéricos)

### F1 — `index.php:128-130` · Fallo de BD se muestra como «Cupos agotados» · **P1**
- **Actual:** `catch (PDOException $e) { $cupos_disponibles = 0; }` → renderiza `index.php:405` `<button disabled …>Cupos agotados</button>`.
- **Problema:** el aprendiz recibe una afirmación falsa (demanda llena) cuando la causa real es un fallo de conexión/consulta; además nunca sabrá que existe un problema y no reintentará.
- **Propuesta:** bandera `$error_cupos`; mantener el botón deshabilitado pero con texto «No pudimos consultar la disponibilidad» y banner `role="alert"`: «No pudimos consultar los cupos de hoy en este momento. Intenta de nuevo en unos minutos.»
- **Impacto tests:** ninguno. `test_billetera.php` no asserta «Cupos agotados»; solo exige `php -l` de `index.php`.

### F2 — `index.php:68-70` · Fallo al leer `cupos_dia` 100% silencioso · **P2**
- **Actual:** solo `error_log('[CUPOS INDEX ERROR] …')`; la página sigue con `$cupos_totales` por defecto.
- **Problema:** el contador `X / Y` puede ser ficticio sin que nadie lo note (dato inventado visualmente).
- **Propuesta:** si falla, mostrar el contador como «— / —» con nota «No disponible por el momento» y el banner de F1.
- **Impacto tests:** ninguno (sin aserciones sobre el contador).

### F3 — `index.php:141-143` · Sección de billetera desaparece sin explicación · **P2**
- **Actual:** `catch (Throwable $e) { error_log(...); }` con `$billetera_disponible = false`; la tarjeta de saldo/recargas deja de renderizarse.
- **Problema:** cambio de interfaz inexplicado: el aprendiz que veía su saldo amanece sin él y sin mensaje; puede creer que perdió su dinero.
- **Propuesta:** sustituir la tarjeta por un aviso `role="alert"`: «No pudimos cargar tu billetera en este momento. Tu saldo no se ha modificado; recarga la página o acércate a Bienestar al Aprendiz.»
- **Impacto tests:** ninguno.

### F4 — `admin_panel.php:784-800` · Panel admin muestra ceros y tablas vacías como si no hubiera datos · **P1**
- **Actual:** el `catch (PDOException)` del dashboard resetea `$total_reservas=0`, `$historial=[]`, `$movimientos=[]`, `$total_paginas=1`, etc., **sin banner**.
- **Problema:** el operador concluye «hoy no hay reservas» cuando la BD falló; puede decidir no abrir el comedor con base en información falsa.
- **Propuesta:** conservar el render defensivo, pero añadir banner `alert-box-danger` con `role="alert"`: «No se pudieron cargar los indicadores del día. Los valores mostrados no son reales. Recarga la página; si el problema continúa, reporta el caso a soporte.»
- **Impacto tests:** ninguno.

### F5 — `index.php:709` · `poll()` falla en silencio · **P1**
- **Actual:** `}).catch(function() { /* silencio */ });` en el ciclo de 4 s (`api/v1/estado_tiempo_real.php`).
- **Problema:** saldo, estado de ficha, QR y recargas quedan congelados sin señal; el aprendiz puede presentar un QR ya liberado.
- **Propuesta:** contador de fallos consecutivos; al 2.º, banner persistente `role="status"`: «Se perdió la conexión con el servidor. La información en pantalla puede estar desactualizada. Reintentando…»; al recuperar, retirarlo.
- **Impacto tests:** ninguno.

### F6 — `admin_panel.php:2691` · Polling del panel admin falla en silencio · **P2**
- **Actual:** `.catch(function() { /* silencio: reintento en el próximo ciclo */ })`.
- **Problema:** la cola de fichas del operador queda obsoleta sin aviso en plena operación.
- **Propuesta:** mismo patrón de F5, con texto «No se pudo actualizar la cola de fichas. Verifica la conexión.»
- **Impacto tests:** ninguno.

### F7 — `admin_panel.php:823-825, 889-982` · Analítica y «fichas de hoy» con `catch` mudo · **P2**
- **Actual:** solo `error_log`; gráficas/tablas se renderizan vacías.
- **Problema:** idéntico a F4, pero en la vista de operación diaria.
- **Propuesta:** aviso único bajo el encabezado: «No se pudieron cargar las fichas de hoy ni la analítica del día. Los datos están incompletos.»
- **Impacto tests:** ninguno.

### F8 — `api/v1/estado_tiempo_real.php:104-110, 133-139, 149-155, 157-163, 177-183` · Errores devuelven ceros con HTTP 200 · **P1**
- **Actual:** cada `catch (Throwable)` hace `error_log` y devuelve `0`/`[]` dentro de una respuesta `success: true`.
- **Problema:** el frontend no puede distinguir «0 cupos reales» de «consulta rota»; el silencio es estructural (afecta a F5/F6 aunque se arregle el JS).
- **Propuesta:** `http_response_code(500)` + `{"success":false,"error":"No pudimos consultar el estado del servicio. Intenta de nuevo en unos minutos.","code":"SERVER_ERROR"}`; el JS ya muestra banner en ese caso tras F5.
- **Impacto tests:** ninguno. **Ojo:** es endpoint de API; requiere también ajustar el JS que ignora `success:false`.

### F9 — `procesar_pago.php:154-161` · Pago fallido sin causa ni garantía · **P2**
- **Actual:** «Error al procesar el pago. Por favor intenta de nuevo.»
- **Problema:** no dice si le cobraron ni qué hacer; el aprendiz no puede decidir si reintentar o ir a caja.
- **Propuesta:** «No pudimos confirmar tu pago en este momento y no se realizó ningún cobro. Intenta de nuevo en unos minutos o acércate a Bienestar al Aprendiz con tu documento.»
- **Impacto tests:** ninguno.

### F10 — `pagar_reserva_saldo.php:108-129` · Fallback genérico e inconsistente · **P2**
- **Actual:** rama final: «Error inesperado al procesar el pago. Intente nuevamente.» (tuteo mezclado: *Intente* en vez de *Intenta*).
- **Problema:** mismo vacío de información que F9, con registro de usted que rompe el tono del resto del flujo.
- **Propuesta:** unificar con F9: «No pudimos pagar tu reserva con saldo en este momento y no se descontó dinero de tu billetera. Intenta de nuevo.»
- **Impacto tests:** ninguno.

### F11 — `procesar_recarga.php:55-61` · Códigos 400/402 del modelo caen al genérico · **P2**
- **Actual:** solo `404` y `409` muestran `$e->getMessage()`; un `400` o `402` de `BilleteraModel::procesarRecarga()` termina en «No se pudo procesar la recarga. Intenta nuevamente.» (el motivo real —p. ej. «La recarga ya fue procesada.»— se descarta).
- **Problema:** el administrador no sabe si debe reintentar, si ya estaba aprobada o si falta un dato.
- **Propuesta:** ampliar la lista a `[400, 402, 404, 409]` conservando `$e->getMessage()`; el genérico queda solo para `Throwable` no tipado.
- **Impacto tests:** ninguno; `test_billetera.php` no asserta esos textos (sí exige `php -l`).

### F12 — `registro.php:128-132` · Documento duplicado termina en mensaje genérico · **P2**
- **Actual:** `catch (PDOException)` → «Error al procesar el registro. Intente nuevamente más tarde.»
- **Problema:** si dos envíos simultáneos pasan el `SELECT` de `registro.php:82-93`, la clave única falla y el usuario ve un error de servidor en lugar de «ese documento ya existe».
- **Propuesta:** detectar duplicado (`$e->getCode() === '23000'` / errno 1062) y responder «Ese documento ya tiene una cuenta. Inicia sesión o recupera tu contraseña.»
- **Impacto tests:** ninguno.

### F13 — `reservar.php:89-143` · `InvalidArgumentException` pierde su motivo · **P2**
- **Actual:** no hay rama para `InvalidArgumentException` (código 0) → cae al `else` con «No se pudo completar la reserva. Intenta nuevamente.»
- **Problema:** las validaciones de negocio (monto, método, comprobante, saldo) se vuelven un error opaco, mientras `solicitar_recarga.php:186-195` sí distingue el caso. Incoherencia entre dos flujos hermanos.
- **Propuesta:** `catch (InvalidArgumentException $e)` antes del genérico → flash con `$e->getMessage()` (ya está en español institucional en el modelo).
- **Impacto tests:** ninguno.

### F14 — `ficha_liberada.php:55-60` · Ficha liberada sin explicación · **P2**
- **Actual:** `catch (PDOException)` → `header('Location: index.php'); exit;` **sin flash**.
- **Problema:** el aprendiz llega desde un enlace/QR esperando ver su ficha liberada y aterriza en el inicio sin mensaje; parece un enlace roto.
- **Propuesta:** `$_SESSION['flash'] = ['tipo'=>'warning','texto'=>'No pudimos cargar los datos de tu ficha liberada. Tu reserva no cambió; verifica en la pantalla principal o acércate a Bienestar al Aprendiz.']` antes del redirect.
- **Impacto tests:** ninguno.

---

## 2. Mensajes de éxito/estado poco claros

### F15 — `index.php:241-243` · Título del banner no coincide con el resultado · **P1**
- **Actual:** para cualquier éxito el título es **«Solicitud registrada»**; debajo puede decir «¡Pago confirmado con éxito!…»; para error, «No se pudo completar la solicitud».
- **Problema:** el encabezado (lo primero y lo que anuncia el lector de pantalla) contradice el cuerpo; en un pago ya confirmado sugiere que solo se registró una solicitud.
- **Propuesta:** título derivado del contexto: éxito de reserva «Reserva registrada», éxito de pago «Pago confirmado», advertencia «Aviso importante», error «No pudimos completar la operación». (Mejor aún: que cada flujo envíe `titulo` en el flash.)
- **Impacto tests:** ninguno (`test_billetera.php` no asserta esos títulos).

### F16 — `index.php:643` (+ `646`) · Ficha expirada se etiqueta «PENDIENTE» y conserva el QR · **P1**
- **Actual:** en `actualizarTicket()`: `estado === 'entregado' ? 'ENTREGADO' : (estado === 'pagado' ? 'PAGADO' : 'PENDIENTE')`; para `'liberado'` cae en «PENDIENTE». Además `qrSec.innerHTML` solo se reemplaza si `estado === 'entregado'`, así que el QR de una ficha liberada sigue visible.
- **Problema:** si la ficha expira con la página abierta, el aprendiz ve «PENDIENTE» + QR válido a simple vista y lo presenta en el comedor: rechazo y fila. Es el peor caso de mensaje de estado incorrecto.
- **Propuesta:** rama explícita `'liberado'` → badge «LIBERADA», clase `ticket-warning--liberada`, reemplazar la sección QR por «Tu ficha fue liberada por límite de tiempo. Selecciona una opción de pago para reservar de nuevo.» y añadir la clase CSS (hoy solo existen `--pagado` y `--entregado`, `estilos.css:2018/2024`).
- **Impacto tests:** ninguno sobre el texto; `test_billetera.php` no ejecuta ese JS. Requiere añadir la regla CSS y no romper `php -l`.

### F17 — `pagar_reserva_saldo.php:104` · Éxito sin datos de la ficha ni saldo restante · **P2**
- **Actual:** «¡Reserva pagada con tu saldo disponible! Ya puedes presentar tu código QR en el comedor.»
- **Problema:** no confirma qué ficha quedó pagada ni cuánto saldo le queda; el aprendiz no puede verificar el descuento sin ir a la tarjeta de billetera.
- **Propuesta:** «¡Reserva pagada con tu saldo disponible! Ficha #003 confirmada. Tu saldo restante es $8.000 COP. Presenta tu código QR en el comedor.»
- **Impacto tests:** ninguno (solo `php -l`).

### F18 — `procesar_pago.php:145-148` · Advertencia sin siguiente paso · **P2**
- **Actual:** «No se pudo confirmar el pago porque el estado de tu ficha cambió.»
- **Problema:** no indica qué hacer; el aprendiz reintenta en bucle.
- **Propuesta:** «No se pudo confirmar el pago porque el estado de tu ficha cambió. Acércate a Bienestar al Aprendiz con tu documento para verificar el estado.»
- **Impacto tests:** ninguno.

### F19 — `pago_nequi.php:53` y `pago_efectivo.php:39` · Contador «29:45» falso (hardcodeado) · **P1**
- **Actual:** `<p class="alert-title">TIEMPO LÍMITE DE PAGO: 29:45 MIN</p>` (no cambia nunca; el texto siguiente sí dice 30 min).
- **Problema:** es la señal más visible de urgencia y es estática; quien la observa 5 minutos ve que no avanza y pierde la noción real de expiración (`config.reservas` ya calcula `$minutos`).
- **Propuesta:** calcular el restante real desde `reservas.created_at`/`fecha_creacion` (el modelo de `pago_*.php` ya tiene `$codigo_ficha`; requiere una consulta de solo lectura) y renderizar «TIEMPO LÍMITE DE PAGO: 27:12 MIN»; si no se puede calcular, sustituir por «TIENES HASTA LAS 09:27 AM».
- **Impacto tests:** ninguno.

### F20 — `pago_nequi.php:60` vs `pago_efectivo.php:51` · Ventanas de compra contradictorias y hardcodeadas · **P2**
- **Actual:** Nequi «08:00 AM - 09:00 AM»; Efectivo «08:00 AM - 11:30 AM» (mismo trámite, mismo día).
- **Problema:** dos horarios distintos para la misma compra generan desconfianza y reclamos en caja.
- **Propuesta:** un único valor (p. ej. «08:00 AM - 11:30 AM») desde `config/config.local.php` (`app.ventana_compra`) y el mismo texto en ambas pestañas.
- **Impacto tests:** ninguno.

### F21 — `registro.php:123` · Tono «usted» rompe la voz institucional · **P3**
- **Actual:** «Registro exitoso. Por favor inicie sesión.» (resto de la app tutea: «Tu bienestar empieza aquí», «Ingresa tu documento»).
- **Problema:** inconsistencia de trato en el punto de conversión.
- **Propuesta:** «Registro exitoso. Ya puedes iniciar sesión.»
- **Impacto tests:** ninguno.

### F22 — `reservar.php:85` + `index.php:247` · Doble escapado del código de ficha · **P3**
- **Actual:** `'texto' => 'Reserva realizada con éxito… ' . htmlspecialchars($codigo_ficha, …)` y luego `index.php:247` vuelve a aplicar `htmlspecialchars`.
- **Problema:** riesgo de mostrar `&amp;`/`&lt;` si el código llegara a contener caracteres especiales; hoy el código es `#NNN` (sin impacto visible, pero es un antipatrón que ya provocó defectos en otras vistas).
- **Propuesta:** quitar el `htmlspecialchars` del valor de sesión y dejar el escapado solo en la salida.
- **Impacto tests:** ninguno.

---

## 3. Jerga técnica / inglés / rutas internas expuestas

### F23 — `procesar_pago.php:56` · Inglés en mensaje al aprendiz · **P1**
- **Actual:** «No se encontró una reserva válida **associated** a tu cuenta.»
- **Problema:** palabra en inglés en el flujo de pago; delata texto generado/traducido y rompe la institucionalidad.
- **Propuesta:** «No encontramos una reserva activa asociada a tu cuenta. Vuelve a la pantalla principal y reserva tu almuerzo.»
- **Impacto tests:** ninguno.

### F24 — `admin_panel.php:2401` · Códigos técnicos en inglés como motivo visible · **P1**
- **Actual:** `var motivo = json.error || json.code || ('Error HTTP ' + result.status);` → puede mostrar `INSUFFICIENT_BALANCE`, `UNAUTHORIZED`, «Error HTTP 500».
- **Problema:** el operador lee un identificador interno en vez de una instrucción; «Error HTTP 500» no le dice nada.
- **Propuesta:** «No se pudo validar el QR. Verifica tu conexión e intenta de nuevo; si persiste, registra el canje manualmente con el código de la ficha.» y enviar `code` solo a `console.warn` (sin exponerlo en pantalla).
- **Impacto tests:** ninguno.

### F25 — `admin_panel.php:2478` · Error crudo del navegador en inglés · **P1**
- **Actual:** `detail = err.name + (err.message ? ': ' + err.message : '')` → «NotAllowedError: Permission denied», «NotFoundError: Requested device not found».
- **Problema:** el operador de cafetería recibe un error de API del navegador en inglés.
- **Propuesta:** mapear: permiso denegado → «El navegador bloqueó la cámara. Permite el acceso a la cámara en el candado de la barra de direcciones y vuelve a intentar.»; sin cámara → «No se detectó una cámara disponible en este equipo. Usa el ingreso manual del código.»; fallback → «No se pudo activar la cámara.»
- **Impacto tests:** ninguno.

### F26 — `admin_panel.php:2420` · Ruta interna del proyecto expuesta · **P2**
- **Actual:** «Verifica que **assets/js/html5-qrcode.min.js** esté disponible.»
- **Problema:** detalle de implementación/ruta interna ante el operador; no accionable y filtra estructura del servidor.
- **Propuesta:** «No se pudo cargar el lector de QR. Recarga la página; si el problema continúa, registra el canje con el código de la ficha.»
- **Impacto tests:** ninguno.

### F27 — `admin_panel.php:207` y `api/v1/auditoria_listar.php:84` · Código de acción crudo en el badge · **P2**
- **Actual:** `default => ['texto' => $accion, 'clase' => 'badge-neutral']` → cualquier acción no mapeada se pinta como `PAGO_EXPIRADO`/`QR_CANJEADO` etc.
- **Problema:** vocabulario técnico en la tabla de auditoría del administrador; además la función está duplicada en dos archivos y puede divergir.
- **Propuesta:** `default => ['texto' => 'OTRO MOVIMIENTO', 'clase' => 'badge-neutral']` (el código sigue disponible en el detalle y en el log).
- **Impacto tests:** ninguno (ninguno de los literales de la tabla de auditoría está assertado en `test_billetera.php`).

### F28 — `api/v1/*` · Tres vocabularios distintos para «sin sesión» y un `success:true` con HTTP 401 · **P2**
- **Actual (comprobado en vivo):**
  - `estado_tiempo_real.php` → 401 `{"success":false,"error":"No autorizado","code":"UNAUTHORIZED"}`
  - `canjear.php` → 401 `{"success":false,"error":"Sesión no iniciada","code":"UNAUTHORIZED"}`
  - `reservar.php` → 401 `{"success":false,"error":"No autenticado","code":"UNAUTHORIZED"}`
  - `sesion.php` → **401** pero `{"success":true,"data":{"autenticado":false}}`
- **Problema:** el mismo hecho tiene 3 redacciones y `sesion.php` rompe el contrato (`success:true` con error HTTP): clientes que revisan `res.ok` y clientes que revisan `json.success` interpretan distinto.
- **Propuesta:** todas → `{"success":false,"error":"Tu sesión expiró. Vuelve a iniciar sesión.","code":"UNAUTHORIZED"}`; en `sesion.php` mantener HTTP 200 con `success:true, data.autenticado=false` (es una consulta de estado, no un error) y documentarlo.
- **Impacto tests:** ninguno directo. **Atención:** cambiar textos aquí exige revisar `tests/qr_e2e_http.php` y el JS consumidor.

### F29 — `api/v1/exportar_reporte.php:105` · Error no-JSON y sin siguiente paso · **P3**
- **Actual:** `text/plain` «No se pudo generar el reporte.»
- **Problema:** el resto de `api/v1/` responde JSON con `success`/`code`; este endpoint rompe la convención y no sugiere qué hacer.
- **Propuesta:** «No se pudo generar el reporte. Ajusta el rango de fechas e intenta de nuevo.» (mantener `text/plain` porque es descarga).
- **Impacto tests:** ninguno.

### F30 — Cadenas QR con jerga, pero **bloqueadas por pruebas** · **P2 (informativo)**
- `procesar_pago.php:147` «…el estado de tu ficha cambió.», `api/v1/canjear.php:74` «QR Falso o Manipulado», `api/v1/canjear.php:77+` «Alerta: Este QR ya fue canjeado», `qr_token.php:254/261` «QR Inválido o Expirado».
- Están **assertadas literalmente** en `tests/qr_token.php` (L319, L343, L347) y `tests/qr_e2e_http.php` (L179, L275, L286) → **no** son `test_billetera.php`, pero cambiarlas implica actualizar esas pruebas. En esta pasada recomiendo **no tocarlas**; solo dejar constancia de que «QR Falso o Manipulado» es vocabulario técnico para el aprendiz.

---

## 4. Banners de alerta: accesibilidad y presentación (verificado en navegador)

### F31 — `login.php:196` · Banner sin `role="alert"` · **P1**
- **Actual:** `<div class="alert-box-<?= … ?> " style="margin-bottom: 16px;">` — **sin** `role` ni `aria-live`; con `style` inline (prohibido por CSP/skill).
- **Comprobado en navegador:** al enviar el formulario vacío el banner **sí se ve** (fondo rojo claro, borde izquierdo rojo, texto «Por favor ingresa tu documento y contraseña.»), pero el Árbol de Accesibilidad no lo anuncia como alerta (el DOM no contiene `role="alert"`).
- **Problema:** usuarios con lector de pantalla no se enteran del error tras el redirect.
- **Propuesta:** `<div class="alert-box alert-flash alert-box-danger" role="alert">` y quitar el `style` inline (mover el margen a una clase/utility existente de `estilos.css`).
- **Impacto tests:** ninguno. *Excepción AppSec:* el **texto** no se toca, solo el atributo.

### F32 — `admin_panel.php:1133` · Banner admin sin `role` y sin clase base · **P1**
- **Actual:** `<div class="<?= $alert_class ?>" style="margin-bottom: var(--space-20);">` (`$alert_class` = `alert-box-danger|warning|success`).
- **Problema:** (a) no se anuncia como alerta — la única región viva del panel es el feedback del escáner (`admin_panel.php:1195` `aria-live="polite"`), que no cubre los flash de aprobación/rechazo de recargas; (b) `style` inline (CSP); (c) falta la clase base `.alert-box` (pierde el `gap`/`margin` previstos en `estilos.css:802`).
- **Propuesta:** `<div class="alert-box <?= $alert_class ?>" role="alert">` + clase de utilidad para el margen.
- **Impacto tests:** ninguno; `test_billetera.php` solo exige `php -l` de `admin_panel.php`.

### F33 — `index.php:245` · Clase muerta `alert-flash` · **P3**
- **Actual:** usa `.alert-box alert-flash …`, pero `estilos.css` no define `.alert-flash`.
- **Problema:** ruido de mantenimiento; el layout funciona solo por `.alert-box`.
- **Propuesta:** eliminar la clase o definirla (preferible eliminarla).
- **Impacto tests:** ninguno.

### F34 — Contraste/forma de banners: **conforme**
- `alert-box-danger` (`estilos.css:791-800`) y `alert-box-success` (`754-763`) usan tokens, no degradados ni glassmorphism; el banner renderizado en login se ve correcto (verificado con captura). Sin hallazgos.

---

## 5. Observaciones fuera de alcance (no se tocó nada)

1. **`ficha_liberada.php:21` vs esquema:** consulta `SELECT codigo_ficha, fecha_creacion` y usa `$reserva_liberada['fecha_creacion']` (L67). `database.sql:39` y `tests/` usan `fecha_creacion`, pero `AGENTS.md` documenta `created_at` y el modelo escribe `created_at` con fallback. Si el entorno real solo tiene `created_at`, esta página lanzaría `SQLSTATE[42S22]` y caería en F14 (redirect mudo). Conviene unificar el esquema con el modelo.
2. **`models/BilleteraModel.php:120-121`:** `validarComprobanteHash` lanza `RuntimeException` aunque su docblock declara `InvalidArgumentException`; los `catch` de los llamadores discriminan por tipo, así que un comprobante inválido puede terminar en el genérico (refuerza F11).
3. **`pago_efectivo.php:127`** `onclick="window.location.href='index.php'"` y decenas de `style=""` en `pago_nequi.php` / `pago_efectivo.php` / `admin_panel.php`: violan `AGENTS.md §1` y la skill, pero son **estilos/markup**, no mensajes; se dejan señalados sin parche en esta pasada.
4. **`admin_etiqueta_movimiento()` duplicada** en `admin_panel.php:194` y `api/v1/auditoria_listar.php:71`: riesgo de divergencia (misma etiqueta hoy).
5. **Falta `favicon.ico`:** el log del servidor local registra `[404]: GET /favicon.ico - No such file or directory` en cada visita. No hay `<link rel="icon">` en las vistas (sí `apple-touch-icon`). Es un 404 inocuo pero visible en la pestaña del navegador y ruido en logs; se propone añadir el icono y el `<link>` en las vistas.

---

## 6. Resumen de impacto en `tests/test_billetera.php`

- Ninguna de las propuestas F1–F33 modifica literales assertados por `test_billetera.php`. Las únicas cadenas que esa prueba exige de la UI son:
  - `index.php`: `Reservar y pagar con saldo ($2.000)`, `Pagar en efectivo / Nequi`, `Selecciona una opción de pago arriba para generar tu código QR.`, y el `<span id="wallet-comprobante-nombre" class="wallet-upload__filename" aria-live="polite"></span>`;
  - `admin_panel.php`: `<th>Estado</th><th>Aprobado por</th><th>Acciones</th>`, `No hay recargas pendientes`, `r.aprobador_nombre`, `r.procesado_en`, `value="aprobar"`, `value="rechazar"`, `action="procesar_recarga.php"`.
- `test_billetera.php` **no** asserta ningún texto de error/éxito, ni `role="alert"`, ni los títulos del flash. Sí ejecuta `php -l` sobre `models/BilleteraModel.php`, `solicitar_recarga.php`, `ver_comprobante.php`, `index.php`, `admin_panel.php` y `tests/test_billetera.php`, y exige los conteos de `beginTransaction`/`commit(`/`rollBack`/`FOR UPDATE`.
- **Único riesgo externo:** F30 (textos de QR) está cubierto por `tests/qr_token.php` y `tests/qr_e2e_http.php`; por eso queda fuera.
- Criterio de aceptación para cualquier parche posterior: `php -l` limpio + `16 pruebas, 0 fallos` (no puede bajar el conteo).

---

## 7. Anexo — Evidencia de verificación (en vivo, sin cambios)

### 7.1 Endpoints `api/v1/` (servidor local efímero `php -S 127.0.0.1:8099`)

```
GET  /api/v1/estado_tiempo_real.php  → 401 {"success":false,"error":"No autorizado","code":"UNAUTHORIZED"}
POST /api/v1/canjear.php             → 401 {"success":false,"error":"Sesión no iniciada","code":"UNAUTHORIZED"}
POST /api/v1/reservar.php            → 401 {"success":false,"error":"No autenticado","code":"UNAUTHORIZED"}
POST /api/v1/estado_tiempo_real.php  → 405 {"success":false,"error":"Método no permitido","code":"METHOD_NOT_ALLOWED"}
GET  /api/v1/auditoria_listar.php    → 403 {"success":false,"error":"Acceso denegado"}
GET  /api/v1/exportar_reporte.php    → 403 texto plano: Acceso denegado.
GET  /api/v1/csrf.php                → 200 {"success":true,"data":{"csrf_token":"…"}}
GET  /api/v1/sesion.php              → 401 {"success":true,"data":{"autenticado":false}}
```

### 7.2 Render del banner en navegador (`login.php`, POST con campos vacíos)

HTML efectivamente recibido tras el redirect (escapado en el código, texto ya limpio):

```html
<!-- login.php:196 -->
<div class="alert-box-danger" style="margin-bottom: 16px;">
  <p style="margin: 0; font-size: 0.875rem; font-weight: 600;">Por favor ingresa tu documento y contraseña.</p>
</div>
```

Resultado observado: el banner se muestra correctamente (fondo rojo claro, borde izquierdo rojo, texto legible, sin desbordes ni solapamientos a 784 px de ancho), pero **no** expone `role="alert"` ni `aria-live`, por lo que no se anuncia a lectores de pantalla. En `admin_panel.php:1133` el banner tampoco lo tiene; en `restablecer.php:216` sí existe un `role="status"`.

### 7.3 Estado de la suite

```
C:\xampp\php\php.exe tests\test_billetera.php
16 pruebas ejecutadas, 0 fallos.
```

`ui_guard.mjs` **no** se ejecutó: requiere `GUARD_USER`/`GUARD_PASS` de una cuenta admin de pruebas, no disponibles en esta sesión. Las pantallas autenticadas quedan, por tanto, **sin verificación visual completa** (solo se verificó `login.php` y las respuestas JSON de los endpoints).

---

## 8. Estado de la misión

- **Cambios aplicados: ninguno.** No se modificó, creó ni eliminó ningún archivo del proyecto durante la auditoría.
- **Lote sugerido para una primera iteración** (mayor impacto, menor riesgo): F23, F1, F4, F15, F16, F24, F25, F31, F32.
- Pendiente de aprobación explícita antes de aplicar cualquier cambio.
