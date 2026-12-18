// Paso a paso de la firma con código (SCM\Support\SigningSteps + ticket-completion-public.js): el código aparece al pedirlo
// (o con «Ya tengo un código») y la firma al escribir los 6 dígitos. Uso: node tests/signing-steps-check.cjs
const path0 = require('node:path');
const root = path0.join(__dirname, '..');
const { chromium } = require(require.resolve('playwright', { paths: [root] }));
const fs = require('node:fs'); const path = require('node:path'); const assert = require('node:assert/strict');
const css = fs.readFileSync(path.join(root, 'public/assets/css/ticket-completion.css'), 'utf8');
const js = fs.readFileSync(path.join(root, 'public/assets/js/ticket-completion-public.js'), 'utf8');
const form = require('node:child_process').execFileSync('php', [path.join(__dirname, 'signing-steps-form.php')], { encoding: 'utf8' });
(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  const page = await browser.newPage({ viewport: { width: 900, height: 1000 } });
  await page.route('https://firma.test/**', async route => {
    if (route.request().method() === 'POST') return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, message: 'Te enviamos un código por WhatsApp al ***7013.' }) });
    return route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><head><meta charset="utf-8"><style>' + css + '</style></head><body class="scm-acta-page"><main class="scm-acta" style="max-width:820px;margin:auto">' + form + '</main><script>' + js + '</script></body></html>' });
  });
  await page.goto('https://firma.test/ticket-acta.php?id=5&token=x');
  const visible = sel => page.locator(sel).isVisible();
  assert.equal(await visible('[data-sign-step="1"]'), true);
  assert.equal(await visible('[data-sign-step="2"]'), false, 'el código no se ve antes de pedirlo');
  assert.equal(await visible('[data-sign-step="3"]'), false, 'la firma no se ve antes de pedir el código');
  assert.equal(await visible('[data-acta-have-code]'), true);
  
  await page.click('[data-acta-request-code]');
  await page.waitForSelector('[data-sign-step="2"]', { state: 'visible' });
  assert.equal(await visible('[data-sign-step="3"]'), false, 'la firma espera el código');
  assert.equal(await page.evaluate(() => document.activeElement && document.activeElement.name), 'otp_code');
  assert.equal(await visible('[data-acta-have-code]'), false);
  await page.fill('[name=otp_code]', '12a34');
  assert.equal(await page.inputValue('[name=otp_code]'), '1234');
  assert.equal(await visible('[data-sign-step="3"]'), false);
  await page.type('[name=otp_code]', '56');
  await page.waitForSelector('[data-sign-step="3"]', { state: 'visible' });
  assert.equal(await page.locator('[data-sign-guide-step="3"]').getAttribute('aria-current'), 'step');
  
  // Al volver a abrir el enlace con el código ya pedido (este equipo lo recuerda): sigue en el paso 2.
  await page.reload();
  assert.equal(await visible('[data-sign-step="2"]'), true, 'al volver sigue en el paso 2');
  assert.equal(await visible('[data-sign-step="3"]'), false);
  // Otro equipo, sin código pedido: «Ya tengo un código» abre el paso 2.
  const other = await browser.newPage();
  await other.route('https://firma.test/**', route => route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><head><meta charset="utf-8"><style>' + css + '</style></head><body><main class="scm-acta">' + form + '</main><script>' + js + '</script></body></html>' }));
  await other.goto('https://firma.test/ticket-acta.php?id=5&token=x');
  await other.click('[data-acta-have-code]');
  assert.equal(await other.locator('[data-sign-step="2"]').isVisible(), true);
  await browser.close();
  console.log('signing-steps-check: OK');
})().catch(e => { console.error(e); process.exit(1); });
