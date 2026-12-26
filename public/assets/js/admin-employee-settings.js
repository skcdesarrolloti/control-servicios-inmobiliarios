(function () {
  "use strict";

  // Configuración › Avisos y responsables › Copiar ajustes (src/Support/EmployeeSettingsTransfer.php): copia a un
  // funcionario los avisos y responsabilidades de otro, o lo pone en su lugar. Siempre muestra la lista antes de guardar.

  var INPUT = "!sp-block !sp-box-border !sp-w-full !sp-h-10 !sp-px-3 !sp-border !sp-border-solid !sp-border-slate-300 !sp-rounded-lg !sp-bg-white !sp-text-service-navy !sp-text-xs !sp-font-sans";
  var LABEL = "!sp-block !sp-text-[11px] !sp-font-semibold !sp-text-service-navy !sp-mb-1";
  var PRIMARY = "!sp-inline-flex !sp-items-center !sp-justify-center !sp-px-4 !sp-py-2.5 !sp-rounded-lg !sp-bg-service-yellow !sp-text-service-navy !sp-border !sp-border-solid !sp-border-service-yellow !sp-text-xs !sp-font-semibold !sp-font-sans !sp-cursor-pointer hover:!sp-bg-amber-300 disabled:!sp-opacity-50";
  var SECONDARY = "!sp-inline-flex !sp-items-center !sp-justify-center !sp-px-3 !sp-py-2.5 !sp-rounded-lg !sp-bg-white !sp-text-service-navy !sp-border !sp-border-solid !sp-border-slate-300 !sp-text-xs !sp-font-medium !sp-font-sans !sp-cursor-pointer hover:!sp-bg-slate-50";
  var MUTED = "!sp-m-0 !sp-text-xs !sp-text-service-muted";

  function esc(value) {
    return String(value == null ? "" : value).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }

  function init(root) {
    var core = window.SCMAdminCore;
    if (!core || root.dataset.employeeSettingsInit === "1") return;
    var runtime = core.parseRuntime(root);
    if (!runtime) return;
    root.dataset.employeeSettingsInit = "1";

    // Mismo permiso de Notificaciones internas: sin él, su modal no está en la página y la sección no sale.
    if (!root.querySelector("#scm-internal-notifications-modal")) {
      document.querySelectorAll("[data-employee-settings-transfer]").forEach(function (button) { button.hidden = true; });
      return;
    }

    var modal = null;
    var people = [];
    var plan = null;
    var confirming = false;
    var saving = false;
    var request = 0;

    function post(data) {
      var body = new FormData();
      Object.keys(data).forEach(function (key) { body.append(key, data[key]); });
      body.set("action", "scm_employee_settings_transfer");
      body.set("nonce", runtime.nonce || "");
      return fetch(runtime.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
        return response.json().catch(function () { throw new Error("El servidor devolvió una respuesta no válida."); });
      }).then(function (json) {
        if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la acción.");
        return json.data || {};
      });
    }
    function find(selector) { return modal.querySelector(selector); }
    function values() {
      return { origen: find('[name="origen"]').value, destino: find('[name="destino"]').value, modo: find('[name="modo"]:checked').value };
    }
    function chosen() {
      return Array.prototype.map.call(modal.querySelectorAll("[data-est-item]:checked"), function (input) { return input.value; });
    }
    function status(text, tone) {
      var box = find("[data-est-status]");
      box.textContent = text || "";
      box.className = "!sp-text-xs !sp-font-semibold " + (tone === "error" ? "!sp-text-red-700" : tone === "ok" ? "!sp-text-emerald-700" : "!sp-text-service-navy");
    }
    function close() {
      if (!modal || saving) return;
      modal.hidden = true;
      document.body.classList.remove("scm-cia-modal-open");
    }

    function options(select, list, placeholder) {
      var current = select.value;
      select.innerHTML = '<option value="">' + placeholder + "</option>" + list.map(function (person) {
        return '<option value="' + esc(person.id) + '">' + esc(person.nombre + (person.cargo ? " · " + person.cargo : "") + (person.activo ? "" : " (inactivo)") + (select.name === "origen" ? " · " + person.ajustes + (person.ajustes === 1 ? " ajuste" : " ajustes") : "")) + "</option>";
      }).join("");
      select.value = current;
      if (select.selectedIndex < 0) select.value = "";
    }
    function fill(data) {
      people = data.people || [];
      options(find('[name="origen"]'), people.filter(function (person) { return person.ajustes > 0; }), "Selecciona");
      options(find('[name="destino"]'), people.filter(function (person) { return person.activo; }), "Selecciona");
      var history = data.history || [];
      find("[data-est-history]").innerHTML = history.length ? '<details class="!sp-text-xs"><summary class="!sp-cursor-pointer !sp-font-semibold">Últimos movimientos</summary><ul class="!sp-m-0 !sp-mt-2 !sp-p-0 !sp-list-none !sp-space-y-2">' + history.map(function (row) {
        var date = new Date(Number(row.fecha) * 1000).toLocaleString("es-CO", { dateStyle: "medium", timeStyle: "short", timeZone: "America/Bogota" });
        return '<li class="!sp-p-3 !sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200"><strong>' + (row.modo === "reemplazar" ? esc(row.destino) + " reemplazó a " + esc(row.origen) : "Copia de " + esc(row.origen) + " a " + esc(row.destino)) + '</strong><span class="!sp-block !sp-text-service-muted">' + esc(date) + " · " + esc(row.por) + '</span><span class="!sp-block !sp-mt-1">' + (row.ajustes || []).map(esc).join("<br>") + "</span></li>";
      }).join("") + "</ul></details>" : "";
    }

    function refreshActions() {
      var total = plan ? chosen().length : 0;
      var replace = plan && plan.modo === "reemplazar";
      var apply = find("[data-est-apply]");
      var cancel = find("[data-est-back]");
      apply.disabled = saving || total === 0;
      cancel.style.setProperty("display", confirming ? "inline-flex" : "none", "important");
      if (confirming) {
        apply.textContent = replace ? "Sí, reemplazar" : "Sí, copiar";
        status(replace
          ? plan.origen + " dejará de tener " + (total === 1 ? "este ajuste" : "estos " + total + " ajustes") + " y " + plan.destino + " quedará en su lugar. ¿Continuar?"
          : plan.destino + " tendrá " + (total === 1 ? "este ajuste" : "estos " + total + " ajustes") + " y " + plan.origen + " los conserva. ¿Continuar?");
      } else {
        apply.textContent = (replace ? "Reemplazar" : "Copiar") + (total ? " (" + total + ")" : "");
      }
    }

    function renderPlan() {
      var box = find("[data-est-plan]");
      var sections = [];
      plan.items.forEach(function (item) {
        var section = sections.filter(function (entry) { return entry.name === item.seccion; })[0];
        if (!section) sections.push(section = { name: item.seccion, items: [] });
        section.items.push(item);
      });
      var available = plan.items.filter(function (item) { return item.estado === "disponible"; }).length;
      box.innerHTML = (plan.advertencias || []).map(function (text) {
        return '<p class="!sp-m-0 !sp-p-3 !sp-rounded-lg !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-xs">' + esc(text) + "</p>";
      }).join("") +
        (available > 1 ? '<label class="!sp-flex !sp-items-center !sp-gap-2 !sp-text-xs !sp-font-semibold !sp-cursor-pointer"><input type="checkbox" data-est-all checked> Marcar todos</label>' : "") +
        (available === 0 ? '<p class="' + MUTED + '">' + (plan.items.length ? "No hay nada por pasar con esta selección." : esc(plan.origen) + " no tiene ajustes por persona.") + "</p>" : "") +
        sections.map(function (section) {
          return '<fieldset class="!sp-m-0 !sp-p-0 !sp-border-0"><legend class="!sp-p-0 !sp-mb-2 !sp-text-xs !sp-font-bold">' + esc(section.name) + '</legend><div class="!sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200">' + section.items.map(function (item) {
            var off = item.estado !== "disponible";
            return '<label class="!sp-flex !sp-items-start !sp-gap-2 !sp-px-3 !sp-py-2 !sp-text-xs ' + (off ? "!sp-text-service-muted" : "!sp-cursor-pointer") + '"><input type="checkbox" data-est-item value="' + esc(item.clave) + '"' + (off ? " disabled" : " checked") + "><span>" + esc(item.nombre) + (item.nota ? '<small class="!sp-block !sp-text-[11px] !sp-text-service-muted">' + esc(item.nota) + "</small>" : "") + "</span></label>";
          }).join("") + "</div></fieldset>";
        }).join("");
    }

    function preview(keepStatus) {
      var data = values();
      var ticket = ++request;
      plan = null;
      confirming = false;
      if (!keepStatus) status("");
      refreshActions();
      var box = find("[data-est-plan]");
      if (!data.origen || !data.destino) {
        box.innerHTML = '<p class="' + MUTED + '">Elige los dos funcionarios para ver qué se va a pasar.</p>';
        return Promise.resolve();
      }
      box.innerHTML = '<p class="' + MUTED + '">Buscando ajustes…</p>';
      return post(Object.assign({ mode: "preview" }, data)).then(function (result) {
        if (ticket !== request) return;
        plan = Object.assign({ modo: data.modo }, result);
        renderPlan();
        refreshActions();
      }).catch(function (error) {
        if (ticket !== request) return;
        box.innerHTML = "";
        status(error.message, "error");
      });
    }

    function apply() {
      if (!plan || saving) return;
      var keys = chosen();
      if (!keys.length) return;
      if (!confirming) {
        confirming = true;
        refreshActions();
        return;
      }
      saving = true;
      refreshActions();
      status("Guardando…");
      find("[data-est-form]").inert = true;
      post(Object.assign({ mode: "apply", ajustes: JSON.stringify(keys) }, values())).then(function (data) {
        document.dispatchEvent(new CustomEvent("scm:employee-settings-changed"));
        fill(data);
        status(data.message, "ok");
        return true;
      }).catch(function (error) {
        status(error.message, "error");
      }).then(function () {
        saving = false;
        find("[data-est-form]").inert = false;
        return preview(true);
      });
    }

    function build() {
      var radio = function (value, title, help, checked) {
        return '<label class="!sp-flex !sp-items-start !sp-gap-2 !sp-p-3 !sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-cursor-pointer"><input type="radio" name="modo" value="' + value + '"' + (checked ? " checked" : "") + '><span><strong class="!sp-block !sp-text-xs">' + title + '</strong><span class="!sp-text-[11px] !sp-text-service-muted">' + help + "</span></span></label>";
      };
      modal = document.createElement("div");
      modal.className = "scm-cia-modal";
      modal.hidden = true;
      modal.innerHTML = '<div class="scm-cia-modal-backdrop" data-employee-settings-close></div>' +
        '<section tabindex="-1" class="!sp-relative !sp-outline-none !sp-flex !sp-flex-col !sp-w-[min(820px,calc(100vw-24px))] !sp-max-h-[92vh] !sp-overflow-hidden !sp-rounded-2xl !sp-bg-service-background !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-2xl !sp-font-sans !sp-text-service-navy" role="dialog" aria-modal="true" aria-labelledby="scm-est-title">' +
        '<header class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-4 !sp-px-4 sm:!sp-px-6 !sp-py-4 !sp-bg-white !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200"><div><h3 id="scm-est-title" class="!sp-m-0 !sp-text-lg !sp-font-bold !sp-text-service-navy">Copiar ajustes entre funcionarios</h3>' +
        '<p class="' + MUTED + '">Avisos y responsabilidades asignados por persona. No cambia el cargo ni traslada casos.</p></div>' +
        '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-9 !sp-h-9 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-employee-settings-close aria-label="Cerrar">&times;</button></header>' +
        '<form class="!sp-flex-1 !sp-min-h-0 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6 !sp-space-y-4" data-est-form autocomplete="off">' +
        '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-3">' + radio("copiar", "Copiar", "Los dos quedan con los ajustes.", true) + radio("reemplazar", "Reemplazar", "El nuevo queda en el lugar del anterior, que deja de tenerlos.", false) + "</div>" +
        '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-3"><label class="!sp-block"><span class="' + LABEL + '">Funcionario que ya los tiene</span><select name="origen" class="' + INPUT + '"></select></label>' +
        '<label class="!sp-block"><span class="' + LABEL + '">Funcionario que los recibe</span><select name="destino" class="' + INPUT + '"></select></label></div>' +
        '<div class="!sp-space-y-4" data-est-plan aria-live="polite"></div><div data-est-history></div></form>' +
        '<footer class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-px-4 sm:!sp-px-6 !sp-py-3 !sp-bg-white !sp-border-0 !sp-border-t !sp-border-solid !sp-border-slate-200"><span class="!sp-text-xs" role="status" data-est-status></span>' +
        '<span class="!sp-flex !sp-gap-2 !sp-ml-auto"><button type="button" class="' + SECONDARY + '" data-est-back>Volver</button><button type="button" class="' + PRIMARY + '" data-est-apply>Copiar</button></span></footer></section>';
      root.appendChild(modal);
      modal.addEventListener("keydown", function (event) { if (event.key === "Escape") close(); });
      modal.addEventListener("submit", function (event) { event.preventDefault(); });
      modal.addEventListener("click", function (event) {
        if (event.target.closest("[data-employee-settings-close]")) close();
        else if (event.target.closest("[data-est-apply]")) apply();
        else if (event.target.closest("[data-est-back]")) { confirming = false; status(""); refreshActions(); }
      });
      modal.addEventListener("change", function (event) {
        if (event.target.matches('[name="modo"], [name="origen"], [name="destino"]')) { preview(); return; }
        if (event.target.matches("[data-est-all]")) {
          modal.querySelectorAll("[data-est-item]:not(:disabled)").forEach(function (input) { input.checked = event.target.checked; });
        } else {
          var all = find("[data-est-all]");
          if (all) all.checked = !modal.querySelector("[data-est-item]:not(:disabled):not(:checked)");
        }
        confirming = false;
        status("");
        refreshActions();
      });
    }

    document.addEventListener("click", function (event) {
      if (!event.target.closest || !event.target.closest("[data-employee-settings-transfer]")) return;
      event.preventDefault();
      post({}).then(function (data) {
        if (!modal) build();
        fill(data);
        modal.hidden = false;
        document.body.classList.add("scm-cia-modal-open");
        find("section").focus();
        return preview();
      }).catch(function (error) { window.alert(error.message); });
    });
  }

  function boot() { document.querySelectorAll("#scm-app").forEach(init); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})();
