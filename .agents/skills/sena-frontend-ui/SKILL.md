---
name: sena-frontend-ui
description: Estándares de diseño institucional SENA, tablas sin solapamiento, diseño responsivo móvil/escritorio y bucle de autoverificación geométrica en Playwright.
---

# Skill: Ingeniería Frontend & UI/UX Institucional SENA

## 1. Identidad Visual, Stack CSS y Paleta Oficial
- **Stack CSS estricto:** Las vistas `.php` de producción usan **exclusivamente CSS3 nativo en `assets/css/estilos.css`** y Vanilla JS (IIFE). **PROHIBIDO usar clases utilitarias de Tailwind CSS** (`w-1/5`, `bg-[#...]`, `px-4`, `truncate`) en las vistas PHP; todos los estilos deben escribirse directamente en `assets/css/estilos.css`.
- **Versionado obligatorio (Cache-Busting):** Toda inclusión de CSS o JS en vistas PHP debe llevar timestamp dinámico:
  `<link rel="stylesheet" href="assets/css/estilos.css?v=<?= filemtime(__DIR__ . '/assets/css/estilos.css') ?>">`
  `<script src="assets/js/archivo.js?v=<?= filemtime(__DIR__ . '/assets/js/archivo.js') ?>"></script>`
- **Verde Institucional Primario:** `#0B3B1E` (botones principales, pestaña activa, cabecera superior, canal Saldo).
- **Verde Secundario:** `#2E7D32` (hover, canal Nequi, estados aprobados).
- **Ámbar Informativo:** `#FEF3C7` fondo / `#92400E` texto / `#F59E0B` borde (badges de pendientes en caja/recargas, canal Efectivo). **No uses rojo `#D32F2F` para contadores informativos.**
- **Superficies y Bordes:** `#FFFFFF` tarjetas, `#F8FAFC` cabeceras de tabla, `#E2E8F0` bordes suaves, `#475569` texto secundario.

## 2. Reglas de Oro para Tablas (Cero Solapamiento y Cero Scroll en Escritorio)
- En escritorio (`@media (min-width: 769px)`), el contenedor central mide ~`620px–760px`. **Nunca diseñes tablas de más de 5 columnas** en ese espacio; consolida datos relacionados en columnas verticales.
- Usa `table-layout: fixed; width: 100%; border-collapse: collapse;` con `box-sizing: border-box;` en `th` y `td`, y anchos porcentuales que sumen **exactamente `100%`**.
- **Prohibido partir palabras de cabecera a la mitad** (ej. `COMPROBA / NTE`): toda cabecera corta (`FECHA`, `MONTO`, `COMPROBANTE`, `ACCIONES`, `IP`) debe tener ancho suficiente y `white-space: nowrap`.
- Toda celda de texto variable (`Detalle`, `Aprendiz`) debe llevar `overflow-wrap: break-word; word-break: normal;` y relleno lateral (`padding: 12px 10px`) para dejar al menos `16px` de aire respecto a badges adyacentes.

### Estructura Canónica de la Tabla de Recargas (`#tab-recargas`, suma = 100%)
- **Col 1 (22%):** Aprendiz (Nombre completo + sublínea `DOC. … · Saldo: …`)
- **Col 2 (17%):** Monto / Método (`$20.000 COP` arriba, método abajo)
- **Col 3 (18%):** Comprobante (`white-space: nowrap; text-align: center;`, botón compacto `Ver pantallazo` o `—`)
- **Col 4 (23%):** Estado / Aprobado por (Badge arriba, fecha y aprobador abajo)
- **Col 5 (20%):** Acciones (Formularios `POST` con `csrf_field()` para Aprobar/Rechazar o badges finalizados)

### Estructura Canónica de la Tabla de Auditoría (`#tab-auditoria`, suma = 100%)
- Sub-pestañas AJAX (`Sesiones`, `Recargas`, `Canjes`) vía `api/v1/auditoria_listar.php` (`LIMIT 10`, sin scroll vertical interno en escritorio).
- **Col 1 (14%):** Fecha · **Col 2 (15%):** Usuario · **Col 3 (24%):** Resultado (badge sin truncar) · **Col 4 (31%):** Detalle · **Col 5 (16%):** IP (`white-space: nowrap; text-align: right; padding-right: 16px;`).

## 3. Reglas Mobile-First (`@media (max-width: 768px)`)
- `body { overflow-x: hidden; }` y contenedores principales con `min-width: 0; max-width: 100%;`.
- Todos los `<input>` y `<select>` deben tener `font-size: 16px` para evitar zoom automático en iOS/Android.
- Todos los botones e íconos interactivos deben tener área táctil mínima de `44×44 px`.
- La tabla de `#tab-auditoria` se transforma en tarjetas apiladas con `data-label="..."` y oculta `.td-ip` en móvil.

## 4. Bucle de Self-Healing Visual (Autocorrección antes de Entregar)
Cuando modifiques CSS o vistas HTML/PHP:
1. Ejecuta `node tests/ui_guard.mjs` (o abre Playwright en `1280×800` y `375×812`).
2. Verifica tres invariantes geométricas:
   - **Cero desbordamiento horizontal:** `document.documentElement.scrollWidth <= window.innerWidth`.
   - **Cero colisión entre columnas:** para cada fila `tr`, `td[i].getBoundingClientRect().right <= td[i+1].getBoundingClientRect().left`.
   - **Cero truncamiento de cabeceras:** `th.scrollWidth <= th.clientWidth + 1`.
3. Si cualquiera de las 3 falla, **ajusta los porcentajes o paddings y vuelve a medir** hasta obtener `0` fallos antes de entregar tu respuesta final.
