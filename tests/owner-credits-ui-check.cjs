const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

// Liquidador de créditos: abrir desde la tarjeta, simular en el servidor, formatear valores,
// confirmar la decisión dentro del popup y cerrar con Escape. El servidor se simula con fetch.
const root = path.resolve(__dirname, '..');
const fixture = String.raw`require 'vendor/autoload.php';
use SCM\Modules\OwnerCredits\{OwnerCreditCalculator, OwnerCreditSettings, OwnerCreditView};
$s = OwnerCreditSettings::defaults();
$ev = OwnerCreditCalculator::evaluate(['gross'=>1075000,'deductions'=>['comision'=>142800],'requested_amount'=>893723,'requested_term'=>12,'request_ts'=>time(),'contract_end_ts'=>strtotime('+14 months'),'vacancy'=>'Baja'], $s);
$ev['other_contracts'] = [['id'=>99,'contrato'=>'818','inmueble'=>'10421','net_income'=>900000,'max_months'=>20]];
$w = ['credit'=>['id'=>12,'status'=>'pendiente','quote_id'=>574,'owner_name'=>'Propietario','property'=>'10420','purpose'=>'','requested_amount'=>893723,'requested_term'=>12,'created_at'=>time(),'decision_note'=>'','decided_by_name'=>'','decided_at'=>0],
'contract'=>['id'=>7,'code'=>'817','estado'=>'Entregado','inicio_ts'=>0,'fin_ts'=>0,'aseguradora'=>'','siniestrado'=>false],'income_source'=>'','income_defaults'=>['gross'=>1075000,'deductions'=>['comision'=>142800,'garantia'=>0,'poliza_servicios'=>50000,'otros'=>0]],'settings'=>$s,'evaluation'=>$ev,
'conditions'=>['amount'=>893723,'term'=>12,'rate'=>0.023,'payment'=>86070,'total_interest'=>139117],'schedule'=>[],'policies'=>[],'policies_ok'=>true,'other_credits'=>[],'events'=>[],
'owners'=>[['key'=>'mandato_1','name'=>'Primer Dueño','document'=>'111','current'=>false],['key'=>'mandato_2','name'=>'Segunda Dueña','document'=>'222','current'=>true]]];
$w['end_dates'] = ['can_update'=>true,'rows'=>\SCM\Modules\OwnerCredits\OwnerCreditEndDates::rows([['id'=>7,'contrato'=>'817','inmueble'=>'10420','estado'=>'Entregado','end_ts'=>strtotime('-20 days'),'main'=>true],['id'=>99,'contrato'=>'818','inmueble'=>'10421','estado'=>'Entregado','end_ts'=>strtotime('+20 months'),'main'=>false]], [], time())];
echo (new OwnerCreditView(true))->workspace($w, true, true);`;
(async () => {
  const workspace = execFileSync('php', ['-r', fixture], { cwd: root, encoding: 'utf8' });
  const browser = await chromium.launch({headless:true, executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'});
  const page = await browser.newPage({viewport:{width:1280,height:900}});
  await page.setContent('<!doctype html><html><head></head><body><div id="scm-app"><button data-owner-credit-open data-quote-id="574">Liquidador</button></div></body></html>');
  await page.evaluate((workspace) => {
    window.calls = [];
    window.SCMAdminCore = { parseRuntime: () => ({ ajaxUrl: '/ajax', nonce: 'n1' }) };
    window.fetch = (url, opts) => {
      const body = Object.fromEntries(opts.body.entries());
      window.calls.push(body);
      if (body.action === 'scm_owner_credit_pdf' || body.action === 'scm_owner_credit_document') {
        return new Promise(r => setTimeout(() => r({ headers: { get: () => 'application/pdf' }, blob: () => Promise.resolve(new Blob(['%PDF-1.4'], { type: 'application/pdf' })) }), 400));
      }
      const data = body.action === 'scm_owner_credit_open' ? { title: 'Crédito #12 · Pendiente', html: workspace }
        : body.action === 'scm_owner_credit_simulate' ? { results_html: '<p data-sim>recalculado ' + body.amount + '</p>', results_below_html: '<p data-sim-below>abajo ' + (body.rate_discount || '') + '</p>', schedule_html: '<p>tabla</p>' }
        : body.action === 'scm_contrato_fecha_fin' ? { message: 'Fecha fin del contrato #817 actualizada.' }
        : body.action === 'scm_owner_credit_decide' ? { message: 'Crédito aprobado.' }
        : body.action === 'scm_owner_credit_rate' ? { message: 'Usura actualizada.' }
        : body.action === 'scm_owner_credit_detail' ? { title: 'Crédito #12 · Aprobado', html: '<div data-owner-credit-detail-box><section data-owner-credit-detail-documents><button data-owner-credit-detail-doc="carta" data-credit-id="12">Ver carta</button></section><section><div data-owner-credit-actions><button data-owner-credit-accounting="1" data-credit-id="12">Marcar</button></div><p data-owner-credit-accounting-status></p></section></div>' }
        : body.action === 'scm_owner_credit_accounting' ? { message: 'Crédito marcado como ingresado a contabilidad.' }
        : body.action === 'scm_owner_credit_prepayment' ? { html: '<p data-prepay-result>abono ' + body.prepay_amount + ' el ' + body.prepay_date + '</p>' } : {};
      return Promise.resolve({ json: () => Promise.resolve({ success: true, data }) });
    };
  }, workspace);
  await page.addScriptTag({ path: path.join(root, 'public/assets/js/admin-owner-credits.js') });
  await page.click('[data-owner-credit-open]');
  await page.waitForSelector('[data-owner-credit-form]');
  let calls = await page.evaluate(() => window.calls);
  assert.equal(calls[0].action, 'scm_owner_credit_open'); assert.equal(calls[0].quote_id, '574'); assert.equal(calls[0].nonce, 'n1');
  assert.equal(await page.textContent('[data-owner-credit-title]'), 'Crédito #12 · Pendiente');
  console.log('OK open from quote card');

  // Pendiente: las etapas a las que aún no llega (firma, respuesta) no se pueden abrir.
  assert.equal(await page.isDisabled('[data-owner-credit-stage-go="firma"]'), true);
  assert.equal(await page.isDisabled('[data-owner-credit-stage-go="respuesta"]'), true);
  assert.equal(await page.isDisabled('[data-owner-credit-stage-go="solicitud"]'), false);
  console.log('OK the stages not reached yet cannot be opened');

  // Las condiciones del crédito siempre están a la vista; el detalle se abre en popups dentro del liquidador.
  assert.match(await page.textContent('[data-owner-credit-summary]'), /Total a pagar/);
  assert.equal(await page.isVisible('[data-owner-credit-dialog="sugerida"]'), false);
  await page.click('[data-owner-credit-dialog-open="sugerida"]');
  assert.equal(await page.isVisible('[data-owner-credit-dialog="sugerida"]'), true);
  await page.keyboard.press('Escape');
  assert.equal(await page.isVisible('[data-owner-credit-dialog="sugerida"]'), false);
  assert.equal(await page.isVisible('[data-owner-credit-form]'), true, 'Escape closes only the popup, not the liquidator');
  await page.click('[data-owner-credit-dialog-open="cobertura"]');
  await page.click('[data-owner-credit-dialog="cobertura"] [data-owner-credit-dialog-close]');
  assert.equal(await page.isVisible('[data-owner-credit-dialog="cobertura"]'), false);
  console.log('OK suggested condition, coverage, discount plan and changes open in popups that close with Escape or the X');

  // Fechas fin: abierto si hay algo por revisar; se guarda en el contrato, recarga el crédito y no dispara el simulador.
  assert.match(await page.textContent('[data-owner-credit-end-dates] summary'), /1 por revisar/);
  assert.equal(await page.isVisible('[data-owner-credit-end-row="vencida"]'), true);
  await page.click('[data-owner-credit-end-date="7"]');
  await page.click('[data-owner-credit-end-save]');
  assert.match(await page.textContent('[data-owner-credit-end-status]'), /Escribe la nueva fecha/);
  await page.fill('[data-owner-credit-end-new]', '2031-05-10');
  await page.fill('[data-owner-credit-end-reason]', 'Prórroga');
  await page.waitForTimeout(450);
  assert.ok(!(await page.evaluate(() => window.calls)).some(c => c.action === 'scm_owner_credit_simulate'), 'writing the date does not simulate');
  if (process.env.SHOT) await page.screenshot({ path: process.env.SHOT });
  await page.click('[data-owner-credit-end-save]');
  await page.waitForFunction(() => window.calls.filter(c => c.action === 'scm_owner_credit_open').length === 2);
  const endCall = (await page.evaluate(() => window.calls)).find(c => c.action === 'scm_contrato_fecha_fin');
  assert.deepEqual([endCall.mode, endCall.contract_id, endCall.fecha, endCall.motivo, endCall.nonce], ['update', '7', '2031-05-10', 'Prórroga', 'n1']);
  await page.waitForFunction(() => /actualizada/.test(document.querySelector('[data-owner-credit-end-status]').textContent));
  console.log('OK contract end dates are reviewed and updated from the liquidator');

  await page.fill('[name="amount"]', '1000000');
  await page.waitForSelector('[data-sim]');
  calls = await page.evaluate(() => window.calls);
  const sim = calls.find(c => c.action === 'scm_owner_credit_simulate');
  assert.equal(sim.credit_id, '12'); assert.equal(sim.amount, '$1.000.000');
  console.log('OK edits are simulated on the server with the credit id');

  // Las etapas son pestañas: se abre en el estudio y la solicitud se ve solo al elegir su pestaña.
  assert.equal(await page.isVisible('[data-owner-credit-stage="solicitud"]'), false);
  await page.click('[data-owner-credit-stage-go="solicitud"]');
  assert.equal(await page.isVisible('[data-owner-credit-stage="solicitud"]'), true);
  assert.equal(await page.isVisible('[data-owner-credit-stage="estudio"]'), false);
  assert.equal(await page.getAttribute('[data-owner-credit-stage-go="solicitud"]', 'aria-selected'), 'true');
  console.log('OK each stage tab shows only its own block');
  await page.fill('[name="contract_end"]', '2028-05-31');
  await page.waitForFunction(() => window.calls.some(c => c.action === 'scm_owner_credit_simulate' && c.contract_end === '2028-05-31'));
  console.log('OK the contract end date is simulated before saving');

  const simsBefore = (await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_simulate').length;
  assert.equal(await page.inputValue('[name="owner_key"]'), 'mandato_2');
  await page.selectOption('[name="owner_key"]', 'mandato_1');
  await page.waitForFunction(() => window.calls.filter(c => c.action === 'scm_owner_credit_open').length === 3);
  calls = await page.evaluate(() => window.calls);
  const ownerChange = calls.find(c => c.action === 'scm_owner_credit_owner');
  assert.equal(ownerChange.credit_id, '12'); assert.equal(ownerChange.owner_key, 'mandato_1');
  assert.equal(calls.filter(c => c.action === 'scm_owner_credit_simulate').length, simsBefore, 'changing the owner does not simulate');
  assert.equal(calls[calls.length - 1].credit_id, '12');
  await page.waitForSelector('[data-owner-credit-form]');
  console.log('OK the owner of a pending credit is changed and the liquidator reloads');

  await page.selectOption('[name="main_contract_id"]', '99');
  await page.waitForFunction(() => window.calls.filter(c => c.action === 'scm_owner_credit_open').length === 4);
  calls = await page.evaluate(() => window.calls);
  const mainChange = calls.find(c => c.action === 'scm_owner_credit_contract');
  assert.equal(mainChange.credit_id, '12'); assert.equal(mainChange.contract_id, '99');
  assert.equal(calls.filter(c => c.action === 'scm_owner_credit_simulate').length, simsBefore, 'changing the main contract does not simulate');
  await page.waitForSelector('[data-owner-credit-form]');
  await page.click('[data-owner-credit-stage-go="solicitud"]');
  assert.equal(await page.inputValue('[name="siniestro"]'), 'no');
  await page.selectOption('[name="siniestro"]', 'si');
  await page.waitForFunction(() => window.calls.some(c => c.action === 'scm_owner_credit_simulate' && c.siniestro === 'si'));
  console.log('OK the main contract is changed in the liquidator and the siniestro Sí/No is simulated');

  await page.click('[data-owner-credit-stage-go="estudio"]');
  await page.fill('[name="gross"]', '');
  await page.type('[name="gross"]', '1250000');
  assert.equal(await page.inputValue('[name="gross"]'), '$1.250.000');
  // La comisión se recalcula con el canon (142.800 × 1.250.000 / 1.075.000); la póliza de servicios no cambia.
  assert.equal(await page.inputValue('[name="ded_comision"]'), '$166.047');
  assert.equal(await page.$eval('[name="ded_poliza_servicios"]', el => el.hasAttribute('data-owner-credit-scale-base')), false);
  await page.evaluate(() => { const i = document.querySelector('[name="gross"]'); i.setSelectionRange(2, 2); });
  await page.keyboard.type('9');
  assert.equal(await page.inputValue('[name="gross"]'), '$19.250.000');
  assert.equal(await page.evaluate(() => document.querySelector('[name="gross"]').selectionStart), 3);
  console.log('OK money inputs are formatted as Colombian pesos while typing and keep the caret');

  // Descuento según política: 0 % por defecto, de 0 a 5 % de a 0,5 %; la tasa final se ve al instante y se simula.
  assert.equal(await page.inputValue('[name="rate_discount"]'), '0.00');
  assert.equal(await page.$$eval('[name="rate_discount"] option', options => options.length), 11);
  await page.selectOption('[name="rate_discount"]', '1.00');
  assert.equal(await page.inputValue('[data-owner-credit-final-rate]'), '2,2770 %');
  await page.waitForFunction(() => window.calls.some(c => c.action === 'scm_owner_credit_simulate' && c.rate_discount === '1.00'));
  await page.waitForSelector('[data-sim-below]');
  assert.match(await page.textContent('[data-owner-credit-results-below]'), /abajo 1.00/);
  console.log('OK the policy discount lowers the final rate, is simulated and refreshes the blocks below the study');

  await page.click('[data-owner-credit-pdf]');
  await page.waitForSelector('[data-owner-credit-pdf-viewer]');
  assert.match(await page.textContent('[data-owner-credit-pdf-viewer]'), /Generando PDF/);
  assert.equal(await page.isDisabled('[data-owner-credit-pdf]'), true);
  await page.waitForSelector('[data-owner-credit-pdf-viewer] iframe');
  assert.equal(await page.isDisabled('[data-owner-credit-pdf]'), false);
  const pdfCall = (await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_pdf').pop();
  assert.equal(pdfCall.gross, '$19.250.000', 'the document is generated with what is on screen');
  assert.equal(pdfCall.credit_id, '12');
  const pdfHeight = await page.evaluate(() => document.querySelector('[data-owner-credit-modal] [role=dialog]').getBoundingClientRect().height);
  assert.ok(pdfHeight > 500, 'the PDF viewer fills the popup, got ' + pdfHeight);
  await page.click('[data-owner-credit-pdf-close]');
  assert.match(await page.textContent('[data-owner-credit-pdf]'), /Ver documento del crédito/);
  console.log('OK Ver documento del crédito shows "Generando PDF…" until the PDF arrives');

  // La usura se vuelve a consultar desde el liquidador, que muestra su vigencia, y el crédito se recarga.
  assert.match(await page.textContent('[data-owner-credit-rates]'), /Usura .* E\.A\..*vigente del/);
  const opensBefore = (await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_open').length;
  await page.click('[data-owner-credit-rate-action="usury"]');
  await page.waitForFunction((n) => window.calls.filter(c => c.action === 'scm_owner_credit_open').length === n + 1, opensBefore);
  assert.equal((await page.evaluate(() => window.calls)).find(c => c.action === 'scm_owner_credit_rate').mode, 'usury');
  await page.waitForFunction(() => (document.querySelector('[data-owner-credit-rates-status]') || {}).textContent === 'Usura actualizada.');
  console.log('OK the usury rate is refreshed from the liquidator and the credit reloads');

  // La tasa se ve en verde o rojo al cargar y la de referencia se guarda sola, sin botón.
  assert.match(await page.textContent('[data-owner-credit-rate-state]'), /Tasa (correcta|incorrecta)/);
  assert.equal(await page.$('[data-owner-credit-rate-action="reference"]'), null, 'there is no save button for the reference rate');
  const reopens = (await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_open').length;
  await page.fill('[data-owner-credit-reference-rate]', '2,05');
  await page.press('[data-owner-credit-reference-rate]', 'Enter');
  await page.waitForFunction((n) => window.calls.filter(c => c.action === 'scm_owner_credit_open').length === n + 1, reopens);
  const savedRate = (await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_rate').pop();
  assert.equal(savedRate.mode, 'reference');
  assert.equal(savedRate.reference_rate, '2,05');
  console.log('OK the reference rate saves by itself and the rate state shows on load');

  // Crédito aprobado: popup propio; el visor no queda en una franja aunque el popup tenga poco contenido.
  await page.evaluate(() => {
    const button = document.createElement('button');
    button.setAttribute('data-owner-credit-detail', 'documentos');
    button.setAttribute('data-credit-id', '12');
    button.textContent = 'Documentos';
    document.querySelector('#scm-app').appendChild(button);
    button.click();
    button.remove();
  });
  await page.waitForSelector('[data-owner-credit-detail-doc="carta"]');
  await page.click('[data-owner-credit-detail-doc="carta"]');
  await page.waitForSelector('[data-owner-credit-pdf-viewer] iframe');
  assert.ok(await page.evaluate(() => document.querySelector('[data-owner-credit-modal] [role=dialog]').getBoundingClientRect().height) > 500, 'a document from the credit popup opens at full height');
  const detailDoc = (await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_document').pop();
  assert.equal(detailDoc.kind, 'carta');
  await page.click('[data-owner-credit-pdf-close]');
  await page.click('[data-owner-credit-accounting="1"]');
  await page.click('[data-owner-credit-confirm-yes]');
  await page.waitForFunction(() => (document.querySelector('[data-owner-credit-accounting-status]') || {}).textContent === 'Crédito marcado como ingresado a contabilidad.');
  assert.equal((await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_accounting').pop().done, '1');
  console.log('OK the approved credit popup shows documents and marks accounting after confirming');

  // Desde el listado: confirma, marca y recarga la lista sin abrir el crédito.
  const opensBeforeList = (await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_detail').length;
  await page.evaluate(() => {
    document.querySelector('#scm-app').insertAdjacentHTML('beforeend', '<div id="list-row"><div data-owner-credit-actions><button id="list-mark" data-owner-credit-accounting="1" data-owner-credit-accounting-list data-credit-id="7">Marcar en contabilidad</button></div></div>');
    document.getElementById('list-mark').click();
  });
  await page.waitForSelector('#list-row [data-owner-credit-confirm-yes]');
  await page.click('#list-row [data-owner-credit-confirm-yes]', { force: true });
  await page.waitForFunction(() => window.calls.some(c => c.action === 'scm_owner_credit_accounting' && c.credit_id === '7'));
  await page.waitForTimeout(50);
  assert.equal((await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_detail').length, opensBeforeList, 'marking from the list does not open the credit');
  await page.evaluate(() => document.getElementById('list-row').remove());
  console.log('OK the accounting mark works from the list');

  // Desde alertas y calendario: lleva a la pestaña de créditos y abre el crédito; sin esa marca se queda donde está.
  const tabClicks = await page.evaluate(async () => {
    const app = document.querySelector('#scm-app');
    app.insertAdjacentHTML('beforeend', '<div class="scm-main-tabs"><button class="scm-tab" data-tab="scm-panel-credito-propietario"></button></div><a class="nav-tab-pill" data-tab-key="credito_propietario" href="#"></a><button id="plain-detail" data-owner-credit-detail data-credit-id="12"></button><button id="go-detail" data-owner-credit-detail data-owner-credit-go-tab data-credit-id="12"></button>');
    window.tabClicks = 0;
    document.querySelector('.nav-tab-pill').addEventListener('click', e => { e.preventDefault(); window.tabClicks += 1; });
    document.getElementById('plain-detail').click();
    const plain = window.tabClicks;
    document.getElementById('go-detail').click();
    return [plain, window.tabClicks];
  });
  assert.deepEqual(tabClicks, [0, 1]);
  await page.waitForSelector('[data-owner-credit-detail-box]');
  await page.evaluate(() => { ['plain-detail', 'go-detail'].forEach(id => document.getElementById(id).remove()); document.querySelector('.scm-main-tabs').remove(); document.querySelector('.nav-tab-pill').remove(); });
  console.log('OK a credit opened from alerts or the calendar goes to its tab');
  await page.evaluate(() => { document.querySelector('[data-owner-credit-open]') || document.querySelector('#scm-app').insertAdjacentHTML('beforeend', '<button data-owner-credit-open data-quote-id="574"></button>'); document.querySelector('#scm-app [data-owner-credit-open]').click(); });
  await page.waitForSelector('[data-owner-credit-form]');

  assert.equal(await page.isVisible('[name="note"]'), false, 'the note is hidden while every policy is met and nothing changed');
  await page.click('[data-owner-credit-decide="aprobado"]');
  await page.waitForSelector('[data-owner-credit-confirm]');
  assert.equal(await page.isVisible('[name="note"]'), false, 'approving within policy goes straight to the confirmation');
  await page.click('[data-owner-credit-confirm-no]');
  await page.evaluate(() => document.querySelector('[data-owner-credit-results] section, [data-owner-credit-form] section').setAttribute('data-owner-credit-needs-note', ''));
  await page.click('[data-owner-credit-decide="aprobado"]');
  assert.equal(await page.isVisible('[name="note"]'), true, 'approving outside policy asks for the note first');
  assert.equal(await page.$('[data-owner-credit-confirm]'), null);
  await page.evaluate(() => document.querySelector('[data-owner-credit-needs-note]').removeAttribute('data-owner-credit-needs-note'));
  await page.click('[data-owner-credit-decide="rechazado"]');
  assert.equal(await page.isVisible('[name="note"]'), true, 'rejecting asks for the note first');
  assert.equal(await page.$('[data-owner-credit-confirm]'), null, 'no confirmation until the note is written');
  await page.fill('[name="note"]', 'Justificación de prueba suficiente.');
  await page.click('[data-owner-credit-decide="aprobado"]');
  await page.waitForSelector('[data-owner-credit-confirm]');
  calls = await page.evaluate(() => window.calls);
  assert.ok(!calls.some(c => c.action === 'scm_owner_credit_decide'), 'decision waits for confirmation');
  await page.click('[data-owner-credit-confirm-yes]');
  await page.waitForFunction(() => window.calls.some(c => c.action === 'scm_owner_credit_decide'));
  calls = await page.evaluate(() => window.calls);
  const decide = calls.find(c => c.action === 'scm_owner_credit_decide');
  assert.equal(decide.decision, 'aprobado'); assert.equal(decide.note, 'Justificación de prueba suficiente.'); assert.equal(decide.credit_id, '12');
  await page.waitForFunction(() => (document.querySelector('[data-owner-credit-status]') || {}).textContent === 'Crédito aprobado.');
  console.log('OK approval asks for confirmation, sends the note and reloads the credit');

  // Simulador de abono (créditos aprobados): formulario aparte, no recalcula el liquidador.
  await page.evaluate(() => {
    const body = document.querySelector('[data-owner-credit-body]');
    body.insertAdjacentHTML('beforeend', '<form data-owner-credit-prepay-form data-credit-id="12"><input name="prepay_date" type="date" value="2026-11-15"><input name="prepay_amount" data-owner-credit-money><button type="submit" data-prepay-submit>Simular abono</button><p data-owner-credit-status></p><div data-owner-credit-prepay-results></div></form>');
  });
  await page.fill('[name="prepay_amount"]', '300000');
  assert.equal(await page.inputValue('[name="prepay_amount"]'), '$300.000', 'the prepayment amount is formatted as pesos');
  const simulatedBefore = (await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_simulate').length;
  await page.click('[data-prepay-submit]');
  await page.waitForSelector('[data-prepay-result]');
  calls = await page.evaluate(() => window.calls);
  const prepayCall = calls.filter(c => c.action === 'scm_owner_credit_prepayment').pop();
  assert.equal(prepayCall.credit_id, '12'); assert.equal(prepayCall.prepay_amount, '$300.000'); assert.equal(prepayCall.prepay_date, '2026-11-15');
  await page.waitForTimeout(450);
  assert.equal((await page.evaluate(() => window.calls)).filter(c => c.action === 'scm_owner_credit_simulate').length, simulatedBefore, 'typing in the prepayment form does not recalculate the liquidator');
  console.log('OK the prepayment simulator posts the date and amount and shows the comparison in the same popup');

  await page.keyboard.press('Escape');
  assert.equal(await page.evaluate(() => document.querySelector('[data-owner-credit-modal]').hidden), true);
  console.log('OK Escape closes the popup');

  // Nueva solicitud: se busca al propietario por documento; queda elegido el contrato de vigencia más larga (el
  // servidor lo envía primero) y se puede cambiar. Sin fecha fin. Se puede simular y ver el PDF sin registrar.
  const newForm = execFileSync('php', ['-r', String.raw`require 'vendor/autoload.php'; echo (new SCM\Modules\OwnerCredits\OwnerCreditView())->newForm();`], { cwd: root, encoding: 'utf8' });
  await page.evaluate((newForm) => {
    const button = document.createElement('button');
    button.setAttribute('data-owner-credit-new', '');
    document.getElementById('scm-app').appendChild(button);
    const owner = { key: 'mandato_2', name: 'Segunda Dueña', document: '22233344', email: 'segunda@example.invalid', phone: '573001110000' };
    window.fetch = (url, opts) => {
      const body = Object.fromEntries(opts.body.entries());
      window.calls.push(body);
      const data = body.action === 'scm_owner_credit_new_form' ? { html: newForm }
        : body.action === 'scm_owner_credit_contracts' ? { contracts: [
          { id: 9, contrato: '950', inmueble: '10600', direccion: 'Calle 1', estado: 'Entregado', arrendatario: 'Inquilino', fin: '15/01/2027', max_months: 2, share: 0.5, owner },
          { id: 10, contrato: '951', inmueble: '10601', direccion: 'Calle 2', estado: 'Entregado', arrendatario: '', fin: '', max_months: 0, owner }],
          preapproval: { contracts: 2, net_income: 3440000, income_months: 3, amount: 10320000, longest_months: 2, max_term: 0, fallback_term: 12, term_basis: '0 cuotas vencen antes del fin del contrato más largo, el 20/12/2026' },
          checks: [{ label: 'Contrato activo', ok: true, detail: '2 de 2 contratos Entregado.' }, { label: 'Sin siniestro', ok: false, detail: 'Cartera marcó como siniestrado: #951.' }],
          property_purposes: ['Servicios públicos', 'Cuotas de administración', 'Reparaciones y mantenimiento'] }
        : body.action === 'scm_owner_credit_create' ? { credit_id: 40, message: 'Solicitud registrada.' } : {};
      if (body.action === 'scm_owner_credit_simulation_pdf') {
        return Promise.resolve({ headers: { get: () => 'application/pdf' }, blob: () => Promise.resolve(new Blob(['%PDF-1.4'], { type: 'application/pdf' })) });
      }
      return Promise.resolve({ json: () => Promise.resolve({ success: true, data }) });
    };
  }, newForm);
  await page.click('[data-owner-credit-new]');
  await page.waitForSelector('[data-owner-credit-new-form]');
  assert.equal(await page.$('[data-owner-credit-new-form] [name="contract_end"]'), null);
  await page.fill('[data-owner-credit-search-query]', '22.233.344');
  await page.press('[data-owner-credit-search-query]', 'Enter');
  await page.waitForSelector('[data-owner-credit-preapproval]:not([hidden])');
  calls = await page.evaluate(() => window.calls);
  assert.equal(calls.find(c => c.action === 'scm_owner_credit_contracts').document, '22.233.344');
  assert.match(await page.textContent('[data-owner-credit-person]'), /Segunda Dueña/);
  assert.match(await page.textContent('[data-owner-credit-preapproval]'), /Cupo preaprobado por verificar\s*\$10\.320\.000/);
  assert.match(await page.textContent('[data-owner-credit-preapproval]'), /Plazo máximo\s*Sin cuotas/);
  assert.match(await page.textContent('[data-owner-credit-request] [data-owner-credit-disclaimer]'), /No constituyen una aprobación/);
  assert.equal(await page.isVisible('[data-owner-credit-request]'), true, 'the request opens without choosing a contract');
  // La nota dice qué ingreso cuenta y quién firma según la destinación.
  await page.selectOption('[data-owner-credit-new-form] [name="purpose"]', 'Servicios públicos');
  assert.match(await page.textContent('[data-owner-credit-purpose-hint]'), /Crédito del inmueble \(servicios públicos\).*100 % del ingreso neto del contrato #950.*50 % de participación.*todos los copropietarios/);
  await page.selectOption('[data-owner-credit-new-form] [name="purpose"]', 'Libre inversión');
  assert.match(await page.textContent('[data-owner-credit-purpose-hint]'), /Libre inversión:.*participación de Segunda Dueña.*50 % del contrato #950.*solo Segunda Dueña/);
  console.log('OK the new request explains which income counts and who signs for each purpose');
  assert.equal(await page.$('[data-owner-credit-contract-card]'), null, 'the contracts are not listed');
  assert.equal(await page.$('[data-owner-credit-checks]'), null, 'the policy pre-check is reviewed in the liquidator');
  assert.equal(await page.$('[data-owner-credit-simulate-pdf]'), null, 'the request is not simulated here');
  assert.equal(await page.inputValue('[data-owner-credit-new-form] [name="contract_id"]'), '9');
  console.log('OK the request only shows the preapproved amount and maximum term, with the longest contract as the main one');
  assert.equal(await page.isVisible('[data-owner-credit-register]'), true);
  await page.click('[data-owner-credit-register]');
  assert.match(await page.textContent('[data-owner-credit-status]'), /valor solicitado/, 'without amount the request is not registered');
  await page.fill('[name="amount"]', '1500000');
  await page.click('[data-owner-credit-register]');
  assert.match(await page.textContent('[data-owner-credit-status]'), /plazo solicitado/, 'without term the request is not registered');
  assert.ok(!(await page.evaluate(() => window.calls)).some(c => c.action === 'scm_owner_credit_create'));
  await page.fill('[name="term"]', '13');
  assert.match(await page.textContent('[data-owner-credit-term-hint]'), /Puedes registrar hasta 12 meses/);
  assert.equal(await page.getAttribute('[name="term"]', 'max'), '12');
  assert.equal(await page.getAttribute('[name="term"]', 'aria-invalid'), 'true', 'the term field turns invalid while typing');
  assert.equal(await page.isDisabled('[data-owner-credit-register]'), true, 'a term above the maximum cannot be registered');
  await page.fill('[name="term"]', '12');
  assert.equal(await page.getAttribute('[name="term"]', 'aria-invalid'), 'false');
  assert.equal(await page.isDisabled('[data-owner-credit-register]'), false);
  await page.click('[data-owner-credit-register]');
  await page.waitForFunction(() => window.calls.some(c => c.action === 'scm_owner_credit_create'));
  calls = await page.evaluate(() => window.calls);
  const create = calls.find(c => c.action === 'scm_owner_credit_create');
  assert.equal(create.contract_id, '9'); assert.equal(create.owner_key, 'mandato_2'); assert.equal(create.term, '12'); assert.equal(create.contract_end, undefined);
  assert.ok(!calls.some(c => c.action === 'scm_owner_credit_simulation_pdf'), 'no simulation PDF is generated');
  await page.waitForSelector('[data-owner-credit-registered]');
  assert.equal((await page.textContent('[data-owner-credit-title]')).trim(), 'Solicitud registrada', 'registering confirms instead of opening the liquidator');
  const afterCreate = (await page.evaluate(() => window.calls)).slice(calls.indexOf(create));
  assert.ok(!afterCreate.some(c => c.action === 'scm_owner_credit_open'), 'the liquidator is not opened after registering');
  console.log('OK new request: register directly with amount and term; the analysis happens in the liquidator');
  await browser.close();
  console.log('Owner credit UI checks passed.');
})().catch((e) => { console.error('FAIL', e.message); process.exit(1); });
