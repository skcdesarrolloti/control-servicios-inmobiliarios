(function () {
  "use strict";

  // Herramientas del encabezado (src/Modules/Tools/ToolsView.php):
  // - Calculadora de mercado: estadística del precio por m² de la tabla de inmuebles.
  // - Calculadora de aseo: cotización por m², jornada, distancia y dificultad; su configuración va en el encabezado.
  // - Generar PSE: sube el Excel de facturación al servidor, que arma los dos .txt y los guarda en el archivador.
  // - Calculadora de mora: copia de herramientas/cal-mora/assets/js/app.js; el cálculo y la tasa SFC se piden
  //   al servidor y el Excel y los PDF se resuelven en el navegador (SheetJS y jsPDF, mismas versiones).
  var LIBS = {
    xlsx: "https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js",
    jspdf: "https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js",
    autotable: "https://cdn.jsdelivr.net/npm/jspdf-autotable@3.8.2/dist/jspdf.plugin.autotable.min.js",
  };
  var scriptLoads = {};

  function loadScript(url) {
    if (!scriptLoads[url]) {
      scriptLoads[url] = new Promise(function (resolve, reject) {
        var script = document.createElement("script");
        script.src = url;
        script.async = true;
        script.onload = resolve;
        script.onerror = function () {
          delete scriptLoads[url];
          reject(new Error("No se pudo cargar una librería necesaria. Revisa la conexión e intenta de nuevo."));
        };
        document.head.appendChild(script);
      });
    }
    return scriptLoads[url];
  }

  // Modal de las herramientas (mismas clases que créditos y configuración): título, subtítulo y cuerpo HTML.
  function createToolModal(root, kicker) {
    var modal = null;
    function ensure() {
      if (modal) return modal;
      modal = document.createElement("div");
      modal.className = "scm-cia-modal";
      modal.hidden = true;
      modal.innerHTML =
        '<div class="scm-cia-modal-backdrop" data-tool-modal-close></div>' +
        '<section tabindex="-1" class="!sp-relative !sp-outline-none !sp-flex !sp-flex-col !sp-w-[min(1100px,calc(100vw-24px))] !sp-max-h-[92vh] !sp-overflow-hidden !sp-rounded-2xl !sp-bg-service-background !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-2xl !sp-font-sans" role="dialog" aria-modal="true">' +
        '<header class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-4 !sp-px-4 sm:!sp-px-6 !sp-py-4 !sp-bg-white !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200">' +
        '<div class="!sp-min-w-0"><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">' + escapeHtml(kicker) + '</p><h3 class="!sp-m-0 !sp-text-lg !sp-font-bold !sp-text-service-navy !sp-truncate" data-tool-modal-title></h3></div>' +
        '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-9 !sp-h-9 !sp-shrink-0 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-tool-modal-close aria-label="Cerrar">&times;</button></header>' +
        '<div class="!sp-flex-1 !sp-min-h-0 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6" data-tool-modal-body></div></section>';
      root.appendChild(modal);
      modal.addEventListener("click", function (event) {
        if (event.target.closest("[data-tool-modal-close]")) close();
      });
      modal.addEventListener("keydown", function (event) {
        if (event.key === "Escape") close();
      });
      return modal;
    }
    function show(title, html) {
      var box = ensure();
      box.querySelector("[data-tool-modal-title]").textContent = title;
      box.querySelector("[data-tool-modal-body]").innerHTML = html;
      box.hidden = false;
      document.body.classList.add("scm-cia-modal-open");
      box.querySelector("section").focus();
    }
    function close() {
      if (!modal) return;
      modal.hidden = true;
      document.body.classList.remove("scm-cia-modal-open");
    }
    return { show: show, close: close };
  }

  function init(root) {
    var core = window.SCMAdminCore;
    if (!core || root.dataset.toolsInit === "1") return;
    var runtime = core.parseRuntime(root);
    if (!runtime) return;
    root.dataset.toolsInit = "1";

    function request(action, data) {
      var body = data instanceof FormData ? data : new FormData();
      if (!(data instanceof FormData)) {
        Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
      }
      body.set("action", action);
      body.set("nonce", runtime.nonce || "");
      return fetch(runtime.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" });
    }

    function post(action, data) {
      return request(action, data)
        .then(function (response) {
          return response.json().catch(function () { throw new Error("El servidor devolvió una respuesta no válida."); });
        })
        .then(function (json) {
          if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la acción.");
          return json.data || {};
        });
    }

    var pse = root.querySelector('[data-scm-tool="pse"]');
    if (pse) initPse(pse, core, request, post);
    var mora = root.querySelector('[data-scm-tool="mora"]');
    if (mora) initMora(mora, post);
    var market = root.querySelector('[data-scm-tool="market"]');
    if (market) initMarket(market, post, createToolModal(root, "Ficha del inmueble"));
    var cleaning = root.querySelector('[data-scm-tool="cleaning"]');
    if (cleaning) initCleaning(cleaning, request, post);
    var duplicate = root.querySelector('[data-scm-tool="duplicate-inventory"]');
    if (duplicate) initDuplicateInventory(duplicate, post);
    var creditSimulator = root.querySelector('[data-scm-tool="credit-simulator"]');
    if (creditSimulator) initCreditSimulator(creditSimulator, core, request, post);
    initCleaningSettings(root, post);
    initQuoteFeeSettings(root, post);
    initCalendarCategorySettings(root, post);
    initClosingPolicySettings(root, post);
    // Si la página abrió directo en una herramienta, el runtime pudo pedir la carga antes de este script.
    [pse, mora, market, creditSimulator].forEach(function (module) {
      var panel = module && module.closest(".scm-tab-panel");
      if (panel && panel.classList.contains("active")) module.dispatchEvent(new CustomEvent("scm:load-tool"));
    });
  }

  // ── Generar PSE ─────────────────────────────────────────────────────────
  function initPse(module, core, request, post) {
    var form = module.querySelector("[data-pse-form]");
    var archive = module.querySelector("[data-pse-archive]");
    var result = module.querySelector("[data-pse-result]");
    var status = module.querySelector("[data-pse-status]");
    var submit = module.querySelector("[data-pse-submit]");
    var notify = typeof core.scmNotify === "function" ? core.scmNotify : function () {};
    var filter = module.querySelector("[data-pse-archive-filter]");

    function applyFilter() {
      var term = String((filter && filter.value) || "").trim().toLowerCase();
      archive.querySelectorAll("[data-pse-archive-item]").forEach(function (item) {
        var hide = term !== "" && String(item.getAttribute("data-pse-archive-item") || "").toLowerCase().indexOf(term) === -1;
        // Las filas usan !sp-flex (display con !important): ocultarlas también con prioridad.
        if (hide) item.style.setProperty("display", "none", "important");
        else item.style.removeProperty("display");
      });
    }

    function loadArchive() {
      return post("scm_tools_pse_archive", {})
        .then(function (data) {
          archive.innerHTML = data.html || "";
          applyFilter();
        })
        .catch(function (error) {
          archive.innerHTML = '<p class="!sp-m-0 !sp-p-6 !sp-text-center !sp-text-xs !sp-text-red-700">' + escapeHtml(error.message) + "</p>";
        });
    }

    function download(name, button) {
      if (button) button.disabled = true;
      request("scm_tools_pse_download", { name: name })
        .then(function (response) {
          var type = response.headers.get("Content-Type") || "";
          if (type.indexOf("application/json") !== -1) {
            return response.json().then(function (json) {
              throw new Error((json && json.data && json.data.message) || "No se pudo descargar el archivo.");
            });
          }
          if (!response.ok) throw new Error("No se pudo descargar el archivo.");
          return response.blob();
        })
        .then(function (blob) {
          var link = document.createElement("a");
          link.href = URL.createObjectURL(blob);
          link.download = name;
          document.body.appendChild(link);
          link.click();
          link.remove();
          window.setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
        })
        .catch(function (error) { notify("error", error.message, "Generar PSE"); })
        .finally(function () { if (button) button.disabled = false; });
    }

    module.addEventListener("scm:load-tool", function () {
      if (module.dataset.scmLoaded === "1") return;
      module.dataset.scmLoaded = "1";
      loadArchive();
    });
    if (filter) filter.addEventListener("input", applyFilter);

    module.addEventListener("click", function (event) {
      var refresh = event.target.closest("[data-pse-archive-refresh]");
      if (refresh) {
        loadArchive();
        return;
      }
      var file = event.target.closest("[data-pse-download]");
      if (file) download(file.getAttribute("data-pse-download") || "", file);
    });

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var missing = Array.prototype.filter.call(form.querySelectorAll("[required]"), function (input) {
        return input.type === "file" ? !input.files || !input.files.length : String(input.value || "").trim() === "";
      });
      if (missing.length) {
        missing[0].focus();
        status.textContent = "Completa las fechas, los porcentajes y el Excel antes de generar.";
        return;
      }
      submit.disabled = true;
      status.textContent = "Leyendo el Excel y generando los archivos…";
      result.innerHTML = "";
      post("scm_tools_pse_generate", new FormData(form))
        .then(function (data) {
          result.innerHTML = data.result_html || "";
          archive.innerHTML = data.archive_html || archive.innerHTML;
          applyFilter();
          status.textContent = "";
          notify("success", data.message || "Archivos PSE generados.", "Generar PSE");
        })
        .catch(function (error) {
          status.textContent = error.message;
          notify("error", error.message, "Generar PSE");
        })
        .finally(function () { submit.disabled = false; });
    });
  }

  // ── Calculadora de mora (port de cal-mora/assets/js/app.js) ────────────────
  var STATUS_TONES = {
    info: { box: "!sp-bg-slate-50 !sp-border-slate-200 !sp-text-service-navy", icon: "info" },
    success: { box: "!sp-bg-emerald-50 !sp-border-emerald-200 !sp-text-emerald-800", icon: "check_circle" },
    warn: { box: "!sp-bg-amber-50 !sp-border-amber-200 !sp-text-amber-900", icon: "warning" },
    error: { box: "!sp-bg-red-50 !sp-border-red-200 !sp-text-red-700", icon: "error" },
  };
  var CELL_INPUT = "!sp-block !sp-box-border !sp-w-full !sp-h-8 !sp-px-2 !sp-border !sp-border-solid !sp-border-slate-300 !sp-rounded-md !sp-bg-white !sp-text-service-navy !sp-text-[11px] !sp-font-sans focus:!sp-outline-none focus:!sp-ring-2 focus:!sp-ring-service-yellow";
  var CELL = "!sp-px-2 !sp-py-2 !sp-align-middle !sp-border-0 !sp-border-t !sp-border-solid !sp-border-slate-100";
  var METHOD_BADGES = {
    interes_mora: "!sp-bg-blue-50 !sp-text-blue-800 !sp-border-blue-200",
    clausula_penal: "!sp-bg-amber-50 !sp-text-amber-900 !sp-border-amber-200",
    none: "!sp-bg-slate-100 !sp-text-service-muted !sp-border-slate-200",
  };

  function initMora(module, post) {
    function el(name) {
      return module.querySelector('[data-mora="' + name + '"]');
    }

    var annualRateInput = el("annualRate");
    var globalPenaltyInput = el("globalPenaltyPct");
    var globalPaymentInput = el("globalPaymentDate");
    var clientNameInput = el("clientName");
    var clientDocumentInput = el("clientDocument");
    var clientDescriptionInput = el("clientDescription");
    var moraAnnualInput = el("moraAnnualRate");
    var moraMonthlyInput = el("moraMonthlyRate");

    var resolutionLabel = el("resolutionLabel");
    var vigenciaText = el("vigenciaText");
    var updatedAtText = el("updatedAtText");
    var resolutionLink = el("resolutionLink");
    var bulletinLink = el("bulletinLink");
    var statusBox = el("statusBox");
    var statusIcon = el("statusIcon");
    var statusText = el("statusText");

    var rowsBody = el("installmentsBody");
    var excelInput = el("excelInput");

    var kpiCapital = el("kpiCapital");
    var kpiInterest = el("kpiInterest");
    var kpiPenalty = el("kpiPenalty");
    var kpiRecommended = el("kpiRecommended");
    var chargeDescriptionText = el("chargeDescriptionText");
    var accountingEntryText = el("accountingEntryText");
    var paymentDetailText = el("paymentDetailText");
    var payBreakdownCanon = el("payBreakdownCanon");
    var payBreakdownServices = el("payBreakdownServices");
    var payBreakdownInterest = el("payBreakdownInterest");
    var payBreakdownRecargo = el("payBreakdownRecargo");
    var payBreakdownTotal = el("payBreakdownTotal");
    var payBreakdownPaid = el("payBreakdownPaid");
    var payBreakdownSaldo = el("payBreakdownSaldo");
    var applyPayTotal = el("applyPayTotal");
    var applyPayServicesTotal = el("applyPayServicesTotal");
    var applyPayInterestTotal = el("applyPayInterestTotal");
    var applyPayCanonTotal = el("applyPayCanonTotal");
    var applyPayPending = el("applyPayPending");

    var rowCounter = 0;
    var latestCalculationData = null;
    var latestSuperfinData = null;
    var pdfLogo = null;

    var currency = new Intl.NumberFormat("es-CO", {
      style: "currency",
      currency: "COP",
      minimumFractionDigits: 2,
    });

    var dateFormat = new Intl.DateTimeFormat("es-CO", {
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
      hour: "2-digit",
      minute: "2-digit",
    });

    function setStatus(message, kind) {
      var tone = STATUS_TONES[kind] || STATUS_TONES.info;
      statusText.textContent = message;
      statusIcon.textContent = tone.icon;
      Object.keys(STATUS_TONES).forEach(function (key) {
        STATUS_TONES[key].box.split(" ").forEach(function (cls) { statusBox.classList.remove(cls); });
      });
      tone.box.split(" ").forEach(function (cls) { statusBox.classList.add(cls); });
    }

    function setReadonlyRateFields() {
      var annualRate = asNumber(annualRateInput.value);
      var moraAnnual = annualRate * 1.5;
      var moraMonthly = moraAnnual / 12;
      moraAnnualInput.value = formatPercent(moraAnnual, 4);
      moraMonthlyInput.value = formatPercent(moraMonthly, 6);
    }

    function methodBadge(method) {
      var key = method === "interes_mora" || method === "clausula_penal" ? method : "none";
      var label = key === "none" ? "-" : methodLabel(method);
      return '<span class="!sp-inline-flex !sp-px-2 !sp-py-0.5 !sp-rounded-full !sp-border !sp-border-solid !sp-text-[10px] !sp-font-semibold !sp-whitespace-nowrap ' + METHOD_BADGES[key] + '">' + label + "</span>";
    }

    function addRow(data) {
      data = data || {};
      rowCounter += 1;
      var tr = document.createElement("tr");
      tr.dataset.rowId = String(rowCounter);
      var installmentType = normalizeInstallmentType(data.installment_type, data.concept);
      tr.innerHTML =
        '<td class="' + CELL + ' row-index !sp-font-semibold"></td>' +
        '<td class="' + CELL + ' !sp-min-w-[140px]"><input type="text" class="' + CELL_INPUT + ' concept" value="' + escapeHtml(data.concept == null ? "" : data.concept) + '" placeholder="Canon"></td>' +
        '<td class="' + CELL + ' !sp-min-w-[130px]"><select class="' + CELL_INPUT + ' installment-type">' +
        '<option value="canon"' + (installmentType === "canon" ? " selected" : "") + ">Canon</option>" +
        '<option value="servicios_publicos"' + (installmentType === "servicios_publicos" ? " selected" : "") + ">Servicios públicos</option>" +
        "</select></td>" +
        '<td class="' + CELL + ' !sp-min-w-[110px]"><input type="text" inputmode="decimal" autocomplete="off" class="' + CELL_INPUT + ' amount !sp-text-right" value="' + safeNum(data.amount) + '"></td>' +
        '<td class="' + CELL + ' !sp-min-w-[110px]"><input type="text" inputmode="decimal" autocomplete="off" class="' + CELL_INPUT + ' amount-paid !sp-text-right" value="' + safeNum(data.paid_amount) + '"></td>' +
        '<td class="' + CELL + ' !sp-min-w-[130px]"><input type="date" class="' + CELL_INPUT + ' due-date" value="' + safeDate(data.due_date) + '"></td>' +
        '<td class="' + CELL + ' !sp-min-w-[130px]"><input type="date" class="' + CELL_INPUT + ' pay-date" value="' + safeDate(data.payment_date) + '"></td>' +
        '<td class="' + CELL + ' !sp-min-w-[70px]"><input type="text" inputmode="decimal" autocomplete="off" class="' + CELL_INPUT + ' penalty-pct !sp-text-right" value="' + safeNum(data.penalty_percent) + '" placeholder="' + safeNum(globalPenaltyInput.value) + '"></td>' +
        '<td class="' + CELL + ' !sp-text-right out-days">0</td>' +
        '<td class="' + CELL + ' !sp-text-right out-months">0.00</td>' +
        '<td class="' + CELL + ' !sp-text-right !sp-whitespace-nowrap out-interest">' + currency.format(0) + "</td>" +
        '<td class="' + CELL + ' !sp-text-right !sp-whitespace-nowrap out-penalty">' + currency.format(0) + "</td>" +
        '<td class="' + CELL + ' !sp-text-right !sp-whitespace-nowrap !sp-font-bold out-best">' + currency.format(0) + "</td>" +
        '<td class="' + CELL + ' out-method">' + methodBadge("") + "</td>" +
        '<td class="' + CELL + ' !sp-text-center"><button type="button" class="!sp-inline-flex !sp-items-center !sp-justify-center !sp-w-8 !sp-h-8 !sp-rounded-md !sp-bg-white !sp-border !sp-border-solid !sp-border-red-200 !sp-text-red-700 !sp-cursor-pointer hover:!sp-bg-red-50 remove-row" title="Eliminar" aria-label="Eliminar fila"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">delete</span></button></td>';

      tr.querySelector(".remove-row").addEventListener("click", function () {
        tr.remove();
        updateRowIndexes();
        if (rowsBody.children.length === 0) {
          addRow();
        }
      });

      rowsBody.appendChild(tr);
      updateRowIndexes();
    }

    function updateRowIndexes() {
      Array.prototype.slice.call(rowsBody.querySelectorAll("tr")).forEach(function (row, index) {
        var idxCell = row.querySelector(".row-index");
        if (idxCell) {
          idxCell.textContent = String(index + 1);
        }
      });
    }

    function rowValue(row, selector) {
      var input = row.querySelector(selector);
      return input ? input.value : undefined;
    }

    function collectRows() {
      return Array.prototype.slice.call(rowsBody.querySelectorAll("tr")).map(function (row) {
        var concept = String(rowValue(row, ".concept") || "").trim();
        var amount = asNumber(rowValue(row, ".amount"));
        var dueDate = rowValue(row, ".due-date") || "";
        var payDate = rowValue(row, ".pay-date") || "";
        var installmentType = normalizeInstallmentType(rowValue(row, ".installment-type"), concept);
        var paidAmount = asNumber(rowValue(row, ".amount-paid"));
        var penaltyPctRaw = rowValue(row, ".penalty-pct") || "";
        var penaltyPct = penaltyPctRaw === "" ? null : asNumber(penaltyPctRaw);
        return {
          concept: concept,
          installment_type: installmentType,
          amount: amount,
          paid_amount: paidAmount,
          due_date: dueDate,
          payment_date: payDate,
          penalty_percent: penaltyPct,
        };
      });
    }

    function calculate() {
      setStatus("Calculando...", "info");
      var payload = {
        annual_effective_rate_percent: asNumber(annualRateInput.value),
        global_penalty_percent: asNumber(globalPenaltyInput.value),
        global_payment_date: globalPaymentInput.value || null,
        installments: collectRows(),
      };
      return post("scm_tools_mora_calculate", { payload: JSON.stringify(payload) })
        .then(function (data) {
          renderCalculation(data.calculation);
          setStatus("Cálculo completado.", "success");
        })
        .catch(function (error) {
          setStatus(error.message || "Error al calcular.", "error");
        });
    }

    function renderCalculation(data) {
      if (!data || !Array.isArray(data.items)) {
        return;
      }

      latestCalculationData = data;
      setReadonlyRateFields();

      var rows = Array.prototype.slice.call(rowsBody.querySelectorAll("tr"));
      data.items.forEach(function (item, index) {
        var row = rows[index];
        if (!row) {
          return;
        }
        var typeSelect = row.querySelector(".installment-type");
        if (typeSelect) {
          typeSelect.value = normalizeInstallmentType(item.installment_type, item.concept);
        }
        var paidInput = row.querySelector(".amount-paid");
        if (paidInput) {
          paidInput.value = safeNum(item.paid_amount);
        }
        setText(row, ".out-days", String(item.days_late == null ? 0 : item.days_late));
        setText(row, ".out-months", formatNumber(item.months_late == null ? 0 : item.months_late, 2));
        setText(row, ".out-interest", currency.format(item.interest_mora || 0));
        setText(row, ".out-penalty", currency.format(item.clausula_penal || 0));
        setText(row, ".out-best", currency.format(item.recommended_charge || 0));

        var methodCell = row.querySelector(".out-method");
        if (methodCell) {
          methodCell.innerHTML = methodBadge(item.recommended_method === "interes_mora" ? "interes_mora" : "clausula_penal");
        }
      });

      var summary = data.summary || {};
      kpiCapital.textContent = currency.format(summary.total_capital || 0);
      kpiInterest.textContent = currency.format(summary.total_interest_mora || 0);
      kpiPenalty.textContent = currency.format(summary.total_clausula_penal || 0);
      kpiRecommended.textContent = currency.format(summary.total_recommended_charge || 0);
      refreshNarrativeBlocks(summary, data.items);
    }

    function ensurePdfLibraries() {
      return loadScript(LIBS.jspdf).then(function () { return loadScript(LIBS.autotable); });
    }

    function generatePdfReport(mode) {
      if (!latestCalculationData || !Array.isArray(latestCalculationData.items) || latestCalculationData.items.length === 0) {
        setStatus("Primero calcula el cobro para generar el PDF.", "warn");
        return Promise.resolve();
      }
      setStatus("Preparando el PDF...", "info");
      return ensurePdfLibraries()
        .then(function () {
          if (!window.jspdf || !window.jspdf.jsPDF) {
            throw new Error("No se pudo cargar la librería de PDF.");
          }
          return buildPdf(mode);
        })
        .catch(function (error) {
          setStatus(error.message || "No se pudo generar el PDF.", "error");
        });
    }

    function buildPdf(mode) {
      var isAdmin = mode === "admin";
      var jsPDF = window.jspdf.jsPDF;
      var doc = new jsPDF({
        orientation: "landscape",
        unit: "pt",
        format: "a4",
      });

      var pageWidth = doc.internal.pageSize.getWidth();
      var pageHeight = doc.internal.pageSize.getHeight();
      var generatedAt = new Date();
      var clientName = (clientNameInput.value || "").trim();
      var clientDocument = (clientDocumentInput.value || "").trim();
      var clientDescription = (clientDescriptionInput.value || "").trim();
      var titleName = clientName || "Cliente";

      var colorLight = [249, 249, 249];

      // Encabezado con el membrete institucional de las actas del panel (antes banda oscura con el logo anterior).
      return getPdfLetterhead().then(function (letterhead) {
        var headerBottom = 20;
        if (letterhead) {
          var logoW = 360;
          var logoH = logoW * (letterhead.height / letterhead.width);
          doc.addImage(letterhead.data, "JPEG", 36, 14, logoW, logoH);
          headerBottom = 14 + logoH;
        } else {
          setStatus("No se pudo cargar el membrete para el PDF. Se generó sin membrete.", "warn");
        }

        doc.setDrawColor(245, 145, 37);
        doc.setLineWidth(1.2);
        doc.line(36, headerBottom + 6, pageWidth - 36, headerBottom + 6);
        doc.setTextColor(23, 37, 63);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(17);
        doc.text(isAdmin ? "Soporte de Cobro - Administrador" : "Soporte de Cobro - " + titleName, 36, headerBottom + 26);

        doc.setFont("helvetica", "normal");
        doc.setFontSize(9.5);
        doc.setTextColor(95, 111, 137);
        doc.text("SKC SuCasa Inmobiliaria · Fecha de emision: " + dateFormat.format(generatedAt) + " · " + (isAdmin ? "Documento interno con detalle de opciones" : "Documento para presentacion al cliente"), 36, headerBottom + 41);
        doc.setLineWidth(0.6);

        var leftX = 36;
        var gapX = 16;
        var boxW = (pageWidth - leftX * 2 - gapX) / 2;
        var boxY = headerBottom + 54;
        var boxH = isAdmin ? 104 : 132;

        doc.setDrawColor(209, 222, 244);
        doc.setFillColor(colorLight[0], colorLight[1], colorLight[2]);
        doc.roundedRect(leftX, boxY, boxW, boxH, 8, 8, "FD");
        doc.roundedRect(leftX + boxW + gapX, boxY, boxW, boxH, 8, 8, "FD");

        doc.setTextColor(23, 37, 63);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(11);
        doc.text("Soporte normativo (SFC)", leftX + 12, boxY + 18);
        doc.text(isAdmin ? "Parametros de calculo" : "Datos del cliente y calculo", leftX + boxW + gapX + 12, boxY + 18);

        var resolution = (latestSuperfinData && latestSuperfinData.resolution_label) || "No disponible";
        var vigencia = (latestSuperfinData && latestSuperfinData.vigencia_text) || "No disponible";
        var tasaEA = formatPercent(asNumber(annualRateInput.value), 4);
        var moraAnual = moraAnnualInput.value || "-";
        var moraMensual = moraMonthlyInput.value || "-";
        var penalPct = formatNumber(asNumber(globalPenaltyInput.value), 2) + "%";
        var fechaGlobal = globalPaymentInput.value ? formatDateForPdf(globalPaymentInput.value) : "No definida";

        doc.setFont("helvetica", "normal");
        doc.setFontSize(9.5);
        doc.text("Resolucion: " + resolution, leftX + 12, boxY + 38);
        doc.text("Vigencia: " + vigencia, leftX + 12, boxY + 54);
        doc.text("Fuente: " + ((latestSuperfinData && latestSuperfinData.source) || "Superintendencia Financiera de Colombia"), leftX + 12, boxY + 70);

        var rightBase = leftX + boxW + gapX + 12;
        if (isAdmin) {
          doc.text("Tasa efectiva anual: " + tasaEA, rightBase, boxY + 38);
          doc.text("Mora anual (x1.5): " + moraAnual, rightBase, boxY + 54);
          doc.text("Mora mensual: " + moraMensual, rightBase, boxY + 70);
          doc.text("% clausula penal: " + penalPct + " | Fecha global pago: " + fechaGlobal, rightBase, boxY + 86);
        } else {
          doc.text("Nombre: " + (clientName || "No definido"), rightBase, boxY + 38);
          doc.text("Cedula: " + (clientDocument || "No definida"), rightBase, boxY + 54);
          doc.text("Tasa efectiva anual: " + tasaEA, rightBase, boxY + 70);
          doc.text("Mora mensual: " + moraMensual + " | Clausula penal: " + penalPct, rightBase, boxY + 86);
          var descriptionText = clientDescription || "Sin descripcion";
          var wrappedDescription = doc.splitTextToSize("Descripcion: " + descriptionText, boxW - 24);
          doc.text(wrappedDescription.slice(0, 2), rightBase, boxY + 102);
        }

        var tableRows = latestCalculationData.items.map(function (item, index) {
          if (isAdmin) {
            return [
              index + 1,
              item.concept || "Canon " + (index + 1),
              installmentTypeLabel(item.installment_type, item.concept),
              currency.format(item.amount || 0),
              currency.format(item.paid_amount || 0),
              formatDateForPdf(item.due_date),
              formatDateForPdf(item.payment_date),
              String(item.days_late == null ? 0 : item.days_late),
              formatNumber(item.penalty_percent == null ? 0 : item.penalty_percent, 2) + "%",
              currency.format(item.interest_mora || 0),
              currency.format(item.clausula_penal || 0),
              currency.format(item.recommended_charge || 0),
              methodLabel(item.recommended_method),
            ];
          }
          return [
            index + 1,
            item.concept || "Canon " + (index + 1),
            installmentTypeLabel(item.installment_type, item.concept),
            currency.format(item.amount || 0),
            currency.format(item.paid_amount || 0),
            formatDateForPdf(item.due_date),
            formatDateForPdf(item.payment_date),
            String(item.days_late == null ? 0 : item.days_late),
            currency.format(item.recommended_charge || 0),
            methodLabel(item.recommended_method),
          ];
        });

        var tableHead = isAdmin
          ? [["#", "Concepto", "Tipo", "Valor canon", "Valor pagado", "Vencimiento", "Pago", "Dias", "% Penal", "Interes mora", "Clausula penal", "Mayor", "Metodo"]]
          : [["#", "Concepto", "Tipo", "Valor canon", "Valor pagado", "Vencimiento", "Pago", "Dias", "Mayor", "Metodo"]];

        var columnStyles = isAdmin
          ? {
            0: { halign: "center", cellWidth: 24 },
            1: { cellWidth: 86 },
            2: { halign: "center", cellWidth: 56 },
            3: { halign: "right", cellWidth: 66 },
            4: { halign: "right", cellWidth: 66 },
            5: { halign: "center", cellWidth: 56 },
            6: { halign: "center", cellWidth: 56 },
            7: { halign: "right", cellWidth: 34 },
            8: { halign: "right", cellWidth: 42 },
            9: { halign: "right", cellWidth: 68 },
            10: { halign: "right", cellWidth: 68 },
            11: { halign: "right", cellWidth: 68 },
            12: { halign: "center", cellWidth: 54 },
          }
          : {
            0: { halign: "center", cellWidth: 24 },
            1: { cellWidth: 112 },
            2: { halign: "center", cellWidth: 58 },
            3: { halign: "right", cellWidth: 80 },
            4: { halign: "right", cellWidth: 80 },
            5: { halign: "center", cellWidth: 62 },
            6: { halign: "center", cellWidth: 62 },
            7: { halign: "right", cellWidth: 34 },
            8: { halign: "right", cellWidth: 86 },
            9: { halign: "center", cellWidth: 74 },
          };

        var methodColumnIndex = isAdmin ? 12 : 9;

        doc.autoTable({
          startY: boxY + boxH + 14,
          margin: { left: 36, right: 36 },
          head: tableHead,
          body: tableRows,
          theme: "grid",
          styles: {
            fontSize: 8.4,
            cellPadding: 4,
            valign: "middle",
            textColor: [25, 35, 52],
            lineColor: [225, 233, 247],
            lineWidth: 0.6,
          },
          headStyles: {
            fillColor: [245, 145, 37],
            textColor: [255, 255, 255],
            fontStyle: "bold",
          },
          columnStyles: columnStyles,
          didParseCell: function (hook) {
            if (hook.section !== "body" || hook.column.index !== methodColumnIndex) {
              return;
            }
            var raw = String(hook.cell.raw || "");
            if (raw === "Interes mora") {
              hook.cell.styles.fillColor = [255, 243, 219];
              hook.cell.styles.textColor = [138, 82, 10];
              hook.cell.styles.fontStyle = "bold";
            } else {
              hook.cell.styles.fillColor = [241, 241, 241];
              hook.cell.styles.textColor = [62, 65, 69];
              hook.cell.styles.fontStyle = "bold";
            }
          },
        });

        var y = ((doc.lastAutoTable && doc.lastAutoTable.finalY) || 250) + 16;
        if (y > pageHeight - 145) {
          doc.addPage();
          y = 40;
        }

        var summary = latestCalculationData.summary || {};
        var byType = summary.by_type || {};
        var canonSummary = byType.canon || {};
        var servicesSummary = byType.servicios_publicos || {};
        var totalCapital = Number(summary.total_capital || 0);
        var totalInterest = Number(summary.total_interest_mora || 0);
        var totalPenalty = Number(summary.total_clausula_penal || 0);
        var totalRecommended = Number(summary.total_recommended_charge || 0);
        var canonRecommended = Number(canonSummary.total_recommended_charge || 0);
        var servicesRecommended = Number(servicesSummary.total_recommended_charge || 0);
        var totalCobro = totalCapital + totalRecommended;

        var cards = isAdmin
          ? [
            { label: "Capital", value: currency.format(totalCapital), color: [244, 244, 244] },
            { label: "Interes mora", value: currency.format(totalInterest), color: [255, 243, 219] },
            { label: "Clausula penal", value: currency.format(totalPenalty), color: [255, 235, 209] },
            { label: "Total recomendado", value: currency.format(totalRecommended), color: [245, 145, 37], invert: true },
            { label: "Capital + recargo", value: currency.format(totalCobro), color: [62, 65, 69], invert: true },
          ]
          : [
            { label: "Capital", value: currency.format(totalCapital), color: [244, 244, 244] },
            { label: "Mayor canon", value: currency.format(canonRecommended), color: [255, 243, 219] },
            { label: "Mayor serv. pub.", value: currency.format(servicesRecommended), color: [255, 235, 209] },
            { label: "Total recomendado", value: currency.format(totalRecommended), color: [245, 145, 37], invert: true },
            { label: "Capital + recargo", value: currency.format(totalCobro), color: [62, 65, 69], invert: true },
          ];

        var cardGap = 8;
        var cardW = (pageWidth - 72 - cardGap * (cards.length - 1)) / cards.length;
        var cardH = 56;
        cards.forEach(function (card, i) {
          var x = 36 + i * (cardW + cardGap);
          var color = card.color || [245, 249, 255];
          doc.setFillColor(color[0], color[1], color[2]);
          doc.setDrawColor(225, 225, 225);
          doc.roundedRect(x, y, cardW, cardH, 8, 8, "FD");
          if (card.invert) {
            doc.setTextColor(255, 255, 255);
          } else {
            doc.setTextColor(42, 56, 80);
          }
          doc.setFont("helvetica", "bold");
          doc.setFontSize(9);
          doc.text(card.label, x + 10, y + 19);
          doc.setFontSize(11);
          doc.text(card.value, x + 10, y + 38);
        });

        y += cardH + 20;
        if (y > pageHeight - 160) {
          doc.addPage();
          y = 40;
        }

        var fileDate = generatedAt.toISOString().slice(0, 10);
        if (!isAdmin) {
          var breakdown = computePaymentBreakdown(summary, latestCalculationData.items);
          var paymentApp = computePaymentApplication(summary, latestCalculationData.items);
          var tableGap = 14;
          var tableW = (pageWidth - 72 - tableGap) / 2;
          var rightX = 36 + tableW + tableGap;
          var leftRows = [
            ["Valor canon", currency.format(breakdown.canon)],
            ["Servicios publicos", currency.format(breakdown.services)],
            ["Intereses de mora", currency.format(breakdown.interest)],
            ["Recargo aplicado (informativo)", currency.format(breakdown.recargo)],
            ["Total discriminado (canon + servicios + intereses)", currency.format(breakdown.total)],
            ["Total pagado", currency.format(breakdown.paid)],
            ["Saldo pendiente", currency.format(breakdown.saldo)],
          ];
          var rightRows = [
            ["Pago total", currency.format(paymentApp.paid)],
            ["Pago total de servicio", currency.format(paymentApp.afterServices)],
            ["Pago total de intereses", currency.format(paymentApp.afterInterest)],
            ["Pago total del canon", currency.format(paymentApp.canonPending)],
            ["Saldo pendiente", currency.format(paymentApp.pendingTotal)],
          ];

          doc.setTextColor(23, 37, 63);
          doc.setFont("helvetica", "bold");
          doc.setFontSize(10.5);
          doc.text("RESUMEN VISUAL VALOR A PAGAR", 36, y);
          doc.text("DISCRIMINACION DE PAGO", rightX, y);

          var tableStartY = y + 8;
          doc.autoTable({
            startY: tableStartY,
            margin: { left: 36, right: pageWidth - 36 - tableW },
            tableWidth: tableW,
            body: leftRows,
            theme: "grid",
            styles: {
              fontSize: 8.8,
              cellPadding: 4.2,
              textColor: [35, 53, 89],
              lineColor: [224, 235, 252],
              lineWidth: 0.55,
            },
            columnStyles: {
              0: { cellWidth: tableW * 0.65, fontStyle: "bold" },
              1: { cellWidth: tableW * 0.35, halign: "right", fontStyle: "bold" },
            },
            didParseCell: function (hook) {
              if (hook.section !== "body") return;
              hook.cell.styles.fillColor = [255, 255, 255];
              var isHighlight = hook.row.index === 4 || hook.row.index === leftRows.length - 1;
              if (isHighlight) {
                hook.cell.styles.fontStyle = "bold";
                hook.cell.styles.textColor = [17, 44, 96];
              }
            },
          });

          doc.autoTable({
            startY: tableStartY,
            margin: { left: rightX, right: 36 },
            tableWidth: tableW,
            body: rightRows,
            theme: "grid",
            styles: {
              fontSize: 8.8,
              cellPadding: 5,
              textColor: [35, 53, 89],
              lineColor: [224, 235, 252],
              lineWidth: 0.55,
            },
            columnStyles: {
              0: { cellWidth: tableW * 0.67, fontStyle: "bold" },
              1: { cellWidth: tableW * 0.33, halign: "right", fontStyle: "bold" },
            },
            didParseCell: function (hook) {
              if (hook.section !== "body") return;
              hook.cell.styles.fillColor = [255, 255, 255];
              if (hook.row.index === rightRows.length - 1) {
                hook.cell.styles.fontStyle = "bold";
                hook.cell.styles.textColor = [17, 44, 96];
              }
            },
          });
          doc.save("Soporte_Cobro_Cliente_" + fileDate + ".pdf");
          setStatus("PDF cliente generado y descargado correctamente.", "success");
          return;
        }

        var descriptionLines = doc.splitTextToSize(buildChargeDescription(summary, latestCalculationData.items), pageWidth - 72);
        var entryLines = doc.splitTextToSize(buildAccountingEntry(summary, latestCalculationData.items), pageWidth - 72);
        var detailLines = doc.splitTextToSize(buildPaymentDetailBreakdown(latestCalculationData.items), pageWidth - 72);

        doc.setTextColor(23, 37, 63);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(9.4);
        doc.text("Descripcion cuenta de cobro", 36, y);
        doc.setFont("helvetica", "normal");
        doc.setFontSize(8.7);
        doc.text(descriptionLines, 36, y + 13);
        y += 13 + descriptionLines.length * 11 + 6;

        if (y > pageHeight - 95) {
          doc.addPage();
          y = 40;
        }

        doc.setTextColor(23, 37, 63);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(9.4);
        doc.text("Registro contable sugerido", 36, y);
        doc.setFont("helvetica", "normal");
        doc.setFontSize(8.7);
        doc.text(entryLines, 36, y + 13);
        y += 13 + entryLines.length * 11 + 6;

        if (y > pageHeight - 95) {
          doc.addPage();
          y = 40;
        }

        doc.setTextColor(23, 37, 63);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(9.4);
        doc.text("Discriminacion detallada por canon", 36, y);
        doc.setFont("helvetica", "normal");
        doc.setFontSize(8.7);
        doc.text(detailLines, 36, y + 13);
        y += 13 + detailLines.length * 11 + 4;

        if (y > pageHeight - 60) {
          doc.addPage();
          y = 40;
        }

        doc.setTextColor(95, 111, 137);
        doc.setFont("helvetica", "normal");
        doc.setFontSize(8.6);
        doc.text("Regla aplicada por cuota: cobrar el mayor valor entre Interes de mora y Clausula penal. Formula mora: ((capital * tasa_mora_mensual) / 30) * dias.", 36, y);
        doc.text("Este documento se genera automaticamente para fines de evidencia de calculo.", 36, y + 13);

        doc.save("Soporte_Cobro_Admin_" + fileDate + ".pdf");
        setStatus("PDF admin generado y descargado correctamente.", "success");
      });
    }

    function syncSuperfin(force) {
      setStatus("Consultando Superfinanciera...", "info");
      return post("scm_tools_mora_rate", { refresh: force ? "1" : "" })
        .then(function (result) {
          var data = result.rate || {};
          latestSuperfinData = data;
          annualRateInput.value = safeNum(data.annual_effective_rate_percent);
          setReadonlyRateFields();

          resolutionLabel.textContent = data.resolution_label || "No disponible";
          vigenciaText.textContent = data.vigencia_text || "No disponible";
          updatedAtText.textContent = data.fetched_at ? formatDateTime(data.fetched_at) : "No disponible";

          applyLink(resolutionLink, data.resolution_url);
          applyLink(bulletinLink, data.bulletin_url);

          if (Array.isArray(data.warnings) && data.warnings.length > 0) {
            setStatus("Actualizado con observaciones: " + data.warnings[0], "warn");
          } else {
            setStatus("Resolución y tasa actualizadas correctamente.", "success");
          }
        })
        .catch(function (error) {
          setStatus(error.message || "Error consultando la SFC.", "error");
        });
    }

    function applyLink(anchor, href) {
      if (!anchor) return;
      if (typeof href === "string" && href.trim() !== "") {
        anchor.href = href;
        anchor.setAttribute("aria-disabled", "false");
        anchor.removeAttribute("tabindex");
      } else {
        anchor.href = "#";
        anchor.setAttribute("aria-disabled", "true");
        anchor.setAttribute("tabindex", "-1");
      }
    }

    function importExcelFile(file) {
      if (!file) return;
      setStatus("Leyendo archivo Excel...", "info");
      loadScript(LIBS.xlsx)
        .then(function () {
          return new Promise(function (resolve, reject) {
            var reader = new FileReader();
            reader.onload = function (event) { resolve(event.target && event.target.result); };
            reader.onerror = function () { reject(new Error("No se pudo leer el archivo.")); };
            reader.readAsArrayBuffer(file);
          });
        })
        .then(function (data) {
          var wb = XLSX.read(data, { type: "array", cellDates: true });
          var specialized = mapRowsFromSuperintendenciaTemplate(wb);
          var parsed = specialized.rows;
          var source = specialized.source;

          if (parsed.length === 0) {
            var sheetName = wb.SheetNames[0];
            var ws = wb.Sheets[sheetName];
            var rows = XLSX.utils.sheet_to_json(ws, { defval: "", raw: true });
            parsed = mapRowsFromExcel(rows);
            source = "hoja tabular";
          }

          if (parsed.length === 0) {
            throw new Error("No se encontraron filas válidas para cargar.");
          }
          rowsBody.innerHTML = "";
          parsed.forEach(function (row) { addRow(row); });
          setStatus("Se importaron " + parsed.length + " cánones desde Excel (" + source + ").", "success");
        })
        .catch(function (error) {
          setStatus(error.message || "No se pudo importar el Excel.", "error");
        })
        .finally(function () {
          excelInput.value = "";
        });
    }

    function mapRowsFromSuperintendenciaTemplate(wb) {
      if (!wb || !Array.isArray(wb.SheetNames)) {
        return { rows: [], source: "" };
      }

      var names = wb.SheetNames;
      var hasTemplate = names.indexOf("Calculos Interes") !== -1 && names.indexOf("Claus. Penal Arriendos") !== -1;

      if (!hasTemplate) {
        return { rows: [], source: "" };
      }

      var clauseSheet = wb.Sheets["Claus. Penal Arriendos"];
      var globalPenalty = normalizePenaltyPercent(parseExcelNumber(readCellValue(clauseSheet, "F4")));

      var candidateSheets = ["Calculos Interes (2)", "Calculos Interes", "Claus. Penal Arriendos"];

      var parsedRows = [];
      candidateSheets.forEach(function (sheetName) {
        var ws = wb.Sheets[sheetName];
        if (!ws) return;

        var amount = parseExcelNumber(readCellValue(ws, "J6"));
        var dueDate = parseExcelDate(readCellValue(ws, "D6"));
        var paymentDate = parseExcelDate(readCellValue(ws, "D7"));

        var penaltyRaw = null;
        if (sheetName === "Claus. Penal Arriendos") {
          penaltyRaw = parseExcelNumber(readCellValue(ws, "F4"));
        } else {
          penaltyRaw = parseExcelNumber(readCellValue(ws, "K13"));
        }
        var penaltySource = penaltyRaw != null ? penaltyRaw : globalPenalty != null ? globalPenalty : parseExcelNumber(globalPenaltyInput.value);
        var penalty = normalizePenaltyPercent(penaltySource);

        if (!amount || !dueDate) {
          return;
        }

        parsedRows.push({
          concept: "Canon (" + sheetName + ")",
          installment_type: "canon",
          amount: amount,
          paid_amount: 0,
          due_date: dueDate,
          payment_date: paymentDate,
          penalty_percent: penalty,
        });
      });

      var rows = dedupeRows(parsedRows);
      if (rows.length === 0) {
        return { rows: [], source: "" };
      }

      return {
        rows: rows,
        source: "plantilla SFC",
      };
    }

    function readCellValue(ws, address) {
      if (!ws || !address) return null;
      var cell = ws[address];
      if (!cell) return null;
      if (cell.v !== undefined && cell.v !== null) return cell.v;
      if (cell.w !== undefined && cell.w !== null) return cell.w;
      return null;
    }

    function normalizePenaltyPercent(value) {
      if (value === null || value === undefined || value === "") return null;
      var num = Number(value);
      if (!Number.isFinite(num)) return null;
      return num <= 1 ? num * 100 : num;
    }

    function dedupeRows(rows) {
      var seen = new Set();
      return rows.filter(function (row) {
        var key = [
          Number(row.amount || 0).toFixed(2),
          Number(row.paid_amount || 0).toFixed(2),
          row.due_date || "",
          row.payment_date || "",
          row.penalty_percent == null ? "" : row.penalty_percent,
          row.installment_type || "",
        ].join("|");
        if (seen.has(key)) return false;
        seen.add(key);
        return true;
      });
    }

    function mapRowsFromExcel(rows) {
      if (!Array.isArray(rows) || rows.length === 0) {
        return [];
      }

      var keys = Object.keys(rows[0] || {});
      var fieldMap = {
        amount: findKey(keys, ["canon", "valor", "capital", "monto", "cuota"]),
        due: findKey(keys, ["fecha de vencimiento", "fecha vencimiento", "vencimiento", "fecha_vencimiento"]),
        payment: findKey(keys, ["fecha de pago", "fecha pago", "pago", "fecha liquidacion", "liquidacion"]),
        concept: findKey(keys, ["concepto", "detalle", "mes", "canon"]),
        penalty: findKey(keys, ["clausula", "penal", "porcentaje", "%"]),
        type: findKey(keys, ["tipo", "categoria", "clase", "servicio"]),
        paid: findKey(keys, ["pagado", "valor pagado", "abono", "pago parcial"]),
      };

      if (!fieldMap.amount || !fieldMap.due) {
        throw new Error("El Excel debe tener columnas de valor canon y fecha de vencimiento.");
      }

      var parsed = [];
      rows.forEach(function (row, index) {
        var amount = parseExcelNumber(row[fieldMap.amount]);
        var dueDate = parseExcelDate(row[fieldMap.due]);
        if (!amount || !dueDate) {
          return;
        }

        parsed.push({
          concept: normalizeCell(row[fieldMap.concept]) || "Canon " + (index + 1),
          installment_type: normalizeInstallmentType(normalizeCell(row[fieldMap.type]), normalizeCell(row[fieldMap.concept])),
          amount: amount,
          paid_amount: parseExcelNumber(row[fieldMap.paid]) || 0,
          due_date: dueDate,
          payment_date: parseExcelDate(row[fieldMap.payment]),
          penalty_percent: parseExcelNumber(row[fieldMap.penalty]),
        });
      });

      return parsed;
    }

    function findKey(keys, aliases) {
      // «%» normaliza a vacío y coincidiría con cualquier columna.
      var normalizedAliases = aliases.map(normalizeKey).filter(Boolean);
      for (var i = 0; i < keys.length; i += 1) {
        var normalized = normalizeKey(keys[i]);
        if (normalizedAliases.some(function (a) { return normalized.indexOf(a) !== -1; })) {
          return keys[i];
        }
      }
      return null;
    }

    function normalizeKey(value) {
      return String(value || "")
        .toLowerCase()
        .normalize("NFD")
        .replace(/[̀-ͯ]/g, "")
        .replace(/[^a-z0-9]+/g, " ")
        .trim();
    }

    function normalizeCell(value) {
      if (value === null || value === undefined) return "";
      return String(value).trim();
    }

    function parseExcelNumber(value) {
      if (value === null || value === undefined || value === "") return null;
      if (typeof value === "number") return Number.isFinite(value) ? value : null;
      return parseLocaleNumber(String(value));
    }

    // Formato colombiano: punto de miles y coma decimal ("1.500.000", "1.500.000,50", "19,06", "$ 80.000").
    // Misma regla que LateFeeCalculator::num en el servidor.
    function parseLocaleNumber(text) {
      var clean = String(text).replace(/[\s$% ]/g, "");
      if (clean === "") return null;
      var lastComma = clean.lastIndexOf(",");
      var lastDot = clean.lastIndexOf(".");
      if (lastComma !== -1 && lastDot !== -1) {
        clean = lastComma > lastDot ? clean.replace(/\./g, "").replace(",", ".") : clean.replace(/,/g, "");
      } else if (lastComma !== -1) {
        clean = (clean.match(/,/g) || []).length > 1 ? clean.replace(/,/g, "") : clean.replace(",", ".");
      } else if (lastDot !== -1 && ((clean.match(/\./g) || []).length > 1 || /^-?\d{1,3}\.\d{3}$/.test(clean))) {
        clean = clean.replace(/\./g, "");
      }
      var num = Number(clean);
      return Number.isFinite(num) ? num : null;
    }

    function parseExcelDate(value) {
      if (value === null || value === undefined || value === "") return "";
      if (value instanceof Date && !Number.isNaN(value.getTime())) {
        return toIsoDate(value.getFullYear(), value.getMonth() + 1, value.getDate());
      }

      if (typeof value === "number") {
        var parsed = XLSX.SSF.parse_date_code(value);
        if (parsed && parsed.y) {
          return toIsoDate(parsed.y, parsed.m, parsed.d);
        }
      }

      var str = String(value).trim();
      var ymd = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(str);
      if (ymd) {
        return toIsoDate(Number(ymd[1]), Number(ymd[2]), Number(ymd[3]));
      }
      var dmy = /^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/.exec(str);
      if (dmy) {
        return toIsoDate(Number(dmy[3]), Number(dmy[2]), Number(dmy[1]));
      }
      return "";
    }

    function toIsoDate(y, m, d) {
      var dt = new Date(Date.UTC(y, m - 1, d));
      if (Number.isNaN(dt.getTime())) return "";
      return dt.toISOString().slice(0, 10);
    }

    function setText(scope, selector, value) {
      var node = scope.querySelector(selector);
      if (node) node.textContent = value;
    }

    function asNumber(value) {
      if (typeof value === "number") return Number.isFinite(value) ? value : 0;
      if (typeof value !== "string") return 0;
      var parsed = parseLocaleNumber(value);
      return parsed === null ? 0 : parsed;
    }

    function formatPercent(value, decimals) {
      return formatNumber(value, decimals == null ? 2 : decimals) + "%";
    }

    function formatNumber(value, decimals) {
      decimals = decimals == null ? 2 : decimals;
      return Number(value || 0).toLocaleString("es-CO", {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
      });
    }

    function formatDateTime(isoText) {
      var date = new Date(isoText);
      return Number.isNaN(date.getTime()) ? isoText : dateFormat.format(date);
    }

    function formatDateForPdf(value) {
      if (!value) return "-";
      if (typeof value !== "string") return String(value);
      var ymd = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
      if (!ymd) return value;
      return ymd[3] + "/" + ymd[2] + "/" + ymd[1];
    }

    function methodLabel(method) {
      return method === "interes_mora" ? "Interes mora" : "Clausula penal";
    }

    function buildChargeDescription(summary, items) {
      items = items || [];
      var byType = (summary && summary.by_type) || {};
      var canonCapital = Number((byType.canon && byType.canon.total_capital) || 0);
      var servicesCapital = Number((byType.servicios_publicos && byType.servicios_publicos.total_capital) || 0);
      var totalInteres = Number((summary && summary.total_interest_mora) || 0);
      var canonRecargo = Number((byType.canon && byType.canon.total_recommended_charge) || 0);
      var servicesRecargo = Number((byType.servicios_publicos && byType.servicios_publicos.total_recommended_charge) || 0);
      var totalCapital = Number((summary && summary.total_capital) || 0);
      var totalRecargo = Number((summary && summary.total_recommended_charge) || 0);
      var totalCobro = totalCapital + totalRecargo;
      var totalPagado = Array.isArray(items)
        ? items.reduce(function (acc, item) { return acc + Number((item && item.paid_amount) || 0); }, 0)
        : Number((summary && summary.total_paid_amount) || 0);
      var saldoPendiente = Math.max(0, totalCobro - totalPagado);
      var saldoFavor = Math.max(0, totalPagado - totalCobro);
      return [
        "Discriminacion del valor a pagar:",
        "Capital canon: " + currency.format(canonCapital) + ".",
        "Capital servicios publicos: " + currency.format(servicesCapital) + ".",
        "Intereses de mora calculados (informativo): " + currency.format(totalInteres) + ".",
        "Recargo recomendado canon: " + currency.format(canonRecargo) + ".",
        "Recargo recomendado servicios publicos: " + currency.format(servicesRecargo) + ".",
        "Total recargo aplicado (mayor por item): " + currency.format(totalRecargo) + ".",
        "Total cuenta de cobro (capital + recargo): " + currency.format(totalCobro) + ".",
        "Total pagado registrado: " + currency.format(totalPagado) + ".",
        "Saldo pendiente total: " + currency.format(saldoPendiente) + ".",
        "Saldo a favor total: " + currency.format(saldoFavor) + ".",
      ].join("\n");
    }

    function refreshNarrativeBlocks(summary, items) {
      refreshPaymentBreakdownTable(summary, items);
      refreshPaymentApplicationTable(summary, items);
      chargeDescriptionText.textContent = buildChargeDescription(summary, items);
      accountingEntryText.textContent = buildAccountingEntry(summary, items);
      paymentDetailText.textContent = buildPaymentDetailBreakdown(items);
    }

    function computePaymentBreakdown(summary, items) {
      var rows = Array.isArray(items) ? items : [];
      var canon = rows.reduce(function (acc, item) {
        var type = normalizeInstallmentType(item && item.installment_type, (item && item.concept) || "");
        if (type !== "canon") {
          return acc;
        }
        return acc + Number((item && item.amount) || 0);
      }, 0);
      var services = rows.reduce(function (acc, item) {
        var type = normalizeInstallmentType(item && item.installment_type, (item && item.concept) || "");
        if (type !== "servicios_publicos") {
          return acc;
        }
        return acc + Number((item && item.amount) || 0);
      }, 0);
      var interest = Number((summary && summary.total_interest_mora) || 0);
      var recargo = Number((summary && summary.total_recommended_charge) || 0);
      var total = canon + services + interest;
      var paid = rows.reduce(function (acc, item) { return acc + Number((item && item.paid_amount) || 0); }, 0);
      var saldo = Math.max(0, total - paid);
      return { canon: canon, services: services, interest: interest, recargo: recargo, total: total, paid: paid, saldo: saldo };
    }

    function refreshPaymentBreakdownTable(summary, items) {
      var breakdown = computePaymentBreakdown(summary, items);
      payBreakdownCanon.textContent = currency.format(breakdown.canon);
      payBreakdownServices.textContent = currency.format(breakdown.services);
      payBreakdownInterest.textContent = currency.format(breakdown.interest);
      payBreakdownRecargo.textContent = currency.format(breakdown.recargo);
      payBreakdownTotal.textContent = currency.format(breakdown.total);
      payBreakdownPaid.textContent = currency.format(breakdown.paid);
      payBreakdownSaldo.textContent = currency.format(breakdown.saldo);
      refreshPaymentApplicationTable(summary, items, breakdown);
    }

    function computePaymentApplication(summary, items) {
      var breakdown = computePaymentBreakdown(summary, items);
      var canon = breakdown.canon;
      var services = breakdown.services;
      var interest = breakdown.interest;
      var paid = breakdown.paid;
      var afterServices = Math.max(0, paid - services);
      var unpaidServices = Math.max(0, services - paid);
      var afterInterest = Math.max(0, afterServices - interest);
      var unpaidInterest = Math.max(0, interest - afterServices);
      var canonApplied = Math.min(canon, afterInterest);
      var canonPending = Math.max(0, canon - canonApplied);
      var pendingTotal = unpaidServices + unpaidInterest + canonPending;
      return {
        canon: canon,
        services: services,
        interest: interest,
        paid: paid,
        afterServices: afterServices,
        afterInterest: afterInterest,
        canonApplied: canonApplied,
        canonPending: canonPending,
        pendingTotal: pendingTotal,
      };
    }

    function refreshPaymentApplicationTable(summary, items, precomputedBreakdown) {
      var baseBreakdown = precomputedBreakdown || computePaymentBreakdown(summary, items);
      var data = computePaymentApplication(summary, items);
      var paid = Number(baseBreakdown.paid || 0);
      var services = Number(baseBreakdown.services || 0);
      var interest = Number(baseBreakdown.interest || 0);
      var canon = Number(baseBreakdown.canon || 0);
      var afterServices = Math.max(0, paid - services);
      var afterInterest = Math.max(0, afterServices - interest);
      var canonPending = Math.max(0, canon - Math.min(canon, afterInterest));
      var pendingTotal = Math.max(0, Math.max(0, services - paid) + Math.max(0, interest - afterServices) + canonPending);
      applyPayTotal.textContent = currency.format(paid || data.paid);
      applyPayServicesTotal.textContent = currency.format(afterServices || data.afterServices);
      applyPayInterestTotal.textContent = currency.format(afterInterest || data.afterInterest);
      applyPayCanonTotal.textContent = currency.format(canonPending || data.canonPending);
      applyPayPending.textContent = currency.format(pendingTotal || data.pendingTotal);
    }

    function syncPaidAmountsFromTable() {
      if (!latestCalculationData || !Array.isArray(latestCalculationData.items)) {
        return;
      }
      var rows = Array.prototype.slice.call(rowsBody.querySelectorAll("tr"));
      latestCalculationData.items = latestCalculationData.items.map(function (item, index) {
        var row = rows[index];
        var paidValue = row ? rowValue(row, ".amount-paid") : undefined;
        return Object.assign({}, item, { paid_amount: asNumber(paidValue) });
      });
      refreshNarrativeBlocks(latestCalculationData.summary || {}, latestCalculationData.items);
    }

    function buildAccountingEntry(summary, items) {
      items = items || [];
      var byType = (summary && summary.by_type) || {};
      var canonCapital = Number((byType.canon && byType.canon.total_capital) || 0);
      var servicesCapital = Number((byType.servicios_publicos && byType.servicios_publicos.total_capital) || 0);
      var totalRecargo = Number((summary && summary.total_recommended_charge) || 0);
      var totalCapital = Number((summary && summary.total_capital) || 0);
      var totalCuentaCobro = totalCapital + totalRecargo;
      var totalPagado = Array.isArray(items)
        ? items.reduce(function (acc, item) { return acc + Number((item && item.paid_amount) || 0); }, 0)
        : 0;
      var aplicado = Math.min(totalPagado, totalCuentaCobro);
      var saldoPendiente = Math.max(0, totalCuentaCobro - aplicado);
      var saldoFavor = Math.max(0, totalPagado - totalCuentaCobro);
      var lines = [];
      lines.push("Causacion:");
      lines.push("Debe  | Cuentas por cobrar - arrendatario | " + currency.format(totalCuentaCobro));
      if (canonCapital > 0) {
        lines.push("Haber | Ingreso por canon de arrendamiento | " + currency.format(canonCapital));
      }
      if (servicesCapital > 0) {
        lines.push("Haber | Reintegro servicios publicos | " + currency.format(servicesCapital));
      }
      if (totalRecargo > 0) {
        lines.push("Haber | Ingreso por recargo mora/clausula | " + currency.format(totalRecargo));
      }
      lines.push("Total Debe: " + currency.format(totalCuentaCobro) + " | Total Haber: " + currency.format(totalCuentaCobro));
      if (totalPagado > 0) {
        lines.push("");
        lines.push("Recaudo:");
        lines.push("Debe  | Caja/Bancos | " + currency.format(totalPagado));
        lines.push("Haber | Cuentas por cobrar - arrendatario | " + currency.format(aplicado));
        if (saldoFavor > 0) {
          lines.push("Haber | Anticipos de arrendatarios | " + currency.format(saldoFavor));
        }
        lines.push("Saldo pendiente por cobrar: " + currency.format(saldoPendiente));
      }
      return lines.join("\n");
    }

    function buildPaymentDetailBreakdown(items) {
      if (!Array.isArray(items) || items.length === 0) {
        return "Sin detalles para discriminar.";
      }
      var totals = items.reduce(function (acc, item) {
        var capital = Number((item && item.amount) || 0);
        var interest = Number((item && item.interest_mora) || 0);
        var recargo = Number((item && item.recommended_charge) || 0);
        var pagado = Number((item && item.paid_amount) || 0);
        var type = normalizeInstallmentType(item && item.installment_type, (item && item.concept) || "");
        if (type === "servicios_publicos") {
          acc.services += capital;
        } else {
          acc.canon += capital;
        }
        acc.interest += interest;
        acc.recargo += recargo;
        acc.total += capital + recargo;
        acc.paid += pagado;
        return acc;
      }, { canon: 0, services: 0, interest: 0, recargo: 0, total: 0, paid: 0 });
      var saldo = Math.max(0, totals.total - totals.paid);
      var header = [
        "Resumen discriminado valor a pagar:",
        "  Valor canon: " + currency.format(totals.canon),
        "  Servicios publicos: " + currency.format(totals.services),
        "  Intereses de mora calculados: " + currency.format(totals.interest),
        "  Recargo aplicado (mayor por item): " + currency.format(totals.recargo),
        "  Total discriminado (canon + servicios + intereses): " + currency.format(totals.canon + totals.services + totals.interest),
        "  Total cuenta de cobro (capital + recargo): " + currency.format(totals.total),
        "  Total pagado: " + currency.format(totals.paid),
        "  Saldo pendiente total: " + currency.format(saldo),
      ].join("\n");
      var detail = items.map(function (item, index) {
        var capital = Number((item && item.amount) || 0);
        var interest = Number((item && item.interest_mora) || 0);
        var penalty = Number((item && item.clausula_penal) || 0);
        var recargo = Number((item && item.recommended_charge) || 0);
        var total = capital + recargo;
        var pagado = Number((item && item.paid_amount) || 0);
        var itemSaldo = Math.max(0, total - pagado);
        var metodo = methodLabel(item && item.recommended_method);
        var concepto = (item && item.concept) || "Canon " + (index + 1);
        var tipo = installmentTypeLabel(item && item.installment_type, item && item.concept);
        return [
          index + 1 + ". " + concepto + " (" + tipo + ")",
          "  Capital: " + currency.format(capital),
          "  Interes mora: " + currency.format(interest),
          "  Clausula penal: " + currency.format(penalty),
          "  Recargo aplicado (" + metodo + "): " + currency.format(recargo),
          "  Total a pagar este canon: " + currency.format(total),
          "  Valor pagado: " + currency.format(pagado),
          "  Saldo pendiente canon: " + currency.format(itemSaldo),
        ].join("\n");
      }).join("\n\n");
      return header + "\n\n" + detail;
    }

    function normalizeInstallmentType(value, concept) {
      var raw = normalizeKey(value);
      if (raw.indexOf("servicio") !== -1 || raw.indexOf("publico") !== -1 || raw.indexOf("acueducto") !== -1 || raw.indexOf("energia") !== -1 || raw.indexOf("gas") !== -1 || /\bluz\b/.test(raw)) {
        return "servicios_publicos";
      }
      if (raw.indexOf("canon") !== -1 || raw.indexOf("arriendo") !== -1) {
        return "canon";
      }
      var conceptRaw = normalizeKey(concept || "");
      if (conceptRaw.indexOf("servicio") !== -1 || conceptRaw.indexOf("publico") !== -1 || conceptRaw.indexOf("acueducto") !== -1 || conceptRaw.indexOf("energia") !== -1 || conceptRaw.indexOf("gas") !== -1 || /\bluz\b/.test(conceptRaw)) {
        return "servicios_publicos";
      }
      return "canon";
    }

    function installmentTypeLabel(type, concept) {
      return normalizeInstallmentType(type, concept || "") === "servicios_publicos" ? "Servicios publicos" : "Canon";
    }

    // Membrete de las actas (resources/assets/membrete-sucasa-header.jpg), servido por el panel.
    function getPdfLetterhead() {
      if (pdfLogo) return Promise.resolve(pdfLogo);
      return post("scm_tools_letterhead", {})
        .then(function (data) {
          pdfLogo = data.header ? { data: data.header, width: data.width || 1131, height: data.height || 235 } : null;
          return pdfLogo;
        })
        .catch(function () { return null; });
    }

    function safeNum(value) {
      if (value === null || value === undefined || value === "") return "";
      return String(value);
    }

    function safeDate(value) {
      return typeof value === "string" ? value : "";
    }

    function bindEvents() {
      module.addEventListener("click", function (event) {
        var button = event.target.closest("[data-mora-action]");
        if (!button || !module.contains(button)) return;
        var action = button.getAttribute("data-mora-action");
        if (action === "addRow") addRow();
        if (action === "calculate") calculate();
        if (action === "pdfClient") generatePdfReport("client");
        if (action === "pdfAdmin") generatePdfReport("admin");
        if (action === "syncSuperfin") syncSuperfin(true);
        if (action === "importExcel") excelInput.click();
        if (action === "applyGlobalDate") {
          var dateValue = globalPaymentInput.value;
          if (!dateValue) {
            setStatus("Selecciona una fecha global para aplicar.", "warn");
            return;
          }
          rowsBody.querySelectorAll(".pay-date").forEach(function (input) {
            input.value = dateValue;
          });
          setStatus("Fecha global aplicada a todos los cánones.", "success");
        }
      });
      excelInput.addEventListener("change", function (event) {
        var file = event.target && event.target.files && event.target.files[0];
        importExcelFile(file);
      });
      annualRateInput.addEventListener("input", setReadonlyRateFields);
      rowsBody.addEventListener("input", function (event) {
        var target = event.target;
        if (!(target instanceof HTMLElement)) {
          return;
        }
        // El tipo sigue al concepto ("Servicio de energía" → Servicios públicos) hasta que se elija a mano.
        if (target.classList.contains("concept")) {
          var typeSelect = target.closest("tr") && target.closest("tr").querySelector(".installment-type");
          if (typeSelect && typeSelect.dataset.manual !== "1") {
            typeSelect.value = normalizeInstallmentType("", target.value);
          }
          return;
        }
        if (target.classList.contains("amount-paid")) {
          syncPaidAmountsFromTable();
        }
      });
      rowsBody.addEventListener("change", function (event) {
        var target = event.target;
        if (target instanceof HTMLElement && target.classList.contains("installment-type")) {
          target.dataset.manual = "1";
        }
      });
    }

    function bootstrap() {
      globalPaymentInput.value = new Date().toLocaleDateString("en-CA", { timeZone: "America/Bogota" });
      addRow();
      bindEvents();
      setReadonlyRateFields();
    }

    bootstrap();
    module.addEventListener("scm:load-tool", function () {
      if (module.dataset.scmLoaded === "1") return;
      module.dataset.scmLoaded = "1";
      syncSuperfin(false);
    });
  }

  // ── Calculadora de mercado (antes shortcode [calculadora_estadistica_inmuebles]) ────────────────
  // El servidor filtra la tabla de inmuebles y devuelve los valores por m²; la estadística se calcula aquí
  // para poder excluir atípicos sin volver a consultar. El listado de inmuebles solo llega con la vista completa.
  var MARKET_MODES = [
    { key: "venta", mode: "Venta", title: "Análisis de ventas", tone: "!sp-text-blue-700", accent: "!sp-border-l-blue-600", badge: "!sp-bg-blue-50 !sp-text-blue-800 !sp-border-blue-200" },
    { key: "arriendo", mode: "Arriendo", title: "Análisis de arriendos", tone: "!sp-text-emerald-700", accent: "!sp-border-l-emerald-600", badge: "!sp-bg-emerald-50 !sp-text-emerald-800 !sp-border-emerald-200" },
  ];
  var MARKET_CARD = "!sp-bg-white !sp-rounded-xl !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-card";
  var MARKET_BUTTON = "!sp-inline-flex !sp-items-center !sp-justify-center !sp-gap-1.5 !sp-px-3 !sp-py-2 !sp-rounded-lg !sp-bg-white !sp-text-service-navy !sp-border !sp-border-solid !sp-border-slate-300 !sp-text-[11px] !sp-font-semibold !sp-font-sans !sp-cursor-pointer hover:!sp-bg-slate-50 disabled:!sp-opacity-50";
  var MIN_SAMPLE = 5;

  function marketStats(values) {
    var sorted = values.slice().sort(function (a, b) { return a - b; });
    var n = sorted.length;
    var mean = sorted.reduce(function (a, b) { return a + b; }, 0) / n;
    var std = Math.sqrt(sorted.reduce(function (a, b) { return a + Math.pow(b - mean, 2); }, 0) / n);
    function quantile(q) {
      var pos = (n - 1) * q;
      var base = Math.floor(pos);
      var next = sorted[base + 1] === undefined ? sorted[base] : sorted[base + 1];
      return sorted[base] + (pos - base) * (next - sorted[base]);
    }
    return {
      n: n,
      mean: mean,
      std: std,
      median: quantile(0.5),
      p25: quantile(0.25),
      p75: quantile(0.75),
      min: sorted[0],
      max: sorted[n - 1],
      cv: mean > 0 ? (std / mean) * 100 : 0,
      upper: mean + std,
      lower: Math.max(0, mean - std),
    };
  }

  function initMarket(module, post, fichaModal) {
    var form = module.querySelector("[data-market-form]");
    var status = module.querySelector("[data-market-status]");
    var optionsStatus = module.querySelector("[data-market-options-status]");
    var results = module.querySelector("[data-market-results]");
    var tableBox = module.querySelector("[data-market-table]");
    var routeInfo = module.querySelector("[data-market-route-info]");
    var statesBox = module.querySelector("[data-market-states]");
    var submit = module.querySelector("[data-market-submit]");
    var field = function (name) { return form.querySelector('[data-market-field="' + name + '"]'); };
    var options = null;
    var state = null;
    var money = new Intl.NumberFormat("es-CO", { style: "currency", currency: "COP", maximumFractionDigits: 0 });
    var number = new Intl.NumberFormat("es-CO", { maximumFractionDigits: 2 });

    function fillSelect(select, values, first) {
      var current = select.value;
      select.innerHTML = '<option value="">' + escapeHtml(first) + "</option>" + values.map(function (value) {
        return '<option value="' + escapeHtml(value) + '">' + escapeHtml(value) + "</option>";
      }).join("");
      if (values.indexOf(current) !== -1) select.value = current;
    }

    function fillBarrios() {
      var ruta = field("ruta").value;
      var list = options.barrios.filter(function (item) { return !ruta || item.ruta === ruta; }).map(function (item) { return item.barrio; });
      fillSelect(field("barrio"), list, "Todos");
      var included = ruta ? options.rutas[ruta] || [] : [];
      routeInfo.innerHTML = included.length ? "<strong>Incluye:</strong> " + escapeHtml(included.join(", ")) : "";
      routeInfo.classList.toggle("!sp-hidden", included.length === 0);
    }

    function renderStates() {
      statesBox.innerHTML = options.estados.map(function (item) {
        return '<label class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-text-xs !sp-text-service-navy !sp-cursor-pointer"><input type="checkbox" name="estados[]" value="' + escapeHtml(item.value) + '"' + (item.default ? " checked" : "") + ' class="!sp-w-4 !sp-h-4 !sp-accent-service-navy">' + escapeHtml(item.value) + ' <span class="!sp-text-[10px] !sp-text-service-muted">(' + item.count + ")</span></label>";
      }).join("");
    }

    function loadOptions() {
      return post("scm_tools_market_options", {})
        .then(function (data) {
          options = data.options || { rutas: {}, barrios: [], tipos: [], destinaciones: [], estratos: [], estados: [] };
          fillSelect(field("ruta"), Object.keys(options.rutas), "Todas las rutas");
          fillSelect(field("tipo_inmueble"), options.tipos, "Todos");
          fillSelect(field("destinacion"), options.destinaciones, "Todos");
          fillSelect(field("estrato"), options.estratos, "Todos");
          fillBarrios();
          renderStates();
          optionsStatus.textContent = options.barrios.length + " barrios · " + Object.keys(options.rutas).length + " rutas";
        })
        .catch(function (error) { optionsStatus.textContent = error.message; });
    }

    function card(label, value, note, classes) {
      return '<div class="' + MARKET_CARD + " !sp-p-4 " + (classes || "") + '"><p class="!sp-m-0 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">' + label + '</p><p class="!sp-m-0 !sp-mt-1 !sp-text-lg !sp-font-extrabold">' + value + "</p>" + (note ? '<p class="!sp-m-0 !sp-mt-0.5 !sp-text-[10px] !sp-text-service-muted">' + note + "</p>" : "") + "</div>";
    }

    function valuesFor(mode) {
      if (!state.admin) return state[mode.key] || [];
      return state.items.filter(function (item, index) { return item.modo === mode.mode && !state.excluded[index]; }).map(function (item) { return item.m2; });
    }

    function renderResults() {
      var html = "";
      MARKET_MODES.forEach(function (mode) {
        var values = valuesFor(mode);
        if (!values.length) return;
        var s = marketStats(values);
        html += '<section class="' + MARKET_CARD + ' !sp-p-5 !sp-border-l-4 ' + mode.accent + '">' +
          '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-4"><h3 class="!sp-m-0 !sp-flex !sp-items-center !sp-gap-2 !sp-text-sm !sp-font-bold ' + mode.tone + '"><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">monitoring</span>' + mode.title + "</h3>" +
          '<span class="!sp-text-[11px] !sp-text-service-muted">Muestra: <strong class="!sp-text-service-navy">' + s.n + "</strong> inmueble(s)</span></div>" +
          (s.n < MIN_SAMPLE ? '<p class="!sp-m-0 !sp-mb-3 !sp-p-2.5 !sp-rounded-lg !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-[11px] !sp-text-amber-900">Muestra pequeña: con menos de ' + MIN_SAMPLE + " inmuebles el promedio es poco confiable. Amplía los filtros.</p>" : "") +
          '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-4 !sp-gap-3">' +
          card("Precio promedio m²", '<span class="' + mode.tone + '">' + money.format(s.mean) + "</span>") +
          card("Mediana m²", money.format(s.median), "Valor central, menos sensible a atípicos") +
          card("Límite superior", money.format(s.upper), "+1 desviación") +
          card("Límite inferior", money.format(s.lower), "−1 desviación") +
          "</div>";
        if (state.admin) {
          html += '<div class="!sp-grid !sp-grid-cols-2 md:!sp-grid-cols-4 xl:!sp-grid-cols-7 !sp-gap-3 !sp-mt-3 !sp-pt-3 !sp-border-0 !sp-border-t !sp-border-dashed !sp-border-slate-200">' +
            card("Coef. variación", number.format(s.cv) + "%", s.cv > 30 ? "Dispersión alta" : "Dispersión aceptable", "!sp-bg-slate-50") +
            card("Desviación estándar", money.format(s.std), "", "!sp-bg-slate-50") +
            card("Percentil 25", money.format(s.p25), "", "!sp-bg-slate-50") +
            card("Percentil 75", money.format(s.p75), "", "!sp-bg-slate-50") +
            card("Mínimo", money.format(s.min), "", "!sp-bg-slate-50") +
            card("Máximo", money.format(s.max), "", "!sp-bg-slate-50") +
            card("Muestra", String(s.n), "", "!sp-bg-slate-50") +
            "</div>";
        }
        html += "</section>";
      });
      if (!html) {
        html = '<div class="' + MARKET_CARD + ' !sp-p-8 !sp-text-center !sp-text-xs !sp-text-service-muted">No se encontraron inmuebles con precio y área para estos filtros.</div>';
      }
      results.innerHTML = html;
    }

    function renderTable() {
      if (!state.admin) {
        tableBox.innerHTML = "";
        return;
      }
      var order = state.items.map(function (item, index) { return index; }).sort(function (a, b) {
        var x = state.items[a];
        var y = state.items[b];
        return x.modo === y.modo ? y.m2 - x.m2 : x.modo < y.modo ? 1 : -1;
      });
      var excludedCount = Object.keys(state.excluded).filter(function (key) { return state.excluded[key]; }).length;
      var th = "!sp-px-3 !sp-py-2.5 !sp-text-left !sp-text-[9px] !sp-uppercase !sp-tracking-wide !sp-font-bold !sp-text-service-muted !sp-whitespace-nowrap";
      var td = "!sp-px-3 !sp-py-2 !sp-align-middle !sp-border-0 !sp-border-t !sp-border-solid !sp-border-slate-100";
      var rows = order.map(function (index) {
        var item = state.items[index];
        var mode = MARKET_MODES[item.modo === "Venta" ? 0 : 1];
        var off = !!state.excluded[index];
        return '<tr class="' + (off ? "!sp-opacity-40 !sp-bg-slate-50" : "!sp-bg-white") + '">' +
          '<td class="' + td + '"><input type="checkbox" class="!sp-w-4 !sp-h-4 !sp-accent-service-navy" data-market-include="' + index + '"' + (off ? "" : " checked") + ' aria-label="Incluir en el cálculo"></td>' +
          '<td class="' + td + ' !sp-font-mono !sp-text-[10px] !sp-text-service-muted">#' + item.id + (item.codigo ? "<br>" + escapeHtml(item.codigo) : "") + "</td>" +
          '<td class="' + td + ' !sp-font-semibold">' + escapeHtml(item.barrio || "-") + '<span class="!sp-block !sp-text-[10px] !sp-font-normal !sp-text-service-muted">' + escapeHtml(item.tipo) + " · " + escapeHtml(item.estado) + "</span></td>" +
          '<td class="' + td + '"><span class="!sp-inline-flex !sp-px-2 !sp-py-0.5 !sp-rounded-full !sp-border !sp-border-solid !sp-text-[10px] !sp-font-semibold ' + mode.badge + '">' + item.modo + "</span></td>" +
          '<td class="' + td + ' !sp-text-right !sp-whitespace-nowrap">' + money.format(item.precio) + "</td>" +
          '<td class="' + td + ' !sp-text-right !sp-whitespace-nowrap">' + number.format(item.area) + " m²</td>" +
          '<td class="' + td + ' !sp-text-right !sp-whitespace-nowrap !sp-font-bold">' + money.format(item.m2) + "</td>" +
          '<td class="' + td + '"><button type="button" class="' + MARKET_BUTTON + ' !sp-py-1" data-market-ficha="' + item.id + '">Ver ficha</button></td>' +
          "</tr>";
      }).join("");
      tableBox.innerHTML = '<section class="' + MARKET_CARD + ' !sp-overflow-hidden">' +
        '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-p-4 !sp-border-0 !sp-border-b !sp-border-solid !sp-border-slate-100">' +
        '<div><h3 class="!sp-m-0 !sp-text-sm !sp-font-bold">Tabla de control · Exclusión de atípicos</h3><p class="!sp-m-0 !sp-mt-0.5 !sp-text-[10px] !sp-text-service-muted">' + state.items.length + " registro(s) · " + excludedCount + " excluido(s) · Desmarca un inmueble para sacarlo del cálculo" + (state.without_area ? " · " + state.without_area + " sin área no entran" : "") + "</p></div>" +
        '<div class="!sp-flex !sp-flex-wrap !sp-gap-2"><button type="button" class="' + MARKET_BUTTON + '" data-market-outliers title="Excluye los valores fuera de 1,5 rangos intercuartiles, por venta y por arriendo"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">filter_alt_off</span>Excluir atípicos</button>' +
        '<button type="button" class="' + MARKET_BUTTON + '" data-market-restore' + (excludedCount ? "" : " disabled") + '><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">restart_alt</span>Restablecer</button>' +
        '<button type="button" class="' + MARKET_BUTTON + '" data-market-export><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">download</span>Exportar CSV</button></div></div>' +
        '<div class="!sp-max-h-[480px] !sp-overflow-auto"><table class="!sp-w-full !sp-min-w-[860px] !sp-border-collapse !sp-text-[11px]"><thead class="!sp-sticky !sp-top-0 !sp-bg-slate-50"><tr>' +
        '<th class="' + th + '">Incluir</th><th class="' + th + '">ID</th><th class="' + th + '">Barrio</th><th class="' + th + '">Modo</th><th class="' + th + ' !sp-text-right">Precio</th><th class="' + th + ' !sp-text-right">Área</th><th class="' + th + ' !sp-text-right">Valor m²</th><th class="' + th + '"></th>' +
        "</tr></thead><tbody>" + (rows || '<tr><td colspan="8" class="!sp-p-6 !sp-text-center !sp-text-service-muted">Sin datos.</td></tr>') + "</tbody></table></div></section>";
    }

    function render() {
      renderResults();
      renderTable();
    }

    function excludeOutliers() {
      MARKET_MODES.forEach(function (mode) {
        var values = valuesFor(mode);
        if (values.length < 4) return;
        var s = marketStats(values);
        var iqr = s.p75 - s.p25;
        var low = s.p25 - 1.5 * iqr;
        var high = s.p75 + 1.5 * iqr;
        state.items.forEach(function (item, index) {
          if (item.modo === mode.mode && !state.excluded[index] && (item.m2 < low || item.m2 > high)) state.excluded[index] = true;
        });
      });
      render();
    }

    function exportCsv() {
      var header = ["ID", "Codigo", "Barrio", "Tipo", "Estado", "Modo", "Precio", "Area m2", "Valor m2", "Incluido"];
      var lines = [header.join(";")].concat(state.items.map(function (item, index) {
        return [item.id, item.codigo, item.barrio, item.tipo, item.estado, item.modo, Math.round(item.precio), String(item.area).replace(".", ","), Math.round(item.m2), state.excluded[index] ? "No" : "Si"]
          .map(function (value) { return '"' + String(value == null ? "" : value).replace(/"/g, '""') + '"'; }).join(";");
      }));
      var link = document.createElement("a");
      link.href = URL.createObjectURL(new Blob(["﻿" + lines.join("\r\n")], { type: "text/csv;charset=utf-8" }));
      link.download = "calculadora-mercado-" + new Date().toISOString().slice(0, 10) + ".csv";
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var data = new FormData(form);
      if (!data.getAll("estados[]").length) {
        status.textContent = "Selecciona al menos un estado del inmueble.";
        return;
      }
      submit.disabled = true;
      status.textContent = "Procesando datos…";
      post("scm_tools_market_analyze", data)
        .then(function (response) {
          state = { admin: !!response.admin, venta: response.venta || [], arriendo: response.arriendo || [], items: response.items || [], without_area: response.without_area || 0, excluded: {} };
          status.textContent = "";
          render();
        })
        .catch(function (error) { status.textContent = error.message; })
        .finally(function () { submit.disabled = false; });
    });

    form.addEventListener("reset", function () {
      window.setTimeout(function () {
        if (!options) return;
        fillBarrios();
        renderStates();
      }, 0);
    });

    field("ruta").addEventListener("change", function () {
      field("barrio").value = "";
      fillBarrios();
    });

    module.addEventListener("change", function (event) {
      var include = event.target.closest && event.target.closest("[data-market-include]");
      if (!include || !state) return;
      state.excluded[include.getAttribute("data-market-include")] = !include.checked;
      render();
    });

    module.addEventListener("click", function (event) {
      if (!state) return;
      if (event.target.closest("[data-market-outliers]")) excludeOutliers();
      if (event.target.closest("[data-market-restore]")) {
        state.excluded = {};
        render();
      }
      if (event.target.closest("[data-market-export]")) exportCsv();
      // Ficha del panel (fotos y datos); el enlace a la web queda dentro de la ficha como "Ver inmueble en web".
      var ficha = event.target.closest("[data-market-ficha]");
      if (ficha) {
        ficha.disabled = true;
        post("scm_tools_market_property", { property_id: ficha.getAttribute("data-market-ficha") || "" })
          .then(function (data) { fichaModal.show(data.title || "Inmueble", data.html || ""); })
          .catch(function (error) { window.alert(error.message); })
          .finally(function () { ficha.disabled = false; });
      }
    });

    module.addEventListener("scm:load-tool", function () {
      if (module.dataset.scmLoaded === "1") return;
      module.dataset.scmLoaded = "1";
      loadOptions();
    });
  }

  // ── Calculadora de aseo (antes plugin "Calculadora de Aseo Universal") ─────────────────────────
  // Duplicar inventario: primero muestra qué se copia y hacia dónde; solo copia al confirmar.
  // ── Simulador de crédito ────────────────────────────────────────────────
  // El servidor calcula (misma tasa, usura y plan del liquidador); aquí se pinta y se piden el PDF y el resumen.
  function initCreditSimulator(module, core, request, post) {
    var form = module.querySelector("[data-credit-sim-form]");
    var result = module.querySelector("[data-credit-sim-result]");
    var status = module.querySelector("[data-credit-sim-status]");
    var submit = module.querySelector("[data-credit-sim-submit]");
    var copyButton = module.querySelector("[data-credit-sim-copy]");
    var pdfButton = module.querySelector("[data-credit-sim-pdf]");
    var notify = typeof core.scmNotify === "function" ? core.scmNotify : function () {};
    var money = new Intl.NumberFormat("es-CO", { style: "currency", currency: "COP", maximumFractionDigits: 0 });
    var summary = "";
    var simulated = false;
    var rateBox = module.querySelector("[data-credit-sim-rate]");
    var rateInput = form.querySelector("[name=tasa]");
    var rateEdited = false;
    var rateChecked = false;
    rateInput.addEventListener("input", function () { rateEdited = true; });

    // Al abrir la herramienta se verifica la tasa: la usura se vuelve a consultar si tiene más de un día o ya no rige.
    // Si el funcionario no cambió la tasa, se reemplaza por la vigente.
    function checkRate() {
      if (rateChecked) return;
      rateChecked = true;
      post("scm_tools_credit_rate", {})
        .then(function (data) {
          if (data.html) rateBox.innerHTML = data.html;
          if (data.rate && !rateEdited) rateInput.value = data.rate;
        })
        .catch(function () { rateChecked = false; });
    }
    module.addEventListener("scm:load-tool", checkRate);

    function percent(value) {
      return (Math.round(Number(value) * 10000) / 100).toLocaleString("es-CO", { maximumFractionDigits: 2 }) + " %";
    }

    function setReady(ready) {
      simulated = ready;
      copyButton.disabled = !ready;
      pdfButton.disabled = !ready;
    }

    function kpi(label, value, note, accent) {
      return '<div class="' + (accent ? "!sp-bg-service-navy !sp-border-service-navy" : "!sp-bg-white !sp-border-slate-200") + ' !sp-rounded-xl !sp-border !sp-border-solid !sp-p-4">' +
        '<p class="!sp-m-0 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-tracking-wide ' + (accent ? "!sp-text-service-yellow" : "!sp-text-service-muted") + '">' + label + "</p>" +
        '<p class="!sp-m-0 !sp-mt-1 !sp-text-lg !sp-font-extrabold ' + (accent ? "!sp-text-white" : "!sp-text-service-navy") + '">' + value + "</p>" +
        (note ? '<p class="!sp-m-0 !sp-mt-1 !sp-text-[10px] ' + (accent ? "!sp-text-white" : "!sp-text-service-muted") + '">' + note + "</p>" : "") + "</div>";
    }

    var TH = '!sp-px-2 !sp-py-2 !sp-text-[9px] !sp-uppercase !sp-tracking-wide !sp-font-bold !sp-text-service-muted !sp-whitespace-nowrap';
    var TD = '!sp-px-2 !sp-py-1.5 !sp-text-[11px] !sp-whitespace-nowrap !sp-border-0 !sp-border-b !sp-border-solid !sp-border-slate-100';

    function render(data) {
      var sim = data.simulation;
      var months = function (n) { return n + (Number(n) === 1 ? " mes" : " meses"); };
      var warnings = (data.warnings || []).map(function (text) {
        return '<li class="!sp-m-0">' + escapeHtml(text) + "</li>";
      }).join("");
      var compare = (data.compare || []).map(function (option) {
        var chosen = Number(option.term) === Number(sim.term);
        return '<tr class="' + (chosen ? "!sp-bg-amber-50 !sp-font-bold" : "") + '">' +
          '<td class="' + TD + ' !sp-text-left"><button type="button" class="!sp-bg-transparent !sp-border-0 !sp-p-0 !sp-text-[11px] !sp-font-semibold !sp-text-service-navy !sp-underline !sp-cursor-pointer" data-credit-sim-term="' + Number(option.term) + '">' + months(option.term) + "</button></td>" +
          '<td class="' + TD + ' !sp-text-right">' + money.format(option.payment) + "</td>" +
          '<td class="' + TD + ' !sp-text-right">' + money.format(option.total_interest) + "</td>" +
          '<td class="' + TD + ' !sp-text-right">' + money.format(option.total) + "</td></tr>";
      }).join("");
      var rows = (sim.rows || []).map(function (row) {
        return "<tr>" +
          '<td class="' + TD + ' !sp-text-left !sp-font-semibold">' + row.mes + "</td>" +
          '<td class="' + TD + ' !sp-text-left">' + escapeHtml(row.fecha_texto || "") + "</td>" +
          '<td class="' + TD + ' !sp-text-right">' + money.format(row.cuota) + "</td>" +
          '<td class="' + TD + ' !sp-text-right">' + money.format(row.interes) + "</td>" +
          '<td class="' + TD + ' !sp-text-right">' + money.format(row.abono) + "</td>" +
          '<td class="' + TD + ' !sp-text-right">' + money.format(row.saldo) + "</td></tr>";
      }).join("");
      // La explicación para decirle al cliente, con las mismas cifras de los recuadros.
      var plain = '<p class="!sp-m-0 !sp-p-3 !sp-rounded-lg !sp-bg-slate-50 !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-xs !sp-leading-relaxed !sp-text-service-navy" data-credit-sim-plain><b>En palabras sencillas:</b> por un crédito de <b>' + money.format(sim.amount) + "</b> pagaría <b>" +
        (Number(sim.term) === 1 ? "1 cuota de " : sim.term + " cuotas mensuales de ") + money.format(sim.payment) + "</b>. Al final habrá pagado <b>" + money.format(sim.total) + "</b>: los " + money.format(sim.amount) + " del crédito más " + money.format(sim.total_interest) + " de intereses.</p>";
      result.innerHTML = '<div class="!sp-space-y-4">' + plain +
        '<div class="!sp-grid !sp-grid-cols-2 lg:!sp-grid-cols-4 !sp-gap-3">' +
        kpi("Cuota mensual", money.format(sim.payment), "A " + months(sim.term), true) +
        kpi("Total intereses", money.format(sim.total_interest), "Lo que cuesta el crédito") +
        kpi("Total a pagar", money.format(sim.total), "Crédito más intereses") +
        kpi("Tasa", percent(sim.rate) + " mensual", percent(sim.effective_annual) + " al año (E.A.)") + "</div>" +
        (sim.first_due ? '<p class="!sp-m-0 !sp-text-[11px] !sp-text-service-muted">Primera cuota: <strong class="!sp-text-service-navy">' + escapeHtml(sim.first_due) + '</strong> · Última: <strong class="!sp-text-service-navy">' + escapeHtml(sim.last_due) + "</strong></p>" : "") +
        (warnings ? '<ul class="!sp-m-0 !sp-p-3 !sp-pl-6 !sp-space-y-1 !sp-rounded-lg !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-[11px] !sp-text-service-navy">' + warnings + "</ul>" : "") +
        '<div><h4 class="!sp-m-0 !sp-mb-2 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-tracking-wide">Cuota según el plazo</h4>' +
        '<div class="!sp-overflow-x-auto !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200"><table class="!sp-w-full !sp-border-collapse"><thead class="!sp-bg-slate-50"><tr>' +
        '<th class="' + TH + ' !sp-text-left">Plazo</th><th class="' + TH + ' !sp-text-right">Cuota mensual</th><th class="' + TH + ' !sp-text-right">Total intereses</th><th class="' + TH + ' !sp-text-right">Total a pagar</th></tr></thead><tbody>' + compare + "</tbody></table></div>" +
        '<p class="!sp-m-0 !sp-mt-1 !sp-text-[10px] !sp-text-service-muted">A más meses, la cuota baja, pero paga más intereses en total. Pulsa un plazo para simularlo.</p></div>' +
        '<div><h4 class="!sp-m-0 !sp-mb-2 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-tracking-wide">Plan de pagos mes a mes</h4>' +
        '<p class="!sp-m-0 !sp-mb-2 !sp-text-[10px] !sp-text-service-muted">Cada cuota paga los intereses del mes y el resto baja la deuda (abono a la deuda). El saldo es lo que le falta por pagar del crédito.</p>' +
        '<div class="!sp-overflow-x-auto !sp-max-h-[480px] !sp-overflow-y-auto !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200"><table class="!sp-w-full !sp-border-collapse"><thead class="!sp-bg-slate-50"><tr>' +
        '<th class="' + TH + ' !sp-text-left">Cuota</th><th class="' + TH + ' !sp-text-left">Vence</th><th class="' + TH + ' !sp-text-right">Valor cuota</th><th class="' + TH + ' !sp-text-right">Intereses</th><th class="' + TH + ' !sp-text-right">Abono a la deuda</th><th class="' + TH + ' !sp-text-right">Saldo</th></tr></thead><tbody>' + rows + "</tbody></table></div></div>" +
        "</div>";
    }

    function simulate() {
      submit.disabled = true;
      status.textContent = "Simulando…";
      return post("scm_tools_credit_simulate", new FormData(form))
        .then(function (data) {
          render(data);
          if (data.rate_html) rateBox.innerHTML = data.rate_html;
          summary = String(data.summary || "");
          setReady(true);
          status.textContent = "";
        })
        .catch(function (error) {
          status.textContent = error.message;
          setReady(false);
        })
        .finally(function () { submit.disabled = false; });
    }

    function copySummary() {
      if (!summary) return;
      var done = function () { notify("success", "Resumen copiado: pégalo en WhatsApp o en el correo.", "Simulador de crédito"); };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(summary).then(done).catch(fallback);
      } else {
        fallback();
      }
      function fallback() {
        var area = document.createElement("textarea");
        area.value = summary;
        area.setAttribute("readonly", "");
        area.style.position = "fixed";
        area.style.opacity = "0";
        document.body.appendChild(area);
        area.select();
        try { document.execCommand("copy"); done(); } catch (error) { status.textContent = "No se pudo copiar el resumen."; }
        area.remove();
      }
    }

    function requestPdf() {
      pdfButton.disabled = true;
      status.textContent = "Generando PDF…";
      request("scm_tools_credit_pdf", new FormData(form))
        .then(function (response) {
          var type = response.headers.get("Content-Type") || "";
          if (type.indexOf("application/json") !== -1) {
            return response.json().then(function (json) { throw new Error((json && json.data && json.data.message) || "No se pudo generar el PDF."); });
          }
          if (!response.ok) throw new Error("No se pudo generar el PDF.");
          var disposition = response.headers.get("Content-Disposition") || "";
          var match = /filename="([^"]+)"/.exec(disposition);
          return response.blob().then(function (blob) { return { blob: blob, name: match ? match[1] : "simulacion-credito.pdf" }; });
        })
        .then(function (file) {
          var link = document.createElement("a");
          link.href = URL.createObjectURL(file.blob);
          link.download = file.name;
          document.body.appendChild(link);
          link.click();
          link.remove();
          window.setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
          status.textContent = "";
        })
        .catch(function (error) { status.textContent = error.message; })
        .finally(function () { pdfButton.disabled = !simulated; });
    }

    // Valor con separador de miles mientras se escribe.
    var amount = form.querySelector("[data-credit-sim-money]");
    amount.addEventListener("input", function () {
      var digits = amount.value.replace(/\D+/g, "");
      amount.value = digits ? Number(digits).toLocaleString("es-CO") : "";
    });
    // Si cambian los datos después de simular, el resumen y el PDF quedarían desactualizados.
    form.addEventListener("input", function () {
      if (!simulated) return;
      setReady(false);
      status.textContent = "Cambiaste los datos: simula de nuevo para copiar el resumen o generar el PDF.";
    });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      simulate();
    });
    module.addEventListener("click", function (event) {
      var term = event.target.closest("[data-credit-sim-term]");
      if (term) {
        form.elements.plazo.value = term.getAttribute("data-credit-sim-term");
        simulate();
        return;
      }
      if (event.target.closest("[data-credit-sim-copy]") && simulated) copySummary();
      if (event.target.closest("[data-credit-sim-pdf]") && simulated) requestPdf();
    });
  }

  function initDuplicateInventory(module, post) {
    var form = module.querySelector("[data-duplicate-form]");
    var status = module.querySelector("[data-duplicate-status]");
    var preview = module.querySelector("[data-duplicate-preview]");
    function say(text, error) {
      status.textContent = text || "";
      status.style.color = error ? "#b42318" : "";
    }
    function send(operation) {
      var data = new FormData(form);
      data.set("operation", operation);
      return post("scm_inventario_duplicar", data);
    }
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      if (!form.reportValidity()) return;
      say("Consultando…");
      preview.innerHTML = "";
      send("preview").then(function (result) {
        say("");
        preview.innerHTML = result.html + '<button type="button" class="scm-inv-tool" data-duplicate-confirm>Crear copia</button>';
      }).catch(function (error) { say(error.message, true); });
    });
    form.addEventListener("input", function () { preview.innerHTML = ""; });
    preview.addEventListener("click", function (event) {
      var button = event.target.closest("[data-duplicate-confirm]");
      if (!button) return;
      button.disabled = true;
      say("Copiando…");
      send("execute").then(function (result) {
        preview.innerHTML = "";
        form.reset();
        say(result.message);
      }).catch(function (error) {
        button.disabled = false;
        say(error.message, true);
      });
    });
  }

  // El cálculo y los PDF se hacen en el servidor (CleaningCalculator / CleaningQuotePdf); los costos y
  // utilidades solo llegan con el permiso de vista interna.
  function initCleaning(module, request, post) {
    var form = module.querySelector("[data-cleaning-form]");
    var result = module.querySelector("[data-cleaning-result]");
    var status = module.querySelector("[data-cleaning-status]");
    var protocol = module.querySelector("[data-cleaning-protocol]");
    var level = module.querySelector("[data-cleaning-level]");
    var submit = module.querySelector("[data-cleaning-submit]");
    var money = new Intl.NumberFormat("es-CO", { style: "currency", currency: "COP", maximumFractionDigits: 0 });
    var calculated = false;

    function toggleProtocol() {
      protocol.classList.toggle("!sp-hidden", Number(level.value) < 4);
    }

    function setPdfEnabled(enabled) {
      module.querySelectorAll("[data-cleaning-pdf]").forEach(function (button) { button.disabled = !enabled; });
    }

    function row(label, value, classes) {
      return '<tr class="!sp-border-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0 ' + (classes || "") + '"><th class="!sp-py-2 !sp-pr-3 !sp-text-left !sp-text-xs !sp-font-medium">' + label + '</th><td class="!sp-py-2 !sp-text-right !sp-text-xs !sp-font-semibold !sp-whitespace-nowrap">' + value + "</td></tr>";
    }

    function block(title, rows, tone) {
      return '<div class="!sp-p-4 !sp-rounded-xl !sp-border !sp-border-solid ' + (tone || "!sp-bg-slate-50 !sp-border-slate-200") + '"><h4 class="!sp-m-0 !sp-mb-2 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-tracking-wide">' + title + '</h4><table class="!sp-w-full !sp-border-collapse"><tbody>' + rows + "</tbody></table></div>";
    }

    function render(data) {
      var r = data.result;
      var lines = r.cliente;
      var html = '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-3">' +
        '<div class="!sp-p-4 !sp-rounded-xl !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200"><p class="!sp-m-0 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-text-service-muted">Subtotal (sin IVA)</p><p class="!sp-m-0 !sp-mt-1 !sp-text-lg !sp-font-extrabold">' + money.format(r.base) + "</p></div>" +
        '<div class="!sp-p-4 !sp-rounded-xl !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200"><p class="!sp-m-0 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-text-service-muted">IVA</p><p class="!sp-m-0 !sp-mt-1 !sp-text-lg !sp-font-extrabold">' + money.format(r.iva) + "</p></div>" +
        '<div class="!sp-p-4 !sp-rounded-xl !sp-bg-service-navy"><p class="!sp-m-0 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-text-service-yellow">Total cliente</p><p class="!sp-m-0 !sp-mt-1 !sp-text-lg !sp-font-extrabold !sp-text-white">' + money.format(r.total) + "</p></div></div>" +
        '<div class="!sp-grid !sp-grid-cols-1 lg:!sp-grid-cols-2 !sp-gap-3">' +
        block("Lo que ve el cliente", row("Servicio de limpieza", money.format(lines.servicio)) + row("Transporte", money.format(lines.transporte)) + row("Insumos profesionales", money.format(lines.insumos)) + row("Subtotal", money.format(r.base), "!sp-font-bold") + row("IVA", money.format(r.iva)) + row("Total a pagar", money.format(r.total), "!sp-font-bold"));
      if (data.internal) {
        html += block("Costos y márgenes", row("Mano de obra (" + String(r.horas).replace(".", ",") + " h)", money.format(r.mano_obra)) + row("Transporte", money.format(r.transporte)) + row("Insumos", money.format(r.insumos)) + row("Costo directo", money.format(r.costo_directo), "!sp-font-bold") + row("Precio contratista", money.format(r.precio_contratista)) + row("Utilidad inmobiliaria", money.format(r.utilidad_inmobiliaria), "!sp-text-emerald-800"), "!sp-bg-white !sp-border-slate-200") +
          "</div>" +
          block(r.input.trabajador === "contratista" ? "Costos reales contratista" : "Utilidad real (funcionario)", row("Costo mano de obra real", money.format(r.real_mano_obra)) + row("Auxilio de transporte real", money.format(r.real_transporte)) + row("Insumos", money.format(r.insumos)) + row("Utilidad real del servicio", money.format(r.utilidad_real), "!sp-font-bold !sp-text-emerald-800"), "!sp-bg-amber-50 !sp-border-amber-200");
      } else {
        html += "</div>";
      }
      result.innerHTML = '<div class="!sp-space-y-3">' + html + "</div>";
    }

    function requestPdf(mode, button) {
      var data = new FormData(form);
      data.append("mode", mode);
      button.disabled = true;
      status.textContent = "Generando PDF…";
      request("scm_tools_cleaning_pdf", data)
        .then(function (response) {
          var type = response.headers.get("Content-Type") || "";
          if (type.indexOf("application/json") !== -1) {
            return response.json().then(function (json) { throw new Error((json && json.data && json.data.message) || "No se pudo generar el PDF."); });
          }
          if (!response.ok) throw new Error("No se pudo generar el PDF.");
          return response.blob();
        })
        .then(function (blob) {
          var link = document.createElement("a");
          link.href = URL.createObjectURL(blob);
          link.download = "aseo-" + mode + "-" + new Date().toISOString().slice(0, 10) + ".pdf";
          document.body.appendChild(link);
          link.click();
          link.remove();
          window.setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
          status.textContent = "";
        })
        .catch(function (error) { status.textContent = error.message; })
        .finally(function () { button.disabled = false; });
    }

    level.addEventListener("change", toggleProtocol);
    // Si cambia un dato después de calcular, el PDF quedaría desactualizado: se pide calcular de nuevo.
    form.addEventListener("input", function () {
      if (!calculated) return;
      calculated = false;
      setPdfEnabled(false);
      status.textContent = "Cambiaste los datos: calcula de nuevo para generar los PDF.";
    });
    form.addEventListener("change", function (event) {
      if (event.target === level || !calculated) return;
      calculated = false;
      setPdfEnabled(false);
      status.textContent = "Cambiaste los datos: calcula de nuevo para generar los PDF.";
    });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      toggleProtocol();
      submit.disabled = true;
      status.textContent = "Calculando…";
      post("scm_tools_cleaning_calculate", new FormData(form))
        .then(function (data) {
          render(data);
          calculated = true;
          setPdfEnabled(true);
          status.textContent = "";
        })
        .catch(function (error) {
          status.textContent = error.message;
          setPdfEnabled(false);
        })
        .finally(function () { submit.disabled = false; });
    });
    module.addEventListener("click", function (event) {
      var pdf = event.target.closest("[data-cleaning-pdf]");
      if (pdf && calculated) requestPdf(pdf.getAttribute("data-cleaning-pdf"), pdf);
    });
    toggleProtocol();
  }

  // Configuración › Calculadora de aseo (menú del encabezado; se oculta sin la acción cleaning_configure).
  function initCleaningSettings(root, post) {
    var modal = null;

    function ensureModal() {
      if (modal) return modal;
      modal = document.createElement("div");
      modal.className = "scm-cia-modal";
      modal.hidden = true;
      modal.innerHTML =
        '<div class="scm-cia-modal-backdrop" data-cleaning-settings-close></div>' +
        '<section tabindex="-1" class="!sp-relative !sp-outline-none !sp-flex !sp-flex-col !sp-w-[min(1100px,calc(100vw-24px))] !sp-max-h-[92vh] !sp-overflow-hidden !sp-rounded-2xl !sp-bg-service-background !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-2xl !sp-font-sans" role="dialog" aria-modal="true" aria-labelledby="scm-cleaning-settings-title">' +
        '<header class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-4 !sp-px-4 sm:!sp-px-6 !sp-py-4 !sp-bg-white !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200">' +
        '<div><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">Configuración</p><h3 id="scm-cleaning-settings-title" class="!sp-m-0 !sp-text-lg !sp-font-bold !sp-text-service-navy">Calculadora de aseo</h3></div>' +
        '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-9 !sp-h-9 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-cleaning-settings-close aria-label="Cerrar">&times;</button></header>' +
        '<div class="!sp-flex !sp-flex-col !sp-flex-1 !sp-min-h-0" data-cleaning-settings-body></div></section>';
      root.appendChild(modal);
      modal.addEventListener("keydown", function (event) {
        if (event.key === "Escape") close();
      });
      modal.addEventListener("click", function (event) {
        if (event.target.closest("[data-cleaning-settings-close]")) {
          close();
          return;
        }
        if (event.target.closest("[data-cleaning-add-row]")) {
          var table = event.target.closest("[data-cleaning-table]");
          var template = table.querySelector("[data-cleaning-row-template]");
          table.querySelector("tbody").insertAdjacentHTML("beforeend", template.innerHTML);
          return;
        }
        var remove = event.target.closest("[data-cleaning-remove-row]");
        if (remove) remove.closest("tr").remove();
      });
      modal.addEventListener("submit", function (event) {
        var form = event.target.closest("[data-cleaning-settings-form]");
        if (!form) return;
        event.preventDefault();
        var settings = {};
        form.querySelectorAll("[data-cleaning-global]").forEach(function (input) { settings[input.name] = input.value; });
        form.querySelectorAll("[data-cleaning-table]").forEach(function (table) {
          settings[table.getAttribute("data-cleaning-table")] = Array.prototype.map.call(table.querySelectorAll("tbody [data-cleaning-row]"), function (tr) {
            var item = {};
            tr.querySelectorAll("[data-field]").forEach(function (input) { item[input.getAttribute("data-field")] = input.value; });
            return item;
          });
        });
        var statusNode = form.querySelector("[data-cleaning-settings-status]");
        statusNode.textContent = "Guardando…";
        post("scm_tools_cleaning_settings", { mode: "save", settings: JSON.stringify(settings) })
          .then(function (data) {
            show(data.html || "");
            var saved = modal.querySelector("[data-cleaning-settings-status]");
            saved.textContent = data.message || "Guardado.";
            saved.classList.add("!sp-text-emerald-700", "!sp-font-semibold");
          })
          .catch(function (error) {
            statusNode.textContent = error.message;
            statusNode.classList.add("!sp-text-red-700", "!sp-font-semibold");
          });
      });
      return modal;
    }

    function show(html) {
      var box = ensureModal();
      box.querySelector("[data-cleaning-settings-body]").innerHTML = html;
      box.hidden = false;
      document.body.classList.add("scm-cia-modal-open");
      box.querySelector("section").focus();
    }

    function close() {
      if (!modal) return;
      modal.hidden = true;
      document.body.classList.remove("scm-cia-modal-open");
    }

    document.addEventListener("click", function (event) {
      if (!event.target.closest || !event.target.closest("[data-cleaning-settings]")) return;
      event.preventDefault();
      post("scm_tools_cleaning_settings", {})
        .then(function (data) { show(data.html || ""); })
        .catch(function (error) { window.alert(error.message); });
    });
  }

  // Configuración › Configuración hoja de cierre (ClosingSheetPolicyView; se oculta sin closing_sheet_policy_configure):
  // políticas por ítem de la lista de chequeo y archivos obligatorios. «Agregar política» abre un popup con el catálogo
  // (buscar, leer completa y agregar); con permiso del Gestor organizacional, también editar o crear políticas con su
  // mismo formulario (window.scmOrgPolicies, organization-manager.js).
  function initClosingPolicySettings(root, post) {
    var modal = null;
    var picker = null;
    var catalog = [];
    var targetRow = null;
    var pick = { id: null, filter: "todas", access: null };

    function ensureModal() {
      if (modal) return modal;
      modal = document.createElement("div");
      modal.className = "scm-cia-modal";
      modal.hidden = true;
      modal.innerHTML =
        '<div class="scm-cia-modal-backdrop" data-cpp-close></div>' +
        '<section tabindex="-1" class="!sp-relative !sp-outline-none !sp-flex !sp-flex-col !sp-w-[min(1180px,calc(100vw-24px))] !sp-max-h-[92vh] !sp-overflow-hidden !sp-rounded-2xl !sp-bg-service-background !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-2xl !sp-font-sans" style="width:min(1180px,calc(100vw - 24px))" role="dialog" aria-modal="true" aria-labelledby="scm-cpp-title">' +
        '<header class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-4 !sp-px-4 sm:!sp-px-6 !sp-py-4 !sp-bg-white !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200">' +
        '<div><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">Configuración</p><h3 id="scm-cpp-title" class="!sp-m-0 !sp-text-lg !sp-font-bold !sp-text-service-navy">Configuración hoja de cierre</h3></div>' +
        '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-9 !sp-h-9 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-cpp-close aria-label="Cerrar">&times;</button></header>' +
        '<div class="!sp-flex !sp-flex-col !sp-flex-1 !sp-min-h-0" data-cpp-body></div></section>';
      root.appendChild(modal);
      modal.addEventListener("keydown", function (event) {
        if (event.key === "Escape") close();
      });
      modal.addEventListener("click", onClick);
      modal.addEventListener("input", function (event) {
        var row = event.target.closest("[data-cpp-item]");
        if (row && event.target.matches("[data-cpp-note]")) markRow(row);
      });
      modal.addEventListener("submit", onSubmit);
      return modal;
    }

    function onClick(event) {
      var target = event.target;
      if (target.closest("[data-cpp-close]")) return close();
      var tab = target.closest("[data-cpp-tab]");
      if (tab) {
        modal.querySelectorAll("[data-cpp-tab]").forEach(function (button) {
          var on = button === tab;
          button.classList.toggle("is-active", on);
          button.setAttribute("aria-selected", on ? "true" : "false");
        });
        modal.querySelectorAll("[data-cpp-panel]").forEach(function (panel) {
          panel.hidden = panel.getAttribute("data-cpp-panel") !== tab.getAttribute("data-cpp-tab");
        });
        return;
      }
      var remove = target.closest("[data-cpp-remove]");
      if (remove) {
        var row = remove.closest("[data-cpp-item]");
        remove.closest("[data-cpp-policy]").remove();
        markRow(row);
        return;
      }
      var add = target.closest("[data-cpp-pick]");
      if (add) return openPicker(add.closest("[data-cpp-item]"), null);
      var view = target.closest("[data-cpp-view]");
      if (view) openPicker(view.closest("[data-cpp-item]"), parseInt(view.closest("[data-cpp-policy]").getAttribute("data-cpp-policy"), 10));
    }

    function onSubmit(event) {
      var form = event.target.closest("[data-cpp-form]");
      if (!form) return;
      event.preventDefault();
      var rules = {};
      form.querySelectorAll("[data-cpp-item]").forEach(function (row) {
        var policies = Array.prototype.map.call(row.querySelectorAll("[data-cpp-policy]"), function (chip) { return parseInt(chip.getAttribute("data-cpp-policy"), 10); });
        var note = row.querySelector("[data-cpp-note]").value.trim();
        var states = Array.prototype.filter.call(row.querySelectorAll("[data-cpp-state]"), function (box) { return box.checked; }).map(function (box) { return box.value; });
        if ((policies.length || note) && states.length) rules[row.getAttribute("data-cpp-item")] = { policies: policies, states: states, note: note };
      });
      var files = Array.prototype.filter.call(form.querySelectorAll("[data-cpp-file]"), function (box) { return box.checked; }).map(function (box) { return box.value; });
      var statusNode = form.querySelector("[data-cpp-status]");
      statusNode.textContent = "Guardando…";
      post("scm_closing_policy_settings", { mode: "save", rules: JSON.stringify({ rules: rules, files: files }) })
        .then(function (data) {
          show(data.html || "");
          var done = modal.querySelector("[data-cpp-status]");
          done.textContent = data.message || "";
          done.classList.add("!sp-text-emerald-700", "!sp-font-semibold");
        })
        .catch(function (error) {
          statusNode.textContent = error.message;
          statusNode.classList.add("!sp-text-red-700", "!sp-font-semibold");
        });
    }

    function policy(id) {
      for (var i = 0; i < catalog.length; i += 1) if (catalog[i].id === id) return catalog[i];
      return null;
    }

    function plain(value) {
      return String(value || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");
    }

    function short(title) {
      return title.length > 48 ? title.slice(0, 47) + "…" : title;
    }

    // Versión para proveedores: por la audiencia del Gestor organizacional o, antes de migrar, por el sufijo «(Prov.)».
    function isProvider(item) {
      return item.audience === "Proveedores" || /\(\s*prov/i.test(item.title);
    }

    function assignedIds() {
      return targetRow ? Array.prototype.map.call(targetRow.querySelectorAll("[data-cpp-policy]"), function (chip) { return parseInt(chip.getAttribute("data-cpp-policy"), 10); }) : [];
    }

    function markRow(row) {
      if (!row) return;
      var active = row.querySelector("[data-cpp-policy]") || row.querySelector("[data-cpp-note]").value.trim() !== "";
      row.classList.toggle("is-active", !!active);
    }

    function addPolicy(row, id) {
      var item = policy(id);
      if (!row || !item || row.querySelector('[data-cpp-policy="' + id + '"]')) return;
      var chip = document.createElement("span");
      chip.className = "cpp-chip";
      chip.setAttribute("data-cpp-policy", String(id));
      var view = document.createElement("button");
      view.type = "button";
      view.className = "cpp-chip-view";
      view.setAttribute("data-cpp-view", "");
      view.title = "Ver la política: " + item.title;
      view.textContent = "#" + id + " · " + short(item.title);
      var remove = document.createElement("button");
      remove.type = "button";
      remove.className = "cpp-chip-x";
      remove.setAttribute("data-cpp-remove", "");
      remove.setAttribute("aria-label", "Quitar la política #" + id);
      remove.textContent = "×";
      chip.append(view, remove);
      row.querySelector("[data-cpp-chips]").appendChild(chip);
      markRow(row);
    }

    // --- Popup «Agregar política» ----------------------------------------------------------------------------
    function ensurePicker() {
      if (picker) return picker;
      picker = document.createElement("div");
      picker.className = "scm-cia-modal cpp-pk-wrap";
      picker.hidden = true;
      picker.setAttribute("data-cpp-picker", "");
      picker.innerHTML =
        '<div class="scm-cia-modal-backdrop" data-cpp-picker-close></div>' +
        '<section class="cpp-pk" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="scm-cpp-picker-title">' +
        '<header class="cpp-pk-head"><div><p>Agregar política al ítem</p><h3 id="scm-cpp-picker-title" data-cpp-picker-title></h3></div>' +
        '<button type="button" class="cpp-pk-x" data-cpp-picker-close aria-label="Cerrar">&times;</button></header>' +
        '<div class="cpp-pk-tools"><input type="search" class="cpp-pk-search" placeholder="Buscar por número, código, título o texto" aria-label="Buscar política" data-cpp-picker-search>' +
        '<div class="cpp-pk-chips" role="group" aria-label="Filtrar" data-cpp-picker-chips></div>' +
        '<button type="button" class="cpp-pk-btn is-navy" data-cpp-picker-new hidden><span class="material-symbols-outlined" aria-hidden="true">add</span>Nueva política</button></div>' +
        '<div class="cpp-pk-body"><div class="cpp-pk-list" role="listbox" aria-label="Políticas" data-cpp-picker-list></div>' +
        '<article class="cpp-pk-view" aria-live="polite" data-cpp-picker-view></article></div>' +
        '<footer class="cpp-pk-foot"><span role="status" data-cpp-picker-status></span><button type="button" class="cpp-pk-btn is-primary" data-cpp-picker-close>Listo</button></footer></section>';
      root.appendChild(picker);
      picker.addEventListener("keydown", function (event) {
        if (event.key === "Escape") { event.stopPropagation(); closePicker(); return; }
        if (!event.target.matches("[data-cpp-picker-search]")) return;
        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
          event.preventDefault();
          var ids = visible().map(function (item) { return item.id; });
          var at = ids.indexOf(pick.id) + (event.key === "ArrowDown" ? 1 : -1);
          if (ids.length) select(ids[Math.max(0, Math.min(ids.length - 1, at))], true);
        } else if (event.key === "Enter") {
          event.preventDefault();
          if (pick.id !== null) addFromPicker(pick.id);
        }
      });
      picker.addEventListener("input", function (event) {
        if (event.target.matches("[data-cpp-picker-search]")) renderPicker(true);
      });
      picker.addEventListener("click", onPickerClick);
      return picker;
    }

    function onPickerClick(event) {
      var target = event.target;
      if (target.closest("[data-cpp-picker-close]")) return closePicker();
      var chip = target.closest("[data-cpp-picker-filter]");
      if (chip) {
        pick.filter = chip.getAttribute("data-cpp-picker-filter");
        return renderPicker(true);
      }
      var item = target.closest("[data-cpp-picker-item]");
      if (item) return select(parseInt(item.getAttribute("data-cpp-picker-item"), 10), false);
      var add = target.closest("[data-cpp-picker-add]");
      if (add) return addFromPicker(parseInt(add.getAttribute("data-cpp-picker-add"), 10));
      var drop = target.closest("[data-cpp-picker-remove]");
      if (drop) {
        var id = drop.getAttribute("data-cpp-picker-remove");
        var chipEl = targetRow && targetRow.querySelector('[data-cpp-policy="' + id + '"]');
        if (chipEl) chipEl.remove();
        markRow(targetRow);
        setStatus("Se quitó la política #" + id + " de este ítem.");
        return renderPicker(false);
      }
      var bridge = window.scmOrgPolicies;
      if (!bridge) return;
      if (target.closest("[data-cpp-picker-new]")) bridge.create(onPolicySaved).catch(failed);
      var edit = target.closest("[data-cpp-picker-edit]");
      if (edit) bridge.edit(parseInt(edit.getAttribute("data-cpp-picker-edit"), 10), onPolicySaved).catch(failed);
      var detail = target.closest("[data-cpp-picker-detail]");
      if (detail) bridge.detail(parseInt(detail.getAttribute("data-cpp-picker-detail"), 10), onPolicySaved).catch(failed);
    }

    function failed(error) {
      setStatus(error && error.message ? error.message : "No se pudo abrir el formulario de políticas.", true);
    }

    function setStatus(message, isError) {
      var node = picker && picker.querySelector("[data-cpp-picker-status]");
      if (!node) return;
      node.textContent = message || "";
      node.classList.toggle("is-error", !!isError);
    }

    function openPicker(row, focusId) {
      if (!row) return;
      ensurePicker();
      targetRow = row;
      pick.id = focusId;
      pick.filter = "todas";
      var heading = picker.querySelector("[data-cpp-picker-title]");
      heading.textContent = row.querySelector(".cpp-text").textContent.trim();
      heading.title = heading.textContent;
      picker.querySelector("[data-cpp-picker-search]").value = "";
      setStatus("");
      renderPicker(focusId === null);
      picker.hidden = false;
      picker.querySelector("[data-cpp-picker-search]").focus();
      if (focusId !== null) scrollToSelected();
      // Editar y crear solo con el Gestor organizacional cargado y su permiso de gestión.
      var bridge = window.scmOrgPolicies;
      if (!pick.access && bridge && typeof bridge.access === "function") {
        bridge.access().then(function (access) { pick.access = access || {}; renderPicker(false); }).catch(function () { pick.access = {}; });
      }
    }

    function closePicker() {
      if (!picker || picker.hidden) return;
      picker.hidden = true;
      var row = targetRow;
      targetRow = null;
      if (row) {
        var button = row.querySelector("[data-cpp-pick]");
        if (button) button.focus();
      }
    }

    function filterCounts() {
      var assigned = assignedIds();
      var counts = { todas: catalog.length, asignadas: assigned.length, empleados: 0, proveedores: 0 };
      catalog.forEach(function (item) { counts[isProvider(item) ? "proveedores" : "empleados"] += 1; });
      return counts;
    }

    function visible() {
      var term = plain(picker.querySelector("[data-cpp-picker-search]").value).trim();
      var idTerm = term.replace(/^#/, "");
      var assigned = assignedIds();
      return catalog.filter(function (item) {
        if (pick.filter === "asignadas" && assigned.indexOf(item.id) === -1) return false;
        if (pick.filter === "empleados" && isProvider(item)) return false;
        if (pick.filter === "proveedores" && !isProvider(item)) return false;
        if (!term) return true;
        if (/^\d+$/.test(idTerm)) return String(item.id) === idTerm;
        return plain(item.title + " " + (item.code || "") + " " + item.text).indexOf(term) !== -1;
      });
    }

    function badge(text, tone) {
      var span = document.createElement("span");
      span.className = "cpp-pk-badge" + (tone ? " is-" + tone : "");
      span.textContent = text;
      return span;
    }

    function badges(item, assigned) {
      var out = [];
      if (assigned.indexOf(item.id) !== -1) out.push(badge("En este ítem", "on"));
      if (isProvider(item)) out.push(badge("Proveedores", "prov"));
      if (item.state && item.state !== "Vigente") out.push(badge(item.state, "off"));
      return out;
    }

    // Lista a la izquierda y lectura a la derecha. autoPick: al buscar o filtrar, se lee la primera que coincida.
    function renderPicker(autoPick) {
      if (!picker) return;
      var assigned = assignedIds();
      var counts = filterCounts();
      var chips = picker.querySelector("[data-cpp-picker-chips]");
      chips.replaceChildren();
      [["todas", "Todas"], ["asignadas", "En este ítem"], ["empleados", "Empleados"], ["proveedores", "Proveedores"]].forEach(function (f) {
        var button = document.createElement("button");
        button.type = "button";
        button.className = "cpp-pk-chip";
        button.setAttribute("data-cpp-picker-filter", f[0]);
        button.setAttribute("aria-pressed", pick.filter === f[0] ? "true" : "false");
        button.append(f[1] + " ");
        var count = document.createElement("span");
        count.textContent = String(counts[f[0]]);
        button.appendChild(count);
        chips.appendChild(button);
      });
      var shown = visible();
      if (autoPick || (pick.id !== null && !shown.some(function (item) { return item.id === pick.id; }))) {
        pick.id = shown.length ? shown[0].id : null;
      }
      var list = picker.querySelector("[data-cpp-picker-list]");
      list.replaceChildren();
      shown.slice(0, 200).forEach(function (item) {
        var button = document.createElement("button");
        button.type = "button";
        button.className = "cpp-pk-item";
        button.setAttribute("role", "option");
        button.setAttribute("data-cpp-picker-item", String(item.id));
        button.setAttribute("aria-selected", item.id === pick.id ? "true" : "false");
        var meta = document.createElement("small");
        meta.textContent = "#" + item.id + (item.code ? " · " + item.code : "");
        var title = document.createElement("strong");
        title.textContent = item.title;
        button.append(meta, title);
        var tags = badges(item, assigned);
        if (tags.length) {
          var row = document.createElement("span");
          row.className = "cpp-pk-badges";
          tags.forEach(function (tag) { row.appendChild(tag); });
          button.appendChild(row);
        }
        list.appendChild(button);
      });
      if (!shown.length) {
        var empty = document.createElement("p");
        empty.className = "cpp-pk-empty";
        empty.textContent = pick.filter === "asignadas" ? "Este ítem todavía no tiene políticas." : "Ninguna política coincide con la búsqueda.";
        list.appendChild(empty);
      } else if (shown.length > 200) {
        var more = document.createElement("p");
        more.className = "cpp-pk-empty";
        more.textContent = "Se muestran 200 de " + shown.length + ". Escribe para filtrar.";
        list.appendChild(more);
      }
      picker.querySelector("[data-cpp-picker-new]").hidden = !(pick.access && pick.access.manage);
      renderView(assigned);
      // Si el botón con el foco se redibujó, el foco vuelve al popup (para que Escape y el teclado sigan funcionando).
      var active = document.activeElement;
      if (!picker.hidden && (!active || active === document.body)) {
        (picker.querySelector('[data-cpp-picker-filter][aria-pressed="true"]:focus-visible') || picker.querySelector("[data-cpp-picker-search]")).focus();
      }
    }

    function renderView(assigned) {
      var view = picker.querySelector("[data-cpp-picker-view]");
      view.replaceChildren();
      var item = pick.id === null ? null : policy(pick.id);
      if (!item) {
        var hint = document.createElement("p");
        hint.className = "cpp-pk-empty";
        hint.textContent = "Elige una política de la lista para leerla completa.";
        view.appendChild(hint);
        return;
      }
      var meta = document.createElement("p");
      meta.className = "cpp-pk-meta";
      meta.textContent = "Política #" + item.id + (item.code ? " · " + item.code : "");
      var title = document.createElement("h4");
      title.textContent = item.title;
      view.append(meta, title);
      var tags = badges(item, assigned);
      if (tags.length) {
        var row = document.createElement("div");
        row.className = "cpp-pk-badges";
        tags.forEach(function (tag) { row.appendChild(tag); });
        view.appendChild(row);
      }
      var text = document.createElement("div");
      text.className = "cpp-pk-text";
      text.textContent = item.text || "Sin texto.";
      view.appendChild(text);
      var actions = document.createElement("div");
      actions.className = "cpp-pk-actions";
      var already = assigned.indexOf(item.id) !== -1;
      actions.appendChild(actionButton(already ? "Quitar de este ítem" : "Agregar a este ítem", already ? "remove" : "add", already ? "is-ghost" : "is-primary", already ? "data-cpp-picker-remove" : "data-cpp-picker-add", item.id));
      if (pick.access && pick.access.manage) actions.appendChild(actionButton("Editar", "edit", "is-ghost", "data-cpp-picker-edit", item.id));
      if (pick.access && pick.access.view) actions.appendChild(actionButton("Ficha, historial y lecturas", "history", "is-ghost", "data-cpp-picker-detail", item.id));
      view.appendChild(actions);
    }

    function actionButton(label, iconName, tone, attr, id) {
      var node = document.createElement("button");
      node.type = "button";
      node.className = "cpp-pk-btn " + tone;
      node.setAttribute(attr, String(id));
      var glyph = document.createElement("span");
      glyph.className = "material-symbols-outlined";
      glyph.setAttribute("aria-hidden", "true");
      glyph.textContent = iconName;
      node.append(glyph, label);
      return node;
    }

    function select(id, scroll) {
      pick.id = id;
      picker.querySelectorAll("[data-cpp-picker-item]").forEach(function (node) {
        node.setAttribute("aria-selected", node.getAttribute("data-cpp-picker-item") === String(id) ? "true" : "false");
      });
      renderView(assignedIds());
      if (scroll) scrollToSelected();
    }

    function scrollToSelected() {
      var node = picker.querySelector('[data-cpp-picker-item][aria-selected="true"]');
      if (node && node.scrollIntoView) node.scrollIntoView({ block: "nearest" });
    }

    function addFromPicker(id) {
      var item = policy(id);
      if (!targetRow || !item) return;
      if (assignedIds().indexOf(id) !== -1) return setStatus("La política #" + id + " ya está en este ítem.");
      addPolicy(targetRow, id);
      setStatus("Agregada: #" + id + " · " + short(item.title) + ". Recuerda guardar la configuración.");
      renderPicker(false);
    }

    // Tras guardar en el formulario del Gestor: se recarga el catálogo, se actualizan los chips y, si es nueva, se
    // agrega al ítem.
    function onPolicySaved(result) {
      var id = parseInt(result && result.id, 10);
      return post("scm_closing_policy_settings", { mode: "catalog" }).then(function (data) {
        catalog = Array.isArray(data.catalog) ? data.catalog : catalog;
        var item = policy(id);
        if (item && modal) {
          modal.querySelectorAll('[data-cpp-policy="' + id + '"] [data-cpp-view]').forEach(function (view) {
            view.title = "Ver la política: " + item.title;
            view.textContent = "#" + id + " · " + short(item.title);
          });
        }
        if (result && result.created && item && targetRow) {
          addPolicy(targetRow, id);
          setStatus("Política #" + id + " creada y agregada a este ítem. Recuerda guardar la configuración.");
        } else if (item) {
          setStatus("Política #" + id + " actualizada.");
        }
        if (picker && !picker.hidden) {
          picker.querySelector("[data-cpp-picker-search]").value = "";
          pick.filter = "todas";
          pick.id = item ? id : pick.id;
          renderPicker(false);
          scrollToSelected();
        }
      }).catch(failed);
    }

    function show(html) {
      var box = ensureModal();
      box.querySelector("[data-cpp-body]").innerHTML = html;
      try {
        catalog = JSON.parse((box.querySelector("[data-cpp-catalog]") || {}).textContent || "[]");
      } catch (error) {
        catalog = [];
      }
      targetRow = null;
      box.hidden = false;
      document.body.classList.add("scm-cia-modal-open");
      box.querySelector("section").focus();
    }

    function close() {
      if (!modal) return;
      closePicker();
      modal.hidden = true;
      document.body.classList.remove("scm-cia-modal-open");
    }

    document.addEventListener("click", function (event) {
      if (!event.target.closest || !event.target.closest("[data-closing-policy-settings]")) return;
      event.preventDefault();
      post("scm_closing_policy_settings", {})
        .then(function (data) { show(data.html || ""); })
        .catch(function (error) { window.alert(error.message); });
    });
  }

  // Configuración › Honorarios de cotización (src/Modules/QuoteFee; se oculta sin la acción quote_fee_configure).
  function initQuoteFeeSettings(root, post) {
    var modal = null;

    function ensureModal() {
      if (modal) return modal;
      modal = document.createElement("div");
      modal.className = "scm-cia-modal";
      modal.hidden = true;
      modal.innerHTML =
        '<div class="scm-cia-modal-backdrop" data-quote-fee-close></div>' +
        '<section tabindex="-1" class="!sp-relative !sp-outline-none !sp-flex !sp-flex-col !sp-w-[min(820px,calc(100vw-24px))] !sp-max-h-[92vh] !sp-overflow-hidden !sp-rounded-2xl !sp-bg-service-background !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-2xl !sp-font-sans" role="dialog" aria-modal="true" aria-labelledby="scm-quote-fee-title">' +
        '<header class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-4 !sp-px-4 sm:!sp-px-6 !sp-py-4 !sp-bg-white !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200">' +
        '<div><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">Configuración</p><h3 id="scm-quote-fee-title" class="!sp-m-0 !sp-text-lg !sp-font-bold !sp-text-service-navy">Honorarios de cotización</h3></div>' +
        '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-9 !sp-h-9 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-quote-fee-close aria-label="Cerrar">&times;</button></header>' +
        '<div class="!sp-flex !sp-flex-col !sp-flex-1 !sp-min-h-0" data-quote-fee-body></div></section>';
      root.appendChild(modal);
      modal.addEventListener("keydown", function (event) {
        if (event.key === "Escape") close();
      });
      modal.addEventListener("click", function (event) {
        if (event.target.closest("[data-quote-fee-close]")) close();
      });
      // F se guarda en SMLMV: al cambiar el salario, F se reescala para conservar esa proporción.
      modal.addEventListener("focusin", function (event) {
        if (event.target.matches("[data-quote-fee-salary]")) event.target.dataset.previous = event.target.value;
      });
      modal.addEventListener("change", function (event) {
        var salary = event.target.closest("[data-quote-fee-salary]");
        if (!salary) return;
        var before = toNumber(salary.dataset.previous);
        var after = toNumber(salary.value);
        var f = modal.querySelector("[data-quote-fee-f]");
        if (f && before > 0 && after > 0) f.value = String(Math.round(toNumber(f.value) * after / before));
        salary.dataset.previous = salary.value;
      });
      modal.addEventListener("submit", function (event) {
        var form = event.target.closest("[data-quote-fee-form]");
        if (!form) return;
        event.preventDefault();
        var mode = event.submitter && event.submitter.value === "preview" ? "preview" : "save";
        var settings = {};
        form.querySelectorAll("[data-quote-fee-field]").forEach(function (input) { settings[input.name] = input.value; });
        var statusNode = form.querySelector("[data-quote-fee-status]");
        statusNode.textContent = mode === "save" ? "Guardando…" : "Calculando…";
        post("scm_quote_fee_settings", { mode: mode, settings: JSON.stringify(settings) })
          .then(function (data) {
            show(data.html || "");
            var done = modal.querySelector("[data-quote-fee-status]");
            done.textContent = data.message || "";
            done.classList.add(mode === "save" ? "!sp-text-emerald-700" : "!sp-text-amber-800", "!sp-font-semibold");
          })
          .catch(function (error) {
            statusNode.textContent = error.message;
            statusNode.classList.add("!sp-text-red-700", "!sp-font-semibold");
          });
      });
      return modal;
    }

    function toNumber(value) {
      var text = String(value || "").replace(/[$\s]/g, "");
      text = /^\d{1,3}(\.\d{3})+$/.test(text) ? text.replace(/\./g, "") : text.replace(",", ".");
      var number = Number(text);
      return isFinite(number) ? number : 0;
    }

    function show(html) {
      var box = ensureModal();
      box.querySelector("[data-quote-fee-body]").innerHTML = html;
      box.hidden = false;
      document.body.classList.add("scm-cia-modal-open");
      box.querySelector("section").focus();
    }

    function close() {
      if (!modal) return;
      modal.hidden = true;
      document.body.classList.remove("scm-cia-modal-open");
    }

    document.addEventListener("click", function (event) {
      if (!event.target.closest || !event.target.closest("[data-quote-fee-settings]")) return;
      event.preventDefault();
      post("scm_quote_fee_settings", {})
        .then(function (data) { show(data.html || ""); })
        .catch(function (error) { window.alert(error.message); });
    });
  }

  // Configuración › Categorías del calendario (src/Modules/Calendar/CalendarCategorySettings.php; se oculta sin
  // calendar_categories_configure). La tabla y el Panel de cada categoría (calendario_categorias_panel) son compartidos con
  // el panel comercial (commercial-settings.js, sección Calendario comercial).
  function initCalendarCategorySettings(root, post) {
    var modal = null;
    var employees = [];
    var deleted = [];
    var INPUT = "!sp-w-full !sp-px-2.5 !sp-py-1.5 !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-300 !sp-bg-white !sp-text-xs !sp-text-service-navy";

    function ensureModal() {
      if (modal) return modal;
      modal = document.createElement("div");
      modal.className = "scm-cia-modal";
      modal.hidden = true;
      modal.innerHTML =
        '<div class="scm-cia-modal-backdrop" data-calcat-close></div>' +
        '<section tabindex="-1" class="!sp-relative !sp-outline-none !sp-flex !sp-flex-col !sp-w-[min(980px,calc(100vw-24px))] !sp-max-h-[92vh] !sp-overflow-hidden !sp-rounded-2xl !sp-bg-service-background !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-2xl !sp-font-sans" role="dialog" aria-modal="true" aria-labelledby="scm-calcat-title">' +
        '<header class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-4 !sp-px-4 sm:!sp-px-6 !sp-py-4 !sp-bg-white !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-200">' +
        '<div><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">Configuración</p><h3 id="scm-calcat-title" class="!sp-m-0 !sp-text-lg !sp-font-bold !sp-text-service-navy">Categorías del calendario</h3></div>' +
        '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-9 !sp-h-9 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-calcat-close aria-label="Cerrar">&times;</button></header>' +
        '<form class="!sp-flex !sp-flex-col !sp-flex-1 !sp-min-h-0 !sp-text-service-navy" data-calcat-form autocomplete="off" novalidate>' +
        '<div class="!sp-flex-1 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6 !sp-space-y-4">' +
        '<p class="!sp-m-0 !sp-text-[11px] !sp-text-service-muted !sp-leading-relaxed">Nombre, color y descripción son compartidos con el panel comercial. Al crear, trasladar o cerrar un evento se avisa por correo al responsable, a quien lo creó y a los funcionarios de <strong>Notificar a</strong> de su categoría. <strong>Panel</strong> dice dónde se usa cada una: <strong>Inmobiliario</strong> solo aquí, <strong>Comercial</strong> solo en el panel comercial y <strong>Ambos</strong> en los dos (hay eventos que sirven a los dos); cada panel ofrece al crear solo las suyas y las de ambos. Una categoría con eventos no se puede eliminar.</p>' +
        '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-2"><input type="search" class="' + INPUT + ' !sp-max-w-xs" placeholder="Buscar categoría" aria-label="Buscar categoría" data-calcat-search>' +
        '<button type="button" class="!sp-inline-flex !sp-items-center !sp-gap-1 !sp-px-3 !sp-py-1.5 !sp-rounded-lg !sp-border-0 !sp-bg-service-blue !sp-text-white !sp-text-xs !sp-font-semibold !sp-cursor-pointer" data-calcat-add><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">add</span>Agregar categoría</button></div>' +
        '<div class="!sp-space-y-2" data-calcat-rows></div>' +
        '</div>' +
        '<footer class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-px-4 sm:!sp-px-6 !sp-py-3 !sp-bg-white !sp-border-0 !sp-border-t !sp-border-solid !sp-border-slate-200">' +
        '<span class="!sp-text-[11px] !sp-text-service-muted" role="status" data-calcat-status></span>' +
        '<button type="submit" class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-px-4 !sp-py-2 !sp-rounded-lg !sp-border-0 !sp-bg-service-navy !sp-text-white !sp-text-xs !sp-font-bold !sp-cursor-pointer disabled:!sp-opacity-60"><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">save</span>Guardar categorías</button></footer>' +
        '</form></section>';
      root.appendChild(modal);

      modal.addEventListener("keydown", function (event) {
        if (event.key === "Escape") close();
      });
      modal.addEventListener("click", function (event) {
        if (event.target.closest("[data-calcat-close]")) return close();
        if (event.target.closest("[data-calcat-add]")) {
          var list = modal.querySelector("[data-calcat-rows]");
          list.insertAdjacentHTML("afterbegin", rowHtml({ id: "", nombre: "", color: "#1e3c76", descripcion: "", notificar: [], eventos: 0, visible: true, panel: "inmobiliario" }));
          list.firstElementChild.querySelector('[data-field="nombre"]').focus();
          return;
        }
        var toggle = event.target.closest("[data-calcat-toggle]");
        if (toggle) {
          var picker = toggle.closest("[data-calcat-row]").querySelector("[data-calcat-picker]");
          picker.hidden = !picker.hidden;
          toggle.setAttribute("aria-expanded", picker.hidden ? "false" : "true");
          if (!picker.hidden) picker.querySelector("[data-calcat-employee-search]").focus();
          return;
        }
        var remove = event.target.closest("[data-calcat-remove]");
        if (remove) {
          var row = remove.closest("[data-calcat-row]");
          var name = row.querySelector('[data-field="nombre"]').value.trim() || "esta categoría";
          if (!window.confirm("¿Eliminar la categoría \"" + name + "\"? Se elimina al guardar y también deja de salir en el panel comercial.")) return;
          if (row.getAttribute("data-id")) deleted.push(row.getAttribute("data-id"));
          row.remove();
        }
      });
      modal.addEventListener("input", function (event) {
        if (event.target.matches("[data-calcat-search]")) {
          var term = normalize(event.target.value);
          modal.querySelectorAll("[data-calcat-row]").forEach(function (row) {
            row.hidden = term !== "" && normalize(row.querySelector('[data-field="nombre"]').value).indexOf(term) === -1;
          });
        } else if (event.target.matches("[data-calcat-employee-search]")) {
          var needle = normalize(event.target.value);
          event.target.closest("[data-calcat-picker]").querySelectorAll("[data-calcat-employee]").forEach(function (label) {
            // Con !sp-flex el atributo hidden no oculta: se usa la clase.
            label.classList.toggle("!sp-hidden", needle !== "" && normalize(label.textContent).indexOf(needle) === -1);
          });
        } else if (event.target.matches('[data-field="color"]')) {
          event.target.closest("[data-calcat-row]").querySelector("[data-calcat-swatch]").style.background = event.target.value;
        }
      });
      modal.addEventListener("change", function (event) {
        if (event.target.matches("[data-calcat-notify]")) refreshSummary(event.target.closest("[data-calcat-row]"));
      });
      modal.addEventListener("submit", function (event) {
        var form = event.target.closest("[data-calcat-form]");
        if (!form) return;
        event.preventDefault();
        var statusNode = form.querySelector("[data-calcat-status]");
        var rows = Array.prototype.slice.call(form.querySelectorAll("[data-calcat-row]")).map(function (row) {
          return {
            id: row.getAttribute("data-id") || "",
            nombre: row.querySelector('[data-field="nombre"]').value,
            color: row.querySelector('[data-field="color"]').value,
            descripcion: row.querySelector('[data-field="descripcion"]').value,
            panel: row.querySelector('[data-field="panel"]').value,
            visible: row.querySelector('[data-field="panel"]').value !== "comercial",
            notificar: Array.prototype.slice.call(row.querySelectorAll("[data-calcat-notify]:checked")).map(function (input) { return input.value; }),
          };
        });
        var empty = rows.filter(function (row) { return !row.nombre.trim(); }).length;
        if (empty) return setStatus(statusNode, "Escribe el nombre de cada categoría.", true);
        if (!rows.some(function (row) { return row.visible; })) return setStatus(statusNode, "Deja al menos una categoría de Inmobiliario o de Ambos.", true);
        var button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        setStatus(statusNode, "Guardando…", false);
        post("scm_calendar_category_settings", { mode: "save", settings: JSON.stringify({ categories: rows, deleted: deleted }) })
          .then(function (data) {
            render(data);
            setStatus(modal.querySelector("[data-calcat-status]"), (data.message || "Guardado.") + " Recarga el calendario para ver los cambios.", false, true);
          })
          .catch(function (error) { setStatus(statusNode, error.message, true); })
          .finally(function () { button.disabled = false; });
      });
      return modal;
    }

    function normalize(value) {
      return String(value || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").trim();
    }

    function setStatus(node, text, isError, ok) {
      node.textContent = text;
      node.classList.remove("!sp-text-red-700", "!sp-text-emerald-700", "!sp-font-semibold");
      if (isError) node.classList.add("!sp-text-red-700", "!sp-font-semibold");
      if (ok) node.classList.add("!sp-text-emerald-700", "!sp-font-semibold");
    }

    function rowHtml(category) {
      var selected = (category.notificar || []).map(String);
      var color = /^#[0-9a-fA-F]{6}$/.test(String(category.color || "")) ? category.color : "#1e3c76";
      var events = Number(category.eventos || 0);
      var checks = employees.map(function (employee) {
        return '<label class="!sp-flex !sp-items-center !sp-gap-2 !sp-px-2 !sp-py-1 !sp-rounded-md hover:!sp-bg-slate-50 !sp-text-xs !sp-cursor-pointer" data-calcat-employee>' +
          '<input type="checkbox" value="' + escapeHtml(employee.id) + '" data-calcat-notify' + (selected.indexOf(String(employee.id)) !== -1 ? " checked" : "") + ">" +
          '<span data-calcat-employee-name>' + escapeHtml(employee.label) + "</span>" + (employee.activo ? "" : ' <em class="!sp-not-italic !sp-text-amber-700">(inactivo)</em>') + "</label>";
      }).join("");
      return '<article class="!sp-rounded-xl !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-p-3" data-calcat-row data-id="' + escapeHtml(category.id || "") + '">' +
        '<div class="!sp-grid !sp-grid-cols-1 md:!sp-grid-cols-[auto_minmax(0,1.2fr)_minmax(0,1fr)_auto] !sp-gap-3 !sp-items-center">' +
        '<label class="!sp-relative !sp-w-9 !sp-h-9 !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-300 !sp-cursor-pointer !sp-overflow-hidden" data-calcat-swatch style="background:' + escapeHtml(color) + '" title="Color">' +
        '<input type="color" data-field="color" value="' + escapeHtml(color) + '" class="!sp-absolute !sp-inset-0 !sp-opacity-0 !sp-cursor-pointer" aria-label="Color de la categoría"></label>' +
        '<input data-field="nombre" value="' + escapeHtml(category.nombre || "") + '" maxlength="100" placeholder="Nombre de la categoría" class="' + INPUT + ' !sp-font-semibold" aria-label="Nombre">' +
        '<input data-field="descripcion" value="' + escapeHtml(category.descripcion || "") + '" maxlength="500" placeholder="Descripción (opcional)" class="' + INPUT + '" aria-label="Descripción">' +
        '<div class="!sp-flex !sp-items-center !sp-gap-3 !sp-justify-end">' +
        '<label class="!sp-flex !sp-items-center !sp-gap-1.5 !sp-text-[11px] !sp-whitespace-nowrap">Panel <select data-field="panel" class="' + INPUT + '" aria-label="Panel donde se usa">' +
        [["ambos", "Ambos"], ["inmobiliario", "Inmobiliario"], ["comercial", "Comercial"]].map(function (option) {
          var current = category.panel || (category.visible === false ? "comercial" : "ambos");
          return '<option value="' + option[0] + '"' + (option[0] === current ? " selected" : "") + ">" + option[1] + "</option>";
        }).join("") + "</select></label>" +
        '<span class="!sp-text-[10px] !sp-text-service-muted !sp-whitespace-nowrap">' + events + (events === 1 ? " evento" : " eventos") + "</span>" +
        (events > 0 ? "" : '<button type="button" class="!sp-flex !sp-items-center !sp-justify-center !sp-w-7 !sp-h-7 !sp-rounded-full !sp-border-0 !sp-bg-transparent !sp-text-red-700 hover:!sp-bg-red-50 !sp-cursor-pointer" data-calcat-remove aria-label="Eliminar categoría" title="Eliminar categoría"><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">delete</span></button>') +
        "</div></div>" +
        '<div class="!sp-mt-2 !sp-flex !sp-flex-wrap !sp-items-center !sp-gap-2">' +
        '<button type="button" class="!sp-inline-flex !sp-items-center !sp-gap-1 !sp-px-2.5 !sp-py-1 !sp-rounded-full !sp-border !sp-border-solid !sp-border-slate-300 !sp-bg-slate-50 !sp-text-[11px] !sp-font-semibold !sp-text-service-navy !sp-cursor-pointer" data-calcat-toggle aria-expanded="false"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">notifications</span>Notificar a</button>' +
        '<span class="!sp-text-[11px] !sp-text-service-muted" data-calcat-summary></span></div>' +
        '<div class="!sp-mt-2 !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200 !sp-bg-slate-50 !sp-p-2" data-calcat-picker hidden>' +
        '<input type="search" class="' + INPUT + ' !sp-mb-2" placeholder="Buscar funcionario" aria-label="Buscar funcionario" data-calcat-employee-search>' +
        (checks ? '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-3 !sp-gap-0.5 !sp-max-h-56 !sp-overflow-y-auto">' + checks + "</div>" : '<p class="!sp-m-0 !sp-text-xs !sp-text-service-muted">No hay funcionarios activos.</p>') +
        "</div></article>";
    }

    function refreshSummary(row) {
      var names = Array.prototype.slice.call(row.querySelectorAll("[data-calcat-notify]:checked")).map(function (input) {
        return input.parentNode.querySelector("[data-calcat-employee-name]").textContent;
      });
      row.querySelector("[data-calcat-summary]").textContent = names.length ? names.join(", ") : "Solo el responsable y quien crea el evento";
    }

    function render(data) {
      var box = ensureModal();
      employees = Array.isArray(data.employees) ? data.employees : [];
      deleted = [];
      var list = box.querySelector("[data-calcat-rows]");
      var categories = Array.isArray(data.categories) ? data.categories : [];
      list.innerHTML = categories.length ? categories.map(rowHtml).join("") : '<p class="!sp-m-0 !sp-text-xs !sp-text-service-muted">No hay categorías. Agrega la primera.</p>';
      list.querySelectorAll("[data-calcat-row]").forEach(refreshSummary);
      box.querySelector("[data-calcat-search]").value = "";
      setStatus(box.querySelector("[data-calcat-status]"), "", false);
    }

    function open(data) {
      render(data);
      modal.hidden = false;
      document.body.classList.add("scm-cia-modal-open");
      modal.querySelector("section").focus();
    }

    function close() {
      if (!modal) return;
      modal.hidden = true;
      document.body.classList.remove("scm-cia-modal-open");
    }

    document.addEventListener("click", function (event) {
      if (!event.target.closest || !event.target.closest("[data-calendar-category-settings]")) return;
      event.preventDefault();
      post("scm_calendar_category_settings", {})
        .then(open)
        .catch(function (error) { window.alert(error.message); });
    });
  }

  function escapeHtml(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function boot() {
    document.querySelectorAll("#scm-app.scm-wrap[data-scm-runtime]").forEach(init);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }
})();
