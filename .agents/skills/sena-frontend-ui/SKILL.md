---
name: sena-frontend-ui
description: Estándares de diseño institucional SENA, tablas sin solapamiento, diseño responsivo móvil/escritorio y bucle de autoverificación geométrica en Playwright.
---

# Skill: Ingeniería Frontend & UI/UX Institucional SENA

## 1. Identidad Visual y Paleta Oficial
- **Verde Institucional Primario:** `#0B3B1E` (botones principales, pestaña activa, cabecera superior, canal Saldo).
- **Verde Secundario:** `#2E7D32` (hover, canal Nequi, estados aprobados).
- **Ámbar Informativo:** `#FEF3C7` fondo / `#92400E` texto / `#F59E0B` borde (badges de pendientes en caja/recargas, canal Efectivo). **No uses rojo `#D32F2F` para contadores informativos.**
- **Superficies y Bordes:** `#FFFFFF` tarjetas, `#F8FAFC` cabeceras de tabla, `#E2E8F0` bordes suaves, `#475569` texto secundario.

## 2. Reglas de Oro para Tablas (Cero Solapamiento y Cero Scroll en Escritorio)
- En escritorio (`@media (min-width: 769px)`), el contenedor central mide ~`620px–760px`. **Nunca diseñes tablas de más de 5 columnas** en ese espacio; consolida datos relacionados en columnas verticales (ej. `Monto / Método`, `Estado / Aprobado por`).
- Usa `table-layout: fixed; width: 100%; border-collapse: collapse;` con `box-sizing: border-box;` en `th` y `td`, y anchos porcentuales que sumen **exactamente `100%`**.
- **Prohibido partir palabras de cabecera a la mitad** (ej. `COMPROBA / NTE`): toda cabecera corta (`FECHA`, `MONTO`, `COMPROBANTE`, `ACCIONES`, `IP`) debe tener ancho suficiente y `white-space: nowrap`.
- Toda celda de texto variable (`Detalle`, `Aprendiz`) debe llevar `overflow-wrap: break-word; word-break: normal;` y relleno lateral (`padding: 12px 10px`) para dejar al menos `16px` de aire respecto a badges adyacentes.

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
