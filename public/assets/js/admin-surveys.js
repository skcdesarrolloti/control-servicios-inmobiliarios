(function () {
  "use strict";

  // Métricas › Encuestas de atención y Configuración › Encuestas de atención (src/Modules/CaseSurveys). El motor es el mismo
  // del panel comercial (src/Surveys, igual en los dos repositorios).

  function post(runtime, action, data) {
    var body = new FormData();
    Object.keys(data).forEach(function (key) { body.append(key, data[key]); });
    body.set("action", action);
    body.set("nonce", runtime.nonce || "");
    return fetch(runtime.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
      return response.json().catch(function () { throw new Error("El servidor devolvió una respuesta no válida."); });
    }).then(function (json) {
      if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la acción.");
      return json.data || {};
    });
  }

  function initPanel(module, runtime) {
    var content = module.querySelector("[data-scm-surveys-content]");
    var state = {};
    var loaded = false;

    function load(extra) {
      module.setAttribute("aria-busy", "true");
      return post(runtime, "scm_encuestas_atencion", Object.assign({}, state, extra || {})).then(function (data) {
        loaded = true;
        content.innerHTML = data.html || "";
      }).catch(function (error) {
        // Un error al revisar se muestra en su ventana; al cargar, en el panel.
        if (extra) throw error;
        content.innerHTML = '<p class="!sp-m-0 !sp-p-8 !sp-text-center !sp-text-xs !sp-text-red-700"></p>';
        content.firstChild.textContent = error.message;
      }).finally(function () { module.removeAttribute("aria-busy"); });
    }

    function review(button) {
      if (!window.Swal) return;
      var option = function (value, title, help, checked) {
        return '<label style="display:flex;gap:8px;align-items:flex-start;text-align:left;margin:0 0 8px;padding:10px 12px;border:1px solid #dbe1ea;border-radius:10px;cursor:pointer"><input type="radio" name="survey-finding" value="' + value + '"' + (checked ? " checked" : "") + '><span style="font-size:13px"><strong style="display:block">' + title + "</strong>" + help + "</span></label>";
      };
      window.Swal.fire({
        title: "Encuesta del caso #" + button.getAttribute("data-survey-number"),
        html: option("corroborada", "Sí hubo una falla nuestra", "Lo que dice la persona se confirma con el caso.", false) + option("descartada", "No hubo falla", "El caso muestra que sí se atendió bien.", false) +
          option("inconclusa", "No se puede saber", "No hay cómo confirmarlo.", true) +
          '<label style="display:block;text-align:left;font-size:12px;font-weight:600">Qué encontraste y qué se va a hacer *<textarea id="survey-note" rows="3" maxlength="600" style="display:block;box-sizing:border-box;width:100%;margin-top:4px;padding:8px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;font-weight:400"></textarea></label>' +
          '<p style="text-align:left;font-size:12px;color:#5a6a85;margin:8px 0 0">Solo la ve quien revisa encuestas. No queda en el caso.</p>',
        showCancelButton: true, confirmButtonText: "Guardar", cancelButtonText: "Cancelar", confirmButtonColor: "#061D49", showLoaderOnConfirm: true, focusConfirm: false,
        preConfirm: function () {
          var note = document.getElementById("survey-note").value.trim();
          if (note.length < 5) { window.Swal.showValidationMessage("Escribe qué encontraste y qué se va a hacer."); return false; }
          return load({ mode: "review", id: button.getAttribute("data-survey-review"), decision: document.querySelector('[name="survey-finding"]:checked').value, nota: note })
            .then(function () { return true; }).catch(function (error) { window.Swal.showValidationMessage(error.message); return false; });
        },
      });
    }

    module.addEventListener("click", function (event) {
      var pill = event.target.closest("[data-survey-state]");
      if (pill) { state = { ca_estado: pill.getAttribute("data-survey-state"), ca_empleado: state.ca_empleado || "" }; load(); return; }
      if (event.target.closest("[data-survey-scores]")) { state = { ca_vista: "calificacion" }; load(); return; }
      var button = event.target.closest("[data-survey-review]");
      if (button) review(button);
    });
    module.addEventListener("change", function (event) {
      if (!event.target.matches("[data-survey-filter]")) return;
      state[event.target.name] = event.target.value;
      load();
    });
    // El runtime avisa cada vez que se abre la pestaña.
    module.addEventListener("scm:load-metrics", function () { if (!loaded) load(); });
    var panel = module.closest(".scm-tab-panel");
    if (panel && panel.classList.contains("active")) load();
  }

  // Mi calificación (menú del usuario, includes/footer.php): el promedio propio, nunca quién respondió qué.
  function openMine(runtime) {
    if (!window.Swal) return;
    window.Swal.fire({ title: "Mi calificación", html: '<p style="font-size:13px">Cargando…</p>', confirmButtonText: "Cerrar", confirmButtonColor: "#061D49", width: 680, didOpen: function () {
      var box = window.Swal.getHtmlContainer();
      post(runtime, "scm_mi_calificacion", {}).then(function (data) {
        if (!data.activa) { box.innerHTML = '<p style="font-size:13px">Todavía no se están haciendo encuestas de lo que atiendes.</p>'; return; }
        var percent = function (value) { return value === null ? "—" : Number(value) + " %"; };
        box.innerHTML = '<p style="font-size:13px;text-align:left;color:#5a6a85;margin:0 0 12px">Lo que opinan de tu atención, sumando los dos paneles. Tu nota sale con ' + Number(data.minimo) + (Number(data.minimo) === 1 ? " respuesta." : " respuestas o más.") + '</p><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;text-align:left">' + data.periodos.map(function (period) {
          return '<section data-my-score style="padding:14px;border:1px solid #dbe1ea;border-radius:12px;font-size:12px;color:#061D49"><strong style="color:#5a6a85"></strong><div style="font-size:' + (period.nota === null ? "15px" : "26px") + ';font-weight:700;margin:4px 0 8px">' + (period.nota === null ? "Aún sin nota" : Number(period.nota).toLocaleString("es-CO", { minimumFractionDigits: 1 }) + ' <small style="font-size:12px;font-weight:500">de 5</small>') + "</div>Respondieron: " + Number(period.respondidas) + " de " + Number(period.enviadas) + "<br>A tiempo: " + percent(period.a_tiempo) + "<br>Se resolvió: " + percent(period.resuelto) + "</section>";
        }).join("") + "</div>";
        box.querySelectorAll("[data-my-score] strong").forEach(function (node, index) { node.textContent = data.periodos[index].nombre; });
      }).catch(function (error) { box.textContent = error.message; });
    } });
  }

  function initSettings(root, runtime) {
    var modal = null;

    function close() {
      if (!modal) return;
      modal.hidden = true;
      document.body.classList.remove("scm-cia-modal-open");
    }
    function sync() {
      var mode = modal.querySelector('[name="modo"]:checked');
      var trial = modal.querySelector("[data-survey-trial]");
      // Las clases del panel llevan !important: sin él no se ocultaría.
      if (trial) trial.style.setProperty("display", mode && mode.value === "prueba" ? "block" : "none", "important");
    }
    function show(html, message) {
      if (!modal) {
        modal = document.createElement("div");
        modal.className = "scm-cia-modal";
        modal.innerHTML = '<div class="scm-cia-modal-backdrop" data-survey-settings-close></div>' +
          '<section tabindex="-1" class="!sp-relative !sp-outline-none !sp-flex !sp-flex-col !sp-w-[min(820px,calc(100vw-24px))] !sp-max-h-[92vh] !sp-overflow-hidden !sp-rounded-2xl !sp-bg-service-background !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-2xl !sp-font-sans" role="dialog" aria-modal="true" aria-labelledby="scm-survey-settings-title">' +
          '<header class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-4 !sp-px-4 sm:!sp-px-6 !sp-py-4 !sp-bg-white !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200">' +
          '<div><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">Configuración</p><h3 id="scm-survey-settings-title" class="!sp-m-0 !sp-text-lg !sp-font-bold !sp-text-service-navy">Encuestas de atención</h3></div>' +
          '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-9 !sp-h-9 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-survey-settings-close aria-label="Cerrar">&times;</button></header>' +
          '<div class="!sp-flex !sp-flex-col !sp-flex-1 !sp-min-h-0" data-survey-settings-body></div></section>';
        root.appendChild(modal);
        modal.addEventListener("keydown", function (event) { if (event.key === "Escape") close(); });
        modal.addEventListener("click", function (event) { if (event.target.closest("[data-survey-settings-close]")) close(); });
        modal.addEventListener("change", sync);
        modal.addEventListener("submit", save);
      }
      modal.querySelector("[data-survey-settings-body]").innerHTML = html;
      modal.hidden = false;
      document.body.classList.add("scm-cia-modal-open");
      sync();
      if (message) {
        var status = modal.querySelector("[data-survey-settings-status]");
        status.textContent = message;
        status.classList.add("!sp-text-emerald-700", "!sp-font-semibold");
      }
      modal.querySelector("section").focus();
    }
    function save(event) {
      var form = event.target.closest("[data-survey-settings-form]");
      if (!form) return;
      event.preventDefault();
      var status = form.querySelector("[data-survey-settings-status]");
      var mode = form.querySelector('[name="modo"]:checked');
      var moments = {};
      form.querySelectorAll("[data-survey-moment]").forEach(function (section) {
        moments[section.getAttribute("data-survey-moment")] = {
          activo: section.querySelector("[data-survey-active]").checked,
          preguntas: Array.prototype.map.call(section.querySelectorAll("[data-survey-question]"), function (input) { return input.value.trim(); }).filter(Boolean),
        };
      });
      status.textContent = "Guardando…";
      post(runtime, "scm_encuestas_atencion_config", { mode: "save", settings: JSON.stringify({ modo: mode ? mode.value : "", prueba: form.elements.prueba.value, minimo: form.elements.minimo.value, momentos: moments }) })
        .then(function (data) { show(data.html || "", data.message || "Guardado."); })
        .catch(function (error) {
          status.textContent = error.message;
          status.classList.add("!sp-text-red-700", "!sp-font-semibold");
        });
    }

    document.addEventListener("click", function (event) {
      if (!event.target.closest || !event.target.closest("[data-survey-settings]")) return;
      event.preventDefault();
      post(runtime, "scm_encuestas_atencion_config", {}).then(function (data) { show(data.html || ""); }).catch(function (error) { window.alert(error.message); });
    });
  }

  function init(root) {
    var core = window.SCMAdminCore;
    if (!core || root.dataset.surveysInit === "1") return;
    var runtime = core.parseRuntime(root);
    if (!runtime) return;
    root.dataset.surveysInit = "1";
    root.querySelectorAll("[data-scm-surveys]").forEach(function (module) { initPanel(module, runtime); });
    initSettings(root, runtime);
    window.scmMyViews = window.scmMyViews || {};
    window.scmMyViews.calificacion = function () { openMine(runtime); };
    if (new URLSearchParams(window.location.search).get("mi_vista") === "calificacion") openMine(runtime);
  }

  function boot() { document.querySelectorAll("#scm-app").forEach(init); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})();
