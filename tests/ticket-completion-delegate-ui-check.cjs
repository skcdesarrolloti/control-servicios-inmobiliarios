// node tests/ticket-completion-delegate-ui-check.cjs (NODE_PATH con playwright): campos del delegado en el formulario del acta.
const { chromium } = require('playwright');
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const root = path.join(__dirname, '..'), read = p => fs.readFileSync(path.join(root, p), 'utf8');
const state = read('public/assets/js/ticket-completion-form-state.js');
const form = (delegate, v) => `<form><select name="signer_delegate" data-acta-signer-delegate><option value="0">No</option><option value="1" ${delegate ? 'selected' : ''}>Sí</option></select>
<label><span data-acta-signer-label></span><select name="signer_role" data-acta-signer><option value="">Seleccionar</option>
<option value="propietario" data-name="Ana" data-email="ana@x.test" data-phone="+573001112233" data-available="1" ${v.role === 'propietario' ? 'selected' : ''}>P</option>
<option value="arrendatario" data-name="Luis" data-email="" data-phone="" data-available="0" ${delegate ? '' : 'disabled'} ${v.role === 'arrendatario' ? 'selected' : ''}>A</option>
<option value="copropiedad" data-name="" data-email="" data-phone="" data-available="0" disabled>C</option></select></label>
<input name="signer_name" data-acta-signer-name value="${v.name || ''}"><input name="signer_email" data-acta-signer-email value="${v.email || ''}"><input name="signer_phone" data-acta-signer-phone value="">
<label data-acta-signer-document-wrap hidden><input name="signer_document" data-acta-signer-document value="${v.doc || ''}"></label></form>`;
(async () => {
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  try {
    const page = await browser.newPage(); let n = 0;
    const ok = (value, label) => { assert(value, label); n++; console.log('PASS: ' + label); };
    const open = async (delegate, v) => { await page.setContent('<style>label[hidden]{display:none}</style>' + form(delegate, v)); await page.addScriptTag({ content: state }); await page.evaluate(() => ScmActaFormState.bindSigner(document.querySelector('form'))); };
    const val = s => page.locator(`[data-acta-signer-${s}]`).inputValue();
    const disabled = v => page.evaluate(x => document.querySelector(`[data-acta-signer] option[value="${x}"]`).disabled, v);
    await open(false, {});
    ok(!(await page.locator('[data-acta-signer-document]').isVisible()) && await disabled('arrendatario'), 'sin delegado: no se pide documento y el titular sin contacto no se puede elegir');
    await page.selectOption('[data-acta-signer]', 'propietario');
    ok(await val('name') === 'Ana' && await val('email') === 'ana@x.test', 'elegir al titular trae sus datos');
    await page.selectOption('[data-acta-signer-delegate]', '1');
    ok(await val('name') === '' && await val('email') === '' && await val('phone') === '', 'al poner delegado se vacían los datos del titular');
    ok(await page.locator('[data-acta-signer-document]').isVisible() && await page.locator('[data-acta-signer-document]').isEnabled(), 'se pide el documento del delegado');
    ok(!(await disabled('arrendatario')) && await disabled('copropiedad'), 'con delegado sirve un titular sin contacto, pero no uno sin nombre');
    await page.fill('[data-acta-signer-name]', 'Marta'); await page.fill('[data-acta-signer-email]', 'marta@x.test');
    await page.selectOption('[data-acta-signer]', 'arrendatario');
    ok(await val('name') === 'Marta' && await val('email') === 'marta@x.test', 'cambiar el titular no borra los datos del delegado');
    await page.selectOption('[data-acta-signer-delegate]', '0');
    ok(await val('name') === '' && await page.locator('[data-acta-signer]').inputValue() === '' && await page.locator('[data-acta-signer-document]').isDisabled(), 'quitar el delegado obliga a elegir un titular con contacto');
    await open(true, { role: 'arrendatario', name: 'Marta', email: 'marta@x.test', doc: '123456' });
    ok(await val('name') === 'Marta' && await val('email') === 'marta@x.test' && await val('document') === '123456' && await page.locator('[data-acta-signer]').inputValue() === 'arrendatario', 'editar un acta con delegado conserva sus datos');
    await open(false, { role: 'propietario', name: 'Ana', email: 'otro@x.test' });
    ok(await val('email') === 'otro@x.test', 'editar conserva el correo propio del acta');
    for (const f of ['ticket-completion-create.js', 'scm-admin.js']) ok(read('public/assets/js/' + f).includes('ScmActaFormState.bindSigner(form)'), f + ' usa los mismos campos');
    console.log(n + ' comprobaciones pasaron.');
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
