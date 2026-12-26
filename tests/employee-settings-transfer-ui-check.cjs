const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');

// Configuración › Avisos y responsables › Copiar ajustes: lista, confirmación, guardado y pantallas angostas. Servidor simulado.
const root = path.resolve(__dirname, '..');
(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent('<!doctype html><html><body><button data-employee-settings-transfer>Copiar ajustes</button><div id="scm-app"><div id="scm-internal-notifications-modal"></div></div></body></html>');
  for (const css of ['admin/06-canon-insurance-audit.css', 'tailwind-services.css']) await page.addStyleTag({ path: path.join(root, 'public/assets/css', css) });
  await page.evaluate(() => {
    window.calls = []; window.changed = 0;
    document.addEventListener('scm:employee-settings-changed', () => { window.changed += 1; });
    window.SCMAdminCore = { parseRuntime: () => ({ ajaxUrl: '/ajax', nonce: 'n1' }) };
    const people = [{ id: '10', nombre: 'Ana <b>', cargo: 'Asistente', activo: false, ajustes: 3 }, { id: '20', nombre: 'Beto', cargo: 'Asistente', activo: true, ajustes: 0 }];
    window.fetch = (_url, options) => {
      const body = Object.fromEntries(options.body.entries());
      window.calls.push(body);
      const item = (clave, seccion, estado, nota = '') => ({ clave, seccion, nombre: 'Ajuste ' + clave, estado, nota });
      const data = body.mode === 'preview' ? { origen: 'Ana <b>', destino: 'Beto', advertencias: ['Tienen cargos distintos.'], items: [item('aviso:a', 'Notificaciones internas', 'disponible'), item('aviso:b', 'Notificaciones internas', 'ya', 'Ya lo tiene.'), item('calendario:1', 'Calendario', 'disponible')] }
        : { people, history: body.mode === 'apply' ? [{ fecha: 1766700000, modo: body.modo, por: 'Admin', origen: 'Ana <b>', destino: 'Beto', ajustes: ['Uno'] }] : [], message: 'Listo.' };
      return Promise.resolve({ json: () => Promise.resolve({ success: true, data }) });
    };
  });
  await page.addScriptTag({ path: path.join(root, 'public/assets/js/admin-employee-settings.js') });
  await page.click('[data-employee-settings-transfer]');
  await page.waitForSelector('[role="dialog"]');
  assert.deepEqual(await page.$$eval('[name="origen"] option', (items) => items.map((item) => item.textContent)), ['Selecciona', 'Ana <b> · Asistente (inactivo) · 3 ajustes']);
  assert.deepEqual(await page.$$eval('[name="destino"] option', (items) => items.map((item) => item.textContent)), ['Selecciona', 'Beto · Asistente']);
  assert.equal(await page.isDisabled('[data-est-apply]'), true);
  assert.equal(await page.isVisible('[data-est-back]'), false);

  await page.selectOption('[name="origen"]', '10');
  await page.selectOption('[name="destino"]', '20');
  await page.waitForSelector('[data-est-item]');
  assert.equal(await page.textContent('[data-est-apply]'), 'Copiar (2)');
  await page.check('[name="modo"][value="reemplazar"]');
  await page.waitForFunction(() => document.querySelector('[data-est-apply]').textContent === 'Reemplazar (2)');
  await page.uncheck('[value="calendario:1"]');
  assert.equal(await page.isChecked('[data-est-all]'), false);
  await page.click('[data-est-apply]');
  assert.match(await page.textContent('[data-est-status]'), /Ana <b> dejará de tener este ajuste y Beto quedará en su lugar/);
  assert.equal(await page.evaluate(() => window.calls.filter((call) => call.mode === 'apply').length), 0, 'nothing is saved before confirming');
  if (process.env.SCM_EST_SHOT) await page.screenshot({ path: process.env.SCM_EST_SHOT });
  await page.click('[data-est-back]');
  assert.equal(await page.isVisible('[data-est-back]'), false);
  await page.click('[data-est-apply]');
  await page.click('[data-est-apply]');
  await page.waitForFunction(() => document.querySelector('[data-est-status]').textContent === 'Listo.');
  const saved = await page.evaluate(() => window.calls.filter((call) => call.mode === 'apply'));
  assert.equal(saved.length, 1);
  assert.deepEqual([saved[0].origen, saved[0].destino, saved[0].modo, saved[0].ajustes, saved[0].nonce], ['10', '20', 'reemplazar', '["aviso:a"]', 'n1']);
  assert.equal(await page.evaluate(() => window.changed), 1, 'the other settings modals are told to reload');
  assert.match(await page.textContent('[data-est-history]'), /Beto reemplazó a Ana <b>/);

  await page.setViewportSize({ width: 390, height: 780 });
  assert.ok(await page.$eval('[role="dialog"]', (el) => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().bottom <= innerHeight), 'fits a phone');
  if (process.env.SCM_EST_SHOT) await page.screenshot({ path: process.env.SCM_EST_SHOT.replace('.png', '-m.png') });
  await page.keyboard.press('Escape');
  assert.equal(await page.isVisible('[role="dialog"]'), false);

  // Sin permiso de Notificaciones internas la sección no sale.
  await page.setContent('<!doctype html><html><body><button data-employee-settings-transfer>Copiar</button><div id="scm-app"></div></body></html>');
  await page.addScriptTag({ path: path.join(root, 'public/assets/js/admin-employee-settings.js') });
  assert.equal(await page.isVisible('[data-employee-settings-transfer]'), false);
  assert.deepEqual(errors, []);
  await browser.close();
  console.log('OK copy settings dialog');
})().catch((error) => { console.error(error); process.exit(1); });
