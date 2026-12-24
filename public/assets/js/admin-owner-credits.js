(function () {
  "use strict";

  // Créditos a propietarios: liquidador (popup sobre la cotización o desde Métricas › Créditos),
  // listado con totales, nuevo crédito manual y configuración. Todos los cálculos se hacen en el
  // servidor (scm_owner_credit_simulate); aquí solo se envía el formulario y se pinta el HTML.
  var moneyFormat = new Intl.NumberFormat("es-CO", { maximumFractionDigits: 0 });
  // Mismas primitivas Tailwind del panel (PublicServicesUi); este archivo está en tailwind.services.config.js.
  var UI = {
    primary: "!sp-inline-flex !sp-items-center !sp-justify-center !sp-gap-2 !sp-px-4 !sp-py-2.5 !sp-rounded-lg !sp-bg-service-yellow !sp-text-service-navy !sp-border !sp-border-solid !sp-border-service-yellow !sp-text-xs !sp-font-semibold !sp-font-sans !sp-cursor-pointer hover:!sp-bg-amber-300",
    secondary: "!sp-inline-flex !sp-items-center !sp-justify-center !sp-gap-2 !sp-px-3 !sp-py-2 !sp-rounded-lg !sp-bg-white !sp-text-service-navy !sp-border !sp-border-solid !sp-border-slate-300 !sp-text-xs !sp-font-medium !sp-font-sans !sp-cursor-pointer hover:!sp-bg-slate-50",
    note: "!sp-m-0 !sp-text-[11px] !sp-text-service-muted",
    tones: { error: " !sp-text-red-700 !sp-font-semibold", success: " !sp-text-emerald-700 !sp-font-semibold", "": "" },
  };

  function init(root) {
    var core = window.SCMAdminCore;
    if (!core || root.dataset.ownerCreditsInit === "1") return;
    var runtime = core.parseRuntime(root);
    if (!runtime) return;
    root.dataset.ownerCreditsInit = "1";

    var modal = null;
    var simulateTimer = 0;
    var simulateSeq = 0;
    var reportModule = root.querySelector("[data-scm-owner-credits]");

    function post(action, data) {
      var body = data instanceof FormData ? data : new FormData();
      if (!(data instanceof FormData)) {
        Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
      }
      body.set("action", action);
      body.set("nonce", runtime.nonce || "");
      return fetch(runtime.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" })
        .then(function (response) {
          return response.json().catch(function () { throw new Error("El servidor devolvió una respuesta no válida."); });
        })
        .then(function (json) {
          if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la acción.");
          return json.data || {};
        });
    }

    function ensureModal() {
      if (modal) return modal;
      modal = document.createElement("div");
      modal.className = "scm-cia-modal";
      modal.hidden = true;
      modal.setAttribute("data-owner-credit-modal", "");
      modal.innerHTML =
        '<div class="scm-cia-modal-backdrop" data-owner-credit-dismiss></div>' +
        '<section tabindex="-1" class="!sp-relative !sp-outline-none !sp-flex !sp-flex-col !sp-w-[min(1240px,calc(100vw-24px))] !sp-max-h-[94vh] !sp-overflow-hidden !sp-rounded-2xl !sp-bg-service-background !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-2xl !sp-font-sans" role="dialog" aria-modal="true" aria-labelledby="scm-owner-credit-title">' +
        '<header class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-4 !sp-px-4 sm:!sp-px-6 !sp-py-4 !sp-bg-white !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200">' +
        '<div class="!sp-flex !sp-items-center !sp-gap-3 !sp-min-w-0"><span class="!sp-p-2.5 !sp-bg-amber-50 !sp-rounded-xl !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-service-navy">' +
        '<svg class="!sp-w-5 !sp-h-5" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7h18v10H3V7zm9 2.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 1 0 0-5zM6 10v4m12-4v4"></path></svg></span>' +
        '<div class="!sp-min-w-0"><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">Liquidador de créditos</p>' +
        '<h3 id="scm-owner-credit-title" class="!sp-m-0 !sp-text-lg !sp-font-bold !sp-text-service-navy" data-owner-credit-title>Crédito</h3>' +
        '<p class="!sp-m-0 !sp-text-[11px] !sp-text-service-muted" data-owner-credit-subtitle>Simulador de créditos a propietarios.</p></div></div>' +
        '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-9 !sp-h-9 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-owner-credit-dismiss aria-label="Cerrar">&times;</button></header>' +
        '<div class="!sp-flex !sp-flex-col !sp-flex-1 !sp-min-h-0" data-owner-credit-body></div></section>';
      root.appendChild(modal);
      // Si el popup de cotizaciones del caso (SweetAlert) sigue abierto detrás, sus atajos de teclado
      // (Tab, Escape) no deben recibir lo que se escribe aquí: Escape cierra solo el liquidador.
      modal.addEventListener("keydown", function (event) {
        event.stopPropagation();
        if (event.key === "Escape" && !closeDialog()) closeModal();
        if (event.key === "Enter" && event.target.matches && event.target.matches("[data-owner-credit-reference-rate]")) {
          event.preventDefault();
          event.target.blur();
        }
        if (event.key === "Enter" && event.target.matches && event.target.matches("[data-owner-credit-search-query]")) {
          event.preventDefault();
          searchContracts(event.target.closest("[data-owner-credit-new-form]"));
        }
      });
      return modal;
    }

    function showModal(title, subtitle, html) {
      var box = ensureModal();
      box.querySelector("[data-owner-credit-title]").textContent = title;
      box.querySelector("[data-owner-credit-subtitle]").textContent = subtitle;
      box.querySelector("[data-owner-credit-body]").innerHTML = html;
      // Un visor de PDF que quedó abierto al cerrar el popup no debe tapar el contenido nuevo.
      box.querySelectorAll("[data-owner-credit-pdf-viewer]").forEach(function (viewer) { viewer.remove(); });
      box.querySelector("[role=dialog]").style.height = "";
      box.hidden = false;
      document.body.classList.add("scm-cia-modal-open");
      // El foco va al diálogo (no al botón cerrar): Tab recorre el formulario desde el inicio.
      box.querySelector("[role=dialog]").focus();
    }

    function closeModal() {
      if (!modal) return;
      modal.hidden = true;
      document.body.classList.remove("scm-cia-modal-open");
    }

    function setStatus(form, message, tone) {
      // Sin botones de gestión (decidido y sin permiso), el resultado se muestra en la sección de la respuesta.
      var status = form && (form.querySelector("[data-owner-credit-status]") || form.querySelector("[data-owner-credit-response-status]"));
      if (!status) return;
      if (!status.hasAttribute("data-base-class")) status.setAttribute("data-base-class", status.className);
      status.textContent = message || "";
      status.className = status.getAttribute("data-base-class") + (UI.tones[tone || ""] || "");
    }

    function message(text, tone) {
      return '<p class="!sp-m-0 !sp-p-8 !sp-text-center !sp-text-xs ' + (tone === "error" ? "!sp-text-red-700 !sp-font-semibold" : "!sp-text-service-muted") + '">' + escapeHtml(text) + "</p>";
    }

    function setLoading(element, loading) {
      if (element) element.style.opacity = loading ? "0.55" : "";
    }

    // Desde las alertas y el calendario el crédito se abre en su pestaña, para seguir trabajando allí al cerrarlo.
    function goToCreditsTab(button) {
      if (!button.hasAttribute("data-owner-credit-go-tab")) return;
      var nativeTab = root.querySelector('.scm-main-tabs .scm-tab[data-tab="scm-panel-credito-propietario"]');
      var link = document.querySelector('.nav-tab-pill[data-tab-key="credito_propietario"]');
      // Sin la pestaña en esta página el enlace recargaría y se perdería el crédito: se abre aquí mismo.
      if (nativeTab && link) link.click();
    }

    // Crédito aprobado: condiciones, documentos y contabilidad, sin el liquidador.
    function openDetail(creditId, focus) {
      showModal("Cargando…", "Condiciones del crédito.", message("Cargando crédito…"));
      return post("scm_owner_credit_detail", { credit_id: creditId })
        .then(function (data) {
          showModal(data.title || "Crédito", "Condiciones aprobadas, documentos enviados y contabilidad.", data.html || "");
          var section = focus === "documentos" && modal.querySelector("[data-owner-credit-detail-documents]");
          if (section) section.scrollIntoView({ block: "start" });
        })
        .catch(function (error) { showModal("No se pudo abrir", "", message(error.message, "error")); });
    }

    function openCredit(params) {
      showModal("Cargando…", "Preparando el liquidador.", message("Cargando crédito…"));
      return post("scm_owner_credit_open", params)
        .then(function (data) {
          // El servidor abre la pestaña de la etapa en curso (estudio, firma o respuesta).
          showModal(data.title || "Crédito", "Solicitud, estudio, firma de documentos y respuesta al propietario.", data.html || "");
        })
        .catch(function (error) {
          showModal("No se pudo abrir", "", message(error.message, "error"));
        });
    }

    // Quien registra ve la confirmación; la revisión y la decisión se hacen después en el liquidador.
    function showRegistered(data) {
      var id = String(data.credit_id || "");
      showModal("Solicitud registrada", "La solicitud quedó pendiente de revisión.",
        '<div class="!sp-p-6 !sp-text-center" data-owner-credit-registered>' +
          '<p class="!sp-m-0 !sp-text-base !sp-font-bold !sp-text-emerald-700">' + escapeHtml(data.message || "Solicitud registrada.") + "</p>" +
          '<p class="!sp-mt-2 !sp-mb-0 !sp-text-xs !sp-text-service-muted">Crédito #' + escapeHtml(id) + ": queda en estado pendiente hasta que el analista la revise y decida en el liquidador.</p>" +
          '<div class="!sp-flex !sp-flex-wrap !sp-justify-center !sp-gap-2 !sp-mt-5">' +
            '<button type="button" class="!sp-px-4 !sp-py-2 !sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-xs !sp-font-semibold !sp-text-service-navy !sp-cursor-pointer hover:!sp-bg-slate-50" data-owner-credit-open data-credit-id="' + escapeHtml(id) + '">Ver solicitud</button>' +
            '<button type="button" class="!sp-px-4 !sp-py-2 !sp-rounded-lg !sp-bg-service-navy !sp-border-0 !sp-text-xs !sp-font-semibold !sp-text-white !sp-cursor-pointer" data-owner-credit-dismiss>Cerrar</button>' +
          "</div></div>");
    }

    function escapeHtml(value) {
      return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
        return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
      });
    }

    function formData(form) {
      var data = new FormData(form);
      data.set("credit_id", form.getAttribute("data-credit-id") || "");
      return data;
    }

    // Pestañas de etapas: muestra solo el bloque de la etapa elegida y marca su paso en la barra.
    var TAB_SELECTED = ["!sp-ring-2", "!sp-ring-service-navy"];
    function goToStage(key) {
      var block = modal && modal.querySelector('[data-owner-credit-stage="' + key + '"]');
      if (!block) return;
      modal.querySelectorAll("[data-owner-credit-stage]").forEach(function (panel) { panel.hidden = panel !== block; });
      modal.querySelectorAll("[data-owner-credit-stage-go]").forEach(function (tab) {
        var selected = tab.getAttribute("data-owner-credit-stage-go") === key;
        tab.setAttribute("aria-selected", selected ? "true" : "false");
        TAB_SELECTED.forEach(function (name) { tab.classList.toggle(name, selected); });
      });
      var nav = modal.querySelector("[data-owner-credit-stepper]");
      if (nav && nav.scrollIntoView) nav.scrollIntoView({ behavior: "smooth", block: "nearest" });
    }

    // Popups de detalle del estudio (condición sugerida, cobertura, plan de descuento, cambios): se abren dentro del
    // liquidador y conservan lo que se está editando.
    var dialogOpener = null;
    function openDialog(form, key, opener) {
      var dialog = form.querySelector('[data-owner-credit-dialog="' + key + '"]');
      if (!dialog) return;
      dialogOpener = opener || null;
      dialog.hidden = false;
      var close = dialog.querySelector("[data-owner-credit-dialog-close]");
      if (close) close.focus();
    }
    function closeDialog() {
      var dialog = modal && modal.querySelector("[data-owner-credit-dialog]:not([hidden])");
      if (!dialog) return false;
      dialog.hidden = true;
      if (dialogOpener && dialogOpener.isConnected) dialogOpener.focus();
      dialogOpener = null;
      return true;
    }

    // Comisión y garantía se calculan sobre el canon: si el analista lo ajusta, se escalan en la misma proporción
    // desde los valores del contrato (la póliza de servicios no cambia). Después se pueden corregir a mano.
    function scaleDeductions(form) {
      var gross = form.elements.gross;
      var base = Number(gross && gross.getAttribute("data-owner-credit-base-gross")) || 0;
      if (!base) return;
      var value = Number(String(gross.value || "").replace(/\D/g, "")) || 0;
      form.querySelectorAll("[data-owner-credit-scale-base]").forEach(function (input) {
        input.value = String(Math.round((Number(input.getAttribute("data-owner-credit-scale-base")) || 0) * value / base));
        formatMoneyInput(input);
      });
    }

    // Tasa final = tasa base × (1 − descuento según política); se muestra mientras se escribe (el servidor la recalcula).
    function syncFinalRate(form) {
      var output = form.querySelector("[data-owner-credit-final-rate]");
      if (!output || !form.elements.rate) return;
      var base = parseFloat(String(form.elements.rate.value || "").replace("%", "").replace(",", ".")) || 0;
      var discount = form.elements.rate_discount ? parseFloat(form.elements.rate_discount.value) || 0 : 0;
      output.value = (base * (1 - discount / 100)).toFixed(4).replace(".", ",") + " %";
    }

    // Acciones del pagaré y de la respuesta: muestran el resultado en su sección y recargan el liquidador.
    function promissoryAction(box, action, data, creditId, statusAttr) {
      statusAttr = statusAttr || "data-owner-credit-promissory-status";
      var status = box.querySelector("[" + statusAttr + "]");
      box.querySelectorAll("button, input").forEach(function (el) { el.disabled = true; });
      if (status) { status.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px]"; status.textContent = "Guardando…"; }
      return post(action, data)
        .then(function (result) {
          loadReport(true);
          return openCredit({ credit_id: creditId }).then(function () {
            var fresh = modal && modal.querySelector("[" + statusAttr + "]");
            if (fresh) { fresh.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-font-semibold !sp-text-emerald-700"; fresh.textContent = result.message || "Listo."; }
          });
        })
        .catch(function (error) {
          box.querySelectorAll("button, input").forEach(function (el) { el.disabled = false; });
          if (status) { status.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-font-semibold !sp-text-red-700"; status.textContent = error.message; }
        });
    }

    // La observación se ve cuando se pulsó una acción que la pide (o ya tiene texto).
    function syncNote(form) {
      var box = form.querySelector("[data-owner-credit-note-box]");
      if (!box) return;
      var show = !!form._noteRequested || box.querySelector("textarea").value.trim() !== "";
      if (show) box.style.removeProperty("display"); else box.style.setProperty("display", "none", "important");
    }

    // Rechazar, pagado, anular y aprobar fuera de política piden la observación: el primer clic la abre y el siguiente confirma.
    function requireNote(form, label) {
      var note = form.elements.note;
      if (!note || note.value.trim().length >= 10) return true;
      form._noteRequested = true;
      syncNote(form);
      note.focus();
      setStatus(form, "Escribe la observación (mínimo 10 caracteres) y vuelve a pulsar " + label + ".", "error");
      return false;
    }

    function simulate(form) {
      var seq = ++simulateSeq;
      var results = form.querySelector("[data-owner-credit-results]");
      var below = form.querySelector("[data-owner-credit-results-below]");
      var schedule = form.querySelector("[data-owner-credit-schedule]");
      setLoading(results, true);
      setLoading(below, true);
      setLoading(schedule, true);
      post("scm_owner_credit_simulate", formData(form))
        .then(function (data) {
          if (seq !== simulateSeq) return;
          // Las guías abiertas siguen abiertas tras recalcular.
          var open = Array.prototype.map.call(form.querySelectorAll("[data-owner-credit-guide][open]"), function (el) { return el.getAttribute("data-owner-credit-guide"); });
          if (results) results.innerHTML = data.results_html || "";
          if (below) below.innerHTML = data.results_below_html || "";
          if (schedule) schedule.innerHTML = data.schedule_html || "";
          open.forEach(function (key) { var guide = form.querySelector('[data-owner-credit-guide="' + key + '"]'); if (guide) guide.open = true; });
          syncNote(form);
          setStatus(form, "");
        })
        .catch(function (error) { if (seq === simulateSeq) setStatus(form, error.message, "error"); })
        .then(function () {
          if (seq !== simulateSeq) return;
          setLoading(results, false);
          setLoading(below, false);
          setLoading(schedule, false);
        });
    }

    // Pesos colombianos: $1.250.000 (sin decimales). Al escribir se conserva el cursor contando dígitos.
    function formatMoneyInput(input, keepCaret) {
      var raw = String(input.value || "");
      var caret = keepCaret && typeof input.selectionStart === "number" ? input.selectionStart : raw.length;
      var digitsBefore = raw.slice(0, caret).replace(/[^\d]/g, "").length;
      var digits = raw.replace(/[^\d]/g, "").replace(/^0+(?=\d)/, "");
      var formatted = digits === "" ? "" : "$" + moneyFormat.format(Number(digits));
      if (formatted === raw) return;
      input.value = formatted;
      if (!keepCaret) return;
      var position = 0;
      for (var seen = 0; position < formatted.length && seen < digitsBefore; position++) {
        if (/\d/.test(formatted.charAt(position))) seen++;
      }
      if (digitsBefore === 0) position = formatted.charAt(0) === "$" ? 1 : 0;
      input.setSelectionRange(position, position);
    }

    function loadReport(force) {
      if (!reportModule) return;
      if (reportModule.getAttribute("data-scm-loaded") === "1" && !force) return;
      var target = reportModule.querySelector("[data-owner-credit-report]");
      var filters = reportModule.querySelector("[data-owner-credit-filters]");
      reportModule.setAttribute("data-scm-loaded", "1");
      setLoading(target, true);
      post("scm_owner_credit_report", filters ? new FormData(filters) : {})
        .then(function (data) {
          if (!target) return;
          target.innerHTML = data.html || "";
          var total = target.querySelector("[data-owner-credit-total]");
          var count = reportModule.querySelector("[data-owner-credit-count]");
          if (count && total) count.textContent = total.getAttribute("data-owner-credit-total");
        })
        .catch(function (error) {
          reportModule.setAttribute("data-scm-loaded", "0");
          if (target) target.innerHTML = message(error.message, "error");
        })
        .then(function () { setLoading(target, false); });
    }

    // Nuevo crédito sin cotización: se busca al propietario por documento y solo se muestra su cupo por verificar.
    // El contrato de vigencia más larga queda como principal; el analista revisa todo en el liquidador.
    function searchContracts(form) {
      var query = form.querySelector("[data-owner-credit-search-query]").value.trim();
      var status = form.querySelector("[data-owner-credit-search-status]");
      var results = form.querySelector("[data-owner-credit-search-results]");
      var person = form.querySelector("[data-owner-credit-person]");
      var preapproval = form.querySelector("[data-owner-credit-preapproval]");
      pickContract(form, null);
      results.innerHTML = "";
      person.hidden = true;
      preapproval.hidden = true;
      form._preapproval = null;
      form._personal = null;
      var byName = /[A-Za-zÁÉÍÓÚÑáéíóúñ]{2,}/.test(query);
      if (byName ? query.length < 3 : query.replace(/[\s.]/g, "").length < 4) { status.textContent = "Escribe la cédula, el NIT o el nombre del propietario (mínimo 4 números o 3 letras)."; return; }
      status.textContent = "Buscando…";
      post("scm_owner_credit_contracts", { document: query })
        .then(function (data) {
          // Búsqueda por nombre: se elige la persona y se busca por su documento.
          if (data.people) {
            var people = data.people;
            if (people.length === 1) { pickPerson(form, people[0].document); return; }
            status.textContent = people.length ? "Encontramos " + people.length + " propietarios con ese nombre: elige uno." : "No encontramos propietarios con ese nombre en contratos Entregado o Por entregar.";
            results.innerHTML = people.map(function (p) {
              return '<button type="button" class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-3 !sp-w-full !sp-p-3 !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200 !sp-bg-white !sp-text-left !sp-text-[11px] !sp-text-service-muted !sp-cursor-pointer hover:!sp-border-service-yellow" data-owner-credit-pick-person="' + escapeHtml(p.document) + '">' +
                '<span><strong class="!sp-block !sp-text-xs !sp-text-service-navy">' + escapeHtml(p.name) + "</strong>Documento " + escapeHtml(p.document) + "</span>" +
                "<span>" + escapeHtml(p.contracts) + (Number(p.contracts) === 1 ? " contrato" : " contratos") + "</span></button>";
            }).join("");
            return;
          }
          var contracts = data.contracts || [];
          if (!contracts.length) {
            status.textContent = "No encontramos contratos Entregado o Por entregar donde este documento sea de un propietario. Revisa el número.";
            return;
          }
          var owner = contracts[0].owner || {};
          var detail = [owner.document ? "Documento " + owner.document : "", owner.phone ? "Cel. " + owner.phone : "", owner.email || ""].filter(Boolean).join(" · ");
          person.innerHTML = '<strong class="!sp-block !sp-text-xs !sp-text-service-navy">' + escapeHtml(owner.name || "Propietario") + "</strong>" +
            '<span class="!sp-block !sp-text-[11px] !sp-text-service-muted">' + escapeHtml(detail || "Sin datos de contacto") + "</span>";
          person.hidden = false;
          form._personal = data.preapproval || null;
          form._propertyPurposes = data.property_purposes || (data.repair_purpose ? [data.repair_purpose] : []);
          form._preapproval = form._personal;
          status.textContent = "";
          // El servidor los ordena con el de vigencia más larga primero: ese es el principal.
          pickContract(form, contracts[0]);
          syncPreapproval(form);
        })
        .catch(function (error) { status.textContent = error.message; });
    }

    function pickPerson(form, documentNumber) {
      form.querySelector("[data-owner-credit-search-query]").value = documentNumber;
      searchContracts(form);
    }

    function money(value) {
      return "$" + moneyFormat.format(Math.round(Number(value) || 0));
    }

    // Servicios públicos, cuotas de administración y reparaciones: cupo del inmueble (el contrato elegido al 100 % más
    // los demás contratos); libre inversión usa el cupo personal (todos sus contratos, cada uno según su %).
    function syncPreapproval(form) {
      var purpose = form.elements.purpose ? form.elements.purpose.value : "";
      var property = purpose !== "" && (form._propertyPurposes || []).indexOf(purpose) !== -1;
      var repair = property && form._contract && form._contract.repair;
      form._preapproval = repair ? form._contract.repair : form._personal;
      renderPreapproval(form.querySelector("[data-owner-credit-preapproval]"), form._preapproval, repair ? form._contract : null);
      renderPurposeHint(form, purpose, property);
      updateTermHint(form);
    }

    // Qué ingreso se usa y quién firma según la destinación: del inmueble, el 100 % de su contrato más los demás y firman
    // todos; libre inversión, la participación de la persona y firma solo ella.
    function renderPurposeHint(form, purpose, property) {
      var hint = form.querySelector("[data-owner-credit-purpose-hint]");
      var contract = form._contract;
      if (!hint) return;
      if (!contract || !purpose) { hint.hidden = true; return; }
      var share = Number(contract.share);
      var shareText = share > 0 && share < 0.9999 ? (Math.round(share * 10000) / 100).toString().replace(".", ",") + " %" : "";
      var name = (contract.owner && contract.owner.name) || "el propietario";
      hint.innerHTML = property
        ? "<b>Crédito del inmueble (" + escapeHtml(purpose.toLowerCase()) + "):</b> se usa el <b>100 % del ingreso neto del contrato #" + escapeHtml(contract.contrato) + "</b>" +
          (shareText ? " aunque " + escapeHtml(name) + " tenga el " + shareText + " de participación" : "") +
          ", más sus demás contratos, y lo firman <b>todos los copropietarios</b> del inmueble."
        : "<b>Libre inversión:</b> se usa solo la participación de " + escapeHtml(name) + " en cada contrato" +
          (shareText ? " (" + shareText + " del contrato #" + escapeHtml(contract.contrato) + ")" : "") + " y lo firma <b>solo " + escapeHtml(name) + "</b>.";
      hint.hidden = false;
    }

    // Cupo por verificar con todos los contratos de la persona: solo el valor y el plazo máximo. El análisis
    // (contratos, políticas, cobertura) se hace en el liquidador.
    function renderPreapproval(box, p, repairContract) {
      if (!box || !p || !p.contracts) return;
      var tile = function (label, value) {
        return '<div><span class="!sp-block !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">' + label + "</span>" +
          '<strong class="!sp-block !sp-text-base !sp-text-service-navy">' + value + "</strong></div>";
      };
      box.innerHTML = '<div class="!sp-grid !sp-grid-cols-2 !sp-gap-3">' +
        tile(repairContract ? "Cupo del inmueble · contrato #" + escapeHtml(repairContract.contrato) + " al 100 % y demás contratos" : "Cupo preaprobado por verificar", money(p.outstanding > 0 ? p.available : p.amount)) +
        tile("Plazo máximo", p.max_term > 0 ? escapeHtml(p.max_term) + (Number(p.max_term) === 1 ? " mes" : " meses") : "Sin cuotas") + "</div>";
      box.className = box.className.replace(/!sp-(bg|border)-(amber|red)-(50|200)/g, "") + (p.max_term > 0 ? " !sp-bg-amber-50 !sp-border-amber-200" : " !sp-bg-red-50 !sp-border-red-200");
      box.hidden = false;
    }

    function pickContract(form, contract) {
      var request = form.querySelector("[data-owner-credit-request]");
      form.elements.contract_id.value = contract ? String(contract.id) : "";
      form.elements.owner_key.value = contract && contract.owner ? contract.owner.key : "";
      request.hidden = !contract;
      form._contract = contract;
      if (!contract) return;
      updateTermHint(form);
      form.elements.amount.focus();
    }

    // Solo informa: el consultor no conoce la fecha fin; si el plazo la supera, el analista la revisa en el liquidador.
    // Plazo máximo de la solicitud: el del preaprobado (cuotas antes del fin del contrato más largo, sin pasar del tope). Si sus
    // contratos no dan cuotas se permite hasta el tope, para que el analista revise la fecha fin en el liquidador.
    function termLimit(form) {
      var p = form._preapproval || {};
      return Number(p.max_term) > 0 ? Number(p.max_term) : (Number(p.fallback_term) || 10);
    }

    function termFits(form) {
      return (Number(form.elements.term.value) || 0) <= termLimit(form);
    }

    function updateTermHint(form) {
      var hint = form.querySelector("[data-owner-credit-term-hint]");
      var p = form._preapproval;
      if (!hint || !form._contract || !p) return;
      var limit = termLimit(form);
      var term = Number(form.elements.term.value) || 0;
      var basis = p.term_basis || "";
      form.elements.term.max = String(limit);
      if (!(Number(p.max_term) > 0)) {
        hint.textContent = "Sus contratos no dan cuotas (" + basis + "). Puedes registrar hasta " + limit + " meses: el analista revisará la fecha fin en el liquidador.";
      } else if (term > limit) {
        hint.textContent = "El plazo máximo es de " + limit + " cuotas (" + basis + "). Corrige el plazo.";
      } else {
        hint.textContent = "";
      }
      hint.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px] " + (term > limit ? "!sp-font-semibold !sp-text-red-700" : (Number(p.max_term) > 0 ? "!sp-text-service-muted" : "!sp-font-semibold !sp-text-amber-800"));
      // Mientras se escribe: campo en rojo y sin registrar hasta corregir (el borde del input usa !important).
      var over = term > limit;
      form.elements.term.setAttribute("aria-invalid", over ? "true" : "false");
      if (over) form.elements.term.style.setProperty("border-color", "#dc2626", "important");
      else form.elements.term.style.removeProperty("border-color");
      var registerButton = form.querySelector("[data-owner-credit-register]");
      if (registerButton) {
        registerButton.disabled = over;
        registerButton.title = over ? "Corrige el plazo: máximo " + limit + " cuotas." : "";
      }
    }

    // Confirmación dentro del mismo popup (los diálogos externos quedarían detrás del modal).
    function askConfirm(button, text, onConfirm) {
      var actions = button.closest("[data-owner-credit-actions]") || button.closest("section") || button.parentNode;
      if (!actions) return;
      var old = actions.parentNode.querySelector("[data-owner-credit-confirm]");
      if (old) old.remove();
      var bar = document.createElement("div");
      bar.className = "!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-end !sp-gap-3 !sp-mt-3 !sp-p-3 !sp-rounded-lg !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-[11px] !sp-font-semibold !sp-text-service-navy";
      bar.setAttribute("data-owner-credit-confirm", "");
      bar.setAttribute("role", "alertdialog");
      bar.innerHTML = '<span class="!sp-flex-1 !sp-min-w-[200px]">' + escapeHtml(text) + '</span><button type="button" class="' + UI.secondary + '" data-owner-credit-confirm-no>Cancelar</button><button type="button" class="' + UI.primary + '" data-owner-credit-confirm-yes>Sí, continuar</button>';
      actions.parentNode.insertBefore(bar, actions.nextSibling);
      bar.querySelector("[data-owner-credit-confirm-no]").addEventListener("click", function () { bar.remove(); });
      bar.querySelector("[data-owner-credit-confirm-yes]").addEventListener("click", function () { bar.remove(); onConfirm(); });
      bar.querySelector("[data-owner-credit-confirm-yes]").focus();
    }

    function runAction(form, action, extra, successReload) {
      var data = formData(form);
      Object.keys(extra).forEach(function (key) { data.set(key, extra[key]); });
      var buttons = form.querySelectorAll("button");
      buttons.forEach(function (button) { button.disabled = true; });
      setStatus(form, "Guardando…", "");
      return post(action, data)
        .then(function (result) {
          loadReport(true);
          refreshQuoteButtons();
          return openCredit({ credit_id: form.getAttribute("data-credit-id") }).then(function () {
            var next = modal.querySelector("[data-owner-credit-form]");
            setStatus(next, result.message || "Guardado.", "success");
          });
        })
        .catch(function (error) {
          buttons.forEach(function (button) { button.disabled = false; });
          setStatus(form, error.message, "error");
        });
    }

    // PDF interno del crédito o simulación de la solicitud: se pide por POST (CSRF) y se muestra en un visor dentro
    // del mismo popup. El visor se abre de inmediato con "Generando PDF…" para que se note que está trabajando.
    function showPdf(button, options) {
      var box = ensureModal();
      var label = button ? button.innerHTML : "";
      if (button) {
        if (button.disabled) return;
        button.disabled = true;
        button.innerHTML = spinner() + "Generando PDF…";
      }
      var viewer = document.createElement("div");
      viewer.className = "!sp-absolute !sp-inset-0 !sp-z-20 !sp-flex !sp-flex-col !sp-bg-white !sp-rounded-2xl !sp-overflow-hidden";
      viewer.setAttribute("data-owner-credit-pdf-viewer", "");
      viewer.innerHTML = '<div class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-3 !sp-px-4 !sp-py-3 !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200 !sp-font-sans">' +
        '<strong class="!sp-text-sm !sp-text-service-navy">' + escapeHtml(options.title) + "</strong>" +
        '<div class="!sp-flex !sp-gap-2" data-owner-credit-pdf-actions><button type="button" class="' + UI.secondary + '" data-owner-credit-pdf-close>' + escapeHtml(options.back) + "</button></div></div>" +
        '<div class="!sp-flex-1 !sp-flex !sp-flex-col !sp-items-center !sp-justify-center !sp-gap-3 !sp-font-sans !sp-text-service-navy" data-owner-credit-pdf-body role="status" aria-live="polite">' +
        spinner("!sp-w-8 !sp-h-8") + '<strong class="!sp-text-sm">Generando PDF…</strong><span class="' + UI.note + '">Suele tardar unos segundos.</span></div>';
      // El visor se ajusta al popup: sin esta altura, un popup vacío lo deja en una franja.
      var dialog = box.querySelector("[role=dialog]");
      var dialogHeight = dialog.style.height;
      dialog.style.height = "94vh";
      dialog.appendChild(viewer);
      var url = "";
      var closed = false;
      var restore = function () {
        if (!button) return;
        button.disabled = false;
        button.innerHTML = label;
      };
      viewer.querySelector("[data-owner-credit-pdf-close]").addEventListener("click", function () {
        closed = true;
        viewer.remove();
        dialog.style.height = dialogHeight;
        if (url) URL.revokeObjectURL(url);
        restore();
        if (options.onClose) options.onClose();
      });
      var body = options.data;
      body.set("action", options.action);
      body.set("nonce", runtime.nonce || "");
      return fetch(runtime.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" })
        .then(function (response) {
          if ((response.headers.get("Content-Type") || "").indexOf("application/pdf") === -1) {
            return response.json().catch(function () { return null; }).then(function (json) { throw new Error((json && json.data && json.data.message) || "No se pudo generar el PDF."); });
          }
          return response.blob();
        })
        .then(function (blob) {
          restore();
          if (closed) return;
          url = URL.createObjectURL(blob);
          viewer.querySelector("[data-owner-credit-pdf-actions]").insertAdjacentHTML("afterbegin", '<a class="' + UI.secondary + '" href="' + url + '" download="' + escapeHtml(options.filename) + '">Descargar</a>');
          var area = viewer.querySelector("[data-owner-credit-pdf-body]");
          area.className = "!sp-flex-1 !sp-flex";
          area.removeAttribute("role");
          area.innerHTML = '<iframe class="!sp-flex-1 !sp-w-full !sp-border-0" title="PDF del crédito" src="' + url + '"></iframe>';
          if (options.onReady) options.onReady(viewer);
        })
        .catch(function (error) {
          restore();
          if (closed) return;
          var area = viewer.querySelector("[data-owner-credit-pdf-body]");
          area.innerHTML = '<strong class="!sp-text-sm !sp-text-red-700">No se pudo generar el PDF</strong><span class="' + UI.note + '">' + escapeHtml(error.message) + "</span>";
        });
    }

    function spinner(size) {
      return '<svg class="' + (size || "!sp-w-3.5 !sp-h-3.5") + ' !sp-animate-spin" aria-hidden="true" fill="none" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".25"></circle><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"></path></svg>';
    }

    // Las tarjetas muestran el estado del crédito en el botón; tras decidir se recargan los listados.
    function refreshQuoteButtons() {
      var panel = root.querySelector("#scm-panel-cotizaciones-mantenimiento");
      if (panel) panel.setAttribute("data-scm-loaded", "0");
    }

    // En el documento: las tarjetas de cotización también se muestran dentro del popup del caso, fuera de #scm-app.
    document.addEventListener("click", function (event) {
      var target = event.target;
      if (!(target instanceof Element)) return;

      var open = target.closest("[data-owner-credit-open]");
      if (open) {
        event.preventDefault();
        event.stopPropagation();
        var creditId = open.getAttribute("data-credit-id");
        goToCreditsTab(open);
        openCredit(creditId ? { credit_id: creditId } : { quote_id: open.getAttribute("data-quote-id") || "" });
        return;
      }
      if (target.closest("[data-owner-credit-dismiss]")) { closeModal(); return; }

      var voidButton = target.closest("[data-owner-credit-void]");
      if (voidButton) {
        event.preventDefault();
        askConfirm(voidButton, "¿Anular la solicitud #" + voidButton.getAttribute("data-credit-id") + "? Deja de aparecer en el listado y en los totales.", function () {
          voidButton.disabled = true;
          post("scm_owner_credit_void", { credit_id: voidButton.getAttribute("data-credit-id") })
            .then(function () { loadReport(true); })
            .catch(function (error) { voidButton.disabled = false; showModal("No se pudo anular", "", message(error.message, "error")); });
        });
        return;
      }

      var detail = target.closest("[data-owner-credit-detail]");
      if (detail) {
        event.preventDefault();
        goToCreditsTab(detail);
        openDetail(detail.getAttribute("data-credit-id"), detail.getAttribute("data-owner-credit-detail"));
        return;
      }

      var detailDoc = target.closest("[data-owner-credit-detail-doc]");
      if (detailDoc) {
        event.preventDefault();
        var detailId = detailDoc.getAttribute("data-credit-id");
        var detailKind = detailDoc.getAttribute("data-owner-credit-detail-doc");
        var detailRequest = new FormData();
        if (detailKind === "pagare") {
          var detailNumber = detailDoc.getAttribute("data-number") || "";
          detailRequest.set("promissory_id", detailDoc.getAttribute("data-promissory-id"));
          showPdf(detailDoc, { title: "Pagaré " + detailNumber + " firmado", back: "Volver al crédito", action: "scm_owner_credit_promissory_pdf", data: detailRequest, filename: "pagare-" + detailNumber + "-firmado.pdf" });
          return;
        }
        detailRequest.set("credit_id", detailId);
        detailRequest.set("kind", detailKind);
        showPdf(detailDoc, { title: (detailKind === "carta" ? "Carta de aprobación" : "Condiciones y plan de pagos") + " · Crédito #" + detailId, back: "Volver al crédito", action: "scm_owner_credit_document", data: detailRequest, filename: (detailKind === "carta" ? "carta-aprobacion" : "condiciones-plan-de-pagos") + "-credito-" + detailId + ".pdf" });
        return;
      }

      var accounting = target.closest("[data-owner-credit-accounting]");
      if (accounting) {
        event.preventDefault();
        var accountingDone = accounting.getAttribute("data-owner-credit-accounting");
        var accountingId = accounting.getAttribute("data-credit-id");
        // Desde el listado solo se recarga la lista: no hace falta abrir el crédito.
        var accountingFromList = accounting.hasAttribute("data-owner-credit-accounting-list");
        askConfirm(accounting, accountingDone === "1" ? "¿Confirmas que el crédito #" + accountingId + " ya quedó ingresado a contabilidad? Queda registrado con tu nombre." : "¿Quitar la marca de ingresado a contabilidad del crédito #" + accountingId + "? Vuelve a quedar pendiente.", function () {
          accounting.disabled = true;
          post("scm_owner_credit_accounting", { credit_id: accountingId, done: accountingDone })
            .then(function (data) {
              loadReport(true);
              if (accountingFromList) return;
              return openDetail(accountingId).then(function () {
                var status = modal.querySelector("[data-owner-credit-accounting-status]");
                if (status) { status.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-font-semibold !sp-text-emerald-700"; status.textContent = data.message || "Listo."; }
              });
            })
            .catch(function (error) {
              accounting.disabled = false;
              if (accountingFromList) { showModal("No se pudo marcar", "", message(error.message, "error")); return; }
              var status = modal.querySelector("[data-owner-credit-accounting-status]");
              if (status) { status.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-font-semibold !sp-text-red-700"; status.textContent = error.message; }
            });
        });
        return;
      }

      // Pagaré firmado desde el listado: se ve en el visor del popup, sin abrir el liquidador.
      var listPromissory = target.closest("[data-owner-credit-list-promissory]");
      if (listPromissory) {
        event.preventDefault();
        var number = listPromissory.getAttribute("data-number") || "";
        var listRequest = new FormData();
        listRequest.set("promissory_id", listPromissory.getAttribute("data-owner-credit-list-promissory"));
        showModal("Pagaré " + number + " firmado", listPromissory.getAttribute("data-owner") || "", "");
        showPdf(listPromissory, { title: "Pagaré " + number + " firmado", back: "Cerrar", action: "scm_owner_credit_promissory_pdf", data: listRequest, filename: "pagare-" + number + "-firmado.pdf", onClose: closeModal });
        return;
      }

      var form = target.closest("[data-owner-credit-form]");
      var dialogButton = form && target.closest("[data-owner-credit-dialog-open]");
      if (dialogButton) { openDialog(form, dialogButton.getAttribute("data-owner-credit-dialog-open"), dialogButton); return; }
      // Se cierra con la X o pulsando fuera del bloque.
      var openPopup = target.closest("[data-owner-credit-dialog]");
      if (openPopup && (target === openPopup || target.closest("[data-owner-credit-dialog-close]"))) { closeDialog(); return; }
      if (form && target.closest("[data-owner-credit-use-suggested]")) {
        var suggested = form.querySelector("[data-owner-credit-suggested]");
        if (!suggested) return;
        form.elements.amount.value = suggested.getAttribute("data-amount") || "";
        formatMoneyInput(form.elements.amount);
        form.elements.term.value = suggested.getAttribute("data-term") || "";
        form.elements.rate.value = suggested.getAttribute("data-rate") || "";
        syncFinalRate(form);
        simulate(form);
        return;
      }
      // Volver a consultar la usura desde el liquidador: se guarda sola y recarga el crédito.
      var rateAction = form && target.closest("[data-owner-credit-rate-action]");
      if (rateAction) {
        var rateData = new FormData();
        rateData.set("mode", rateAction.getAttribute("data-owner-credit-rate-action"));
        promissoryAction(rateAction.closest("[data-owner-credit-rates]"), "scm_owner_credit_rate", rateData, form.getAttribute("data-credit-id"), "data-owner-credit-rates-status");
        return;
      }
      if (form && target.closest("[data-owner-credit-pdf]")) {
        var creditId = form.getAttribute("data-credit-id") || "";
        // El documento sale con lo que está en pantalla (canon, fecha fin, condiciones…), igual que el recálculo.
        showPdf(target.closest("[data-owner-credit-pdf]"), { title: "Documento del crédito #" + creditId, back: "Volver al liquidador", action: "scm_owner_credit_pdf", data: formData(form), filename: "credito-propietario-" + creditId + ".pdf" });
        return;
      }
      var stageGo = form && target.closest("[data-owner-credit-stage-go]");
      if (stageGo) { goToStage(stageGo.getAttribute("data-owner-credit-stage-go")); return; }
      // Documentos de la respuesta: carta de aprobación y plan de pagos (se generan al verlos) y pagaré firmado.
      var responseDoc = form && target.closest("[data-owner-credit-document]");
      if (responseDoc) {
        var kind = responseDoc.getAttribute("data-owner-credit-document");
        var docRequest = new FormData();
        docRequest.set("credit_id", form.getAttribute("data-credit-id") || "");
        docRequest.set("kind", kind);
        var docTitle = (kind === "carta" ? "Carta de aprobación" : "Condiciones y plan de pagos") + " · Crédito #" + form.getAttribute("data-credit-id");
        showPdf(responseDoc, { title: docTitle, back: "Volver al liquidador", action: "scm_owner_credit_document", data: docRequest, filename: (kind === "carta" ? "carta-aprobacion" : "condiciones-plan-de-pagos") + "-credito-" + form.getAttribute("data-credit-id") + ".pdf" });
        return;
      }
      var responsePromissory = form && target.closest("[data-owner-credit-document-promissory]");
      if (responsePromissory) {
        var responsePdfRequest = new FormData();
        responsePdfRequest.set("promissory_id", responsePromissory.getAttribute("data-owner-credit-document-promissory"));
        showPdf(responsePromissory, { title: "Pagaré " + responsePromissory.getAttribute("data-number") + " firmado", back: "Volver al liquidador", action: "scm_owner_credit_promissory_pdf", data: responsePdfRequest, filename: "pagare-" + responsePromissory.getAttribute("data-number") + "-firmado.pdf" });
        return;
      }
      var responseSend = form && target.closest("[data-owner-credit-response-send]");
      if (responseSend) {
        var responseBox = responseSend.closest("[data-owner-credit-response]");
        var responseData = new FormData();
        responseData.set("credit_id", form.getAttribute("data-credit-id") || "");
        askConfirm(responseSend, responseSend.getAttribute("data-owner-credit-response-send") === "reenviar"
          ? "Se reenviarán la carta de aprobación, el pagaré firmado y el plan de pagos al propietario y a los funcionarios configurados."
          : "Se enviarán la carta de aprobación, el pagaré firmado y el plan de pagos al propietario y a los funcionarios configurados.", function () {
          promissoryAction(responseBox, "scm_owner_credit_response_send", responseData, form.getAttribute("data-credit-id"), "data-owner-credit-response-status");
        });
        return;
      }
      var promissoryBox = form && target.closest("[data-owner-credit-promissory]");
      if (promissoryBox && target.closest("[data-owner-credit-promissory-send]")) {
        var sendData = new FormData();
        sendData.set("credit_id", form.getAttribute("data-credit-id"));
        promissoryBox.querySelectorAll('[name="promissory_channels[]"]:checked').forEach(function (input) { sendData.append("channels[]", input.value); });
        if (!sendData.getAll("channels[]").length) {
          var sendStatus = promissoryBox.querySelector("[data-owner-credit-promissory-status]");
          if (sendStatus) { sendStatus.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-font-semibold !sp-text-red-700"; sendStatus.textContent = "Elige correo, WhatsApp o ambos."; }
          return;
        }
        askConfirm(target.closest("[data-owner-credit-promissory-send]"), "Se enviará el enlace personal para firmar el pagaré y la carta de instrucciones a quienes aún no lo han firmado.", function () {
          promissoryAction(promissoryBox, "scm_owner_credit_promissory_send", sendData, form.getAttribute("data-credit-id"));
        });
        return;
      }
      // Vuelve a consultar el liquidador: si ya firmaron todos, abre la etapa de respuesta; si no, lo dice aquí.
      var refreshPromissory = promissoryBox && target.closest("[data-owner-credit-promissory-refresh]");
      if (refreshPromissory) {
        var refreshId = form.getAttribute("data-credit-id");
        refreshPromissory.disabled = true;
        refreshPromissory.style.opacity = "0.55";
        loadReport(true);
        openCredit({ credit_id: refreshId }).then(function () {
          var fresh = modal && modal.querySelector("[data-owner-credit-promissory-status]");
          var still = modal && modal.querySelector("[data-owner-credit-promissory-refresh]");
          if (fresh && still && !fresh.closest("[hidden]")) {
            fresh.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-font-semibold !sp-text-amber-800";
            fresh.textContent = "Estado actualizado a las " + new Date().toLocaleTimeString("es-CO", { hour: "2-digit", minute: "2-digit" }) + ": aún falta la firma.";
          }
        });
        return;
      }
      var promissoryPdf = promissoryBox && target.closest("[data-owner-credit-promissory-pdf]");
      if (promissoryPdf) {
        var pdfRequest = new FormData();
        pdfRequest.set("promissory_id", promissoryPdf.getAttribute("data-owner-credit-promissory-pdf"));
        showPdf(promissoryPdf, { title: "Pagaré " + promissoryPdf.getAttribute("data-number") + " firmado", back: "Volver al liquidador", action: "scm_owner_credit_promissory_pdf", data: pdfRequest, filename: "pagare-" + promissoryPdf.getAttribute("data-number") + "-firmado.pdf" });
        return;
      }
      // Otro correo o celular para firmar (p. ej. el propietario está en otro país): se edita dentro de la sección,
      // se guarda en el crédito y, si ya está aprobado, se le reenvía el enlace solo a esa persona.
      var contactButton = promissoryBox && target.closest("[data-owner-credit-promissory-contact]");
      if (contactButton) {
        var oldBar = promissoryBox.querySelector("[data-owner-credit-promissory-contact-bar]");
        if (oldBar) oldBar.remove();
        var approved = !!promissoryBox.querySelector("[data-owner-credit-promissory-send]");
        var inputClass = "!sp-block !sp-box-border !sp-w-full !sp-h-9 !sp-px-3 !sp-border !sp-border-solid !sp-border-slate-300 !sp-rounded-lg !sp-bg-white !sp-text-service-navy !sp-text-xs !sp-font-sans";
        var contactBar = document.createElement("div");
        contactBar.setAttribute("data-owner-credit-promissory-contact-bar", "");
        contactBar.className = "!sp-mt-3 !sp-p-3 !sp-rounded-lg !sp-bg-blue-50 !sp-border !sp-border-solid !sp-border-blue-200 !sp-text-[11px]";
        contactBar.innerHTML = '<p class="!sp-m-0 !sp-mb-2 !sp-font-semibold !sp-text-service-navy">Contacto para firmar de ' + escapeHtml(contactButton.getAttribute("data-name")) + '</p>' +
          '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-3">' +
          '<label class="!sp-block"><span class="!sp-block !sp-font-semibold !sp-mb-1">Correo</span><input type="email" class="' + inputClass + '" name="promissory_contact_email" maxlength="190" value="' + escapeHtml(contactButton.getAttribute("data-email")) + '"></label>' +
          '<label class="!sp-block"><span class="!sp-block !sp-font-semibold !sp-mb-1">Celular (WhatsApp)</span><input type="tel" class="' + inputClass + '" name="promissory_contact_phone" maxlength="25" placeholder="Otro país: +1 305 555 1234" value="' + escapeHtml(contactButton.getAttribute("data-phone")) + '"></label></div>' +
          '<p class="!sp-m-0 !sp-mt-2 !sp-text-service-muted">Solo cambia el contacto de este crédito (no el del contrato). Si el celular es de otro país, escríbelo con "+" y el indicativo.' + (approved ? ' Al guardar se le reenvía el enlace para firmar; el enlace anterior deja de servir.' : ' Al aprobar, el enlace se envía a este contacto.') + '</p>' +
          '<div class="!sp-flex !sp-justify-end !sp-gap-2 !sp-mt-2"><button type="button" class="' + UI.secondary + '" data-owner-credit-promissory-contact-cancel>Cancelar</button><button type="button" class="' + UI.secondary + '" data-owner-credit-promissory-contact-save>' + (approved ? "Guardar y reenviar enlace" : "Guardar contacto") + '</button></div>';
        contactButton.closest("li").insertAdjacentElement("afterend", contactBar);
        contactBar.querySelector("[data-owner-credit-promissory-contact-cancel]").addEventListener("click", function () { contactBar.remove(); });
        contactBar.querySelector("[data-owner-credit-promissory-contact-save]").addEventListener("click", function () {
          var contactData = new FormData();
          contactData.set("credit_id", form.getAttribute("data-credit-id"));
          contactData.set("owner_key", contactButton.getAttribute("data-owner-credit-promissory-contact"));
          contactData.set("email", contactBar.querySelector('[name="promissory_contact_email"]').value.trim());
          contactData.set("phone", contactBar.querySelector('[name="promissory_contact_phone"]').value.trim());
          var checked = promissoryBox.querySelectorAll('[name="promissory_channels[]"]:checked');
          if (checked.length) checked.forEach(function (input) { contactData.append("channels[]", input.value); });
          else { contactData.append("channels[]", "email"); contactData.append("channels[]", "whatsapp"); }
          promissoryAction(promissoryBox, "scm_owner_credit_promissory_contact", contactData, form.getAttribute("data-credit-id"));
        });
        contactBar.querySelector('[name="promissory_contact_email"]').focus();
        return;
      }
      // Contrato renovado con la fecha vieja: se actualiza en el contrato (misma acción de Por terminar) y se recalcula.
      var endButton = form && target.closest("[data-owner-credit-end-date]");
      if (endButton) {
        var endBox = endButton.closest("[data-owner-credit-end-dates]");
        var oldEndBar = endBox.querySelector("[data-owner-credit-end-bar]");
        if (oldEndBar) oldEndBar.remove();
        var currentEnd = endButton.getAttribute("data-end") || "";
        var endInput = "!sp-block !sp-box-border !sp-w-full !sp-h-9 !sp-px-3 !sp-border !sp-border-solid !sp-border-slate-300 !sp-rounded-lg !sp-bg-white !sp-text-service-navy !sp-text-xs !sp-font-sans";
        var endBar = document.createElement("div");
        endBar.setAttribute("data-owner-credit-end-bar", "");
        endBar.className = "!sp-mt-3 !sp-p-3 !sp-rounded-lg !sp-bg-blue-50 !sp-border !sp-border-solid !sp-border-blue-200 !sp-text-[11px]";
        endBar.innerHTML = '<p class="!sp-m-0 !sp-mb-2 !sp-font-semibold !sp-text-service-navy">Nueva fecha fin del contrato #' + escapeHtml(endButton.getAttribute("data-contract")) + '</p>' +
          '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-3">' +
          '<label class="!sp-block"><span class="!sp-block !sp-font-semibold !sp-mb-1">Nueva fecha fin</span><input type="date" class="' + endInput + '" data-owner-credit-end-new' + (currentEnd ? ' min="' + escapeHtml(currentEnd) + '"' : "") + '></label>' +
          '<label class="!sp-block"><span class="!sp-block !sp-font-semibold !sp-mb-1">Motivo (opcional)</span><input type="text" class="' + endInput + '" data-owner-credit-end-reason maxlength="300" placeholder="Ej.: prórroga automática por 12 meses"></label></div>' +
          '<p class="!sp-m-0 !sp-mt-2 !sp-text-service-muted">Úsalo solo si el contrato se renovó. Queda en el historial del contrato y del inmueble. Al guardar se recarga el crédito: lo que hayas cambiado sin decidir se pierde.</p>' +
          '<div class="!sp-flex !sp-justify-end !sp-gap-2 !sp-mt-2"><button type="button" class="' + UI.secondary + '" data-owner-credit-end-cancel>Cancelar</button><button type="button" class="' + UI.primary + '" data-owner-credit-end-save>Guardar fecha</button></div>';
        endButton.closest("li").appendChild(endBar);
        endBar.style.flexBasis = "100%";
        // No son datos del crédito: no recalculan el liquidador mientras se escriben.
        ["input", "change"].forEach(function (name) { endBar.addEventListener(name, function (editEvent) { editEvent.stopPropagation(); }); });
        endBar.querySelector("[data-owner-credit-end-cancel]").addEventListener("click", function () { endBar.remove(); });
        endBar.querySelector("[data-owner-credit-end-save]").addEventListener("click", function () {
          var newEnd = endBar.querySelector("[data-owner-credit-end-new]").value;
          var endStatus = endBox.querySelector("[data-owner-credit-end-status]");
          if (!newEnd) {
            endStatus.className = "!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-font-semibold !sp-text-red-700";
            endStatus.textContent = "Escribe la nueva fecha fin.";
            return;
          }
          var endData = new FormData();
          endData.set("mode", "update");
          endData.set("contract_id", endButton.getAttribute("data-owner-credit-end-date"));
          endData.set("fecha", newEnd);
          endData.set("motivo", endBar.querySelector("[data-owner-credit-end-reason]").value);
          promissoryAction(endBox, "scm_contrato_fecha_fin", endData, form.getAttribute("data-credit-id"), "data-owner-credit-end-status")
            .then(function () { var fresh = modal && modal.querySelector("[data-owner-credit-end-dates]"); if (fresh) fresh.open = true; });
        });
        endBar.querySelector("[data-owner-credit-end-new]").focus();
        return;
      }
      // Cuenta para el giro del crédito: se guarda sola, sin aprobar, y recarga el liquidador.
      var disbursementSave = form && target.closest("[data-owner-credit-disbursement-save]");
      if (disbursementSave) {
        var disbursementBox = disbursementSave.closest("[data-owner-credit-disbursement]");
        var disbursementData = new FormData();
        disbursementData.set("credit_id", form.getAttribute("data-credit-id"));
        disbursementBox.querySelectorAll('[name^="disb_"]').forEach(function (input) { disbursementData.set(input.name, input.value); });
        // Al recargar, el liquidador abre la etapa en curso: se vuelve a la solicitud para ver el resultado.
        promissoryAction(disbursementBox, "scm_owner_credit_disbursement", disbursementData, form.getAttribute("data-credit-id"), "data-owner-credit-disbursement-status")
          .then(function () { goToStage("solicitud"); });
        return;
      }
      var voidPromissory = promissoryBox && target.closest("[data-owner-credit-promissory-void]");
      if (voidPromissory) {
        // Anular un pagaré pide el motivo dentro de la sección (queda en el historial del crédito).
        var bar = promissoryBox.querySelector("[data-owner-credit-promissory-void-bar]");
        if (bar) bar.remove();
        bar = document.createElement("div");
        bar.setAttribute("data-owner-credit-promissory-void-bar", "");
        bar.className = "!sp-mt-3 !sp-p-3 !sp-rounded-lg !sp-bg-red-50 !sp-border !sp-border-solid !sp-border-red-200 !sp-text-[11px]";
        bar.innerHTML = '<label class="!sp-block"><span class="!sp-block !sp-font-semibold !sp-text-red-800 !sp-mb-1">Motivo de la anulación (la persona tendrá que firmar un pagaré nuevo)</span><textarea class="!sp-block !sp-box-border !sp-w-full !sp-h-16 !sp-px-3 !sp-py-2 !sp-border !sp-border-solid !sp-border-slate-300 !sp-rounded-lg !sp-bg-white !sp-text-service-navy !sp-text-xs !sp-font-sans" name="promissory_void_note" maxlength="1000"></textarea></label>' +
          '<div class="!sp-flex !sp-justify-end !sp-gap-2 !sp-mt-2"><button type="button" class="' + UI.secondary + '" data-owner-credit-promissory-void-cancel>Cancelar</button><button type="button" class="' + UI.secondary + ' !sp-text-red-700" data-owner-credit-promissory-void-confirm>Anular pagaré</button></div>';
        promissoryBox.appendChild(bar);
        bar.querySelector("[data-owner-credit-promissory-void-cancel]").addEventListener("click", function () { bar.remove(); });
        bar.querySelector("[data-owner-credit-promissory-void-confirm]").addEventListener("click", function () {
          var voidData = new FormData();
          voidData.set("credit_id", form.getAttribute("data-credit-id"));
          voidData.set("promissory_id", voidPromissory.getAttribute("data-owner-credit-promissory-void"));
          voidData.set("note", bar.querySelector("textarea").value);
          promissoryAction(promissoryBox, "scm_owner_credit_promissory_void", voidData, form.getAttribute("data-credit-id"));
        });
        bar.querySelector("textarea").focus();
        return;
      }
      var decide = form && target.closest("[data-owner-credit-decide]");
      if (decide) {
        var decision = decide.getAttribute("data-owner-credit-decide");
        if (decision === "rechazado" && !requireNote(form, "Rechazar")) return;
        if (decision === "aprobado" && form.querySelector("[data-owner-credit-needs-note]") && !requireNote(form, "Aprobar crédito")) return;
        askConfirm(decide, decision === "aprobado"
          ? "Se aprobará el crédito con las condiciones del analista. Si el propietario no tiene el pagaré firmado se le envía para firmar; con la firma sale la respuesta con la carta de aprobación, el pagaré firmado y el plan de pagos."
          : "Se rechazará la solicitud y se avisará al propietario.", function () {
          runAction(form, "scm_owner_credit_decide", { decision: decision });
        });
        return;
      }
      var close = form && target.closest("[data-owner-credit-close]");
      if (close) {
        var status = close.getAttribute("data-owner-credit-close");
        if (!requireNote(form, status === "pagado" ? "Marcar como pagado" : "Anular")) return;
        askConfirm(close, status === "pagado" ? "El crédito quedará como pagado y dejará de contar como vigente." : "El crédito quedará anulado y dejará de salir en el listado y en los totales (se ve filtrando por Anulado). Queda en el historial y, si ya estaba aprobado, se avisa por correo a los funcionarios configurados (no al propietario).", function () {
          runAction(form, "scm_owner_credit_close", { status: status });
        });
        return;
      }
      var newForm = target.closest("[data-owner-credit-new-form]");
      if (newForm && target.closest("[data-owner-credit-search]")) { searchContracts(newForm); return; }
      var personButton = newForm && target.closest("[data-owner-credit-pick-person]");
      if (personButton) { pickPerson(newForm, personButton.getAttribute("data-owner-credit-pick-person")); return; }
      if (target.closest("[data-owner-credit-new]")) {
        post("scm_owner_credit_new_form", {})
          .then(function (data) { showModal("Nueva solicitud de crédito", "Registra lo que pide el propietario; luego se evalúa y se aprueba o rechaza en el liquidador.", data.html || ""); })
          .catch(function (error) { window.alert(error.message); });
        return;
      }
      var refresh = target.closest("[data-owner-credit-usury-refresh]");
      if (refresh) {
        var settingsForm = refresh.closest("[data-owner-credit-settings-form]");
        refresh.disabled = true;
        setStatus(settingsForm, "Consultando datos.gov.co…", "");
        post("scm_owner_credit_settings", { mode: "refresh" })
          .then(function (data) {
            showModal("Configuración de créditos", "Variables de entrada del simulador y avisos.", data.html || "");
            setStatus(modal.querySelector("[data-owner-credit-settings-form]"), data.message || "", "success");
          })
          .catch(function (error) { refresh.disabled = false; setStatus(settingsForm, error.message, "error"); });
        return;
      }
      if (target.closest("[data-owner-credit-settings]")) {
        post("scm_owner_credit_settings", {})
          .then(function (data) { showModal("Configuración de créditos", "Variables de entrada del simulador y avisos.", data.html || ""); })
          .catch(function (error) { window.alert(error.message); });
      }
    });

    root.addEventListener("input", function (event) {
      if (event.target.matches && event.target.matches("[data-owner-credit-money]:not([readonly])")) formatMoneyInput(event.target, true);
      var newCredit = event.target.closest && event.target.closest("[data-owner-credit-new-form]");
      if (newCredit && event.target.name === "term") updateTermHint(newCredit);
      if (newCredit && event.target.name === "purpose") syncPreapproval(newCredit);
      var form = event.target.closest && event.target.closest("[data-owner-credit-form][data-credit-id]");
      // El pagaré y el abono no recalculan el liquidador.
      // La cuenta del giro y el contacto para firmar tampoco.
      if (!form || /^(disb_|promissory_contact_)/.test(event.target.name || "") || ["note", "owner_key", "main_contract_id", "promissory_signers[]", "promissory_channels[]", "promissory_void_note", "reference_rate"].indexOf(event.target.name) >= 0) return;
      if (event.target.name === "rate" || event.target.name === "rate_discount") syncFinalRate(form);
      if (event.target.name === "gross") scaleDeductions(form);
      window.clearTimeout(simulateTimer);
      simulateTimer = window.setTimeout(function () { simulate(form); }, 350);
    });
    root.addEventListener("change", function (event) {
      var form = event.target.closest && event.target.closest("[data-owner-credit-form][data-credit-id]");
      // Quién firma el pagaré: se guarda y recarga el liquidador.
      if (form && event.target.matches("[data-owner-credit-promissory-signer]")) {
        var box = event.target.closest("[data-owner-credit-promissory]");
        var signers = new FormData();
        signers.set("credit_id", form.getAttribute("data-credit-id"));
        box.querySelectorAll("[data-owner-credit-promissory-signer]:checked").forEach(function (input) { signers.append("signers[]", input.value); });
        promissoryAction(box, "scm_owner_credit_promissory_signers", signers, form.getAttribute("data-credit-id"));
        return;
      }
      // La tasa de referencia se guarda al salir del campo (o con Enter) y recarga el liquidador.
      if (form && event.target.matches("[data-owner-credit-reference-rate]")) {
        var reference = new FormData();
        reference.set("mode", "reference");
        reference.set("reference_rate", event.target.value);
        promissoryAction(event.target.closest("[data-owner-credit-rates]"), "scm_owner_credit_rate", reference, form.getAttribute("data-credit-id"), "data-owner-credit-rates-status");
        return;
      }
      // Cambiar a quién es el crédito o su contrato principal se guarda y recarga el liquidador.
      var owner = form && event.target.matches("[data-owner-credit-owner]");
      if (owner || (form && event.target.matches("[data-owner-credit-main-contract]"))) {
        var creditId = form.getAttribute("data-credit-id");
        var change = owner ? { action: "scm_owner_credit_owner", key: "owner_key" } : { action: "scm_owner_credit_contract", key: "contract_id" };
        var payload = { credit_id: creditId };
        payload[change.key] = event.target.value;
        event.target.disabled = true;
        post(change.action, payload)
          .then(function () { loadReport(true); return openCredit({ credit_id: creditId }); })
          .catch(function (error) { event.target.disabled = false; window.alert(error.message); });
        return;
      }
      // Selects y fecha fin recalculan al cambiar (algunos navegadores no emiten "input" en fechas).
      if (form && /^disb_/.test(event.target.name || "")) return;
      if (form && (event.target.tagName === "SELECT" || event.target.type === "date")) simulate(form);
    });
    root.addEventListener("focusout", function (event) {
      if (event.target.matches && event.target.matches("[data-owner-credit-money]:not([readonly])")) formatMoneyInput(event.target);
    });

    root.addEventListener("reset", function (event) {
      if (event.target.matches && event.target.matches("[data-owner-credit-filters]")) window.setTimeout(function () { loadReport(true); }, 0);
    });

    root.addEventListener("submit", function (event) {
      var form = event.target;
      if (form.matches("[data-owner-credit-filters]")) {
        event.preventDefault();
        loadReport(true);
        return;
      }
      if (form.matches("[data-owner-credit-settings-form]")) {
        event.preventDefault();
        var settings = new FormData(form);
        settings.set("mode", "save");
        setStatus(form, "Guardando…", "");
        post("scm_owner_credit_settings", settings)
          .then(function (data) {
            if (data.html) showModal("Configuración de créditos", "Variables de entrada del simulador y avisos.", data.html);
            setStatus(modal.querySelector("[data-owner-credit-settings-form]"), data.message || "Guardado.", "success");
          })
          .catch(function (error) { setStatus(form, error.message, "error"); });
        return;
      }
      // Abono extraordinario: solo simula, en el mismo popup, sin tocar el liquidador.
      if (form.matches("[data-owner-credit-prepay-form]")) {
        event.preventDefault();
        var prepay = new FormData(form);
        prepay.set("credit_id", form.getAttribute("data-credit-id") || "");
        var prepayResults = form.querySelector("[data-owner-credit-prepay-results]");
        setStatus(form, "Simulando…", "");
        setLoading(prepayResults, true);
        post("scm_owner_credit_prepayment", prepay)
          .then(function (data) { if (prepayResults) prepayResults.innerHTML = data.html || ""; setStatus(form, ""); })
          .catch(function (error) { setStatus(form, error.message, "error"); })
          .then(function () { setLoading(prepayResults, false); });
        return;
      }
      if (form.matches("[data-owner-credit-new-form]")) {
        event.preventDefault();
        if (!form.elements.contract_id.value) { setStatus(form, "Busca al propietario por documento.", "error"); return; }
        if (!termFits(form)) { setStatus(form, "El plazo supera el máximo de " + termLimit(form) + " cuotas.", "error"); return; }
        if (!(Number(String(form.elements.amount.value).replace(/\D/g, "")) > 0)) { setStatus(form, "Escribe el valor solicitado.", "error"); form.elements.amount.focus(); return; }
        if (!(Number(form.elements.term.value) > 0)) { setStatus(form, "Escribe el plazo solicitado en meses.", "error"); form.elements.term.focus(); return; }
        setStatus(form, "Registrando…", "");
        post("scm_owner_credit_create", new FormData(form))
          .then(function (data) { loadReport(true); showRegistered(data); })
          .catch(function (error) { setStatus(form, error.message, "error"); });
        return;
      }
      if (form.matches("[data-owner-credit-form]")) event.preventDefault();
    });

    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape" && modal && !modal.hidden) closeModal();
    });

    if (reportModule) {
      reportModule.addEventListener("scm:load-owner-credits", function () { loadReport(false); });
      var panel = reportModule.closest(".scm-tab-panel");
      if (panel && panel.classList.contains("active")) loadReport(false);
    }

    // Enlace de los avisos (correo/WhatsApp): "?tab=credito_propietario&credito=2" abre ese crédito. Se quita de la URL
    // para que recargar la página no lo vuelva a abrir.
    try {
      var url = new URL(window.location.href);
      var linkedCredit = url.searchParams.get("credito") || "";
      if (/^\d+$/.test(linkedCredit)) {
        url.searchParams.delete("credito");
        window.history.replaceState(window.history.state, "", url.pathname + url.search + url.hash);
        openCredit({ credit_id: linkedCredit });
      }
    } catch (error) {}
  }

  function boot() {
    document.querySelectorAll("#scm-app").forEach(init);
  }
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot, { once: true });
  } else {
    boot();
  }
})();
