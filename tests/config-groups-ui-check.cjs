const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');

// Configuración › grupos: al cambiar de pestaña la ventana no se cierra ni se mueve, aunque la sección tarde en llegar.
const root = path.resolve(__dirname, '..');
const twModal = (id, kind, closeId, head) => `<div id="${id}" class="scm-pqr-settings-modal ${kind} scm-tw-modal" aria-hidden="true"><div class="scm-pqr-settings-dialog ${kind === 'scm-config-modal--internal' ? 'scm-internal-notifications-dialog ' : ''}scm-tw-dialog"><button type="button" class="scm-pqr-settings-close scm-tw-close" id="${closeId}">x</button><div class="scm-pqr-settings-head scm-tw-head"><h3>${head}</h3></div><section class="scm-pqr-settings-section"><h4>Contenido</h4>${'<p>Fila</p>'.repeat(head === 'Guardian' ? 60 : 2)}</section></div></div>`;

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe' });
  try {
    const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const tabs = JSON.stringify([['notifications', 'Notificaciones internas'], ['guardian-settings', 'Guardian'], ['employee-settings-transfer', 'Copiar ajustes'], ['actas-guide', 'Guía']]);
    await page.setContent(`<!doctype html><html><body><button id="btn-global-configuracion">c</button><div id="global-config-dropdown-menu"><button data-scm-config-group-open="avisos" data-scm-config-group-title="Avisos y responsables" data-scm-config-group-tabs='${tabs}'>Avisos</button><div data-scm-config-sources style="display:none"><button data-scm-config-action="notifications">n</button><button data-scm-config-action="guardian-settings">g</button><button data-scm-config-action="employee-settings-transfer" data-employee-settings-transfer>e</button><button data-scm-config-action="actas-guide">a</button></div></div><div style="height:3000px">Página</div><div id="scm-app">${twModal('scm-internal-notifications-modal', 'scm-config-modal--internal', 'scm-close-internal-notifications', 'Notificaciones')}${twModal('scm-pqr-settings-modal', 'scm-config-modal--guardian', 'scm-close-pqr-settings', 'Guardian')}</div></body></html>`);
    for (const css of ['scm-admin.css', 'tailwind-services.css', 'modern-ui.css']) await page.addStyleTag({ url: 'file:///' + path.join(root, 'public/assets/css', css).replace(/\\/g, '/') }).catch(() => page.addStyleTag({ path: path.join(root, 'public/assets/css', css) }));
    for (const css of ['01-core.css', '06-canon-insurance-audit.css', '09-config-modals.css']) await page.addStyleTag({ path: path.join(root, 'public/assets/css/admin', css) });
    await page.evaluate(() => {
      window.SCMAdminCore = { parseRuntime: () => ({ ajaxUrl: '/ajax', nonce: 'n' }) };
      window.delay = 400;
      window.fetch = () => new Promise((resolve) => setTimeout(() => resolve({ json: () => Promise.resolve({ success: true, data: { people: [], history: [] } }) }), window.delay));
      const open = (id, wait) => setTimeout(() => document.getElementById(id).classList.add('open'), wait);
      document.querySelector('[data-scm-config-action="notifications"]').onclick = () => document.getElementById('scm-internal-notifications-modal').classList.add('open');
      document.querySelector('[data-scm-config-action="guardian-settings"]').onclick = () => open('scm-pqr-settings-modal', 400);
      document.getElementById('scm-close-internal-notifications').onclick = () => document.getElementById('scm-internal-notifications-modal').classList.remove('open');
      document.getElementById('scm-close-pqr-settings').onclick = () => document.getElementById('scm-pqr-settings-modal').classList.remove('open');
      // SweetAlert mínimo, con su popup pequeño.
      let popup = null;
      window.Swal = { isVisible: () => !!popup, getPopup: () => popup, close: () => { if (popup) popup.parentNode.remove(); popup = null; } };
      document.querySelector('[data-scm-config-action="actas-guide"]').onclick = () => {
        document.body.insertAdjacentHTML('beforeend', '<div class="swal2-container" style="position:fixed;inset:0;display:grid"><div class="swal2-popup" style="display:grid;width:32em;background:#fff"><h2>Guía</h2></div></div>');
        popup = document.querySelector('.swal2-popup');
      };
      // En cada cuadro: dónde está la barra de pestañas y el marco.
      window.frames_ = [];
      window.record = () => {
        const bar = [...document.querySelectorAll('[data-scm-cfg-group-bar]')].filter((el) => el.offsetParent !== null || el.getClientRects().length).pop();
        const box = bar && bar.parentNode.getBoundingClientRect();
        window.frames_.push(box ? [box.x, box.y, box.width, box.height].map(Math.round).join() : 'nada');
        if (window.recording) requestAnimationFrame(window.record);
      };
    });
    await page.addScriptTag({ path: path.join(root, 'public/assets/js/admin-employee-settings.js') });
    await page.addScriptTag({ path: path.join(root, 'public/assets/js/admin-config-groups.js') });

    await page.click('[data-scm-config-group-open]');
    await page.waitForSelector('#scm-internal-notifications-modal [data-scm-cfg-group-bar]');
    await page.evaluate(() => { window.recording = true; requestAnimationFrame(window.record); });
    const go = async (key, selector) => {
      await page.locator(`[data-scm-cfg-tab="${key}"]`).last().click();
      await page.waitForSelector(selector + ' > [data-scm-cfg-group-bar]');
      assert.equal(await page.locator('[data-scm-cfg-stage]').count(), 0, 'the loading frame leaves when ' + key + ' opens');
      if (process.env.SCM_CFG_SHOT) await page.screenshot({ path: process.env.SCM_CFG_SHOT.replace('.png', '-' + key + '.png') });
    };
    await page.locator('[data-scm-cfg-tab="guardian-settings"]').click();
    assert.match(await page.textContent('[data-scm-cfg-stage]'), /Guardian.*Cargando/s, 'the frame stays while the section loads');
    if (process.env.SCM_CFG_SHOT) await page.screenshot({ path: process.env.SCM_CFG_SHOT });
    await page.waitForSelector('#scm-pqr-settings-modal .scm-tw-dialog > [data-scm-cfg-group-bar]');
    await go('employee-settings-transfer', '.scm-cia-modal section');
    await go('actas-guide', '.swal2-popup');
    await go('notifications', '#scm-internal-notifications-modal .scm-tw-dialog');
    await go('guardian-settings', '#scm-pqr-settings-modal .scm-tw-dialog');
    const frames = await page.evaluate(() => { window.recording = false; return [...new Set(window.frames_)]; });
    assert.deepEqual(frames.length, 1, 'the window never disappears, moves or changes size: ' + frames.join(' | '));
    assert.ok(await page.$eval('#scm-pqr-settings-modal .scm-tw-dialog', (el) => el.scrollHeight > el.clientHeight && getComputedStyle(el).overflowY === 'auto'), 'a long section scrolls inside the window');

    // Un aviso que reemplaza el popup de la sección conserva su propio tamaño.
    await go('actas-guide', '.swal2-popup');
    await page.evaluate(() => { window.Swal.close(); document.querySelector('[data-scm-config-action="actas-guide"]').onclick(); });
    await page.waitForFunction(() => !document.documentElement.classList.contains('scm-cfg-group-open'));
    assert.equal(await page.locator('.swal2-popup.scm-cfg-framed').count(), 0);
    await page.evaluate(() => window.Swal.close());
    await page.click('[data-scm-config-group-open]');
    await go('guardian-settings', '#scm-pqr-settings-modal .scm-tw-dialog');

    // Cerrar de verdad: vuelve el tamaño propio y la página se puede desplazar.
    await page.click('#scm-close-pqr-settings');
    await page.waitForFunction(() => !document.documentElement.classList.contains('scm-cfg-group-open'));
    assert.equal(await page.locator('.scm-cfg-framed, [data-scm-cfg-group-bar], [data-scm-cfg-stage]').count(), 0);

    // Cerrar mientras carga.
    await page.evaluate(() => { window.delay = 60000; });
    await page.click('[data-scm-config-group-open]');
    await page.locator('[data-scm-cfg-tab="employee-settings-transfer"]').click();
    await page.click('[data-scm-cfg-stage-close]');
    assert.equal(await page.locator('[data-scm-cfg-stage]').count(), 0);

    await page.setViewportSize({ width: 390, height: 780 });
    await page.click('[data-scm-config-group-open]');
    const box = await page.locator('#scm-internal-notifications-modal .scm-tw-dialog').boundingBox();
    assert.ok(box.x >= 0 && box.x + box.width <= 390 && box.y + box.height <= 780, 'fits a phone');
    assert.deepEqual(errors, []);
    console.log('OK config groups keep one window while switching tabs');
  } finally { await browser.close(); }
})().catch((error) => { console.error(error); process.exit(1); });
