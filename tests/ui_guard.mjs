// Guardián geométrico UI/UX (Desktop 1280x800 y Móvil 375x812)
// Uso: node tests/ui_guard.mjs [BASE_URL]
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
  { name: 'desktop', width: 1280, height: 800 },
  { name: 'mobile', width: 375, height: 812 }
];

async function auditPage(page, label, viewport) {
  const issues = await page.evaluate(({ vpName }) => {
    const errs = [];
    if (document.documentElement.scrollWidth > window.innerWidth + 1) {
      errs.push(`Overflow horizontal: scrollWidth=${document.documentElement.scrollWidth} > innerWidth=${window.innerWidth}`);
    }
    if (vpName === 'desktop') {
      document.querySelectorAll('table').forEach((tbl, tIdx) => {
        if (tbl.offsetParent === null) return;
        tbl.querySelectorAll('th').forEach((th) => {
          if (th.offsetParent !== null && th.scrollWidth > th.clientWidth + 2) {
            errs.push(`Tabla #${tIdx} cabecera apretada "${th.innerText.trim()}": scrollWidth=${th.scrollWidth} > clientWidth=${th.clientWidth}`);
          }
        });
        tbl.querySelectorAll('tbody tr').forEach((tr, rIdx) => {
          const cells = Array.from(tr.querySelectorAll('td')).filter((c) => c.offsetParent !== null);
          for (let i = 0; i < cells.length - 1; i++) {
            const a = cells[i].getBoundingClientRect();
            const b = cells[i + 1].getBoundingClientRect();
            if (a.width > 0 && b.width > 0 && Math.abs(a.top - b.top) < 20 && a.right > b.left + 1) {
              errs.push(`Tabla #${tIdx} fila #${rIdx} colisión col ${i} -> ${i + 1} (${Math.round(a.right - b.left)}px)`);
            }
          }
        });
      });
    }
    return errs;
  }, { vpName: viewport.name });

  if (issues.length > 0) {
    console.error(`[FAIL] ${label} (${viewport.name}):\n  - ` + issues.join('\n  - '));
    return false;
  }
  console.log(`[OK]   ${label} (${viewport.name})`);
  return true;
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  let ok = true;
  for (const vp of VIEWPORTS) {
    const context = await browser.newContext({ viewport: { width: vp.width, height: vp.height } });
    const page = await context.newPage();
    for (const path of ['/login.php', '/restablecer.php', '/registro.php']) {
      const resp = await page.goto(BASE_URL + path, { waitUntil: 'networkidle' }).catch(() => null);
      if (!resp || resp.status() >= 500) {
        console.error(`[FAIL] No se pudo cargar ${BASE_URL + path}`);
        ok = false;
        continue;
      }
      if (!(await auditPage(page, path, vp))) ok = false;
    }
    await context.close();
  }
  await browser.close();
  process.exit(ok ? 0 : 1);
})();
