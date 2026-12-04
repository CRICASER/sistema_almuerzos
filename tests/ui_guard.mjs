// Guardián geométrico UI/UX (5 viewports: 320, 375, 768, 769, 1280 + consola/CSP + inputs 16px)
// Uso: node tests/ui_guard.mjs [BASE_URL]
// Opcional para auditar paneles autenticados: GUARD_USER=... GUARD_PASS=... node tests/ui_guard.mjs
import { createRequire } from 'module';
const require = createRequire(import.meta.url);

let chromium;
try {
  ({ chromium } = require('playwright'));
} catch {
  ({ chromium } = require('C:\\xampp\\htdocs\\almuerzos_qa\\qa\\node_modules\\playwright'));
}

const BASE_URL = process.argv[2] || 'http://localhost/sistema_almuerzos';
const VIEWPORTS = [
  { name: 'mobile-320', width: 320, height: 568 },
  { name: 'mobile-375', width: 375, height: 812 },
  { name: 'tablet-768', width: 768, height: 1024 },
  { name: 'desktop-769', width: 769, height: 900 },
  { name: 'desktop-1280', width: 1280, height: 800 }
];

async function lanzarNavegador() {
  let ultimoError;
  for (const channel of [undefined, 'msedge', 'chrome']) {
    try {
      return await chromium.launch({ headless: true, ...(channel ? { channel } : {}) });
    } catch (error) {
      ultimoError = error;
    }
  }
  throw ultimoError;
}

async function iniciarSesion(page, usuario, clave) {
  await page.goto(BASE_URL + '/login.php', { waitUntil: 'domcontentloaded' });
  await page.fill('#documento', usuario);
  await page.fill('#password', clave);
  await Promise.all([
    page.waitForURL(/index\.php|admin_panel\.php/, { timeout: 10000 }),
    page.click('button[type="submit"]')
  ]);
  await page.waitForTimeout(800);
}

async function auditPage(page, label, viewport, consoleErrors) {
  const issues = await page.evaluate(({ vpWidth }) => {
    const errs = [];
    if (document.documentElement.scrollWidth > window.innerWidth + 1) {
      errs.push(`Overflow horizontal: scrollWidth=${document.documentElement.scrollWidth} > innerWidth=${window.innerWidth}`);
    }
    if (vpWidth <= 768) {
      document.querySelectorAll('input:not([type="hidden"]), select, textarea').forEach((el) => {
        if (el.offsetParent === null) return;
        const fs = parseFloat(getComputedStyle(el).fontSize || '16');
        if (fs < 16) {
          errs.push(`Input "${el.name || el.id || el.type}" con font-size=${fs}px (< 16px)`);
        }
      });
    }
    if (vpWidth >= 769) {
      document.querySelectorAll('table').forEach((tbl, tIdx) => {
        if (tbl.offsetParent === null) return;
        tbl.querySelectorAll('th').forEach((th) => {
          if (th.offsetParent !== null && th.scrollWidth > th.clientWidth + 2) {
            errs.push(`Tabla #${tIdx} cabecera truncada "${th.innerText.trim()}": scrollWidth=${th.scrollWidth} > clientWidth=${th.clientWidth}`);
          }
        });
        tbl.querySelectorAll('tbody tr').forEach((tr, rIdx) => {
          tr.querySelectorAll('td').forEach((td, cIdx) => {
            if (td.offsetParent === null) return;
            const tdRect = td.getBoundingClientRect();
            if (td.scrollWidth > td.clientWidth + 2) {
              errs.push(`Tabla #${tIdx} fila #${rIdx} col #${cIdx} desborda celda: scrollWidth=${td.scrollWidth} > clientWidth=${td.clientWidth}`);
            }
            td.querySelectorAll('span, a, button').forEach((child) => {
              const cRect = child.getBoundingClientRect();
              if (cRect.width > 0 && cRect.right > tdRect.right + 2) {
                errs.push(`Tabla #${tIdx} fila #${rIdx} col #${cIdx} hijo "${child.innerText.trim()}" sale de celda (${Math.round(cRect.right - tdRect.right)}px)`);
              }
            });
          });
        });
      });
    }
    return errs;
  }, { vpWidth: viewport.width });

  if (consoleErrors.length > 0) {
    issues.push(...consoleErrors.map((e) => `Consola/CSP: ${e}`));
  }

  if (issues.length > 0) {
    console.error(`[FAIL] ${label} (${viewport.name}):\n  - ` + issues.join('\n  - '));
    return false;
  }
  console.log(`[OK]   ${label} (${viewport.name})`);
  return true;
}

(async () => {
  const browser = await lanzarNavegador();
  const usuario = process.env.GUARD_USER || '';
  const clave = process.env.GUARD_PASS || '';
  const auditarPanel = usuario !== '' && clave !== '';
  let ok = true;
  for (const vp of VIEWPORTS) {
    const context = await browser.newContext({ viewport: { width: vp.width, height: vp.height } });
    const page = await context.newPage();
    for (const path of ['/login.php', '/restablecer.php', '/registro.php']) {
      const consoleErrors = [];
      const onErr = (msg) => { if (msg.type() === 'error') consoleErrors.push(msg.text()); };
      page.on('console', onErr);
      const resp = await page.goto(BASE_URL + path, { waitUntil: 'networkidle' }).catch(() => null);
      if (!resp || resp.status() >= 500) {
        console.error(`[FAIL] No se pudo cargar ${BASE_URL + path}`);
        ok = false;
        page.off('console', onErr);
        continue;
      }
      if (!(await auditPage(page, path, vp, consoleErrors))) ok = false;
      page.off('console', onErr);
    }

    if (auditarPanel) {
      await iniciarSesion(page, usuario, clave).catch(() => {
        console.error(`[FAIL] No se pudo iniciar sesión como administrador (${vp.name})`);
        ok = false;
      });

      const pestanas = [
        ['admin-tab-escaner', 'escaner'],
        ['admin-tab-caja', 'caja'],
        ['admin-tab-recargas', 'recargas'],
        ['admin-tab-analitica', 'analitica'],
        ['admin-tab-auditoria', 'auditoria']
      ];
      for (const [etiqueta, tab] of pestanas) {
        const consoleErrors = [];
        const onErr = (msg) => { if (msg.type() === 'error') consoleErrors.push(msg.text()); };
        page.on('console', onErr);
        await page.goto(BASE_URL + '/admin_panel.php?tab=' + tab, { waitUntil: 'domcontentloaded' });
        const enlace = page.locator('[data-tab="' + etiqueta + '"]').first();
        if (await enlace.count()) await enlace.click({ force: true }).catch(() => {});
        await page.waitForTimeout(650);
        if (!(await auditPage(page, etiqueta, vp, consoleErrors))) ok = false;
        page.off('console', onErr);
      }

      for (const [etiqueta, sub] of [['admin-auditoria-sesiones', 'sesiones'], ['admin-auditoria-recargas', 'recargas'], ['admin-auditoria-canjes', 'canjes']]) {
        const consoleErrors = [];
        const onErr = (msg) => { if (msg.type() === 'error') consoleErrors.push(msg.text()); };
        page.on('console', onErr);
        const enlace = page.locator('[data-cat-aud="' + sub + '"]').first();
        if (await enlace.count()) {
          await enlace.click({ force: true }).catch(() => {});
          await page.waitForTimeout(700);
          if (!(await auditPage(page, etiqueta, vp, consoleErrors))) ok = false;
        } else {
          console.error(`[FAIL] No se encontró la sub-pestaña ${sub} (${vp.name})`);
          ok = false;
        }
        page.off('console', onErr);
      }
    }
    await context.close();
  }
  await browser.close();
  process.exit(ok ? 0 : 1);
})();
