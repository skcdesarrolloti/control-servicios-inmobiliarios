// Run with NODE_PATH pointing to the installed Playwright package directory.
// Copia en el servidor de los borradores (server-drafts.js): sin fotos, recuperación en otro equipo (otro contexto
// del navegador, con su propio IndexedDB y localStorage), la copia local gana en empate, borrar quita la del servidor
// y sin sesión (401) todo sigue funcionando solo en el navegador.
const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const js = (name) => fs.readFileSync(path.join(__dirname, '../public/assets/js', name), 'utf8');
const assets = { 'server-drafts.js': js('server-drafts.js'), 'ticket-completion-form-state.js': js('ticket-completion-form-state.js'), 'form-draft.js': js('form-draft.js') };
let checks = 0;
function check(value, label) { assert(value, label); checks++; console.log('PASS: ' + label); }
const photo = { name: 'foto.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jhmkAAAAASUVORK5CYII=', 'base64') };

const panelPage = `<!doctype html><meta charset="utf-8"><script src="/assets/js/server-drafts.js"></script><script src="/assets/js/ticket-completion-form-state.js" data-scm-draft-user="7"></script>
<form id="f"><textarea name="observacion"></textarea><input type="file" name="fotos" multiple></form>
<script>
const form=document.getElementById('f');
window.state=ScmPanelDrafts.bind(form,'scm:revision-entrega-draft:7:10841:create:new',{revision:'v1',
  snapshot:function(){return {observacion:form.observacion.value,photos:ScmPanelDrafts.pack(Array.from(form.fotos.files||[]))};},
  restore:function(p){form.observacion.value=p.observacion||'';var t=new DataTransfer();ScmPanelDrafts.unpack(p.photos).forEach(function(f){t.items.add(f);});form.fotos.files=t.files;}});
</script>`;
const sheetPage = `<!doctype html><meta charset="utf-8"><script src="/assets/js/server-drafts.js"></script><script src="/assets/js/form-draft.js"></script>
<form id="s"><input name="canon" value=""></form><script>window.sheet=SCMFormDraft.attach(document.getElementById('s'),'hoja-12');</script>`;

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.EDGE_PATH || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  const stored = new Map();
  const requests = [];
  let unauthorized = false;
  async function device() {
    const context = await browser.newContext();
    await context.route('http://drafts.test/**', async (route) => {
      const url = new URL(route.request().url());
      if (url.pathname === '/borrador.php') {
        const body = JSON.parse(route.request().postData() || '{}');
        requests.push({ ...body, header: route.request().headers()['x-scm-draft'] });
        if (unauthorized) return route.fulfill({ status: 401, contentType: 'application/json', body: '{"success":false}' });
        if (body.operation === 'save') stored.set(body.key, body.data);
        if (body.operation === 'delete') stored.delete(body.key);
        const data = body.operation === 'get' ? { draft: stored.get(body.key) || null } : { status: 'ok' };
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
      }
      const asset = url.pathname.startsWith('/assets/js/') ? assets[url.pathname.slice('/assets/js/'.length)] : null;
      if (asset) return route.fulfill({ contentType: 'text/javascript', body: asset });
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: url.pathname === '/hoja' ? sheetPage : panelPage });
    });
    return context;
  }
  const hint = (page) => page.locator('#f > p[role=status]').textContent();
  try {
    const key = 'scm:revision-entrega-draft:7:10841:create:new';
    const laptop = await device();
    let page = await laptop.newPage();
    await page.goto('http://drafts.test/panel');
    await page.waitForFunction(() => window.state);
    await page.fill('textarea', 'Grieta en la cocina');
    await page.setInputFiles('input[type=file]', photo);
    await page.evaluate(() => window.state.save());
    await page.evaluate(() => ScmServerDrafts.flush());
    await page.waitForTimeout(300);
    const saved = stored.get(key);
    check(saved && saved.observacion === 'Grieta en la cocina', 'the server copy has what was written');
    check(Array.isArray(saved.photos) && saved.photos.length === 0 && !JSON.stringify(saved).includes('blob'), 'photos stay out of the server copy');
    check(requests.every((r) => r.header === '1'), 'every request carries the X-SCM-Draft header');

    // Otro equipo: sin copia local, recupera la del servidor y avisa que las fotos no viajan.
    const phone = await device();
    const other = await phone.newPage();
    await other.goto('http://drafts.test/panel');
    await other.waitForFunction(() => document.querySelector('textarea').value !== '');
    check(await other.inputValue('textarea') === 'Grieta en la cocina', 'another device restores the server copy');
    check((await hint(other)).includes('otro equipo'), 'the hint says it came from another device without photos');

    // Mismo equipo: empate de fechas, gana la copia local con la foto.
    page = await laptop.newPage();
    await page.goto('http://drafts.test/panel');
    await page.waitForFunction(() => document.querySelector('input[type=file]').files.length === 1);
    check((await hint(page)).includes('incluidas las fotos'), 'the same device keeps its local copy with photos');

    // Guardar el registro borra la copia del servidor.
    await page.evaluate(() => window.state.clear());
    await page.waitForTimeout(300);
    check(!stored.has(key), 'clearing the draft deletes the server copy');

    // Hoja de cierre (form-draft.js): la copia del servidor se ofrece en otro equipo.
    const sheetPageA = await laptop.newPage();
    await sheetPageA.goto('http://drafts.test/hoja');
    await sheetPageA.fill('input[name=canon]', '1500000');
    await sheetPageA.waitForTimeout(800);
    await sheetPageA.evaluate(() => ScmServerDrafts.flush());
    await sheetPageA.waitForTimeout(300);
    check(stored.has('scm:borrador:hoja-12'), 'closing sheet draft reaches the server');
    const sheetPageB = await phone.newPage();
    await sheetPageB.goto('http://drafts.test/hoja');
    await sheetPageB.waitForSelector('.scm-draft-banner');
    check((await sheetPageB.textContent('.scm-draft-banner')).includes('otro equipo'), 'the banner offers the draft from another device');
    await sheetPageB.click('[data-draft-restore]');
    check(await sheetPageB.inputValue('input[name=canon]') === '1500000', 'recovering applies the server copy');
    await sheetPageB.evaluate(() => window.sheet.markSaved());
    await sheetPageB.waitForTimeout(300);
    check(!stored.has('scm:borrador:hoja-12'), 'saving the sheet deletes the server copy');

    // Sin sesión: el servidor responde 401 y el borrador local sigue funcionando.
    unauthorized = true;
    const guest = await (await device()).newPage();
    await guest.goto('http://drafts.test/panel');
    await guest.waitForFunction(() => window.state);
    await guest.fill('textarea', 'Sin sesión');
    await guest.evaluate(() => window.state.save());
    check((await hint(guest)).includes('Borrador guardado'), 'without a session the local draft still saves');
    const before = requests.length;
    await guest.evaluate(() => { ScmServerDrafts.put('acta:1', { a: 1 }); return ScmServerDrafts.flush(); });
    await guest.waitForTimeout(300);
    check(requests.length === before, 'after a 401 the page stops calling the server');
    console.log(checks + ' checks passed.');
  } finally {
    await browser.close();
  }
})().catch((error) => { console.error(error); process.exit(1); });
