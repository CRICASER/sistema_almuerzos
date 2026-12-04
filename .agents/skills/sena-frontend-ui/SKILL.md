---
name: sena-frontend-ui
description: Úsala SIEMPRE que crees o modifiques vistas .php, public/assets/css/estilos.css o JS de interfaz del sistema de almuerzos SENA (tablas, formularios, pestañas, paginación, responsive, accesibilidad, estados de UI). Define tokens de diseño, reglas de tablas, mobile-first, accesibilidad WCAG AA y el bucle de verificación geométrica con Playwright.
---

# Skill: Ingeniería Frontend & UI/UX Institucional SENA

Objetivo: que cada pantalla se vea y se comporte como la haría un frontend senior: consistente, accesible, sin desbordes y con todos sus estados resueltos. Cada regla trae su motivo; si te encuentras con un caso no previsto, aplica el motivo, no solo la letra.

## 0. Cómo trabajar (orden obligatorio)
1. Lee esta skill completa y abre `public/assets/css/estilos.css` para reutilizar clases y tokens existentes antes de crear nuevos.
2. Reutiliza antes de crear: si ya existe un componente (`.btn`, `.badge`, `.tabla`, `.paginacion`), úsalo. No dupliques estilos.
3. Implementa mobile-first (sección 3), con todos los estados (sección 5).
4. Verifica con el bucle de la sección 10 antes de entregar.
5. Tu alcance es la tarea pedida. No reformatees ni refactorices código que no tocaste.

## 1. Stack y restricciones técnicas
- **Solo CSS3 nativo en `public/assets/css/estilos.css` (fuente en `public/assets/css/modules/`) y Vanilla JS (IIFE) en `public/assets/js/`.** No Tailwind (`w-1/5`, `bg-[#...]`, `px-4`, `truncate`), no frameworks, no React (`frontend/` es legado inactivo).
  *Motivo:* no existe paso de build y la CSP bloquea CDNs.
- **CSP estricta (`default-src 'self'`).** Consecuencias que debes respetar:
  - Sin atributos `style="..."` ni handlers inline (`onclick="..."`). Usa clases y `addEventListener`.
  - Sin CDNs de JS, CSS, fuentes o iconos. Iconos como SVG inline o sprite local.
  - Fuentes: solo la pila del sistema (`--font`).
- **Cache-busting con helper único**, no con `filemtime` repetido a mano:
  ```php
  <link rel="stylesheet" href="<?= asset('css/estilos.css') ?>">
  <script src="<?= asset('js/archivo.js') ?>" defer></script>
  ```
  `asset()` resuelve la ruta desde la raíz del proyecto y añade `?v=<filemtime>`. Si el helper no existe, créalo una sola vez en `config/seguridad.php` dentro de `if (!function_exists('asset'))` (no en cada vista), con fallback a `time()` si `filemtime` devuelve `false`.
  *Motivo:* `__DIR__` cambia según la carpeta de la vista y rompe la ruta.
- **Escapado de salida obligatorio.** Todo dato dinámico se imprime con el helper `e()` (`htmlspecialchars($v, ENT_QUOTES, 'UTF-8')`), definido una sola vez en `config/seguridad.php` con `function_exists`. Nunca `echo $dato` crudo (nombres de aprendices, detalles de auditoría, referencias de recarga).
  *Motivo:* XSS almacenado.
- `<html lang="es">`, `<meta charset="utf-8">` y `<meta name="viewport" content="width=device-width, initial-scale=1">` en toda página.
- Interfaz siempre en español, tono institucional y claro (sin jerga técnica en mensajes al usuario).

## 2. Tokens de diseño (fuente única de verdad)
Declara en `:root` y **úsalos siempre con `var(--...)`**. Prohibido hex, píxeles de espaciado o sombras sueltas fuera de `:root`. Cero `!important`.

```css
:root {
  /* Marca */
  --c-primary: #0B3B1E;      /* botón principal, pestaña activa, cabecera, canal Saldo */
  --c-secondary: #2E7D32;    /* hover, canal Nequi, aprobado */
  /* Informativo (pendientes, canal Efectivo). NO usar rojo para contadores */
  --c-warn-bg: #FEF3C7;  --c-warn-text: #92400E;  --c-warn-border: #F59E0B;
  /* Destructivo: SOLO Rechazar/Eliminar/Liberar */
  --c-danger: #B91C1C;   --c-danger-bg: #FEE2E2;
  /* Superficies */
  --c-surface: #FFFFFF;  --c-subtle: #F8FAFC;  --c-border: #E2E8F0;  --c-muted: #475569;
  --c-text: #0F172A;
  --c-focus: #1D4ED8;
  /* Espaciado (escala de 4px) */
  --sp-1: 4px; --sp-2: 8px; --sp-3: 12px; --sp-4: 16px; --sp-6: 24px; --sp-8: 32px;
  /* Forma */
  --radius: 8px;  --radius-sm: 4px;
  --shadow-1: 0 1px 2px rgba(15, 23, 42, .08);
  --shadow-2: 0 4px 12px rgba(15, 23, 42, .12);
  /* Tipografía */
  --font: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
  --fs-sm: .875rem; --fs-base: 1rem; --fs-lg: 1.25rem; --fs-xl: 1.5rem;
  --lh: 1.5;
  /* Capas */
  --z-sticky: 10; --z-dropdown: 20; --z-modal: 100; --z-toast: 200;
  /* Tamaño táctil */
  --tap: 44px;
}
```

Jerarquía tipográfica: un solo `h1` por pantalla (`--fs-xl`), `h2` secciones (`--fs-lg`), texto base `--fs-base`, notas y sublíneas `--fs-sm`. No saltes niveles de encabezado. No uses texto de menos de `--fs-sm`.

## 3. Mobile-First real
- El CSS **base es móvil**. Se extiende hacia arriba con `@media (min-width: ...)`. En reglas nuevas no escribas bloques `max-width` (se pisan con los `min-width` y duplican reglas); el CSS heredado que ya los usa se migra solo si la tarea toca ese componente.
- Puntos de quiebre: `640px`, `769px` (escritorio), `1024px`.
- Base móvil: `body { overflow-x: hidden; }`, contenedores con `min-width: 0; max-width: 100%;`, `img, svg { max-width: 100%; height: auto; }`.
- Todo `<input>`, `<select>` y `<textarea>` con `font-size: 16px` como mínimo (evita zoom automático en iOS/Android).
- Todo botón, enlace-botón, pestaña e ícono interactivo mide mínimo `var(--tap)` × `var(--tap)` (44×44 px). Separación mínima entre objetivos táctiles: `var(--sp-2)`.
- Sin hover como única vía: toda acción alcanzable con toque y con teclado.
- `prefers-reduced-motion: reduce` desactiva transiciones y animaciones.

## 4. Reglas de oro para tablas (cero solapamiento, cero scroll horizontal)
"Cero scroll" significa: **ningún scroll horizontal de página ni scroll interno de tabla en escritorio.** La página sí puede crecer hacia abajo.

### 4.1 Escritorio (`@media (min-width: 769px)`)
- El contenedor central mide ~`620px–760px`. **Máximo 5 columnas.** Consolida datos relacionados apilados en una misma celda.
- `table-layout: fixed; width: 100%; border-collapse: collapse;` y `box-sizing: border-box` en `th` y `td`. Los anchos porcentuales suman **exactamente `100%`**.
- Cabeceras cortas (`FECHA`, `MONTO`, `COMPROBANTE`, `ACCIONES`, `IP`): `white-space: nowrap` y ancho suficiente. **Nunca partir una palabra de cabecera** (`COMPROBA / NTE`).
- Celdas de texto variable (`Detalle`, `Aprendiz`): `overflow-wrap: break-word; word-break: normal;` y `padding: 12px 10px` (mínimo 16px de aire respecto a badges contiguos).
- Badges: nunca truncados (`white-space: nowrap`, `max-width: 100%`). Si no caben, se reduce el texto del contenido vecino, no el badge.

### 4.2 Móvil (regla general, aplica a toda tabla de más de 3 columnas)
- Por debajo de `769px` la tabla se transforma en **tarjetas apiladas**: `thead` oculto accesiblemente (visually-hidden, no `display:none`), cada `td` en bloque con `data-label="..."` mostrado con `td::before { content: attr(data-label); }`.
- Cada fila-tarjeta: borde `--c-border`, `--radius`, `--sp-3` de padding, `--sp-3` de separación entre tarjetas.
- Acciones de la fila al final de la tarjeta, con botones de 44×44 mínimo.
- En auditoría, ocultar `.td-ip` en móvil.

### 4.3 Estructura canónica `#tab-recargas` (suma = 100%)
| Col | Ancho | Contenido |
|---|---|---|
| 1 | 22% | **Aprendiz**: nombre completo + sublínea `DOC. … · Saldo: …` |
| 2 | 17% | **Monto / Método**: `$20.000 COP` arriba, método abajo |
| 3 | 18% | **Comprobante**: `white-space: nowrap; text-align: center;` botón compacto `Ver pantallazo` o `—` |
| 4 | 23% | **Estado / Aprobado por**: badge arriba; fecha y aprobador abajo |
| 5 | 20% | **Acciones**: formularios `POST` con `csrf_field()` para Aprobar/Rechazar, o badges finalizados |

### 4.4 Estructura canónica `#tab-auditoria` (suma = 100%)
Sub-pestañas AJAX (`Sesiones`, `Recargas`, `Canjes`) vía `app/Controllers/Api/AuditoriaListarController.php`, `LIMIT 10`.

Vistas: `views/auth/`, `views/aprendiz/`, `views/admin/` y parciales en `views/partials/`. Toda ruta interna se resuelve con `BASE_PATH` (definido en `public/index.php`).
| Col | Ancho | Contenido |
|---|---|---|
| 1 | 14% | Fecha |
| 2 | 15% | Usuario |
| 3 | 24% | Resultado (badge sin truncar) |
| 4 | 31% | Detalle |
| 5 | 16% | IP (`white-space: nowrap; text-align: right; padding-right: 16px;`) |

## 5. Estados de interfaz (todo componente los tiene)
Antes de dar una vista por terminada, comprueba que existan **todos**:
- **Interacción:** `:hover`, `:focus-visible`, `:active`, `:disabled` / `[aria-disabled="true"]`.
- **Carga:** texto "Cargando…" o skeleton en zonas AJAX, con `aria-busy="true"` mientras dura.
- **Vacío:** mensaje útil, p. ej. "No hay recargas pendientes." (nunca una tabla vacía sin explicación).
- **Error:** si falla el AJAX, mensaje en español + botón "Reintentar". Nunca fallar en silencio ni dejar el spinner infinito.
- **Éxito/feedback:** mensajes flash con `role="status"` (informativo) o `role="alert"` (error).

## 6. Componentes

### Botones
- **Primario** (`--c-primary`): una sola acción principal por zona.
- **Secundario** (borde `--c-primary`, fondo transparente).
- **Destructivo** (`--c-danger`): Rechazar, Eliminar, Liberar. Pide confirmación con un `<dialog>` propio (texto claro: qué se hace y sobre quién). Prohibido `confirm()` y `onclick` inline.
- Todo botón de envío se **desactiva y muestra "Procesando…"** tras el primer clic para evitar doble envío (crítico en Aprobar recarga, Canjear, Reservar). Se rehabilita si la petición falla.

### Badges
- Siempre con **texto** además de color (nunca solo color).
- Ámbar para pendientes/informativos, verde secundario para aprobado, `--c-danger-bg`/`--c-danger` para rechazado/error.

### Pestañas
- `role="tablist"` / `role="tab"` / `role="tabpanel"`, `aria-selected`, `aria-controls`, `tabindex` gestionado (solo la activa en el orden de tabulación).
- Navegación con flechas ← → y Home/End.
- La pestaña activa se refleja en la URL (`?tab=auditoria&sub=canjes&p=2`) para sobrevivir a recargas y poder compartir el enlace.

### Formularios
- `<label for>` en todo campo, nunca solo `placeholder`.
- Validación junto al campo, en español claro, con `aria-describedby` y `aria-invalid`.
- Subida de comprobante: `accept` explícito, límite de tamaño visible y vista previa o nombre del archivo elegido.
- Toda mutación es `POST` con `csrf_field()`. Nunca `<a href>` GET para aprobar, rechazar, canjear o liberar.

### Pantalla del QR (canje en la fila del comedor)
- Tamaño mínimo `240px`, fondo blanco con margen blanco (quiet zone) de al menos 16px, contraste máximo, nunca redondear ni superponer elementos sobre el código.
- Debe verse completo en `320px` de ancho sin scroll.

## 7. Paginación
- **Servidor:** `COUNT(*)` + `LIMIT/OFFSET` con `bindValue(..., PDO::PARAM_INT)`. Obligatorio: con `EMULATE_PREPARES => false` un `LIMIT` enlazado como string lanza error.
- `page` validada: entero ≥ 1, acotada a `[1, totalPaginas]`. Tamaño de página fijo (10).
- **Interfaz:** `‹ Anterior · Página 2 de 7 · Siguiente ›`
  - Botones de 44×44, deshabilitados en los extremos (`disabled` + `aria-label="Página anterior"` / `"Página siguiente"`).
  - Contenedor `<nav aria-label="Paginación">`.
- **Al cambiar de página (AJAX):** estado de carga, luego foco al inicio de la tabla y anuncio en una región `aria-live="polite"` ("Página 2 de 7").
- Se conserva sub-pestaña y página en la URL (`?tab=…&sub=…&p=…`).
- En móvil se muestran solo Anterior / Siguiente y el texto "Página X de Y".
- Si hay 0 resultados: estado vacío, sin controles de paginación.

## 8. Accesibilidad (WCAG 2.1 AA, no negociable)
- Contraste de texto ≥ **4.5:1** (≥ 3:1 en texto grande e iconos). Comprueba especialmente texto sobre ámbar y sobre `--c-primary`.
- Foco visible siempre: `:focus-visible { outline: 3px solid var(--c-focus); outline-offset: 2px; }`. Nunca `outline: none` sin reemplazo.
- Todo interactivo operable con teclado, en orden lógico.
- `aria-live="polite"` en zonas que se actualizan por AJAX.
- Imágenes informativas con `alt`; decorativas con `alt=""`. Iconos solos llevan `aria-label`.
- No transmitir información solo por color.
- Jerarquía `h1`→`h3` sin saltos; landmarks (`header`, `nav`, `main`).

## 9. Formato y dominio (Colombia)
- Moneda: `Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 })` en JS; en PHP, `number_format($v, 0, ',', '.')` → `$20.000 COP`.
- Fechas `dd/mm/aaaa` y hora 24 h o `a. m./p. m.` de forma consistente; zona `America/Bogota`.
- Contenido por rol (`usuarios.rol`): el aprendiz ve reservas, saldo, QR y recargas propias; el administrador ve aprobación de recargas y auditoría. Nunca renderizar controles de administrador a un aprendiz, ni siquiera ocultos con CSS.

## 10. Bucle de Self-Healing Visual (antes de entregar)
Cuando modifiques CSS o vistas:
1. Ejecuta `node tests/ui_guard.mjs` con el servidor local activo y `GUARD_USER` / `GUARD_PASS` definidos (cuenta de administrador de pruebas). Sin credenciales solo se revisan login, registro y restablecer: las tablas NO quedan verificadas y debes reportarlo así.
2. Se prueba en **5 viewports**: `320×568`, `375×812`, `768×1024`, `769×900`, `1280×800` (y `1024×768` si hay layout propio).
3. Se prueba con **datos de peor caso**: nombre de 60 caracteres, `$1.000.000 COP`, aprobador con nombre largo, detalle de 200 caracteres sin espacios.
4. Invariantes que deben dar **0 fallos**:
   - **Sin desbordamiento horizontal de página:** `document.documentElement.scrollWidth <= window.innerWidth`.
   - **Sin desbordamiento de contenido en celdas:** para cada `td`/`th`, `scrollWidth <= clientWidth + 1`, y todo hijo (badge, botón) cumple `hijo.right <= celda.right`. *(Con `table-layout: fixed` las celdas siempre son contiguas, por eso comparar `td[i].right` con `td[i+1].left` no detecta nada.)*
   - **Sin cabeceras truncadas:** `th.scrollWidth <= th.clientWidth + 1`.
   - **Áreas táctiles:** en móvil, todo botón/enlace/pestaña ≥ 44×44.
   - **Campos:** `font-size >= 16px` en `input`, `select`, `textarea`.
   - **Consola limpia:** 0 errores de consola y 0 recursos bloqueados por la CSP.
5. Si algo falla, ajusta porcentajes/paddings/contenido y vuelve a medir. **Máximo 3 iteraciones.** Si persiste, deja de tocar valores, **reporta el fallo con la medición exacta** (selector, viewport, valores) y propón alternativas. No entregues como "verificado" algo que no pasó.
6. Si el servidor local no está activo o Playwright no corre, dilo explícitamente en el reporte: la UI queda **sin verificar**, no "verificada".
7. Revisa las capturas por viewport que genera el guard antes de cerrar.

## 11. Antipatrones (no hacer)
- Valores mágicos (`margin-left: 13px`) en lugar de tokens.
- `!important`, `outline: none` sin reemplazo, `display:none` en `thead` sin alternativa accesible.
- Anchos fijos en píxeles en contenedores que deben fluir.
- `alert()`, `confirm()`, `prompt()` para feedback.
- Rojo para contadores informativos (usa ámbar).
- Texto de interfaz en inglés o mezcla de idiomas.
- Duplicar una clase existente con otro nombre.

### Reglas Anti-Clichés de IA (Estética Operativa Institucional SENA)
- **Cero adornos SaaS genéricos:** Prohibido usar degradados llamativos, sombras difusas exageradas, efectos *glassmorphism* (`backdrop-filter: blur`) o formas decorativas flotantes. Usa superficies planas (`--c-surface`) con bordes nítidos de `1px solid var(--c-border)`.
- **Cero emojis en cabeceras o botones operativos:** En el panel administrativo, usa texto institucional limpio o iconos SVG minimalistas de `16–18px` en un solo trazo, nunca emojis (`🚀`, `✨`, `🔥`, `📊`) en títulos ni botones.
- **Números tabulares (`font-variant-numeric: tabular-nums`):** Obligatorio en montos (`$2.000 COP`, `$20.000 COP`), consecutivos (`#001`), documentos y fechas para que las columnas numéricas queden alineadas verticalmente.
- **Densidad operativa, no relleno vacío:** No añadas banners de bienvenida, ilustraciones decorativas ni espacios blancos excesivos en el panel de administración; prioriza que el operador vea los datos y acciones clave sin hacer scroll innecesario.
