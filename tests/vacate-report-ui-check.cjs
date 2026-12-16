const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

// Actividades de Cartera › Informe de desocupaciones: consulta el mes, arma el borrador, genera y envía. Sin red ni envíos reales.
const root = path.resolve(__dirname, '..');
const fixture = JSON.parse(execFileSync('php', ['-r', `
  require '${root.replace(/\\/g, '/')}/vendor/autoload.php';
  date_default_timezone_set('America/Bogota');
  use SCM\\Modules\\ContractMovements\\ContractVacatePlan as P;
  use SCM\\Modules\\ContractMovements\\VacateReportDocument as D;
  use SCM\\Modules\\ContractMovements\\VacateReportView as V;
  $ts = fn($d) => (string) (new DateTimeImmutable($d, new DateTimeZone('America/Bogota')))->getTimestamp();
  $contracts = [
    1 => ['_ID' => 1, 'contrato' => '688', 'estado' => 'Entregado', 'fin_contrato' => $ts('2026-12-10'), 'propiedad_horizontal' => 'Si', 'copropiedad' => 'Conjunto Alto Faro', 'arrendatario' => 'Ana Pérez', 'direccion' => 'CL 1 # 2-3', 'inmueble' => '501', 'valor_canon' => '1.500.000'],
    2 => ['_ID' => 2, 'contrato' => '702', 'estado' => 'Recibido', 'fin_contrato' => $ts('2027-06-01'), 'fecha_recibo' => $ts('2026-12-05'), 'arrendatario' => 'Luis Gómez', 'direccion' => 'KR 9 # 10-11', 'inmueble' => '502', 'valor_canon' => '900.000'],
  ];
  $letters = [['_ID' => 9, 'id_ticket' => '10830', 'id_contrato' => '1', 'contrato' => '688', 'tema_ayuda' => 'No prorroga de contrato', 'estado' => 'Cerrado', 'estado_administrativo' => 'Finalizado', 'fecha_terminacion_contrato' => $ts('2026-12-10'), 'cct_created' => '2026-09-30']];
  $data = P::monthReport(P::merge($contracts, [], $letters, []), $contracts, 2026, 12, new DateTimeImmutable('2026-12-16'));
  $cols = ['id','contrato','estado','ingreso','egreso','fin','canon','tipo','destinacion','gestion','funcionario','direccion','arrendatario','inmueble','entrega','inicio','recibo','admin','meses','dias_gracia','dias_gracia_fuente','estado_simi','obs_simi','derechos','tasa_admin'];
  $occ = array_combine($cols, [3, '905', 'entregado', '2026-12-04', null, '2027-12-03', 2000000, 'Apartamento', 'Vivienda', '', '7', 'CL 50 # 1-2', 'Marta Ruiz', '520', '2026-12-04', '2026-12-04', null, 150000, 12, 15, 'contrato', 'Correcto', '', 10, 8]) + ['fecha' => '2026-12-04', 'fecha_respaldo' => false, 'funcionario_nombre' => 'Ana Funcionaria'];
  $data = P::withMovements($data, ['ocupaciones' => [$occ], 'desocupaciones' => [], 'simi_enabled' => true], $contracts);
  echo json_encode(['shell' => (new V())->renderShell(2026, 12), 'data' => $data, 'preview_html' => D::render(['data' => $data])]);
`], { encoding: 'utf8' }));

const staff = [
  { id: 3, name: 'Gerente General', cargo: 'Gerencia', email: 'gerencia@example.test', phone: '3000000000', suggested: true },
  { id: 4, name: 'Coordinadora Cartera', cargo: 'Cartera', email: 'cartera@example.test', phone: '', suggested: false },
];
let history = [];
const calls = [];

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  const page = await browser.newPage({ viewport: { width: 1400, height: 1000 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('**/ajax', async (route) => {
    const body = route.request().postData() || '';
    const action = /name="action"\r\n\r\n([^\r]+)/.exec(body)[1];
    calls.push({ action, body });
    let data;
    if (action === 'data') data = { data: fixture.data, preview_html: fixture.preview_html, history, staff };
    if (action === 'save') {
      history = [{ id: 7, periodo: 'diciembre de 2026', totales: fixture.data.totales, por: 'Cartera', creado: '16/12/2026 10:00', envios: [], url: '/informe-desocupaciones.php?numero=7', pdf_url: '/file.php?n=informe.pdf&s=x' }];
      data = { message: 'Informe #7 generado.', report: { id: 7, periodo: 'diciembre de 2026', url: '/informe-desocupaciones.php?numero=7', pdf_url: '/file.php?n=informe.pdf&s=x' }, history };
    }
    if (action === 'send') {
      history[0].envios = [{ at: '16/12/2026 10:05', by: 'Cartera', channels: ['email', 'whatsapp'], to: ['Gerente General'] }];
      data = { message: 'Informe enviado. Correos en cola: 1 · WhatsApp en cola: 1.', history };
    }
    await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
  });
  await page.route('https://panel.test/', (route) => route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><body></body></html>' }));
  await page.goto('https://panel.test/');
  await page.setContent('<!doctype html><html><head><link rel="stylesheet" href="https://panel.test/cm.css"></head><body><div id="scm-app"><div class="scm-tab-panel active">' + fixture.shell + '</div></div></body></html>');
  await page.addStyleTag({ path: path.join(root, 'public/assets/css/contract-movements.css') });
  await page.addScriptTag({ url: 'https://cdn.jsdelivr.net/npm/sweetalert2@11' });
  await page.evaluate(() => { window.SCMAdminCore = { parseRuntime: () => ({ actions: { vacate_report_data: 'data', vacate_report_save: 'save', vacate_report_send: 'send' }, nonce: 'n', ajaxUrl: '/ajax' }) }; });
  await page.addScriptTag({ path: path.join(root, 'public/assets/js/admin-vacate-report.js') });
  await page.waitForFunction(() => document.querySelector('[data-scm-vr-preview]').textContent.includes('Desocupaciones realizadas'));

  const draft = await page.inputValue('[data-scm-vr-body]');
  assert.match(draft, /Informe de cartera de diciembre de 2026/, 'the draft starts with the period');
  assert.match(draft, /1\. Ocupaciones: 1 contrato\(s\) nuevo\(s\)/, 'the draft counts the occupations');
  assert.match(await page.textContent('[data-scm-vr-preview]'), /Ocupaciones del mes[\s\S]*Marta Ruiz[\s\S]*Ana Funcionaria/, 'the preview shows the full occupations table');
  assert.match(draft, /Contrato #688 .* sale el 10\/12\/2026 \(Carta de no prórroga respondida #10830\)/, 'pending exits list their origin');
  assert.match(draft, /1 en copropiedad, con bloqueo en el programa contable/, 'the draft reminds the copropiedad block');
  assert.match(draft, /Contrato #702 \(realizada\): Sale \d+ días antes del fin del contrato/, 'unplanned exits are explained');
  assert.match(await page.textContent('[data-scm-vr-preview]'), /Vista previa/, 'before saving it is a preview');
  console.log('OK the month loads with a draft from its figures');
  if (process.env.SCM_VACATE_SHOT) await page.screenshot({ path: process.env.SCM_VACATE_SHOT, fullPage: true });

  await page.fill('[data-scm-vr-body]', draft + 'Se gestionó la cesión del contrato 702.');
  await page.click('[data-scm-vr-save]');
  await page.waitForSelector('[data-scm-vr-result]:not([hidden])');
  assert.match(await page.textContent('[data-scm-vr-result]'), /Informe #7 generado/);
  assert.match(calls.find((call) => call.action === 'save').body, /Se gestionó la cesión del contrato 702/, 'the written report is sent to the server');
  assert.equal(await page.getAttribute('[data-scm-vr-result] [data-scm-open-iframe]', 'data-iframe-url'), '/informe-desocupaciones.php?numero=7', 'the report opens inside the panel');
  assert.equal(await page.getAttribute('[data-scm-vr-result] [data-scm-open-iframe]:nth-child(2)', 'data-iframe-url'), '/file.php?n=informe.pdf&s=x', 'the PDF opens inside the panel too');
  console.log('OK generating keeps the written report and links it');

  if (await page.evaluate(() => !!window.Swal)) {
    await page.click('[data-scm-vr-result] [data-scm-vr-send]');
    await page.waitForSelector('.scm-vr-people');
    assert.match(await page.textContent('.scm-vr-send'), /PDF del informe va adjunto/, 'the popup says the PDF is attached');
    assert.deepEqual(await page.$$eval('.scm-vr-person input', (inputs) => inputs.map((input) => input.checked)), [true, false], 'suggested recipients come checked');
    await page.check('.scm-vr-channels input[value="whatsapp"]');
    await page.fill('[data-scm-vr-search]', 'cartera');
    assert.deepEqual(await page.$$eval('.scm-vr-person', (labels) => labels.map((label) => label.hidden)), [true, false], 'the search filters people');
    if (process.env.SCM_VACATE_SEND_SHOT) await page.screenshot({ path: process.env.SCM_VACATE_SEND_SHOT });
    await page.click('.swal2-confirm');
    await page.waitForSelector('.swal2-icon-success');
    const send = calls.find((call) => call.action === 'send').body;
    assert.match(send, /name="recipients\[\]"\r\n\r\n3/, 'the checked person is sent');
    assert.match(send, /name="channels\[\]"\r\n\r\nemail[\s\S]*name="channels\[\]"\r\n\r\nwhatsapp/, 'both channels are sent');
    assert.match(await page.textContent('[data-scm-vr-history]'), /correo y WhatsApp a Gerente General/, 'the history shows who got it');
    console.log('OK sending picks recipients and channels');
  } else {
    throw new Error('SweetAlert2 did not load');
  }

  assert.deepEqual(errors, []);
  await browser.close();
  console.log('Vacate report UI checks passed.');
})().catch((error) => { console.error('FAIL', error.stack); process.exit(1); });
