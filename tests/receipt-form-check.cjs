const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');

// Recibo en el popup del caso: asistente de la revisión antes de la desocupación (estado final por elemento, «Todo igual
// al inventario», muebles, servicios, validación por paso y envío) y acta de recibo (servicios con lectura final y
// confirmación antes de guardar). El HTML sale de tests/receipt-check.php.
const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/scm-admin.js'), 'utf8');
const start = source.indexOf('  var DAMAGE_REVIEW_KINDS = {');
const editor = source.slice(start, source.indexOf('  function openTicketResponseEditor(', start));
assert(start > 0 && editor.includes('function bindReceiptForm'), 'Receipt editor code was not found');
const drafts = fs.readFileSync(path.join(__dirname, '../public/assets/js/ticket-completion-form-state.js'), 'utf8');
const css = ['admin/10-review-forms.css', 'preventive-review.css', 'delivery-review.css', 'inventory-form.css', 'inventory-public.css'].map(file => fs.readFileSync(path.join(__dirname, '../public/assets/css/', file), 'utf8')).join('\n');
const raw = execFileSync('php', [path.join(__dirname, 'receipt-check.php')], { env: { ...process.env, RECEIPT_EMIT_FORMS: '1' }, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] });
const forms = JSON.parse(raw.slice(raw.indexOf('{"review"')));
const shots = process.env.RECEIPT_SHOTS || '';

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.EDGE_PATH || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  try {
    const page = await browser.newPage({ viewport: { width: 1100, height: 900 } });
    const errors = [];
    const posts = [];
    let kind = 'review';
    page.on('pageerror', e => errors.push(e.message));
    page.on('dialog', dialog => dialog.accept());
    await page.route('https://panel.test/', route => route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:sans-serif;margin:0;padding:16px}' + css + '</style></head><body><div id="app" data-scm-draft-user="qa"><div id="modal"><div id="sub"><h4 class="scm-case-submodal-title"></h4><div class="scm-case-submodal-body"></div></div></div><button id="case" data-ticket-pk="950" data-tab-key="recibo"></button></div></body></html>' }));
    await page.route('https://panel.test/api.php', async route => {
      const body = route.request().postDataBuffer().toString('utf8');
      const field = name => (body.match(new RegExp('name="' + name.replace(/[[\]]/g, '\\$&') + '"\\r\\n\\r\\n([^\\r]*)')) || [])[1];
      const operation = field('operation');
      posts.push({ operation, field, body });
      const html = operation === 'read' ? forms[kind] : '<div class="scm-acta"><p data-corrective-review-message></p>Guardada</div>';
      await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: { html, message: operation === 'create' ? 'Guardado.' : '' } }) });
    });
    await page.goto('https://panel.test/');
    await page.addScriptTag({ content: drafts });
    await page.addScriptTag({ content: `
      function ensureCaseSubmodal() { return document.getElementById('sub'); }
      function findRootFromNode() { return document.getElementById('app'); }
      function parseRuntime() { return { ajaxUrl: 'https://panel.test/api.php', nonce: 'n', actions: {} }; }
      function setCaseSubmodalMeta() {}
      function scmNotify() {}
      function dispatchCaseActionSaved() {}
      function escHtml(v) { return String(v); }
      ${editor}
      window.openKind = function (k) { openDamageReviewEditor(document.getElementById('modal'), document.getElementById('case'), k); };
    ` });

    // Revisión antes de la desocupación.
    await page.evaluate(() => window.openKind('recibo_revision'));
    await page.locator('[data-receipt-review-form]').waitFor();
    const visibleStep = () => page.evaluate(() => document.querySelector('[data-prev-step]:not([hidden])').getAttribute('data-prev-step'));
    assert.equal(await page.textContent('.scm-case-submodal-title'), 'Revisión antes de la desocupación');
    assert.equal(await visibleStep(), 'datos');
    assert.ok(await page.locator('[data-delivery-when="tiene_delegado=Si"]').isHidden(), 'Delegate fields hidden until "Sí"');
    await page.locator('input[name="tiene_delegado"][value="Si"]').check({ force: true });
    assert.ok(await page.locator('[data-delivery-when="tiene_delegado=Si"]').isVisible(), 'Delegate fields shown after "Sí"');
    await page.locator('input[name="tiene_delegado"][value="No"]').check({ force: true });
    if (shots) await page.screenshot({ path: path.join(shots, 'recibo-1-datos.png'), fullPage: true });
    await page.locator('[data-prev-next]').click();
    assert.equal(await visibleStep(), 'espacios');
    // Sin el estado final no deja seguir.
    await page.locator('[data-prev-next]').click();
    assert.equal(await visibleStep(), 'espacios', 'Missing final states block the step');
    for (const button of await page.locator('[data-prev-step="espacios"] [data-receipt-same]').all()) await button.click();
    assert.equal(await page.locator('input[name="espacios[sala][f][1]"]:checked').getAttribute('value'), 'Regular', '«Todo igual» copies the initial state');
    await page.locator('input[name="espacios[sala][f][1]"][value="Malo"]').check({ force: true });
    await page.fill('textarea[name="espacios[sala][obs]"]', 'Ventana rota');
    if (shots) await page.screenshot({ path: path.join(shots, 'recibo-2-espacios.png'), fullPage: true });
    await page.locator('[data-prev-next]').click();
    assert.equal(await visibleStep(), 'muebles');
    await page.locator('[data-prev-step="muebles"] [data-receipt-same]').first().click();
    await page.locator('[data-prev-next]').click();
    assert.equal(await visibleStep(), 'cierre');
    assert.ok(await page.locator('label[data-delivery-when="servicios_publicos=Agua"]').isVisible(), 'Contract water service shown');
    await page.selectOption('select[name="resultado_revision"]', 'Requiere intervencion');
    if (shots) await page.screenshot({ path: path.join(shots, 'recibo-3-cierre.png'), fullPage: true });
    // El transporte no viene marcado: sin responderlo no se envía.
    await page.locator('[data-prev-submit]').click();
    await page.waitForFunction(() => document.querySelector('[data-corrective-review-message]').textContent.includes('Cobrar transporte'));
    assert.equal(posts.filter(p => p.operation === 'create').length, 0, 'Nothing was sent without answering the transport');
    await page.locator('label:has(input[name="con_transporte"][value="Si"])').click();
    await page.locator('[data-prev-submit]').click();
    await page.waitForFunction(() => document.body.textContent.includes('Guardada'));
    const create = posts.find(p => p.operation === 'create');
    assert.ok(create, 'Review submitted');
    assert.equal(create.field('espacios[sala][f][1]'), 'Malo');
    assert.equal(create.field('espacios[sala][f][0]'), 'Bueno');
    assert.equal(create.field('espacios[sala][obs]'), 'Ventana rota');
    assert.equal(create.field('espacios[sala][mf][0]'), 'Bueno');
    assert.equal(create.field('resultado_revision'), 'Requiere intervencion');
    assert.equal(create.field('con_transporte'), 'Si');

    // Acta de recibo: lectura final y confirmación.
    kind = 'act';
    await page.evaluate(() => window.openKind('acta_recibo'));
    await page.locator('[data-receipt-act-form]').waitFor();
    assert.equal(await page.textContent('.scm-case-submodal-title'), 'Acta de recibo');
    assert.ok(await page.locator('fieldset[data-delivery-when="servicios_publicos=Gas"]').isHidden(), 'Gas hidden when not active');
    await page.fill('input[name="fecha_recibo"]', '2026-12-18T15:45');
    await page.fill('input[name="lectura_final_agua"]', '187');
    await page.locator('[data-receipt-act-form] button[type="submit"]').click();
    assert.equal(posts.filter(p => p.operation === 'create').length, 1, 'The act is not sent without answering the transport');
    assert.ok(await page.evaluate(() => document.activeElement.name === 'con_transporte'), 'The transport question gets the focus');
    await page.locator('label:has(input[name="con_transporte"][value="No"])').click();
    await page.fill('input[name="lectura_final_agua"]', '0');
    await page.locator('[data-receipt-act-form] button[type="submit"]').click();
    assert.ok((await page.textContent('[data-corrective-review-message]')).includes('no es un dato válido'), 'A reading of 0 is rejected in the browser');
    assert.equal(posts.filter(p => p.operation === 'create').length, 1, 'Nothing was sent with a filler reading');
    await page.fill('input[name="lectura_final_agua"]', '187');
    if (shots) await page.screenshot({ path: path.join(shots, 'recibo-4-acta.png'), fullPage: true });
    await page.setViewportSize({ width: 390, height: 800 });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    assert.ok(overflow <= 1, 'No horizontal scroll on a phone: ' + overflow);
    if (shots) await page.screenshot({ path: path.join(shots, 'recibo-5-acta-celular.png'), fullPage: true });
    await page.locator('[data-receipt-act-form] button[type="submit"]').click();
    await page.waitForFunction(() => document.body.textContent.includes('Guardada'));
    const actCreate = posts.filter(p => p.operation === 'create').pop();
    assert.equal(actCreate.field('lectura_final_agua'), '187');
    assert.equal(actCreate.field('es_cesion'), undefined, 'The form no longer asks about cession');
    assert.equal(await page.locator('input[name="es_cesion"]').count(), 0);
    assert.equal(actCreate.field('fecha_recibo'), '2026-12-18T15:45', 'A changed receipt time is kept');
    // Recibo con la aseguradora: el acta manual se sube sin input nativo a la vista y se envía con la confirmación.
    kind = 'insurer';
    await page.setViewportSize({ width: 1100, height: 900 });
    await page.evaluate(() => window.openKind('recibo_aseguradora'));
    await page.locator('[data-receipt-insurer-form]').waitFor();
    assert.ok(await page.locator('[data-insurer-files]').isHidden(), 'Native file input stays hidden');
    await page.locator('[data-receipt-insurer-form] button[type="submit"]').click();
    assert.ok((await page.textContent('[data-corrective-review-message]')).includes('Sube las fotos o el PDF'), 'Asks for the manual act');
    await page.setInputFiles('[data-insurer-files]', [{ name: 'acta-manual.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4 acta') }]);
    await page.locator('.scm-file-item').waitFor();
    assert.ok((await page.textContent('[data-insurer-list]')).includes('acta-manual.pdf'), 'Shows the chosen file');
    await page.locator('input[name="cobro"][value="servicio"]').check({ force: true });
    if (shots) await page.screenshot({ path: path.join(shots, 'recibo-6-aseguradora.png'), fullPage: true });
    await page.locator('[data-receipt-insurer-form] button[type="submit"]').click();
    await page.waitForFunction(() => document.body.textContent.includes('Guardada'));
    const insurerCreate = posts.filter(p => p.operation === 'create').pop();
    assert.equal(insurerCreate.field('aseguradora'), 'El Libertador');
    assert.equal(insurerCreate.field('cobro'), 'servicio');
    assert.ok(/name="acta_manual\[\]"; filename="acta-manual\.pdf"/.test(insurerCreate.body), 'Sends the manual act file');

    // Cobro manual: según lo que se cobra se ocultan los valores y cambia el total.
    kind = 'charge';
    await page.evaluate(() => window.openKind('cobro_manual'));
    await page.locator('[data-manual-charge-form]').waitFor();
    await page.locator('input[name="cobro"][value="transporte"]').check({ force: true });
    assert.ok(await page.locator('[data-charge-when="servicio"]').isHidden(), 'Service value hidden when only transport');
    assert.equal(await page.textContent('[data-charge-total]'), '$8.000');
    await page.fill('input[name="transporte"]', '12000');
    assert.equal(await page.inputValue('input[name="transporte"]'), '12.000');
    assert.equal(await page.textContent('[data-charge-total]'), '$12.000');
    if (shots) await page.screenshot({ path: path.join(shots, 'recibo-7-cobro.png'), fullPage: true });
    await page.fill('textarea[name="descripcion"]', 'Visita adicional');
    await page.locator('[data-manual-charge-form] button[type="submit"]').click();
    await page.waitForFunction(() => document.body.textContent.includes('Guardada'));
    const chargeCreate = posts.filter(p => p.operation === 'create').pop();
    assert.equal(chargeCreate.field('cobro'), 'transporte');
    assert.equal(chargeCreate.field('transporte'), '12.000');

    // Recibo con el servicio cobrado y transporte 0: solo ese transporte, a nombre de quien hizo la visita.
    kind = 'missing';
    await page.evaluate(() => window.openKind('cobro_manual'));
    await page.locator('input[name="reporte_sin_transporte"]').waitFor({ state: 'attached' });
    assert.equal(await page.textContent('[data-charge-total]'), '$8.000');
    assert.equal(await page.inputValue('select[name="funcionario_visita"]'), '3200');
    if (shots) await page.screenshot({ path: path.join(shots, 'recibo-8-transporte-faltante.png'), fullPage: true });
    await page.fill('textarea[name="descripcion"]', 'Fue al inmueble');
    const missingBefore = posts.filter(p => p.operation === 'create').length;
    await page.locator('[data-manual-charge-form] button[type="submit"]').click();
    await page.waitForFunction(() => document.body.textContent.includes('Guardada'));
    const missingCreate = posts.filter(p => p.operation === 'create').pop();
    assert.equal(posts.filter(p => p.operation === 'create').length, missingBefore + 1);
    assert.equal(missingCreate.field('cobro'), 'transporte');
    assert.equal(missingCreate.field('reporte_sin_transporte'), '9001');

    // Mantenimiento: transporte de una visita no atendida, a nombre del funcionario elegido.
    kind = 'visit';
    await page.evaluate(() => window.openKind('cobro_manual'));
    await page.locator('select[name="funcionario_visita"]').waitFor();
    assert.equal(await page.inputValue('select[name="funcionario_visita"]'), '3100');
    assert.equal(await page.textContent('[data-charge-total]'), '$8.000');
    if (shots) await page.screenshot({ path: path.join(shots, 'mantenimiento-visita.png'), fullPage: true });
    await page.setViewportSize({ width: 390, height: 800 });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, 'Visit form fits a phone');
    await page.fill('textarea[name="descripcion"]', 'Nadie abrió');
    await page.locator('[data-manual-charge-form] button[type="submit"]').click();
    await page.waitForFunction(() => document.body.textContent.includes('Guardada'));
    const visitCreate = posts.filter(p => p.operation === 'create').pop();
    assert.equal(visitCreate.field('cobro'), 'transporte');
    assert.equal(visitCreate.field('funcionario_visita'), '3100');

    // Correctiva sin cotización: servicio y transporte, solo servicio o la visita no atendida.
    kind = 'unquoted';
    await page.setViewportSize({ width: 1100, height: 900 });
    await page.evaluate(() => window.openKind('cobro_manual'));
    await page.locator('input[name="cobro"][value="servicio"]').waitFor({ state: 'attached' });
    assert.equal(await page.textContent('[data-charge-total]'), '$30.967');
    if (shots) await page.screenshot({ path: path.join(shots, 'mantenimiento-sin-cotizacion.png'), fullPage: true });
    await page.locator('input[name="cobro"][value="servicio"]').check({ force: true });
    assert.equal(await page.textContent('[data-charge-total]'), '$22.967');
    await page.setViewportSize({ width: 390, height: 800 });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, 'Unquoted form fits a phone');
    await page.fill('textarea[name="descripcion"]', 'Le corresponde a administración');
    await page.locator('[data-manual-charge-form] button[type="submit"]').click();
    await page.waitForFunction(() => document.body.textContent.includes('Guardada'));
    assert.equal(posts.filter(p => p.operation === 'create').pop().field('cobro'), 'servicio');
    assert.deepEqual(errors, [], 'No page errors');
    console.log('Receipt form checks passed: wizard steps, final state per item, same-as-inventory, furniture, services, act readings, confirmation, mobile, insurer manual act upload, manual charge.');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
