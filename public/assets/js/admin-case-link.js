(function () {
  'use strict';
  // Vincular inmueble o contrato a un caso creado sin contrato (botón «Vincular inmueble o contrato» de la ficha del caso).
  // Popup interno: conserva la ficha abierta y, al guardar, la recarga con el evento scm:case-action-saved.
  const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const option = (value, label) => `<option value="${escape(value)}">${escape(label ?? value)}</option>`;
  let dialog = null;

  document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-scm-open-case-link]');
    if (!trigger) return;
    event.preventDefault();
    open(String(trigger.dataset.ticketPk || ''), trigger);
  });

  async function open(ticketPk, trigger) {
    if (dialog || !/^\d+$/.test(ticketPk)) return;
    const root = document.querySelector('[data-scm-runtime]');
    if (!root) return;
    const runtime = JSON.parse(root.dataset.scmRuntime || '{}');
    const api = async (action, values) => {
      const data = new FormData();
      Object.entries(values || {}).forEach(([key, value]) => data.set(key, value));
      data.set('action', action); data.set('nonce', runtime.nonce);
      const response = await fetch(runtime.ajaxUrl, {method: 'POST', body: data, credentials: 'same-origin'});
      let json;
      try { json = await response.json(); } catch (_) { throw new Error('El servidor no respondió correctamente. Revisa la conexión e inténtalo nuevamente.'); }
      if (!json.success) throw new Error(json.data?.message || 'No se pudo completar la solicitud.');
      return json.data;
    };
    let busy = false;
    let saved = false;
    let sequence = 0;
    dialog = document.createElement('dialog');
    dialog.className = 'scm-new-case';
    dialog.setAttribute('aria-labelledby', 'scm-case-link-title');
    dialog.innerHTML = `<header class="scm-new-case-header">
      <div><p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Caso #${escape(ticketPk)}</p><h2 id="scm-case-link-title" class="text-xl font-bold text-slate-900 mt-1">Vincular inmueble o contrato</h2><p class="text-sm text-slate-500 mt-1">Completa el caso con el inmueble registrado o el contrato que no tenía al crearse.</p></div>
      <button type="button" data-close class="scm-new-case-icon" aria-label="Cerrar popup"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
    </header><div data-content class="p-6"><p role="status" class="text-sm text-slate-500">Consultando el caso…</p></div>`;
    document.body.append(dialog);
    const current = dialog;
    const content = current.querySelector('[data-content]');
    const close = () => { if (!busy && current.isConnected) current.close(); };
    current.addEventListener('cancel', event => { event.preventDefault(); close(); });
    ['click', 'pointerdown'].forEach(type => current.addEventListener(type, event => event.stopPropagation()));
    current.addEventListener('close', () => {
      sequence++; current.remove(); dialog = null;
      if (saved) root.dispatchEvent(new CustomEvent('scm:case-action-saved', {detail: {ticketPk, fromNode: root}}));
      else trigger?.focus();
    });
    current.querySelector('[data-close]').onclick = close;
    current.showModal();

    let state;
    try {
      state = (await api('scm_panel_case_link_state', {ticket_pk: ticketPk})).state;
    } catch (e) {
      if (current.isConnected) content.innerHTML = `<p role="alert" class="text-sm text-rose-700">${escape(e.message)}</p>`;
      return;
    }
    if (!current.isConnected) return;
    if (state.has_contract) {
      content.innerHTML = `<p class="text-sm text-slate-700">Este caso ya tiene el contrato ${escape(state.contrato)} vinculado. No hay nada por completar.</p><div class="mt-4 flex justify-end"><button type="button" data-done class="scm-new-case-primary">Aceptar</button></div>`;
      content.querySelector('[data-done]').onclick = close;
      return;
    }

    const property = state.property;
    const contractsOfProperty = Array.isArray(property?.contracts) ? property.contracts : [];
    const modes = state.has_property ? ['contrato'] : ['inmueble', 'contrato'];
    content.innerHTML = `<div class="flex flex-col gap-5">
      <section class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700"><h3 class="text-sm font-semibold text-slate-900">Lo que tiene el caso</h3>
        <p class="mt-2">${state.has_property ? `Inmueble código web ${escape(state.codigo || property?.codigo || '-')}` : 'Inmueble no registrado'}${state.direccion ? ` · ${escape(state.direccion)}` : ''}</p>
        <p class="mt-1">Contrato: sin contrato${state.propietario ? ` · Propietario: ${escape(state.propietario)}` : ''}</p></section>
      ${modes.length > 1 ? `<section class="grid grid-cols-1 sm:grid-cols-2 gap-3">${modes.map(mode => `<button type="button" data-mode="${mode}" aria-pressed="false" class="scm-new-case-button">${mode === 'inmueble' ? 'Vincular inmueble registrado' : 'Vincular contrato'}</button>`).join('')}</section>` : ''}
      <section data-search-section hidden class="flex flex-col gap-3">
        ${contractsOfProperty.length ? `<div data-property-contracts class="rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-slate-700"><p>Contratos de este inmueble:</p><div class="mt-2 flex flex-col gap-2"></div></div>` : ''}
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <label data-by-wrap class="scm-new-case-label">Buscar por<select data-by>${option('contrato', 'Contrato')}${option('inmueble', 'Inmueble SIMI')}${option('propietario', 'Propietario')}${option('documento', 'Documento o NIT')}</select></label>
          <label class="scm-new-case-label sm:col-span-2"><span data-query-label>Dato a buscar</span><div class="flex gap-2"><input type="search" data-query maxlength="100" class="min-w-0 flex-1"><button type="button" data-search class="scm-new-case-button">Buscar</button></div></label>
        </div>
        <p data-status role="status" aria-live="polite" class="text-xs text-slate-500"></p>
        <div data-results class="flex flex-col gap-2 max-h-64 overflow-y-auto"></div>
      </section>
      <section data-confirm hidden class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-slate-700"></section>
      <p data-error hidden role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700"></p>
      <footer class="border-t border-slate-200 pt-4 flex justify-end"><button type="button" data-cancel class="scm-new-case-button">Cancelar</button></footer>
    </div>`;
    const searchSection = content.querySelector('[data-search-section]');
    const by = content.querySelector('[data-by]');
    const byWrap = content.querySelector('[data-by-wrap]');
    const query = content.querySelector('[data-query]');
    const queryLabel = content.querySelector('[data-query-label]');
    const status = content.querySelector('[data-status]');
    const results = content.querySelector('[data-results]');
    const confirm = content.querySelector('[data-confirm]');
    const error = content.querySelector('[data-error]');
    const showError = message => { error.textContent = message; error.hidden = !message; };
    content.querySelector('[data-cancel]').onclick = close;
    let mode = '';

    const contractButton = contract => {
      const button = document.createElement('button');
      button.type = 'button'; button.className = 'scm-new-case-result';
      button.innerHTML = `<strong>Contrato ${escape(contract.contrato)} · SIMI ${escape(contract.inmueble || '-')}</strong><span>${escape(contract.direccion || '')}${contract.estado ? ` · ${escape(contract.estado)}` : ''}</span><span>Propietario: ${escape(contract.propietario || '-')} · Arrendatario: ${escape(contract.arrendatario || '-')}</span>`;
      button.onclick = () => ask('contrato', contract._ID, `el contrato ${contract.contrato} (${contract.direccion || 'sin dirección'})`,
        'El caso tomará el contrato, el inmueble, la sucursal y los datos de propietario y arrendatario del contrato.');
      return button;
    };
    const setMode = value => {
      mode = value; sequence++; showError(''); confirm.hidden = true; results.replaceChildren();
      content.querySelectorAll('[data-mode]').forEach(button => { const active = button.dataset.mode === mode; button.setAttribute('aria-pressed', String(active)); button.classList.toggle('is-active', active); });
      searchSection.hidden = false;
      byWrap.hidden = mode === 'inmueble';
      queryLabel.textContent = mode === 'inmueble' ? 'Código web, dirección o propietario' : 'Número de contrato, SIMI, propietario o documento';
      query.placeholder = mode === 'inmueble' ? 'Ej.: 152990' : 'Ej.: 1234';
      status.textContent = mode === 'inmueble' ? 'Busca el inmueble registrado del caso.' : 'Busca el contrato del inmueble del caso.';
      const box = content.querySelector('[data-property-contracts]');
      if (box) {
        box.hidden = mode !== 'contrato';
        const list = box.querySelector('div');
        list.replaceChildren(...contractsOfProperty.map(contractButton));
      }
      query.value = ''; query.focus();
    };
    content.querySelectorAll('[data-mode]').forEach(button => button.onclick = () => setMode(button.dataset.mode));
    if (modes.length === 1) setMode(modes[0]);

    const search = async () => {
      const value = query.value.trim();
      if (busy || !mode) return;
      if (value.length < 2) { status.textContent = 'Escribe al menos 2 caracteres para buscar.'; query.focus(); return; }
      const run = ++sequence;
      confirm.hidden = true; showError(''); results.replaceChildren();
      status.textContent = 'Buscando…';
      try {
        const response = await api('scm_panel_case_link_search', {query: value, by: mode === 'inmueble' ? 'inmueble_registrado' : by.value});
        if (!current.isConnected || run !== sequence) return;
        if (mode === 'inmueble') {
          const properties = Array.isArray(response.properties) ? response.properties : [];
          status.textContent = properties.length ? `${properties.length} inmueble(s). Selecciona el del caso.` : 'No se encontraron inmuebles registrados con ese dato.';
          properties.forEach(item => {
            const contracts = Array.isArray(item.contracts) ? item.contracts : [];
            const button = document.createElement('button');
            button.type = 'button'; button.className = 'scm-new-case-result';
            button.innerHTML = `<strong>Código web ${escape(item.codigo)}${item.estado ? ` · ${escape(item.estado)}` : ''}</strong><span>${escape([item.direccion, item.barrio].filter(Boolean).join(' · ') || 'Sin dirección registrada')}</span><span>${item.owner ? `Propietario: ${escape(item.owner.nombre)}` : 'Sin propietario en la ficha'} · ${contracts.length ? `Contrato ${contracts.map(contract => escape(contract.contrato)).join(', ')}` : 'Sin contrato'}</span>`;
            button.onclick = () => ask('inmueble', item._ID, `el inmueble código web ${item.codigo} (${item.direccion || 'sin dirección'})`,
              (item.owner ? `El caso tomará la dirección del inmueble y el propietario de su ficha (${item.owner.nombre}).` : 'El caso tomará la dirección del inmueble y conservará el propietario que tiene, porque el inmueble no tiene propietario en su ficha.')
              + (contracts.length ? ' Este inmueble ya tiene contrato: si el caso es de ese contrato, vincula mejor el contrato.' : ''));
            results.append(button);
          });
          return;
        }
        const contracts = Array.isArray(response.contracts) ? response.contracts : [];
        status.textContent = contracts.length ? `${contracts.length} contrato(s). Selecciona el del caso.` : 'No se encontraron contratos. Revisa el dato o cambia el tipo de búsqueda.';
        contracts.forEach(contract => results.append(contractButton(contract)));
      } catch (e) { if (run === sequence && current.isConnected) status.textContent = e.message; }
    };
    content.querySelector('[data-search]').onclick = search;
    query.onkeydown = event => { if (event.key === 'Enter') { event.preventDefault(); search(); } };
    by.onchange = () => { sequence++; results.replaceChildren(); confirm.hidden = true; };

    function ask(linkMode, targetId, label, effect) {
      showError('');
      confirm.innerHTML = `<h3 class="text-sm font-semibold text-slate-900">¿Vincular ${escape(label)} al caso #${escape(ticketPk)}?</h3>
        <p class="mt-2">${escape(effect)}</p>
        <p class="mt-2">Las revisiones, cotizaciones, órdenes y actas del caso se completan solo en los datos que tengan vacíos. Queda registro en el historial del caso y del inmueble. Esta acción no se puede deshacer desde el panel.</p>
        <div class="mt-4 flex flex-wrap gap-2"><button type="button" data-confirm-link class="scm-new-case-primary">Sí, vincular</button><button type="button" data-cancel-link class="scm-new-case-button">No, elegir otro</button></div>`;
      confirm.hidden = false;
      confirm.scrollIntoView({block: 'nearest'});
      confirm.querySelector('[data-cancel-link]').onclick = () => { confirm.hidden = true; };
      const button = confirm.querySelector('[data-confirm-link]');
      button.focus();
      button.onclick = async () => {
        if (busy) return;
        busy = true; button.disabled = true; button.textContent = 'Vinculando…';
        try {
          const response = await api('scm_panel_case_link', {ticket_pk: ticketPk, mode: linkMode, target_id: targetId});
          if (!current.isConnected) return;
          saved = true; busy = false;
          content.innerHTML = `<div class="p-2 text-center flex flex-col items-center gap-4"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true" class="text-emerald-700"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg><p role="status" class="text-sm text-slate-700">${escape(response.message)}</p><button type="button" data-done class="scm-new-case-primary">Aceptar</button></div>`;
          content.querySelector('[data-done]').onclick = close;
          content.querySelector('[data-done]').focus();
        } catch (e) {
          busy = false;
          showError(e.message);
          button.disabled = false; button.textContent = 'Sí, vincular';
        }
      };
    }
  }
})();
