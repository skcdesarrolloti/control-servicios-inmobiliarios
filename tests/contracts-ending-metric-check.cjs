const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');

// Ocupaciones y Desocupaciones tienen dos partes: Realizadas y pendientes (Pendientes por entrega / Por terminar). Con un año
// elegido, cada parte muestra sus doce meses. Por terminar lista todo contrato vigente por su fecha de salida (recibo, carta o
// aviso) o, sin ella, por su fin de contrato, también en el año que viene. Aumentos abre en el mes en curso.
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
  // Ocupaciones › Pendientes por entrega: contratos Por entregar con su fecha prevista (sin crear aún, desde la hoja de cierre).
  deliveries: [
    { id: 50, contrato: '', inmueble: '', direccion: 'CR 70 LOCAL 3', arrendatario: 'Villa Wilson', funcionario: '9', tipo: 'Local', destinacion: 'Comercio', canon: 1500000, admin: 0, fecha: iso(year - 1, 11, 5), fuente: 'Posible entrega (hoja de cierre)', cierre: '437', creado: iso(year - 1, 11, 1), copropiedad: '' },
    { id: 51, contrato: '1051', inmueble: '551', direccion: 'CL 51', arrendatario: 'Inquilino 51', funcionario: '7', tipo: 'Apartamento', destinacion: 'Vivienda', canon: 2450000, admin: 300000, fecha: iso(year + 1, 2, 10), fuente: 'Fecha de entrega', cierre: '', creado: iso(year, 1, 5), copropiedad: 'Conjunto Las Américas' },
    { id: 52, contrato: '1052', inmueble: '552', direccion: 'CL 52', arrendatario: 'Inquilino 52', funcionario: '', tipo: 'Apartamento', destinacion: '', canon: 3000000, admin: 0, fecha: null, fuente: '', cierre: '', creado: '2025-06-05', copropiedad: '' },
  ],
  funcionarios: { 7: 'Ana Funcionaria', 8: 'Luis Funcionario', 9: 'Eva Comercial' },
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

  const parts = () => page.$$eval('[data-scm-cm-kpis] .scm-cm-parts [data-scm-subview-target]', (buttons) => buttons.map((button) => button.textContent.trim() + (button.classList.contains('is-active') ? '*' : '')));
  const summaryRows = () => page.$$eval('[data-scm-cm-content] .scm-cm-summary tbody tr', (trs) => trs.map((tr) => Array.from(tr.children).map((td) => td.textContent.trim())));
  const partButton = (view) => page.click('[data-scm-cm-kpis] [data-scm-subview-target="' + view + '"]');
  // El resumen por mes va en un acordeón cerrado: se abre para tocar un periodo.
  const pick = async (kind, value) => {
    await page.evaluate(() => document.querySelectorAll('[data-scm-cm-summary]').forEach((details) => { details.open = true; }));
    await page.click('[data-scm-cm-pick="' + kind + '"][data-value="' + value + '"]');
  };
  const groups = () => page.$$eval('[data-scm-cm-detail] tr.scm-cm-group th, [data-scm-cm-detail] tr.scm-cm-subtotal td:first-child, [data-scm-cm-detail] tfoot td:first-child', (cells) => cells.map((cell) => cell.textContent.trim()));
  const dataRows = () => page.$$eval('[data-scm-cm-detail] tbody tr:not(.scm-cm-group):not(.scm-cm-subtotal)', (trs) => trs.map((tr) => tr.textContent));

  await open('por_terminar');
  assert.equal(await page.textContent('[data-scm-cm-title]'), 'Desocupaciones', 'Por terminar is a part of Desocupaciones');
  assert.deepEqual(await parts(), ['logoutRealizadas', 'event_busyPor terminar*'], 'the parts switch shows done and pending exits');
  assert.equal(await page.inputValue('[data-scm-cm-filter="month"]'), '', 'it opens on the whole year');
  let rows = await summaryRows();
  assert.equal(rows.length, 12, 'the year shows its twelve months, also the empty ones');
  assert.deepEqual(rows[month - 1].slice(0, 3), [['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'][month - 1], '2', '2'], 'the current month has its two exits');
  assert.equal(await page.$eval('[data-scm-cm-summary]', (details) => details.open), false, 'the summary starts closed: the detail comes first');
  const monthName = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'][month - 1];
  const yearGroups = await groups();
  assert.equal(yearGroups[0], monthName + ' ' + year + '2 contratos', 'the year detail goes month by month, each month with its band');
  assert.equal(yearGroups[1], 'Total ' + monthName + ' ' + year + ' · 2 contratos', 'each month closes with its total');
  assert.equal(yearGroups[yearGroups.length - 1], 'Total ' + year + ' · ' + (nextY === year ? '3' : '2') + ' contratos', 'the year closes with the grand total');
  await pick('month', month);
  assert.equal(await page.inputValue('[data-scm-cm-filter="month"]'), String(month), 'a month in the summary opens its detail');
  assert.equal(await page.locator('[data-scm-cm-detail] tr.scm-cm-group').count(), 0, 'a single month is one plain table');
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
  rows = await summaryRows();
  assert.equal(rows.length, 12, 'next year also shows its twelve months');
  assert.deepEqual(rows.filter((row) => row[1] !== '0').map((row) => row[0]), ['Enero'], 'only January has contracts ending');
  await pick('month', 1);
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
  assert.deepEqual(await parts(), ['loginRealizadas*', 'schedulePendientes por entrega'], 'Ocupaciones has its done and pending parts');
  await page.click('[data-scm-subview-target="por_terminar"]');
  assert.equal(await page.inputValue('[data-scm-cm-filter="month"]'), '', 'coming back keeps the whole year');
  console.log('OK switching views keeps each period');

  // Realizadas mes a mes: los doce meses del año con lo pendiente del mismo mes al lado.
  await partButton('desocupaciones');
  assert.equal(await page.textContent('[data-scm-cm-title]'), 'Desocupaciones');
  assert.deepEqual(await parts(), ['logoutRealizadas*', 'event_busyPor terminar']);
  rows = await summaryRows();
  assert.equal(rows.length, 12, 'Desocupaciones realizadas shows the twelve months of the year');
  assert.equal(rows[month - 1][6], nextY === year ? '3' : '2', 'the Por terminar column counts the pending exits of the month');
  assert.doesNotMatch(await page.textContent('[data-scm-cm-content]'), /Por desocupar/, 'the old Por recibir accordion is gone: it is the Por terminar part');
  await page.click('[data-scm-subview-target="ocupaciones"]');
  await page.selectOption('[data-scm-cm-filter="year"]', String(year - 1));
  rows = await summaryRows();
  assert.equal(rows.length, 12, 'Ocupaciones realizadas shows the twelve months of the year');
  assert.deepEqual(rows[0].slice(0, 4), ['Enero', '5', '5', '0'], 'January has the five deliveries, all housing');
  assert.equal(rows[10][6], '1', 'the pending deliveries column counts the expected delivery of November');
  await page.selectOption('[data-scm-cm-filter="year"]', '');
  assert.deepEqual((await summaryRows()).map((row) => row[0]), [String(year - 1), String(year + 1)], 'with every year it summarises year by year, pending ones included');
  await pick('year', year - 1);
  assert.equal(await page.inputValue('[data-scm-cm-filter="year"]'), String(year - 1), 'a year in the summary opens it');
  assert.deepEqual(await groups(), ['Enero ' + (year - 1) + '5 contratos', 'Total Enero ' + (year - 1) + ' · 5 contratos', 'Total ' + (year - 1) + ' · 5 contratos'], 'done deliveries go month by month with their totals');
  assert.equal(digits(await page.textContent('[data-scm-cm-detail] tr.scm-cm-subtotal')), String(year - 1) + '5' + '6200000' + '500000' + '6700000', 'the month total adds canon, administration and total');
  const download = page.waitForEvent('download');
  await page.click('[data-scm-cm-export]');
  const excel = fs.readFileSync(await (await download).path(), 'utf8');
  assert.match(excel, new RegExp('Total Enero ' + (year - 1) + ' · 5 contratos'), 'the Excel has the total of each month');
  assert.match(excel, new RegExp('Total ' + (year - 1) + ' · 5 contratos</td>(<td[^>]*></td>)*<td>6200000</td>'), 'and the grand total with the sums');
  console.log('OK done movements show every month with the pending ones');

  // Pendientes por entrega: contratos Por entregar en el mes en que se espera entregar el inmueble.
  await partButton('por_entregar');
  assert.equal(await page.textContent('[data-scm-cm-title]'), 'Ocupaciones');
  assert.deepEqual(await parts(), ['loginRealizadas', 'schedulePendientes por entrega*']);
  assert.equal(await page.inputValue('[data-scm-cm-filter="year"]'), String(year - 1), 'the period is kept when switching parts');
  values = await kpis();
  assert.equal(values['Pendientes por entrega'], '1');
  assert.equal(values['Atrasadas'], '1', 'a past expected date is flagged');
  assert.equal(values['Contrato sin crear'], '1');
  assert.equal((await summaryRows()).length, 12);
  const pendingDetail = await page.textContent('[data-scm-cm-detail] tbody');
  assert.match(pendingDetail, /Sin crear/, 'a contract still unassigned says so');
  assert.match(pendingDetail, /Hoja de cierre #437/, 'the closing sheet is the source of the date');
  assert.match(pendingDetail, /Atrasada · sigue Por entregar/);
  assert.match(pendingDetail, /Eva Comercial/, 'the closing sheet staff member is shown');
  assert.match(await page.textContent('[data-scm-cm-content]'), /Contrato 1052 \(creado el 05 Jun 2025\)/, 'contracts without any date are listed apart');
  await page.selectOption('[data-scm-cm-filter="year"]', '');
  values = await kpis();
  assert.equal(values['Pendientes por entrega'], '2');
  assert.match((await dataRows()).pop(), /Copropiedad · Conjunto Las Américas/);
  await page.selectOption('[data-scm-cm-filter="destinacion"]', 'Vivienda');
  assert.equal((await kpis())['Pendientes por entrega'], '1', 'the shared filters apply to the pending deliveries');
  await page.selectOption('[data-scm-cm-filter="destinacion"]', '');
  console.log('OK Pendientes por entrega lists the contracts waiting to be delivered');

  // Desde Actividades de cartera, la URL y el menú se quedan en cartera aunque sea la misma vista de Métricas.
  const tabParam = () => page.evaluate(() => new URL(window.location.href).searchParams.get('tab'));
  await page.evaluate(() => { const url = new URL(window.location.href); url.searchParams.set('tab', 'cartera_ocupaciones'); window.history.replaceState({}, '', url.toString()); });
  await page.click('[data-scm-subview-target="ocupaciones"]');
  assert.equal(await page.textContent('[data-scm-cm-title]'), 'Ocupaciones');
  assert.equal(await tabParam(), 'cartera_ocupaciones', 'the cartera route is kept');
  await partButton('por_entregar');
  assert.equal(await tabParam(), 'cartera_por_entregar', 'the pending part has its own route');
  await partButton('ocupaciones');
  assert.equal(await tabParam(), 'cartera_ocupaciones', 'going back keeps the cartera route');
  await page.click('[data-scm-subview-target="aumentos"]');
  assert.equal(await tabParam(), 'metricas_aumentos', 'other views use their own route');
  // Desde Métricas, Desocupaciones › Por terminar vuelve a la ruta de Métricas.
  await page.evaluate(() => { const url = new URL(window.location.href); url.searchParams.set('tab', 'desocupaciones'); window.history.replaceState({}, '', url.toString()); });
  await page.click('[data-scm-subview-target="por_terminar"]');
  assert.equal(await tabParam(), 'metricas_por_terminar');
  await partButton('desocupaciones');
  assert.equal(await tabParam(), 'desocupaciones', 'the metrics route is kept');
  console.log('OK the cartera options keep their own route');

  assert.deepEqual(errors, []);
  await browser.close();
  console.log('Contracts ending metric checks passed.');
})().catch((error) => { console.error('FAIL', error.message); process.exit(1); });
