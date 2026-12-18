const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');

// Asistente de la revisión antes de la ocupación en el popup del caso: pasos, campos condicionales,
// fichas por habitación, filas repetibles, servicios, resumen, autoguardado y envío.
const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/scm-admin.js'), 'utf8');
const start = source.indexOf('  var DAMAGE_REVIEW_KINDS = {');
const editor = source.slice(start, source.indexOf('  function openTicketResponseEditor(', start));
assert(start > 0 && editor.includes('function bindDeliveryReviewForm'), 'Delivery editor code was not found');
const drafts = fs.readFileSync(path.join(__dirname, '../public/assets/js/ticket-completion-form-state.js'), 'utf8');
const css = ['admin/10-review-forms.css', 'preventive-review.css', 'delivery-review.css', 'inventory-form.css'].map(file => fs.readFileSync(path.join(__dirname, '../public/assets/css/', file), 'utf8')).join('\n');
const form = execFileSync('php', [path.join(__dirname, 'delivery-review-check.php')], { env: { ...process.env, DELIVERY_EMIT_FORM: '1' }, encoding: 'utf8' });
const shots = process.env.DELIVERY_SHOTS || '';

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.EDGE_PATH || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream'] });
  try {
    const page = await browser.newPage({ viewport: { width: 1100, height: 900 } });
    const errors = [];
    const posts = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route('https://panel.test/', route => route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:sans-serif;margin:0;padding:16px}' + css + '</style></head><body><div id="app" data-scm-draft-user="qa"><div id="modal"><div id="sub"><h4 class="scm-case-submodal-title"></h4><div class="scm-case-submodal-body"></div></div></div><button id="case" data-ticket-pk="11106" data-tab-key="entrega"></button></div></body></html>' }));
    await page.route('https://panel.test/api.php', async route => {
      const body = route.request().postDataBuffer().toString('utf8');
      const operation = (body.match(/name="operation"\r\n\r\n([^\r]+)/) || [])[1];
      posts.push({ operation, body });
      if (/name="action"\r\n\r\nscm_inventario_voz/.test(body)) {
        await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: { text: 'la pared tiene humedad' } }) });
        return;
      }
      const html = operation === 'read' ? form.replace('data-delivery-review-form', 'data-delivery-review-form data-delivery-voice') : '<div class="scm-acta"><p data-corrective-review-message></p>Guardada</div>';
      await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: { html, message: operation === 'create' ? 'Revisión antes de la ocupación #1 guardada.' : '' } }) });
    });
    await page.goto('https://panel.test/');
    await page.addScriptTag({ content: drafts });
    await page.addScriptTag({ content: `
      window.saved = 0;
      function ensureCaseSubmodal() { return document.getElementById('sub'); }
      function findRootFromNode() { return document.getElementById('app'); }
      function parseRuntime() { return { ajaxUrl: 'https://panel.test/api.php', nonce: 'n', actions: {} }; }
      function setCaseSubmodalMeta() {}
      function scmNotify() {}
      function dispatchCaseActionSaved() { window.saved++; }
      function escHtml(v) { return String(v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c])); }
      ${editor}
      window.openDelivery = function () { openDamageReviewEditor(document.getElementById('modal'), document.getElementById('case'), 'entrega'); };
    ` });
    await page.evaluate(() => window.openDelivery());
    await page.locator('[data-delivery-review-form]').waitFor();
    const visibleStep = () => page.evaluate(() => document.querySelector('[data-prev-step]:not([hidden])').getAttribute('data-prev-step'));
    const rows = key => page.evaluate(k => document.querySelectorAll('[data-delivery-list="' + k + '"] > [data-delivery-row]').length, key);
    assert.equal(await visibleStep(), 'inmueble');
    assert.equal(await page.textContent('.scm-case-submodal-title'), 'Revisión antes de la ocupación');
    assert.equal(await rows('esp-habitacion_p1'), 3, 'One room card per room from the property');
    assert.equal(await rows('esp-bano_p1'), 2, 'One bathroom card per bathroom');
    assert.equal(await page.inputValue('select[name="espacios[habitacion_p1][0][tipo]"]'), 'Principal');
    assert.equal(await page.inputValue('select[name="espacios[habitacion_p1][1][tipo]"]'), 'Secundaria');
    assert.equal(await page.isVisible('.scm-delivery-floor-label'), false, 'Single floor hides the floor label');
    if (shots) await page.screenshot({ path: path.join(shots, 'entrega-1-inmueble.png'), fullPage: true });

    // Habitaciones: subir agrega fichas con nombre; bajar solo quita las vacías.
    await page.fill('input[name="hab_piso[1]"]', '4');
    await page.dispatchEvent('input[name="hab_piso[1]"]', 'change');
    assert.equal(await rows('esp-habitacion_p1'), 4);
    assert.equal(await page.inputValue('select[name="espacios[habitacion_p1][3][tipo]"]'), 'Secundaria');
    await page.fill('input[name="hab_piso[1]"]', '2');
    await page.dispatchEvent('input[name="hab_piso[1]"]', 'change');
    assert.equal(await rows('esp-habitacion_p1'), 2, 'Empty extra room cards are removed');

    // Pisos: cada piso tiene su cantidad y su bloque de habitaciones y baños.
    await page.fill('input[name="piso"]', '2');
    await page.dispatchEvent('input[name="piso"]', 'change');
    assert.equal(await page.isVisible('input[name="hab_piso[2]"]'), true);
    assert.equal(await page.isVisible('.scm-delivery-floor-label'), true);
    await page.fill('input[name="hab_piso[2]"]', '1');
    await page.dispatchEvent('input[name="hab_piso[2]"]', 'change');
    assert.equal(await rows('esp-habitacion_p2'), 1);
    assert.equal(await page.inputValue('select[name="espacios[habitacion_p2][0][tipo]"]'), 'Secundaria');
    await page.fill('input[name="piso"]', '1');
    await page.dispatchEvent('input[name="piso"]', 'change');
    assert.equal(await page.$('input[name="hab_piso[2]"]'), null, 'An empty floor is removed');
    await page.fill('input[name="piso"]', '2');
    await page.dispatchEvent('input[name="piso"]', 'change');
    await page.fill('input[name="hab_piso[2]"]', '1');
    await page.dispatchEvent('input[name="hab_piso[2]"]', 'change');
    await page.fill('input[name="ban_piso[2]"]', '0');

    // Condicionales: sin parqueadero se ocultan sus campos y no bloquean el avance.
    await page.click('input[name="tiene_parqueadero"][value="No"] + span');
    assert.equal(await page.isVisible('select[name="tipo_parqueadero"]'), false);
    await page.click('input[name="tiene_parqueadero"][value="Si"] + span');
    assert.equal(await page.isVisible('select[name="tipo_parqueadero"]'), true);
    await page.fill('input[name="numero_parqueadero"]', '');
    await page.click('[data-prev-next]');
    assert.equal(await visibleStep(), 'inmueble', 'Required parking number blocks the step');
    await page.fill('input[name="numero_parqueadero"]', '14');
    await page.click('[data-prev-next]');
    assert.equal(await visibleStep(), 'linderos');
    assert.equal(await page.isVisible('[data-delivery-list="lin-parqueadero"]'), true);
    assert.equal(await page.isVisible('[data-delivery-list="lin-deposito"]'), false);
    // Conjunto y torre: "Registrar linderos" muestra u oculta sus campos (no todos los inmuebles los tienen).
    const conjuntoToggle = 'input[data-delivery-boundary-toggle="conjunto"]';
    assert.equal(await page.isVisible('input[data-delivery-boundary-toggle="inmueble_rep"]'), false, 'El inmueble siempre se registra');
    const conjuntoOn = await page.isChecked(conjuntoToggle);
    assert.equal(await page.isVisible('[data-delivery-boundary-body="conjunto"]'), conjuntoOn);
    await page.click(conjuntoToggle);
    assert.equal(await page.isVisible('[data-delivery-boundary-body="conjunto"]'), !conjuntoOn, 'El interruptor muestra u oculta los linderos del conjunto');
    if (!conjuntoOn) await page.click(conjuntoToggle);
    else await page.click(conjuntoToggle);
    assert.equal(await page.isVisible('[data-delivery-boundary-body="conjunto"]'), conjuntoOn);
    await page.click('[data-delivery-add="lin-parqueadero"]');
    await page.fill('input[name="linderos[parqueadero][0][num]"]', '14');
    if (shots) await page.screenshot({ path: path.join(shots, 'entrega-2-linderos.png'), fullPage: true });

    // Espacios: "Sin novedad", "Marcar todo" y quitar una fila renumera.
    await page.click('[data-prev-next]');
    assert.equal(await visibleStep(), 'espacios');
    assert.equal(await page.textContent('[data-delivery-floor="2"] [data-delivery-floor-title]'), 'Piso 2');
    await page.selectOption('select[name="espacios[habitacion_p2][0][tipo]"]', 'De servicio');
    const firstRoom = '[data-delivery-list="esp-habitacion_p1"] > [data-delivery-row]:first-child';
    await page.click(firstRoom + ' [data-delivery-none]');
    assert.equal(await page.inputValue(firstRoom + ' textarea'), 'Ninguna');
    await page.click(firstRoom + ' [data-delivery-all]');
    assert.equal(await page.evaluate(sel => [...document.querySelectorAll(sel + ' .scm-delivery-chips input')].every(i => i.checked), firstRoom), true);
    await page.click('[data-delivery-add="esp-patio_p1"]');
    await page.fill('textarea[name="espacios[patio_p1][0][observacion]"]', 'Grieta en el muro');
    // Dictado de la observación: micrófono dentro del campo (también en filas nuevas); se agrega a lo escrito.
    const patioMic = '[data-delivery-list="esp-patio_p1"] > [data-delivery-row]:first-child [data-obs-dictate]';
    await page.click(patioMic);
    await page.locator(patioMic + '.is-recording').waitFor();
    await page.waitForTimeout(400);
    await page.click(patioMic);
    await page.waitForFunction(() => /humedad/.test(document.querySelector('textarea[name="espacios[patio_p1][0][observacion]"]').value), null, { timeout: 15000 });
    assert.equal(await page.inputValue('textarea[name="espacios[patio_p1][0][observacion]"]'), 'Grieta en el muro. La pared tiene humedad', 'La observación dictada se agrega con mayúscula inicial');
    const voicePost = posts.filter(p => /scm_inventario_voz/.test(p.body)).pop();
    assert.ok(/name="target"\r\n\r\nrevision/.test(voicePost.body) && /name="solo_texto"\r\n\r\n1/.test(voicePost.body) && /name="case_ticket"\r\n\r\n11106/.test(voicePost.body), 'El dictado de la revisión pide solo el texto del caso');
    await page.click(firstRoom + ' [data-obs-dictate]');
    await page.locator(firstRoom + ' [data-obs-dictate].is-recording').waitFor();
    await page.waitForTimeout(400);
    await page.click(firstRoom + ' [data-obs-dictate]');
    await page.waitForFunction(sel => /humedad/.test(document.querySelector(sel + ' textarea').value), firstRoom, { timeout: 15000 });
    assert.equal(await page.inputValue(firstRoom + ' textarea'), 'La pared tiene humedad', '«Ninguna» se reemplaza por lo dictado');
    // «Otros»: se escribe a mano, queda como chip marcado y se envía como nuevo para el glosario.
    const patioRow = '[data-delivery-list="esp-patio_p1"] > [data-delivery-row]:first-child';
    await page.click(patioRow + ' [data-delivery-other]');
    await page.fill(patioRow + ' [data-delivery-other-input]', 'Lavadero  doble');
    await page.press(patioRow + ' [data-delivery-other-input]', 'Enter');
    assert.equal(await page.isChecked(patioRow + ' [data-delivery-custom] input[value="Lavadero doble"]'), true, 'Otros crea el chip marcado');
    assert.equal(await page.isVisible(patioRow + ' [data-delivery-other]'), true, 'El botón Otros vuelve a mostrarse');
    await page.click(patioRow + ' [data-delivery-other]');
    await page.fill(patioRow + ' [data-delivery-other-input]', 'lavadero DOBLE');
    await page.click(patioRow + ' [data-delivery-other-add]');
    assert.equal(await page.locator(patioRow + ' [data-delivery-custom]').count(), 1, 'Lo que ya existe no se repite');
    await page.click('[data-delivery-add="esp-cocina_p2"]');
    assert.equal(await rows('esp-cocina_p2'), 1, 'Each floor has every interior space');
    await page.click('[data-delivery-list="esp-habitacion_p1"] > [data-delivery-row]:first-child [data-delivery-remove]');
    assert.equal(await rows('esp-habitacion_p1'), 1);
    assert.equal(await page.inputValue('select[name="espacios[habitacion_p1][0][tipo]"]'), 'Secundaria', 'Rows are renumbered after removing one');
    if (shots) await page.screenshot({ path: path.join(shots, 'entrega-3-espacios.png'), fullPage: true });

    // Servicios: activar energía exige sus datos; quitar gas lo oculta.
    await page.click('[data-prev-next]');
    assert.equal(await visibleStep(), 'servicios');
    assert.ok(await page.locator('.scm-delivery-field--obs [data-obs-dictate]').count() > 0, 'Las observaciones de servicios también tienen micrófono');
    assert.equal(await page.isVisible('[data-delivery-service="gas"]'), true, 'Gas comes active from the contract');
    await page.click('[data-delivery-service-toggle="gas"] + span');
    assert.equal(await page.isVisible('[data-delivery-service="gas"]'), false);
    await page.click('[data-delivery-service-toggle="luz"] + span');
    assert.equal(await page.isVisible('[data-delivery-service="luz"]'), true);
    await page.click('[data-prev-next]');
    assert.equal(await visibleStep(), 'servicios', 'Missing required service fields block the step');
    await page.click('[data-prev-goto="resumen"]');
    assert.equal(await visibleStep(), 'servicios', 'Jumping ahead with the step tabs is also blocked by missing required fields');
    for (const [prefix, med] of [['ag', 'agua'], ['luz', 'luz']]) {
      if (prefix === 'luz') {
        await page.fill('input[name="servicios[num_nic_luz]"]', '1187772');
      }
      await page.fill(`input[name="servicios[num_med_${prefix}]"]`, '014298');
      await page.selectOption(`select[name="servicios[num_med_igual_${prefix}]"]`, 'Igual');
      await page.selectOption(`select[name="servicios[est_med_${prefix}]"]`, { index: 1 });
      await page.selectOption(`select[name="servicios[dir_${prefix}]"]`, 'Coincide');
      await page.fill(`input[name="servicios[lec_${prefix}]"]`, '100');
      assert(med);
    }
    if (shots) await page.screenshot({ path: path.join(shots, 'entrega-4-servicios.png'), fullPage: true });
    await page.click('[data-prev-next]');
    assert.equal(await visibleStep(), 'resumen');
    const summary = await page.textContent('[data-delivery-summary]');
    assert.match(summary, /Pisos: 2 · Habitaciones: 2 \(2 ficha\(s\)\)/);
    assert.match(summary, /Grieta en el muro/);
    assert.match(summary, /Agua, Energía/);
    assert.doesNotMatch(summary, /menos fichas/, 'Removing a card lowers the room count, so cards and rooms match');

    // Autoguardado: reabrir el editor restaura filas y valores.
    await page.waitForTimeout(600);
    await page.evaluate(() => { document.querySelector('#sub .scm-case-submodal-body').innerHTML = ''; window.openDelivery(); });
    await page.locator('[data-delivery-review-form]').waitFor();
    await page.waitForFunction(() => {
      const field = document.querySelector('textarea[name="espacios[patio_p1][0][observacion]"]');
      return field && field.value === 'Grieta en el muro. La pared tiene humedad';
    }, null, { timeout: 5000 });
    assert.equal(await rows('esp-habitacion_p1'), 1, 'Draft restores the room cards');
    assert.equal(await rows('esp-habitacion_p2'), 1, 'Draft restores the second floor');
    assert.equal(await page.inputValue('input[name="hab_piso[2]"]'), '1');
    assert.equal(await page.inputValue('select[name="espacios[habitacion_p2][0][tipo]"]'), 'De servicio');
    assert.equal(await page.inputValue('input[name="linderos[parqueadero][0][num]"]'), '14');
    assert.equal(await page.isChecked('[data-delivery-service-toggle="luz"]'), true);
    assert.equal(await page.isVisible('[data-delivery-service="gas"]'), false, 'Restored service toggles keep their sections hidden');
    assert.equal(await page.isChecked('[data-delivery-list="esp-patio_p1"] > [data-delivery-row]:first-child [data-delivery-custom] input[value="Lavadero doble"]'), true, 'El borrador conserva el chip escrito con Otros');

    // Guardar.
    await page.click('[data-prev-goto="resumen"]');
    await page.click('[data-prev-submit]');
    await page.waitForFunction(() => window.saved === 1, null, { timeout: 5000 });
    const sent = posts.find(p => p.operation === 'create');
    assert(sent, 'Create request was not sent');
    assert.match(sent.body, /name="action"\r\n\r\nscm_revision_entrega/);
    assert.match(sent.body, /name="espacios\[habitacion_p1\]\[0\]\[tipo\]"\r\n\r\nSecundaria/);
    assert.match(sent.body, /name="espacios\[habitacion_p2\]\[0\]\[tipo\]"\r\n\r\nDe servicio/);
    assert.match(sent.body, /name="espacios\[patio_p1\]\[0\]\[observacion\]"\r\n\r\nGrieta en el muro/);
    assert.match(sent.body, /name="servicios_publicos\[\]"\r\n\r\nEnergia/);
    assert.match(sent.body, /name="piso"\r\n\r\n2/);
    assert.match(sent.body, /name="hab_piso\[2\]"\r\n\r\n1/);
    assert.doesNotMatch(sent.body, /servicios_publicos\[\]"\r\n\r\nGas/);
    assert.match(sent.body, /name="espacios\[patio_p1\]\[0\]\[contiene\]\[\]"\r\n\r\nLavadero doble/);
    assert.match(sent.body, /name="espacios\[patio_p1\]\[0\]\[nuevos\]\[\]"\r\n\r\nLavadero doble/, 'Otros se envía como nuevo para el glosario');

    // Computador, tablet horizontal/vertical y celular: sin desbordamiento horizontal en ningún paso.
    for (const width of [1366, 1024, 768, 600, 380]) {
      await page.setViewportSize({ width, height: 900 });
      await page.evaluate(() => { document.querySelector('#sub .scm-case-submodal-body').innerHTML = ''; window.openDelivery(); });
      await page.locator('[data-delivery-review-form]').waitFor();
      for (const step of ['inmueble', 'linderos', 'espacios', 'servicios']) {
        await page.click(`[data-prev-goto="${step}"]`).catch(() => {});
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), true, 'Wizard overflows at ' + width + 'px on ' + step);
        if (shots && (step === 'inmueble' || step === 'espacios')) await page.screenshot({ path: path.join(shots, 'entrega-' + width + '-' + step + '.png'), fullPage: true });
      }
    }

    assert.deepEqual(errors, []);
    console.log('PASS: delivery review wizard steps, conditionals, room cards, repeaters, services, summary, autosave restore, submit payload and mobile layout.');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exit(1);
});
