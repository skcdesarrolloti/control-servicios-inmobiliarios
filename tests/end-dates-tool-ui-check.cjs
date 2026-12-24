const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

// Herramientas › Actualizar fechas fin: qué se lista, el buscador, actualizar uno y recargar. El servidor se simula.
const root = path.resolve(__dirname, '..');
const html = execFileSync('php', ['-r', "require 'vendor/autoload.php'; echo (new SCM\\Modules\\Tools\\ToolsView())->endDates();"], { cwd: root, encoding: 'utf8' });
const row = (id, situacion, fin, extra = {}) => ({ id_contrato: String(id), contrato: String(1000 + id), estado: 'Entregado', inmueble: 'I-' + id, direccion: 'Calle ' + id, arrendatario: 'Arrendatario ' + id, propietario: 'José Núñez ' + id, fin_contrato: fin, salida: '', salida_origen: '', situacion, ...extra });
const rows = [row(1, 'vencida', '2020-02-29'), row(2, 'sin_fecha', ''), row(3, 'proxima', '2027-01-15'), row(4, 'salida', '2026-01-01', { salida: '2027-01-05', salida_origen: 'Caso de recibo' }),
  ...Array.from({ length: 60 }, (_, i) => row(10 + i, 'ok', '2030-01-01'))];

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent('<!doctype html><html><body><div id="scm-app"><div class="scm-tab-panel active">' + html + '</div></div></body></html>');
  for (const css of ['tailwind-services.css', 'contract-movements.css']) await page.addStyleTag({ path: path.join(root, 'public/assets/css', css) });
  await page.evaluate((data) => {
    window.calls = [];
    window.SCMAdminCore = { parseRuntime: () => ({ ajaxUrl: '/ajax', nonce: 'n1', actions: { contract_end_date: 'scm_contrato_fecha_fin' } }) };
    window.fetch = (_url, options) => {
      const body = Object.fromEntries(options.body.entries());
      window.calls.push(body);
      return Promise.resolve({ json: () => Promise.resolve({ success: true, data: body.mode === 'list' ? { rows: data } : { message: 'Fecha fin actualizada.' } }) });
    };
    // Popup mínimo: pinta el HTML y confirma con preConfirm.
    window.Swal = { shown: [], getPopup: () => document.querySelector('.test-popup'), showValidationMessage: (text) => { window.validation = text; }, fire: (options) => {
      window.Swal.shown.push(options);
      if (!options.preConfirm) return Promise.resolve({});
      document.body.insertAdjacentHTML('beforeend', '<div class="test-popup">' + options.html + '<button class="test-confirm">ok</button></div>');
      return new Promise((resolve) => document.querySelector('.test-confirm').addEventListener('click', async () => {
        const value = await options.preConfirm();
        if (value === false) return;
        document.querySelector('.test-popup').remove();
        resolve({ isConfirmed: true, value });
      }));
    } };
  }, rows);
  await page.addScriptTag({ path: path.join(root, 'public/assets/js/admin-contract-end-dates.js') });
  await page.waitForSelector('[data-end-list] tbody tr');
  const contracts = () => page.$$eval('[data-end-list] tbody tr', (items) => items.map((item) => item.querySelector('strong').textContent));
  assert.deepEqual(await contracts(), ['1001', '1002'], 'it opens with what needs a review');
  assert.match(await page.textContent('[data-end-filters]'), /Por revisar \(2\).*60 días \(1\).*vigentes \(64\)/);
  if (process.env.SCM_END_DATES_SHOT) await page.screenshot({ path: process.env.SCM_END_DATES_SHOT });
  console.log('OK the tool opens with the expired contracts and those without a date');

  await page.fill('[data-end-search]', 'nunez 4');
  assert.ok((await contracts()).includes('1004'), 'the search ignores accents and looks at every contract');
  assert.equal(await page.locator('[data-end-update="4"]').count(), 0, 'a confirmed exit cannot be extended');
  assert.match(await page.textContent('[data-end-list]'), /Salida confirmada el 05 Ene 2027 \(Caso de recibo\)/);
  await page.click('[data-end-filter="todos"]');
  assert.equal((await contracts()).length, 50);
  await page.click('[data-end-more]');
  assert.equal((await contracts()).length, 64);
  console.log('OK search, filters and paging');

  await page.click('[data-end-filter="revisar"]');
  await page.click('[data-end-update="1"]');
  const suggested = await page.inputValue('[data-scm-cm-end-date]');
  assert.ok(new Date(suggested) > new Date() && /-02-2[89]$/.test(suggested), 'it proposes a valid date that has not passed, got ' + suggested);
  await page.fill('[data-scm-cm-end-date]', '2031-05-10');
  await page.click('.test-confirm');
  await page.waitForFunction(() => window.calls.filter((call) => call.mode === 'list').length === 2);
  const update = (await page.evaluate(() => window.calls)).find((call) => call.mode === 'update');
  assert.deepEqual([update.action, update.contract_id, update.fecha, update.nonce], ['scm_contrato_fecha_fin', '1', '2031-05-10', 'n1']);
  await page.click('[data-end-import]');
  assert.match(await page.textContent('.test-popup'), /Descargar plantilla/);
  assert.deepEqual(errors, []);
  await browser.close();
  console.log('End dates tool checks passed.');
})().catch((error) => { console.error('FAIL', error.message); process.exit(1); });
