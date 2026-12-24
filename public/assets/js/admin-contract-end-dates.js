(function () {
  "use strict";

  // Fecha fin de contratos renovados: los popups (uno a uno y con Excel) que usan Desocupaciones › Por terminar y
  // Herramientas › Actualizar fechas fin, y el panel de esa herramienta. Guarda ContractEndDates.php con el permiso
  // contract_end_date_update.
  var MONTHS = ["Ene", "Feb", "Mar", "Abr", "May", "Jun", "Jul", "Ago", "Sep", "Oct", "Nov", "Dic"];
  var numberFormat = new Intl.NumberFormat("es-CO");

  function esc(value) {
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (char) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[char]; });
  }
  function num(value) { return numberFormat.format(Number(value) || 0); }
  function formatDate(iso) { return iso ? iso.slice(8, 10) + " " + MONTHS[Number(iso.slice(5, 7)) - 1] + " " + iso.slice(0, 4) : "Sin fecha"; }

  // La misma fecha en el próximo año que todavía no ha pasado (un contrato vencido hace años no se propone vencido).
  function suggestedEnd(iso, now) {
    if (!iso) return "";
    var today = now.getFullYear() + "-" + ("0" + (now.getMonth() + 1)).slice(-2) + "-" + ("0" + now.getDate()).slice(-2);
    var year = Number(iso.slice(0, 4)) + 1;
    var date = function () {
      var leap = (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;
      return year + (iso.slice(4) === "-02-29" && !leap ? "-02-28" : iso.slice(4));
    };
    while (date() <= today) year += 1;
    return date();
  }

  // options: request(acción, campos), action, rows() (contratos para la plantilla) y onSaved().
  function dialogs(options) {
    var request = options.request;
    var endAction = options.action;

    function saved() {
      // Cartera guarda su consulta unos minutos: se descarta para que no muestre la fecha anterior.
      try { Object.keys(window.sessionStorage).forEach(function (key) { if (key.indexOf("scm-contract-movements-") === 0) window.sessionStorage.removeItem(key); }); } catch (_error) {}
      options.onSaved();
    }

    // Un contrato renovado: su nueva fecha fin (posterior a la actual).
    function openDate(row) {
      if (!row || !window.Swal || !endAction) return;
      var nextYear = suggestedEnd(row.fin_contrato, new Date());
      window.Swal.fire({
        title: "Actualizar fecha fin · contrato " + row.contrato,
        html: '<div class="scm-cm-simi-form scm-cm-end-form"><p>Inmueble <strong>' + esc(row.inmueble || "—") + "</strong> · " + esc(row.direccion || "") + "<br>" + esc(row.arrendatario || "") + "</p>" +
          '<p class="scm-cm-end-current">Fecha fin actual: <strong>' + esc(row.fin_contrato ? formatDate(row.fin_contrato) : "sin fecha") + "</strong></p>" +
          '<label class="scm-cm-simi-obs"><span>Nueva fecha fin</span><input type="date" data-scm-cm-end-date value="' + esc(nextYear) + '"' + (row.fin_contrato ? ' min="' + esc(row.fin_contrato) + '"' : "") + "></label>" +
          '<label class="scm-cm-simi-obs"><span>Motivo (opcional)</span><textarea rows="2" maxlength="300" data-scm-cm-end-reason placeholder="Ej.: prórroga automática por 12 meses, otrosí firmado"></textarea></label>' +
          "<small>Úsalo solo si el contrato se renovó. Queda en el historial del contrato y del inmueble con la fecha anterior y la nueva.</small></div>",
        width: "min(560px, 96vw)",
        showCloseButton: true,
        showCancelButton: true,
        confirmButtonText: "Guardar nueva fecha",
        cancelButtonText: "Cancelar",
        focusConfirm: false,
        customClass: { popup: "scm-cm-simi-swal" },
        preConfirm: function () {
          var popup = window.Swal.getPopup();
          var date = popup.querySelector("[data-scm-cm-end-date]").value;
          if (!date) {
            window.Swal.showValidationMessage("Escribe la nueva fecha fin.");
            return false;
          }
          return request(endAction, { mode: "update", contract_id: row.id_contrato, fecha: date, motivo: popup.querySelector("[data-scm-cm-end-reason]").value })
            .catch(function (error) {
              window.Swal.showValidationMessage(error.message || "No se pudo actualizar la fecha fin.");
              return false;
            });
        },
      }).then(function (result) {
        if (!result.isConfirmed || !result.value) return;
        saved();
        window.Swal.fire({ icon: "success", title: result.value.message, timer: 2600, showConfirmButton: false });
      });
    }

    // Plantilla con los contratos sin aviso del detalle que se está viendo; "Nueva fecha fin" queda vacía para llenarla.
    function downloadEndTemplate() {
      var rows = options.rows();
      var text = function (value) { return '<td style="mso-number-format:\'\\@\';">' + esc(value == null ? "" : value) + "</td>"; };
      var dmy = function (iso) { return iso ? iso.slice(8, 10) + "/" + iso.slice(5, 7) + "/" + iso.slice(0, 4) : ""; };
      var html = '<html><head><meta charset="UTF-8"><style>td,th{border:1px solid #b7b7b7;padding:6px}th{background:#0f1e36;color:#fff}</style></head><body><table><thead><tr>' +
        ["Contrato", "Inmueble", "Direccion", "Arrendatario", "Fin actual", "Nueva fecha fin"].map(function (title) { return "<th>" + title + "</th>"; }).join("") + "</tr></thead><tbody>" +
        rows.map(function (row) { return "<tr>" + text(row.contrato) + text(row.inmueble) + text(row.direccion) + text(row.arrendatario) + text(dmy(row.fin_contrato)) + text("") + "</tr>"; }).join("") +
        "</tbody></table></body></html>";
      var link = document.createElement("a");
      link.href = URL.createObjectURL(new Blob(["\ufeff" + html], { type: "application/vnd.ms-excel;charset=utf-8" }));
      link.download = "actualizar-fecha-fin.xls";
      document.body.appendChild(link);
      link.click();
      setTimeout(function () { URL.revokeObjectURL(link.href); link.remove(); }, 0);
    }

    // Varios renovados con Excel: 1) subir y ver qué se actualizaría y qué no (y por qué); 2) confirmar.
    function openImport() {
      if (!window.Swal || !endAction) return;
      var checked = null;
      var previewHtml = function (data) {
        var rows = data.rows || [];
        return '<p class="scm-cm-end-count"><strong>' + esc(num(data.ok)) + "</strong> listo" + (data.ok === 1 ? "" : "s") + " para actualizar · <strong>" + esc(num(data.skipped)) + "</strong> omitido" + (data.skipped === 1 ? "" : "s") + "</p>" +
          '<div class="scm-cm-table-wrap scm-cm-end-preview"><table class="scm-cm-table"><thead><tr><th>Fila</th><th>Contrato</th><th>Arrendatario</th><th>Fin actual</th><th>Nueva fecha fin</th><th>Resultado</th></tr></thead><tbody>' +
          rows.map(function (row) {
            var ok = row.estado === "ok";
            return '<tr class="' + (ok ? "is-ok" : "is-skip") + '"><td>' + esc(row.fila) + "</td><td>" + esc(row.contrato || "—") + "</td><td>" + esc(row.arrendatario || "—") + "</td><td>" + esc(row.anterior ? formatDate(row.anterior) : "—") +
              "</td><td>" + esc(row.nueva ? formatDate(row.nueva) : row.fecha_texto || "—") + "</td><td>" + (ok ? '<span class="scm-cm-badge is-simi-ok">Se actualiza</span>' : '<span class="scm-cm-badge is-simi-bad">Omitido</span><small class="scm-cm-source">' + esc(row.motivo) + "</small>") + "</td></tr>";
          }).join("") + "</tbody></table></div>";
      };
      window.Swal.fire({
        title: "Actualizar fechas fin con Excel",
        html: '<div class="scm-cm-simi-form scm-cm-end-form">' +
          "<p>Para contratos renovados que siguen vigentes. El archivo necesita las columnas <strong>Contrato</strong> y <strong>Nueva fecha fin</strong> (día/mes/año). Los que tienen salida confirmada, no están vigentes o tendrían una fecha anterior se omiten.</p>" +
          '<button type="button" class="scm-cm-btn" data-scm-cm-end-template><span class="material-symbols-outlined" aria-hidden="true">download</span><span>Descargar plantilla con los contratos sin aviso de esta vista</span></button>' +
          '<div class="scm-cm-drop" data-scm-cm-drop tabindex="0" role="button" aria-label="Elegir el archivo de Excel">' +
          '<span class="material-symbols-outlined" aria-hidden="true">upload_file</span><strong data-scm-cm-drop-name>Arrastra aquí el Excel o haz clic para elegirlo</strong><small>.xlsx, .xls o .csv · hasta 5 MB</small>' +
          '<input type="file" accept=".xlsx,.xls,.csv" data-scm-cm-drop-input hidden></div>' +
          '<div data-scm-cm-end-preview></div>' +
          '<label class="scm-cm-simi-obs" data-scm-cm-end-reason-wrap hidden><span>Motivo (opcional, para todos)</span><textarea rows="2" maxlength="300" data-scm-cm-end-reason placeholder="Ej.: renovaciones automáticas de diciembre"></textarea></label></div>',
        width: "min(900px, 96vw)",
        showCloseButton: true,
        showCancelButton: true,
        confirmButtonText: "Revisa el archivo primero",
        cancelButtonText: "Cancelar",
        focusConfirm: false,
        customClass: { popup: "scm-cm-simi-swal" },
        didOpen: function (popup) {
          var input = popup.querySelector("[data-scm-cm-drop-input]");
          var drop = popup.querySelector("[data-scm-cm-drop]");
          var confirm = window.Swal.getConfirmButton();
          // SweetAlert habilita sus botones al terminar de abrir: se deshabilita después, hasta revisar un archivo.
          setTimeout(function () { if (!checked) confirm.disabled = true; }, 0);
          var upload = function (file) {
            if (!file) return;
            popup.querySelector("[data-scm-cm-drop-name]").textContent = file.name;
            popup.querySelector("[data-scm-cm-end-preview]").innerHTML = '<p class="scm-cm-hint">Revisando el archivo…</p>';
            checked = null;
            confirm.disabled = true;
            window.Swal.resetValidationMessage();
            request(endAction, { mode: "preview", file: file }).then(function (data) {
              checked = data;
              popup.querySelector("[data-scm-cm-end-preview]").innerHTML = previewHtml(data);
              popup.querySelector("[data-scm-cm-end-reason-wrap]").hidden = !data.ok;
              confirm.disabled = !data.ok;
              confirm.textContent = data.ok ? "Actualizar " + num(data.ok) + (data.ok === 1 ? " contrato" : " contratos") : "Nada para actualizar";
            }).catch(function (error) {
              popup.querySelector("[data-scm-cm-end-preview]").innerHTML = "";
              window.Swal.showValidationMessage(error.message || "No se pudo leer el archivo.");
            });
          };
          popup.querySelector("[data-scm-cm-end-template]").addEventListener("click", downloadEndTemplate);
          drop.addEventListener("click", function () { input.click(); });
          drop.addEventListener("keydown", function (event) { if (event.key === "Enter" || event.key === " ") { event.preventDefault(); input.click(); } });
          input.addEventListener("change", function () { upload(input.files[0]); });
          drop.addEventListener("dragover", function (event) { event.preventDefault(); drop.classList.add("is-over"); });
          drop.addEventListener("dragleave", function () { drop.classList.remove("is-over"); });
          drop.addEventListener("drop", function (event) {
            event.preventDefault();
            drop.classList.remove("is-over");
            upload(event.dataTransfer.files[0]);
          });
        },
        preConfirm: function () {
          if (!checked || !checked.ok) {
            window.Swal.showValidationMessage("Sube el Excel y revisa la vista previa antes de actualizar.");
            return false;
          }
          var rows = checked.rows.filter(function (row) { return row.estado === "ok"; }).map(function (row) { return { contrato: row.contrato, fecha: row.nueva }; });
          return request(endAction, { mode: "import", rows: JSON.stringify(rows), motivo: window.Swal.getPopup().querySelector("[data-scm-cm-end-reason]").value })
            .catch(function (error) {
              window.Swal.showValidationMessage(error.message || "No se pudieron actualizar las fechas.");
              return false;
            });
        },
      }).then(function (result) {
        if (!result.isConfirmed || !result.value) return;
        saved();
        var errors = result.value.errors || [];
        window.Swal.fire({
          icon: errors.length ? "warning" : "success",
          title: result.value.message,
          html: errors.length ? "<ul class=\"scm-cm-end-errors\">" + errors.map(function (error) { return "<li>Contrato " + esc(error.contrato) + ": " + esc(error.motivo) + "</li>"; }).join("") + "</ul>" : "",
        });
      });
    }

    return { openDate: openDate, openImport: openImport };
  }

  window.SCMContractEndDates = { dialogs: dialogs, suggestedEnd: suggestedEnd };

  var FILTERS = { revisar: "Por revisar", proximas: "Terminan en 60 días", todos: "Todos los vigentes" };
  var STATES = {
    vencida: { label: "Vencida", tone: "is-simi-bad", hint: "Sigue vigente: si se renovó, actualízala." },
    sin_fecha: { label: "Sin fecha", tone: "is-simi-bad", hint: "Escribe hasta cuándo va el contrato." },
    proxima: { label: "Termina pronto", tone: "is-por_recibir", hint: "Actualízala cuando se confirme la renovación." },
    salida: { label: "Sale", tone: "is-muted", hint: "" },
    ok: { label: "Al día", tone: "is-simi-ok", hint: "" },
  };
  var PAGE = 50;

  function fold(value) { return String(value == null ? "" : value).toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, ""); }

  function initTool(tool) {
    var app = document.getElementById("scm-app");
    var search = tool.querySelector("[data-end-search]");
    var filters = tool.querySelector("[data-end-filters]");
    var list = tool.querySelector("[data-end-list]");
    var status = tool.querySelector("[data-end-status]");
    var state = { rows: null, filter: "revisar", limit: PAGE, turn: 0 };

    function runtime() {
      var core = window.SCMAdminCore;
      return (core && core.parseRuntime && core.parseRuntime(app)) || {};
    }
    function action() { return (runtime().actions || {}).contract_end_date || ""; }
    function request(name, fields) {
      var current = runtime();
      var body = new FormData();
      body.append("action", name);
      body.append("nonce", current.nonce || "");
      Object.keys(fields).forEach(function (key) { body.append(key, fields[key]); });
      return fetch(current.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" })
        .then(function (response) { return response.json().catch(function () { throw new Error("El servidor devolvió una respuesta no válida."); }); })
        .then(function (json) {
          if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudieron consultar los contratos.");
          return json.data || {};
        });
    }
    function inFilter(row, filter) {
      return filter === "todos" || (filter === "proximas" ? row.situacion === "proxima" : row.situacion === "vencida" || row.situacion === "sin_fecha");
    }
    // Al buscar se mira en todos los vigentes, no solo en el filtro marcado.
    function visible() {
      var words = fold(search.value).split(/\s+/).filter(Boolean);
      return (state.rows || []).filter(function (row) {
        if (!words.length) return inFilter(row, state.filter);
        var text = fold([row.contrato, row.inmueble, row.direccion, row.arrendatario, row.propietario].join(" "));
        return words.every(function (word) { return text.indexOf(word) >= 0; });
      });
    }
    function render() {
      if (!state.rows) return;
      var searching = search.value.trim() !== "";
      filters.innerHTML = Object.keys(FILTERS).map(function (key) {
        var active = !searching && state.filter === key;
        return '<button type="button" class="scm-cm-btn' + (active ? " scm-vr-primary" : "") + '" data-end-filter="' + key + '" aria-pressed="' + active + '">' + FILTERS[key] + " (" + num(state.rows.filter(function (row) { return inFilter(row, key); }).length) + ")</button>";
      }).join("");
      var rows = visible();
      if (!rows.length) {
        list.innerHTML = '<p class="scm-cm-hint">' + (searching ? "Ningún contrato vigente coincide con la búsqueda." : state.filter === "revisar" ? "No hay contratos vigentes con la fecha vencida o sin fecha." : "No hay contratos en esta lista.") + "</p>";
        return;
      }
      list.innerHTML = '<div class="scm-cm-table-wrap"><table class="scm-cm-table"><thead><tr><th>Contrato</th><th>Inmueble</th><th>Arrendatario</th><th>Propietario</th><th>Fecha fin</th><th>Situación</th><th></th></tr></thead><tbody>' +
        rows.slice(0, state.limit).map(function (row) {
          var info = STATES[row.situacion] || STATES.ok;
          var hint = row.situacion === "salida" ? "Salida confirmada el " + formatDate(row.salida) + " (" + row.salida_origen + ")" : info.hint;
          return "<tr><td><strong>" + esc(row.contrato) + '</strong><small class="scm-cm-source">' + esc(row.estado) + "</small></td><td>" + esc(row.inmueble || "—") + '<small class="scm-cm-source">' + esc(row.direccion) + "</small></td><td>" + esc(row.arrendatario || "—") + "</td><td>" + esc(row.propietario || "—") +
            "</td><td>" + esc(formatDate(row.fin_contrato)) + '</td><td><span class="scm-cm-badge ' + info.tone + '">' + info.label + "</span>" + (hint ? '<small class="scm-cm-source">' + esc(hint) + "</small>" : "") +
            "</td><td>" + (row.situacion === "salida" ? "" : '<button type="button" class="scm-cm-btn" data-end-update="' + esc(row.id_contrato) + '" aria-label="Actualizar la fecha fin del contrato ' + esc(row.contrato) + '">Actualizar</button>') + "</td></tr>";
        }).join("") + "</tbody></table></div>" +
        (rows.length > state.limit ? '<p class="scm-cm-hint">Se muestran ' + num(state.limit) + " de " + num(rows.length) + '. <button type="button" class="scm-cm-btn" data-end-more>Ver más</button></p>' : "");
    }
    function load() {
      var turn = ++state.turn;
      status.textContent = "Consultando contratos…";
      return request(action(), { mode: "list" }).then(function (data) {
        if (turn !== state.turn) return;
        state.rows = data.rows || [];
        status.textContent = "";
        render();
      }).catch(function (error) {
        if (turn === state.turn) status.textContent = error.message;
      });
    }
    var popups = dialogs({ request: request, action: action(), rows: function () { return visible().filter(function (row) { return row.situacion !== "salida"; }); }, onSaved: function () { document.dispatchEvent(new CustomEvent("scm:contract-end-dates-saved")); load(); } });

    tool.addEventListener("scm:load-tool", load);
    search.addEventListener("input", function () { state.limit = PAGE; render(); });
    tool.addEventListener("click", function (event) {
      var filter = event.target.closest("[data-end-filter]");
      if (filter) {
        state.filter = filter.getAttribute("data-end-filter");
        state.limit = PAGE;
        search.value = "";
        render();
        return;
      }
      if (event.target.closest("[data-end-more]")) { state.limit += PAGE; render(); return; }
      if (event.target.closest("[data-end-import]")) { popups.openImport(); return; }
      var update = event.target.closest("[data-end-update]");
      if (update) popups.openDate(state.rows.find(function (row) { return row.id_contrato === update.getAttribute("data-end-update"); }));
    });
    // Abierta directamente por su enlace: el panel ya está activo antes de cargar este archivo.
    var panel = tool.closest(".scm-tab-panel");
    if (panel && panel.classList.contains("active")) load();
  }

  document.querySelectorAll('[data-scm-tool="end-dates"]').forEach(initTool);
})();
