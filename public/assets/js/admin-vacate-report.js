(function () {
  "use strict";

  // Actividades de Cartera › Informe de cartera (ocupaciones y desocupaciones): el mes se consulta en el servidor (ContractVacatePlan),
  // el funcionario escribe su análisis, genera el informe (se guardan las cifras) y lo envía por correo o WhatsApp.
  var MONTHS = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "septiembre", "octubre", "noviembre", "diciembre"];
  var moneyFormat = new Intl.NumberFormat("es-CO", { style: "currency", currency: "COP", maximumFractionDigits: 0 });

  function esc(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }
  function fold(value) {
    return String(value || "").normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase();
  }
  function dmy(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || "");
    return m ? m[3] + "/" + m[2] + "/" + m[1] : "";
  }

  // Borrador con las cifras del mes: el funcionario lo completa con su análisis.
  function draftText(data) {
    var t = data.totales || {};
    var lines = [];
    lines.push("Informe de cartera de " + data.periodo + ": ocupaciones y desocupaciones.");
    lines.push("");
    var occ = data.resumen_ocupaciones;
    if (occ) {
      lines.push("1. Ocupaciones: " + (t.ocupaciones || 0) + " contrato(s) nuevo(s), con un canon mensual de " + moneyFormat.format(t.canon_ocupaciones || 0) +
        (occ.total ? " (canon promedio " + moneyFormat.format(occ.promedio) + "; vivienda " + occ.vivienda + ", comercio " + occ.comercio + ")" : "") + ".");
      lines.push("");
    }
    lines.push((occ ? "2" : "1") + ". Desocupaciones realizadas: " + (t.realizadas || 0) + " contrato(s) recibido(s), con un canon mensual de " + moneyFormat.format(t.canon_realizadas || 0) + ".");
    (data.realizadas || []).forEach(function (row) {
      lines.push("   - Contrato #" + row.contrato + " · " + (row.direccion || row.inmueble) + " · recibido el " + dmy(row.fecha) + ".");
    });
    lines.push("");
    lines.push((occ ? "3" : "2") + ". Contratos pendientes por desocupar: " + (t.pendientes || 0) + ", con un canon mensual de " + moneyFormat.format(t.canon_pendientes || 0) + (t.con_copropiedad ? " (" + t.con_copropiedad + " en copropiedad, con bloqueo en el programa contable)" : "") + ".");
    (data.pendientes || []).forEach(function (row) {
      lines.push("   - Contrato #" + row.contrato + " · " + (row.direccion || row.inmueble) + " · sale el " + dmy(row.fecha) + " (" + row.origen_label + ")" + (row.vencida ? " · fecha vencida" : "") + ".");
    });
    if ((data.atrasadas || []).length) {
      lines.push("   Pendientes de meses anteriores sin recibir: " + data.atrasadas.length + ".");
    }
    // Salidas confirmadas de los meses siguientes (también del año que viene), agrupadas por mes.
    if ((data.proximas || []).length) {
      lines.push("   Próximas salidas confirmadas (meses siguientes): " + data.proximas.length + ", con un canon mensual de " + moneyFormat.format(t.canon_proximas || 0) + ".");
      var lastMonth = "";
      data.proximas.forEach(function (row) {
        var key = String(row.fecha || "").slice(0, 7);
        if (key !== lastMonth) {
          lastMonth = key;
          lines.push("   " + ((MONTHS[Number(key.slice(5, 7)) - 1] || "sin fecha").replace(/^./, function (c) { return c.toUpperCase(); })) + " de " + key.slice(0, 4) + ":");
        }
        lines.push("   - Contrato #" + row.contrato + " · " + (row.direccion || row.inmueble) + " · sale el " + dmy(row.fecha) + " (" + row.origen_label + ")" + (row.copropiedad ? " · copropiedad" : "") + ".");
      });
    }
    lines.push("");
    lines.push((occ ? "4" : "3") + ". Imprevistos: " + (t.imprevistos || 0) + ".");
    (data.imprevistos || []).forEach(function (row) {
      lines.push("   - Contrato #" + row.contrato + " (" + row.situacion.toLowerCase() + "): " + row.imprevisto_motivo + ".");
    });
    lines.push("");
    lines.push("Análisis y gestiones del mes:");
    lines.push("");
    return lines.join("\n");
  }

  function init(root) {
    var module = root.querySelector("[data-scm-vacate-report]");
    var core = window.SCMAdminCore;
    if (!module || !core || module.dataset.vrInit === "1") return;
    var runtime = core.parseRuntime(root);
    if (!runtime) return;
    module.dataset.vrInit = "1";
    var actions = runtime.actions || {};
    var panel = module.closest(".scm-tab-panel");
    var status = module.querySelector("[data-scm-vr-status]");
    var preview = module.querySelector("[data-scm-vr-preview]");
    var body = module.querySelector("[data-scm-vr-body]");
    var saveBtn = module.querySelector("[data-scm-vr-save]");
    var result = module.querySelector("[data-scm-vr-result]");
    var historyBox = module.querySelector("[data-scm-vr-history]");
    var yearSelect = module.querySelector("[data-scm-vr-year]");
    var monthSelect = module.querySelector("[data-scm-vr-month]");
    var state = { data: null, staff: [], history: [], pending: null, edited: false, loadedKey: "" };

    function setStatus(message, tone) {
      status.textContent = message || "";
      status.hidden = !message;
      status.className = "scm-cm-status" + (tone ? " is-" + tone : "");
    }

    function request(actionName, fields) {
      var form = new FormData();
      form.append("action", actionName || "");
      form.append("nonce", runtime.nonce || "");
      Object.keys(fields || {}).forEach(function (key) {
        var value = fields[key];
        if (Array.isArray(value)) value.forEach(function (item) { form.append(key + "[]", item); });
        else form.append(key, value);
      });
      return fetch(runtime.ajaxUrl || "", { method: "POST", body: form, credentials: "same-origin" })
        .then(function (response) {
          return response.json().catch(function () { throw new Error("El servidor devolvió una respuesta no válida."); });
        })
        .then(function (json) {
          if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la acción.");
          return json.data || {};
        });
    }

    function periodKey() {
      return yearSelect.value + "-" + monthSelect.value;
    }

    function load(force) {
      if (state.pending) return state.pending;
      if (!force && state.data && state.loadedKey === periodKey()) return Promise.resolve();
      if (!actions.vacate_report_data) {
        setStatus("Actualiza la página para cargar el informe.", "error");
        return Promise.resolve();
      }
      var key = periodKey();
      setStatus("Consultando " + MONTHS[Number(monthSelect.value) - 1] + " de " + yearSelect.value + "…", "loading");
      module.classList.add("is-busy");
      state.pending = request(actions.vacate_report_data, { year: yearSelect.value, month: monthSelect.value })
        .then(function (data) {
          state.data = data.data || null;
          state.staff = data.staff || [];
          state.loadedKey = key;
          preview.innerHTML = data.preview_html || "";
          renderHistory(data.history || []);
          if (!state.edited || !body.value.trim()) {
            body.value = state.data ? draftText(state.data) : "";
            state.edited = false;
          }
          saveBtn.disabled = !state.data;
          result.hidden = true;
          setStatus("");
          if (panel) panel.setAttribute("data-scm-loaded", "1");
        })
        .catch(function (error) {
          setStatus(error.message || "No se pudo consultar el informe.", "error");
        })
        .then(function () {
          state.pending = null;
          module.classList.remove("is-busy");
        });
      return state.pending;
    }

    function reportButtons(report) {
      return '<button type="button" class="scm-cm-btn" data-scm-open-iframe data-iframe-url="' + esc(report.url) + '" data-iframe-title="Informe de cartera · ' + esc(report.periodo) + '">' +
        '<span class="material-symbols-outlined" aria-hidden="true">visibility</span><span>Ver</span></button>' +
        (report.pdf_url ? '<button type="button" class="scm-cm-btn" data-scm-open-iframe data-iframe-url="' + esc(report.pdf_url) + '" data-iframe-title="PDF · Informe de cartera ' + esc(report.periodo) + '">' +
          '<span class="material-symbols-outlined" aria-hidden="true">picture_as_pdf</span><span>PDF</span></button>' : "") +
        '<button type="button" class="scm-cm-btn scm-vr-primary" data-scm-vr-send="' + esc(report.id) + '"><span class="material-symbols-outlined" aria-hidden="true">send</span><span>Enviar</span></button>';
    }

    function renderHistory(list) {
      state.history = list;
      if (!list.length) {
        historyBox.innerHTML = '<p class="scm-cm-muted">Sin informes todavía.</p>';
        return;
      }
      historyBox.innerHTML = '<div class="scm-cm-table-wrap"><table class="scm-cm-table"><thead><tr><th>Informe</th><th>Periodo</th><th>Generado</th><th>Cifras</th><th>Envíos</th><th></th></tr></thead><tbody>' +
        list.map(function (report) {
          var t = report.totales || {};
          var sends = (report.envios || []).map(function (send) {
            return send.at + " · " + (send.channels || []).map(function (c) { return c === "email" ? "correo" : "WhatsApp"; }).join(" y ") + " a " + (send.to || []).join(", ");
          });
          return "<tr><td>#" + esc(report.id) + "</td><td>" + esc(report.periodo) + "</td><td>" + esc(report.creado) + '<small class="scm-cm-source">' + esc(report.por) + "</small></td>" +
            "<td>" + esc((t.realizadas || 0) + " realizadas · " + (t.pendientes || 0) + " pendientes · " + (t.imprevistos || 0) + " imprevistos") + "</td>" +
            "<td>" + (sends.length ? sends.map(function (line) { return '<small class="scm-cm-source">' + esc(line) + "</small>"; }).join("") : '<span class="scm-cm-muted">Sin enviar</span>') + "</td>" +
            '<td><div class="scm-vr-row-actions">' + reportButtons(report) + "</div></td></tr>";
        }).join("") + "</tbody></table></div>";
    }

    function save() {
      if (!state.data || !actions.vacate_report_save) return;
      if (body.value.trim().length < 20) {
        setStatus("Escribe el informe antes de generarlo.", "error");
        body.focus();
        return;
      }
      saveBtn.disabled = true;
      request(actions.vacate_report_save, { year: yearSelect.value, month: monthSelect.value, body: body.value })
        .then(function (data) {
          renderHistory(data.history || []);
          var report = data.report || {};
          result.hidden = false;
          result.innerHTML = '<p><span class="material-symbols-outlined" aria-hidden="true">task_alt</span>' + esc(data.message || "Informe generado.") + "</p>" +
            '<div class="scm-vr-row-actions">' + reportButtons(report) + "</div>";
          state.edited = false;
          setStatus("");
        })
        .catch(function (error) {
          setStatus(error.message || "No se pudo generar el informe.", "error");
        })
        .then(function () {
          saveBtn.disabled = !state.data;
        });
    }

    // Popup de envío: funcionarios activos (los sugeridos por Notificaciones internas ya vienen marcados) y canales.
    function openSend(reportId) {
      var report = state.history.filter(function (item) { return String(item.id) === String(reportId); })[0];
      if (!report || !window.Swal || !actions.vacate_report_send) return;
      var people = state.staff.map(function (person) {
        var contact = [person.cargo, person.email || "sin correo", person.phone ? "WhatsApp " + person.phone : "sin celular"].filter(Boolean).join(" · ");
        return '<label class="scm-vr-person" data-search="' + esc(fold(person.name + " " + person.cargo)) + '"><input type="checkbox" value="' + esc(person.id) + '"' + (person.suggested ? " checked" : "") + ">" +
          "<span><strong>" + esc(person.name) + (person.suggested ? ' <em>Sugerido</em>' : "") + "</strong><small>" + esc(contact) + "</small></span></label>";
      }).join("");
      window.Swal.fire({
        title: "Enviar informe #" + report.id + " · " + report.periodo,
        html: '<div class="scm-vr-send">' +
          '<fieldset class="scm-vr-channels"><legend>Canales</legend><label><input type="checkbox" value="email" checked> Correo</label><label><input type="checkbox" value="whatsapp"> WhatsApp</label></fieldset>' +
          '<input type="search" class="scm-vr-search" placeholder="Buscar funcionario o cargo" data-scm-vr-search autocomplete="off">' +
          '<div class="scm-vr-people">' + (people || '<p class="scm-cm-muted">No hay funcionarios activos.</p>') + "</div>" +
          "<small>El PDF del informe va adjunto en el correo y como documento en el WhatsApp. Los marcados como sugeridos se configuran en Notificaciones internas › Contratos › Informe de cartera; puedes quitar o agregar funcionarios para este envío.</small></div>",
        width: "min(640px, 96vw)",
        showCloseButton: true,
        showCancelButton: true,
        confirmButtonText: "Enviar informe",
        cancelButtonText: "Cancelar",
        focusConfirm: false,
        customClass: { popup: "scm-cm-simi-swal" },
        didOpen: function (popup) {
          var search = popup.querySelector("[data-scm-vr-search]");
          if (search) search.addEventListener("input", function () {
            var text = fold(search.value);
            popup.querySelectorAll(".scm-vr-person").forEach(function (label) {
              label.hidden = !!text && label.getAttribute("data-search").indexOf(text) === -1;
            });
          });
        },
        preConfirm: function () {
          var popup = window.Swal.getPopup();
          var recipients = Array.prototype.map.call(popup.querySelectorAll(".scm-vr-person input:checked"), function (input) { return input.value; });
          var channels = Array.prototype.map.call(popup.querySelectorAll(".scm-vr-channels input:checked"), function (input) { return input.value; });
          if (!channels.length) {
            window.Swal.showValidationMessage("Escoge correo, WhatsApp o ambos.");
            return false;
          }
          if (!recipients.length) {
            window.Swal.showValidationMessage("Escoge al menos un funcionario.");
            return false;
          }
          return request(actions.vacate_report_send, { report_id: report.id, recipients: recipients, channels: channels })
            .catch(function (error) {
              window.Swal.showValidationMessage(error.message || "No se pudo enviar el informe.");
              return false;
            });
        },
      }).then(function (outcome) {
        if (!outcome || !outcome.isConfirmed || !outcome.value) return;
        renderHistory(outcome.value.history || state.history);
        window.Swal.fire({ icon: "success", title: "Informe enviado", text: outcome.value.message || "", confirmButtonText: "Listo" });
      });
    }

    body.addEventListener("input", function () { state.edited = true; });

    module.addEventListener("click", function (event) {
      if (event.target.closest("[data-scm-vr-load]")) { load(true); return; }
      if (event.target.closest("[data-scm-vr-save]")) { save(); return; }
      if (event.target.closest("[data-scm-vr-draft]")) {
        if (!state.data) return;
        if (state.edited && body.value.trim() && !window.confirm("¿Reemplazar lo que escribiste por el borrador con las cifras del mes?")) return;
        body.value = draftText(state.data);
        state.edited = false;
        return;
      }
      var send = event.target.closest("[data-scm-vr-send]");
      if (send) openSend(send.getAttribute("data-scm-vr-send"));
    });

    module.addEventListener("change", function (event) {
      if (event.target === yearSelect || event.target === monthSelect) {
        if (state.edited && body.value.trim() && !window.confirm("Cambiar de mes reemplaza el borrador que escribiste. ¿Continuar?")) {
          var parts = state.loadedKey.split("-");
          yearSelect.value = parts[0];
          monthSelect.value = parts[1];
          return;
        }
        state.edited = false;
        load(true);
      }
    });

    module.addEventListener("scm:load-vacate-report", function () { load(false); });
    if (panel && panel.classList.contains("active")) load(false);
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
