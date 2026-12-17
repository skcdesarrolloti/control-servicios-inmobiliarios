const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');

// Métricas › Contratos por terminar y Aumentos: abren en el mes en curso. Por terminar lista todo contrato vigente por su fecha de
// salida (recibo, carta o aviso) o, sin ella, por su fin de contrato, también en el año que viene; no toca las otras vistas.
const root = path.resolve(__dirname, '..');
const now = new Date();
const year = now.getFullYear();
const month = now.getMonth() + 1;
const iso = (y, m, d) => `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
const [nextY, nextM] = month === 12 ? [year + 1, 1] : [year, month + 1];
const columns = ['id', 'contrato', 'estado', 'ingreso', 'egreso', 'fin', 'canon', 'tipo', 'destinacion', 'gestion', 'funcionario', 'direccion', 'arrendatario', 'inmueble', 'entrega', 'inicio', 'recibo', 'admin', 'meses', 'dias_gracia', 'dias_gracia_fuente', 'estado_simi', 'obs_simi', 'derechos', 'tasa_admin'];
const contract = (id, funcionario, canon) => [id, String(1000 + id), 'entregado', iso(year - 1, 1, 10), null, iso(year + 1, 1, 1), canon, 'Apartamento', 'Vivienda', '', funcionario, 'CL ' + id, 'Inquilino ' + id, String(500 + id), iso(year - 1, 1, 10), iso(year - 1, 1, 10), null, 100000, 12, null, '', '', '', null, null];
// Plan de desocupaciones (ContractVacatePlan): recibo abierto, carta contestada o aviso; abierto = contrato aún sin recibir.
const vacate = (id, fin, abierto, origen, extra = {}) => ({ caso: origen.startsWith('Caso de recibo') ? String(9000 + id) : '', id_contrato: String(id), contrato: String(1000 + id), inmueble: String(500 + id), direccion: 'CL ' + id, arrendatario: 'Inquilino ' + id, fin, abierto, origen_label: origen, fuentes: [{ tipo: 'recibo', fecha: fin, ref: String(9000 + id), label: origen, detalle: '' }], motivo: '', imprevisto: false, imprevisto_motivo: '', copropiedad: '', ...extra });
const increase = (id, fecha, tipo, anterior, nuevo, extra = {}) => ({ fecha, vigencia: '', tipo_aumento: tipo, id_contrato: String(id), contrato: String(1000 + id), inmueble: String(500 + id), direccion: 'CL ' + id, arrendatario: 'Inquilino ' + id, anterior, nuevo, diferencia: nuevo - anterior, porcentaje: 5, calculado: false, retroactivo: '', ...extra });
const snapshot = {
  columns,
  rows: [contract(1, '7', 2000000), contract(2, '7', 1500000), contract(3, '8', 1000000), contract(4, '8', 900000), Object.assign(contract(5, '8', 800000), { 2: 'recibido' })],
  vacates: [
    vacate(1, iso(year, month, 15), true, 'Caso de recibo #9001'),
    vacate(2, iso(year, month, 16), false, 'Caso de recibo #9002'),
    vacate(3, iso(year, month, 20), true, 'Carta de terminación respondida #9003', { copropiedad: 'Edificio Mar Azul', imprevisto: true, imprevisto_motivo: 'Paga la indemnización de 3 cánones' }),
    vacate(4, iso(nextY, nextM, 3), true, 'Caso de recibo #9004'),
    vacate(5, iso(year, month, 21), true, 'Caso de recibo #9005'),
  ],
  increases: [
    increase(1, iso(year, month, 2), 'canon', 2000000, 2100000),
    increase(1, iso(year, month, 2), 'admin', 100000, 110000, { vigencia: iso(year, 1, 1), retroactivo: 'Retroactivo por $50.000' }),
    increase(2, iso(year, month, 4), 'canon', 1000000, 1070000, { calculado: true }),
    increase(3, iso(nextY, nextM, 2), 'canon', 1000000, 1050000),
  ],
  funcionarios: { 7: 'Ana Funcionaria', 8: 'Luis Funcionario' },
  simi_enabled: false,
  correctable: [],
  generated_at: Math.floor(Date.now() / 1000),
};
const shell = (view) => `<div id="scm-app"><div class="scm-tab-panel active"><section data-scm-contract-movements data-initial-view="${view}">
  <h1 data-scm-cm-title></h1><p data-scm-cm-subtitle></p><span data-scm-cm-updated></span>
  <button data-scm-cm-export></button><button data-scm-cm-refresh></button>
  <button data-scm-subview-target="ocupaciones"></button><button data-scm-subview-target="por_terminar"></button><button data-scm-subview-target="aumentos"></button>
  <div data-scm-cm-kpis></div>
  <select data-scm-cm-filter="year"><option value="">Todos</option></select>
  <select data-scm-cm-filter="month"><option value="">Todos</option>${Array.from({ length: 12 }, (_, i) => `<option value="${i + 1}">${i + 1}</option>`).join('')}</select>
  <select data-scm-cm-filter="funcionario"><option value="">Todos</option></select><select data-scm-cm-filter="tipo"><option value="">Todos</option></select><select data-scm-cm-filter="destinacion"><option value="">Todas</option></select><select data-scm-cm-filter="estado"><option value="">Todos</option></select>
  <input data-scm-cm-filter="arrendatario" data-scm-cm-text><input data-scm-cm-filter="inmueble" data-scm-cm-text><input data-scm-cm-filter="contrato" data-scm-cm-text>
  <button data-scm-cm-clear></button><div data-scm-cm-status></div><div data-scm-cm-content></div></section></div></div>`;

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('**/ajax', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: snapshot }) }));
  await page.route('https://panel.test/', (route) => route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><body></body></html>' }));
  const open = async (view) => {
    await page.goto('https://panel.test/');
    await page.evaluate(() => window.sessionStorage.clear());
    await page.setContent('<!doctype html><html><body>' + shell(view) + '</body></html>');
    await page.evaluate(() => { window.SCMAdminCore = { parseRuntime: () => ({ actions: { contract_movements: 'scm_contract_movements' }, nonce: 'n', ajaxUrl: '/ajax' }) }; });
    await page.addScriptTag({ path: path.join(root, 'public/assets/js/admin-contract-movements.js') });
    await page.waitForFunction(() => document.querySelector('[data-scm-cm-kpis]').textContent !== '');
  };
  const kpis = () => page.$$eval('[data-scm-cm-kpis] .scm-cm-kpi', (items) => Object.fromEntries(items.map((item) => [item.querySelector('span').textContent, item.querySelector('strong').textContent])));
  const column = (index) => page.$$eval('[data-scm-cm-detail] tbody tr', (trs, i) => trs.map((tr) => tr.children[i].textContent), index);
  const digits = (text) => text.replace(/\D/g, '');

  await open('por_terminar');
  assert.equal(await page.textContent('[data-scm-cm-title]'), 'Contratos por terminar');
  assert.equal(await page.inputValue('[data-scm-cm-filter="month"]'), String(month), 'it opens on the current month');
  let values = await kpis();
  assert.equal(values['Contratos por terminar'], '2', 'closed cases and contracts already received do not count');
  assert.equal(values['Con salida confirmada'], '2', 'both have a confirmed exit');
  assert.equal(values['Sin aviso de salida'], '0');
  assert.deepEqual(await column(2), ['1001', '1003'], 'contracts are ordered by their exit date');
  const origins = await column(1);
  assert.match(origins[0], /^Caso de recibo #9001/, 'each row shows where its date comes from');
  assert.match(origins[1], /^Carta de terminación respondida #9003/, 'an answered letter counts even without a receipt case');
  assert.equal(values['En copropiedad'], '1', 'the copropiedad KPI counts the rows to block');
  assert.equal(values['Imprevistos'], '1', 'unplanned exits are counted');
  assert.deepEqual(await page.$$eval('[data-scm-cm-detail] tbody tr', (trs) => trs.map((tr) => tr.classList.contains('is-coprop'))), [false, true], 'copropiedad rows get their own color');
  assert.match(await page.textContent('[data-scm-cm-detail] tbody tr:last-child'), /Copropiedad · Edificio Mar Azul/);
  assert.match(await page.textContent('[data-scm-cm-content]'), /bloquear la salida en el programa contable/, 'the legend reminds to block it');
  assert.match(await page.textContent('[data-scm-cm-detail] tbody tr:first-child'), /Ana Funcionaria/, 'contract data fills what the case does not have');
  assert.doesNotMatch(await page.textContent('[data-scm-cm-detail]'), /Recibido/, 'received contracts never show');
  assert.match(await page.textContent('[data-scm-cm-content]'), new RegExp('Resumen por mes · ' + year), 'there is a monthly summary of the year');
  const years = await page.$$eval('[data-scm-cm-filter="year"] option', (options) => options.map((option) => option.value));
  assert.ok(years.includes(String(year + 1)), 'next year can be chosen');
  console.log('OK Contratos por terminar lists the confirmed exits of the month');

  // El año que viene: el contrato 1002 (su recibo se cerró sin recibirse) vuelve a su fecha fin; 1004 sale por su recibo si cae ese año.
  await page.selectOption('[data-scm-cm-filter="year"]', String(year + 1));
  values = await kpis();
  assert.equal(values['Contratos por terminar'], nextY === year + 1 ? '2' : '1', 'contracts that end next year show without any letter or case');
  assert.equal(values['Sin aviso de salida'], '1');
  const january = await page.$$eval('[data-scm-cm-content] .scm-cm-card:not(.scm-cm-accordion) table:not(.scm-cm-detail) tbody tr', (trs) => trs.map((tr) => tr.children[0].textContent));
  assert.deepEqual(january, ['Enero'], 'the summary lists the months with contracts');
  await page.click('[data-scm-cm-pick="month"][data-value="1"]');
  assert.equal(await page.inputValue('[data-scm-cm-filter="month"]'), '1', 'a month in the summary opens its detail');
  assert.match(await page.textContent('[data-scm-cm-detail] tbody'), /1002/);
  await page.selectOption('[data-scm-cm-sub-filter]', 'vence');
  assert.deepEqual(await column(2), ['1002'], 'the situation filter keeps only the contracts without an exit');
  assert.match((await column(1))[0], /Fecha fin del contrato[\s\S]*Sin aviso de salida/, 'the origin says the date is the contract end');
  await page.selectOption('[data-scm-cm-filter="year"]', String(year));
  console.log('OK next year shows every contract by its end date and month');

  await page.selectOption('[data-scm-cm-filter="funcionario"]', '8');
  assert.equal((await kpis())['Contratos por terminar'], '1', 'the shared filters apply to the receipt cases');
  await page.selectOption('[data-scm-cm-filter="funcionario"]', '');
  await page.selectOption('[data-scm-cm-filter="month"]', '');
  assert.equal((await kpis())['Contratos por terminar'], nextY === year ? '3' : '2', 'without a month it shows the whole year');
  console.log('OK the filters narrow the cases');

  await page.click('[data-scm-subview-target="aumentos"]');
  assert.equal(await page.textContent('[data-scm-cm-title]'), 'Aumentos');
  assert.equal(await page.inputValue('[data-scm-cm-filter="month"]'), String(month), 'Aumentos opens on the current month');
  values = await kpis();
  assert.equal(values['Contratos con aumento'], '2', 'a contract with two letters counts once');
  assert.equal(values['Aumentos de canon'], '2');
  assert.equal(values['Aumentos de administración'], '1');
  assert.equal(digits(values['Canon adicional al mes']), '170000');
  assert.equal(digits(values['Administración adicional al mes']), '10000');
  const detail = await page.textContent('[data-scm-cm-detail]');
  assert.match(detail, /calculado/, 'a calculated previous value is flagged');
  assert.match(detail, /Retroactivo por \$50\.000/, 'the retroactive text is visible');
  assert.match(await page.textContent('[data-scm-cm-detail] tfoot'), /3 aumentos/);
  await page.selectOption('[data-scm-cm-sub-filter]', 'admin');
  assert.deepEqual(await column(2), ['Administración'], 'the type filter narrows the detail');
  await page.selectOption('[data-scm-cm-filter="month"]', '');
  await page.selectOption('[data-scm-cm-sub-filter]', '');
  assert.equal((await kpis())['Aumentos de canon'], nextY === year ? '3' : '2', 'without a month it shows the whole year');
  assert.doesNotMatch(await page.textContent('[data-scm-cm-content]'), /Resumen mensual/, 'there is no monthly summary');
  if (process.env.SCM_INCREASES_SHOT) await page.screenshot({ path: process.env.SCM_INCREASES_SHOT, fullPage: true });
  console.log('OK Aumentos shows the increases by month and year');

  await page.click('[data-scm-subview-target="ocupaciones"]');
  assert.equal(await page.textContent('[data-scm-cm-title]'), 'Ocupaciones');
  assert.equal(await page.inputValue('[data-scm-cm-filter="month"]'), '', 'leaving the view releases the month');
  assert.equal(await page.locator('[data-scm-cm-sub-filter]').count(), 0);
  await page.click('[data-scm-subview-target="por_terminar"]');
  assert.equal(await page.inputValue('[data-scm-cm-filter="month"]'), String(month), 'coming back returns to the current month');
  console.log('OK switching views keeps each period');

  // Desde Actividades de cartera, la URL y el menú se quedan en cartera aunque sea la misma vista de Métricas.
  const tabParam = () => page.evaluate(() => new URL(window.location.href).searchParams.get('tab'));
  await page.evaluate(() => { const url = new URL(window.location.href); url.searchParams.set('tab', 'cartera_ocupaciones'); window.history.replaceState({}, '', url.toString()); });
  await page.click('[data-scm-subview-target="ocupaciones"]');
  assert.equal(await page.textContent('[data-scm-cm-title]'), 'Ocupaciones');
  assert.equal(await tabParam(), 'cartera_ocupaciones', 'the cartera route is kept');
  await page.click('[data-scm-subview-target="aumentos"]');
  assert.equal(await tabParam(), 'metricas_aumentos', 'other views use their own route');
  console.log('OK the cartera options keep their own route');

  assert.deepEqual(errors, []);
  await browser.close();
  console.log('Contracts ending metric checks passed.');
})().catch((error) => { console.error('FAIL', error.message); process.exit(1); });
