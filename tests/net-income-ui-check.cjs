// Herramientas › Simulador de ingreso neto: plazo con el tope de la política, condiciones que faltan y contratos vigentes.
const { chromium } = require('playwright');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');

const { html } = JSON.parse(execFileSync('php', ['tests/net-income-ui-fixture.php'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }));
const contract = { contrato: '583', inmueble: '10468', direccion: 'Calle 1', estado: 'Entregado', canon: 2000000, administracion: 0, comision: 238000, garantia: 50000, servicios: { estado: 'pagada', cuotas: 1, pagadas: 1, valor: 3000000, inicio: '2025-01-01' } };
const owner = { name: 'Ana', document: '111', phone: '3000000000', email: 'ana@example.invalid' };

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  try {
    const page = await browser.newPage({ viewport: { width: 1280, height: 1100 } });
    await page.setContent('<div id="scm-app" data-scm-runtime="{}">' + html + '</div>');
    await page.addStyleTag({ content: fs.readFileSync('public/assets/css/owner-net-income.css', 'utf8') });
    await page.evaluate(() => {
      window.fetch = () => Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true, data: window.lookup }) });
      Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: (text) => { window.copied = text; return Promise.resolve(); } } });
    });
    await page.addScriptTag({ content: fs.readFileSync('public/assets/js/owner-net-income.js', 'utf8') });
    const text = (selector) => page.textContent(selector);
    const card = '[data-pre-sources] [data-pre-source]';
    const search = async (data) => {
      await page.evaluate((value) => { window.lookup = value; document.querySelector('[data-pre-status]').textContent = ''; }, data);
      await page.fill('[data-pre-document]', '11111');
      await page.click('[data-pre-search-button]');
      await page.waitForFunction(() => /es propietario/.test(document.querySelector('[data-pre-status]').textContent));
    };
    const copy = async () => {
      await page.evaluate(() => { window.copied = ''; });
      await page.click('[data-pre-copy]');
      await page.waitForFunction(() => window.copied !== '');
      return page.evaluate(() => window.copied);
    };

    // Contrato vigente con 8 meses: no se le exige el mínimo de 12 de un contrato nuevo.
    await search({ owner, active_credits: 0, contracts: [{ ...contract, fin: '2027-08-30', max_months: 8 }] });
    assert.equal(await page.getAttribute('[data-pre-conditions]', 'data-state'), 'ok');
    assert.equal(await page.isVisible(card + ' [data-pre-source-warning]'), false);
    assert.match(await text(card + ' [data-pre-duration-label]'), /le quedan/);
    assert.match(await text(card + ' [data-pre-duration-note]'), /30\/08\/2027/);
    assert.equal(await text('[data-pre-term]'), 'Hasta 6 cuotas');
    assert.match(await copy(), /cuentas con un crédito preaprobado/);

    // Con vigencia larga manda el tope de la política.
    await search({ owner, active_credits: 1, contracts: [{ ...contract, fin: '2028-12-30', max_months: 24 }] });
    assert.equal(await text('[data-pre-term]'), 'Hasta 10 cuotas');
    assert.match(await text('[data-pre-conditions]'), /1 crédito vigente/);
    assert.match(await copy(), /su saldo se descuenta/);

    // Fecha vencida: no se suponen 12 meses y dice dónde corregirla.
    await search({ owner, active_credits: 0, contracts: [{ ...contract, fin: '2025-12-30', max_months: 0 }] });
    assert.equal(await text('[data-pre-term]'), 'Según vigencia');
    assert.match(await text(card + ' [data-pre-source-warning]'), /Actualizar fechas fin/);
    assert.equal(await text('[data-pre-credit-label]'), 'Crédito estimado hasta');

    // Inmueble nuevo sin póliza: ni el mensaje ni el resumen lo llaman preaprobado.
    await page.click('[data-pre-mode="manual"]');
    assert.equal(await page.isVisible('[data-pre-conditions]'), false);
    await page.fill(card + ' [data-pre-field="canon"]', '2000000');
    assert.match(await text('[data-pre-conditions]'), /no tiene póliza de servicios públicos/);
    const message = await copy();
    assert.match(message, /podrías acceder/);
    assert.match(message, /Para poder aprobarlo falta resolver/);
    assert.doesNotMatch(message, /preaprobado/);
    if (process.env.SHOT) await page.screenshot({ path: process.env.SHOT });
    console.log('Net income simulator UI checks passed.');
  } finally {
    await browser.close();
  }
})().catch((error) => { console.error(error); process.exit(1); });
