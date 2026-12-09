// Crear caso de inmueble sin contrato (inmueble registrado, propietario o todo a mano) y «Vincular inmueble o contrato».
// Respuestas simuladas: no llama al servidor real. Capturas en output/panel-case-no-contract.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const property = {_ID: '501', codigo: '777001', estado: 'En borrador', direccion: 'Calle 10 # 5-20 Apto 301', barrio: 'Manga', ciudad: 'Cartagena', owner: {_ID: '71', nombre: 'Ana Pérez Dueña', documento: '1045678901', correo: 'ana@example.invalid', celular: '3001112250'}, contracts: []};
const withContract = {_ID: '502', codigo: '777002', estado: 'Arrendado', direccion: 'Carrera 3 # 8-10', barrio: 'Centro', owner: property.owner, contracts: [{_ID: '851', contrato: 'QA851', inmueble: 'SIMI851', direccion: 'Carrera 3 # 8-10', estado: 'Entregado', propietario: 'Ana Pérez Dueña', arrendatario: 'Inquilino QA'}]};
const owner = {_ID: '72', nombre: 'Luis Sin Inmueble', documento: '73001002', correo: 'luis@example.invalid', celular: '3001112260'};

(async () => {
  const out = path.join(__dirname, '../output/panel-case-no-contract');
  fs.mkdirSync(out, {recursive: true});
  const browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'});
  try {
    const page = await browser.newPage({viewport: {width: 1280, height: 1000}});
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const calls = [];
    await page.route('https://panel.test/api.php', async route => {
      const body = route.request().postDataBuffer().toString();
      const field = name => body.match(new RegExp(`name="${name.replace(/[[\]]/g, '\\$&')}"\\r\\n\\r\\n([^\\r]*)`))?.[1];
      const action = field('action');
      calls.push({action, by: field('by'), scope: field('case_scope'), property: field('property_id'), owner: field('owner_id'), ownerName: field('owner_nombre'), address: field('direccion_manual'), contract: field('contract_id'), mode: field('mode'), target: field('target_id'), roles: [...body.matchAll(/name="notify_roles\[\]"\r\n\r\n([^\r]+)/g)].map(m => m[1])});
      let data;
      if (action === 'scm_panel_case_options') data = {themes: ['Reparaciones necesarias', 'Recibo de inmuebles'], departments: ['Servicio al propietario', 'Servicio al arrendatario', 'Servicio a la copropiedad'], theme_departments: {}, employees: [{employee_id: '9002', name: 'Responsable Ejemplo', cargo: 'Coordinación', email: 'responsable@example.invalid', phone: '3001112202'}], max_file_bytes: 10485760, whatsapp_enabled: false};
      else if (action === 'scm_panel_case_search' && field('by') === 'inmueble_registrado') data = {properties: [property, withContract], owners: [owner]};
      else if (action === 'scm_panel_case_search') data = {contracts: [withContract.contracts[0]]};
      else if (action === 'scm_panel_case_create') data = {ticket_id: 11001, queued: 1, whatsapp_queued: 0, message: 'Caso #11001 creado.'};
      else if (action === 'scm_panel_case_link_state') data = {state: {ticket_pk: 11001, has_contract: false, has_property: false, contrato: '', codigo: '', direccion: 'Calle Nueva # 9-99', propietario: 'Escrito A Mano', property: null}};
      else if (action === 'scm_panel_case_link_search') data = field('by') === 'inmueble_registrado' ? {properties: [property], owners: []} : {contracts: [withContract.contracts[0]]};
      else if (action === 'scm_panel_case_link') data = {message: 'Se vinculó el inmueble código web 777001 al caso.', updated: {}, ticket_pk: 11001};
      assert(data, `unexpected action: ${action}`);
      return route.fulfill({contentType: 'application/json', body: JSON.stringify({success: true, data})});
    });
    await page.route('https://panel.test/', route => route.fulfill({contentType: 'text/html', body: '<html></html>'}));
    await page.goto('https://panel.test', {waitUntil: 'domcontentloaded'});
    await page.setContent('<div data-scm-runtime="{&quot;ajaxUrl&quot;:&quot;https://panel.test/api.php&quot;,&quot;nonce&quot;:&quot;qa-nonce&quot;}"><button id="open" onclick="window.dispatchEvent(new CustomEvent(\'scm:open-nuevo-ticket\'))">Nuevo Caso</button><button id="link" data-scm-open-case-link data-ticket-pk="11001">Vincular inmueble o contrato</button></div>');
    await page.addStyleTag({content: fs.readFileSync(path.join(__dirname, '../public/assets/css/tailwind-admin.css'), 'utf8')});
    await page.evaluate(() => { indexedDB.deleteDatabase('scm-panel-case-drafts'); window.saved = []; document.querySelector('[data-scm-runtime]').addEventListener('scm:case-action-saved', e => window.saved.push(e.detail.ticketPk)); });
    await page.addScriptTag({path: path.join(__dirname, '../public/assets/js/admin-case-create.js')});
    await page.addScriptTag({path: path.join(__dirname, '../public/assets/js/admin-case-link.js')});

    // 1. Buscar inmueble sin contrato: inmuebles, propietarios y la opción manual.
    await page.locator('#open').click();
    await page.locator('[data-case-form]').waitFor();
    // Buscar el contrato por propietario ofrece buscar el mismo dato como inmueble sin contrato.
    await page.locator('[data-search-by]').selectOption('propietario');
    await page.locator('[data-search]').fill('Ana');
    await page.locator('[data-search]').press('Enter');
    await page.locator('[data-search-no-contract]').click();
    assert.equal(await page.locator('[data-search-by]').inputValue(), 'inmueble_registrado', 'the shortcut switches to the no-contract search');
    assert.equal(await page.locator('[data-search-label]').textContent(), 'Código web, dirección o propietario');
    assert.equal(calls.filter(c => c.action === 'scm_panel_case_search').map(c => c.by).join(), 'propietario,inmueble_registrado', 'the shortcut repeats the same query as no-contract search');
    await page.locator('[data-results] .scm-new-case-result').first().waitFor();
    assert.equal(await page.locator('[data-results] .scm-new-case-result').count(), 3, 'two properties and one owner are listed');
    assert(await page.locator('[data-results]').getByText('No está registrado: escribir propietario y dirección').isVisible(), 'manual option is offered');

    // 2. Inmueble registrado: propietario de la ficha, solo se avisa al propietario.
    await page.locator('[data-results] .scm-new-case-result').first().click();
    assert(await page.locator('[data-selected]').getByText('Inmueble código web 777001').isVisible());
    assert(await page.locator('[data-selected]').getByText('Propietario: Ana Pérez Dueña').isVisible());
    await page.locator('[data-assistant-choice=no]').click();
    const role = value => page.locator(`[name="notify_roles[]"][value=${value}]`);
    assert(await role('propietario').isEnabled() && await role('arrendatario').isDisabled() && await role('copropiedad').isDisabled(), 'without contract only the owner can be notified');
    await page.screenshot({path: path.join(out, 'inmueble-registrado.png'), fullPage: true});

    // 3. Inmueble con contrato: sugiere usar el contrato.
    await page.locator('[data-search]').fill('Carrera 3');
    await page.locator('[data-search]').press('Enter');
    await page.locator('[data-results] .scm-new-case-result').nth(1).click();
    await page.locator('[data-use-contract]').click();
    assert.equal(await page.locator('[data-search-by]').inputValue(), 'contrato');
    assert(await page.locator('[data-selected]').getByText('Contrato QA851').isVisible(), 'using the suggested contract selects it');
    await page.locator('[data-assistant-choice=no]').click();
    assert(await role('arrendatario').isEnabled(), 'with contract the tenant can be notified again');

    // 4. Todo a mano y creación.
    await page.locator('[data-search-by]').selectOption('inmueble_registrado');
    await page.locator('[data-search]').fill('Nadie');
    await page.locator('[data-search]').press('Enter');
    await page.getByText('No está registrado: escribir propietario y dirección').click();
    await page.locator('[data-assistant-choice=no]').click();
    await page.locator('[name=asunto]').fill('Reparar tubería antes del contrato');
    await page.locator('[name=descripcion]').fill('Fuga en el baño antes de firmar.');
    await page.locator('[name=tema_ayuda]').selectOption('Reparaciones necesarias');
    await page.locator('[name=departamento]').selectOption('Servicio al propietario');
    await page.locator('[name=id_empleado]').selectOption('9002');
    await page.locator('[name=has_attachments]').selectOption('No');
    await page.locator('[type=submit]').click();
    assert.equal(calls.filter(c => c.action === 'scm_panel_case_create').length, 0, 'required manual address and owner block the submission');
    await page.locator('[name=direccion_manual]').fill('Calle Nueva # 9-99');
    await page.locator('[name=owner_nombre]').fill('Escrito A Mano');
    await page.locator('[name=owner_correo]').fill('mano@example.invalid');
    await page.locator('[name=owner_celular]').fill('3001112299');
    await role('propietario').check();
    await page.screenshot({path: path.join(out, 'manual.png'), fullPage: true});
    await page.locator('[type=submit]').click();
    await page.getByRole('heading', {name: 'Caso #11001 creado'}).waitFor();
    const created = calls.find(c => c.action === 'scm_panel_case_create');
    assert.deepEqual([created.scope, created.contract, created.address, created.ownerName, created.roles.join()], ['manual', '', 'Calle Nueva # 9-99', 'Escrito A Mano', 'propietario'], 'manual case sends scope, address, owner and roles');
    await page.locator('[data-done]').click();

    // 5. Vincular después desde la ficha del caso.
    await page.locator('#link').click();
    await page.locator('[data-mode=inmueble]').waitFor();
    assert(await page.getByText('Inmueble no registrado · Calle Nueva # 9-99').isVisible());
    await page.locator('[data-mode=inmueble]').click();
    await page.locator('[data-query]').fill('777001');
    await page.locator('[data-query]').press('Enter');
    await page.locator('dialog [data-results] .scm-new-case-result').first().click();
    assert(await page.getByText('¿Vincular el inmueble código web 777001').isVisible(), 'asks for confirmation before linking');
    assert.equal(calls.filter(c => c.action === 'scm_panel_case_link').length, 0, 'nothing is linked before confirming');
    await page.screenshot({path: path.join(out, 'vincular-confirmacion.png'), fullPage: true});
    await page.locator('[data-confirm-link]').click();
    await page.getByText('Se vinculó el inmueble código web 777001 al caso.').waitFor();
    const link = calls.find(c => c.action === 'scm_panel_case_link');
    assert.deepEqual([link.mode, link.target], ['inmueble', '501']);
    await page.locator('dialog [data-done]').click();
    await page.waitForFunction(() => window.saved.length > 0 && !document.querySelector('dialog'));
    assert.deepEqual(await page.evaluate(() => window.saved), ['11001'], 'closing after linking refreshes the case');
    assert.equal(await page.locator('dialog').count(), 0);
    assert.deepEqual(errors, []);
    console.log('PASS: no-contract search, owner-only notices, suggested contract, manual case, required fields, link confirmation and case refresh');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
