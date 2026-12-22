// Sesión cerrada sin perder lo escrito (public/assets/js/scm-session.js). Fixture tests/session-guard-ui-fixture.php.
// Servir el repositorio en 127.0.0.1:8779 y ejecutar: node tests/session-guard-ui-check.cjs
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.argv[2] ? path.join(process.argv[2], 'playwright') : 'playwright');
const fixture = 'http://127.0.0.1:8779/tests/session-guard-ui-fixture.php';

(async () => {
  const browser = await chromium.launch({ headless: true, channel: 'msedge' });
  try {
    const context = await browser.newContext({ viewport: { width: 1200, height: 850 } });
    const requests = [];
    const route = (from, to) => context.route(from, r => {
      const url = new URL(r.request().url());
      if (to === 'api') requests.push(r.request().url());
      return r.continue({ url: fixture + '?do=' + to + (url.search ? '&' + url.search.slice(1) : '') });
    });
    await route('**/public/*api.php*', 'api');
    await context.route(url => url.href.startsWith(fixture) && (url.searchParams.has('persona')), r => r.continue({ url: fixture + '?do=sesion&' + new URL(r.request().url()).search.slice(1) }));
    await context.route(url => url.href === fixture, r => r.request().method() === 'POST' ? r.continue({ url: fixture + '?do=sesion' }) : r.continue());
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const server = what => context.request.get(fixture + '?do=' + what);
    const dialog = page.locator('dialog.scm-session');
    const last = async () => JSON.parse((await page.locator('#out').innerText()).trim().split('\n').pop());
    const enter = async (user, pass) => { await dialog.locator('[name=username]').fill(user); await dialog.locator('[name=password]').fill(pass); await dialog.locator('[name=password]').press('Enter'); };

    await page.goto(fixture);
    await page.locator('[name=nota]').fill('Nota larga que no se puede perder');
    await page.locator('[name=foto]').setInputFiles({ name: 'foto.png', mimeType: 'image/png', buffer: Buffer.alloc(3210, 1) });
    await page.getByRole('button', { name: 'Guardar' }).click();
    await page.waitForFunction(() => document.getElementById('out').textContent.includes('3210'));
    assert.equal(await dialog.count(), 0);

    // Se cierra la sesión con un aviso de SweetAlert abierto: la ventana sale encima y se puede escribir en ella.
    await server('close');
    await page.evaluate(() => { document.getElementById('f').requestSubmit(); Swal.fire('Guardando'); });
    await dialog.waitFor();
    assert.match(await dialog.innerText(), /Tu sesión se cerró[\s\S]*sigue aquí/);
    assert.equal(await dialog.locator('[name=username]').inputValue(), 'kellys');
    await page.waitForTimeout(300);
    if (process.argv[3]) await page.screenshot({ path: process.argv[3] });
    await page.keyboard.press('Escape');
    assert.equal(await dialog.count(), 1, 'Escape no la cierra');
    await enter('kellys', 'mala');
    await dialog.getByText('Usuario o contraseña incorrectos.').waitFor();
    await enter('kellys', 'clave-de-prueba');
    await dialog.waitFor({ state: 'detached' });
    await page.waitForFunction(() => document.getElementById('out').textContent.trim().split('\n').length === 2);
    assert.deepEqual((await last()).data, { nota: 'Nota larga que no se puede perder', archivo: 3210, user: 'Kellys' }, 'Se guardó solo, con el archivo');
    assert.equal(await page.locator('[name=nota]').inputValue(), 'Nota larga que no se puede perder');
    await page.evaluate(() => Swal.close());

    // El tiempo límite de la petición vence mientras escribe la contraseña: igual se guarda.
    await server('close');
    const slow = page.evaluate(() => { const c = new AbortController(); setTimeout(() => c.abort(), 800); const b = new FormData(); b.set('nonce', nonce); b.set('nota', 'lenta'); return fetch('/public/api.php', { method: 'POST', body: b, signal: c.signal }).then(r => r.json()); });
    await dialog.waitFor();
    await page.waitForTimeout(1300);
    await enter('kellys', 'clave-de-prueba');
    assert.equal((await slow).data.nota, 'lenta');
    // Un formulario enviado sin fetch lleva el token nuevo.
    assert.notEqual(await page.evaluate(() => { const f = document.createElement('form'); f.action = '/public/api.php'; f.innerHTML = '<input name="nonce" value="viejo">'; f.target = 'nada'; f.onsubmit = e => e.preventDefault(); document.body.append(f); f.requestSubmit(); return f.elements.nonce.value; }), 'viejo');

    // Después de renovar, las peticiones salen con el token nuevo a la primera (también las del calendario, en el encabezado).
    requests.length = 0;
    assert.equal((await page.evaluate(() => window.calendar())).success, true);
    assert.equal(requests.length, 1);

    // Ya entró en otra pestaña: sigue sin preguntar.
    await server('close'); await server('login');
    assert.equal((await page.evaluate(() => window.calendar())).success, true);
    assert.equal(await dialog.count(), 0);

    // Entró otra persona: no se guarda a su nombre.
    await server('close'); await server('login&user=jocabeth');
    const other = page.evaluate(() => window.calendar());
    await dialog.waitFor();
    assert.match(await dialog.innerText(), /Entró otra persona[\s\S]*Jocabeth/);
    await dialog.getByRole('button', { name: 'Ahora no' }).click();
    assert.equal((await other).success, false);
    await server('close'); await server('login');

    // Volver a la pestaña avisa sin esperar a guardar.
    await page.goto(fixture);
    await server('close');
    await page.evaluate(() => { const now = Date.now; Date.now = () => now() + 120000; window.dispatchEvent(new Event('focus')); });
    await dialog.waitFor();
    // …y si mientras tanto entró en otra pestaña, la ventana se quita sola.
    await server('login');
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await dialog.waitFor({ state: 'detached' });

    // Dentro de un iframe (Precaptación) la ventana es la del panel.
    await page.goto(fixture + '?frame=1');
    const frame = page.frameLocator('#frame');
    await frame.locator('[name=nota]').fill('Desde el iframe');
    await server('close');
    await frame.getByRole('button', { name: 'Guardar' }).click();
    await dialog.waitFor();
    assert.equal(await frame.locator('dialog.scm-session').count(), 0);
    await enter('kellys', 'clave-de-prueba');
    await frame.getByText('Desde el iframe","archivo"').waitFor();
    assert.deepEqual(errors, []);
    console.log('OK sesión: avisa, entra sin recargar, repite lo pendiente, otra pestaña, otra persona e iframe');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
