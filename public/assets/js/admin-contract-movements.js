(function () {
  "use strict";

  // Los contratos llegan en una sola petición y todo lo demás (vistas, filtros,
  // drill-down por mes, tablas y CSV) se calcula aquí, sin volver al servidor.
  var CACHE_KEY = "scm-contract-movements-v9";
  var CACHE_TTL_MS = 10 * 60 * 1000;
  var PAGE_SIZE = 15;
  var MONTHS = ["Ene", "Feb", "Mar", "Abr", "May", "Jun", "Jul", "Ago", "Sep", "Oct", "Nov", "Dic"];
  var MONTHS_LONG = ["Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];
  var STATE_LABELS = { entregado: "Entregado", por_recibir: "Por recibir", recibido: "Recibido" };
  var SIMI_FILTERS = { "": "Auditoría SIMI: todas", Correcto: "Correcto", Incorrecto: "Incorrecto", pendiente: "Sin auditar" };
  var INCREASE_LABELS = { canon: "Canon", admin: "Administración" };
  var SUB_FILTERS = {
    aumentos: { "": "Tipo: todos", canon: "Canon", admin: "Administración" },
    por_terminar: { "": "Situación: todas", salida: "Con salida confirmada", vence: "Sin aviso de salida" },
  };
  var FILTER_LABELS = { estado: "Estado actual", funcionario: "Funcionario", tipo: "Tipo", destinacion: "Destinación", arrendatario: "Arrendatario", inmueble: "Inmueble", contrato: "Contrato" };
  var TEXT_FILTERS = ["arrendatario", "inmueble", "contrato"];
  // Ocupaciones y Desocupaciones tienen dos partes: lo realizado y lo pendiente (por entregar / por terminar).
  // `menu` es la opción del menú superior que queda marcada; `part` agrupa las dos partes de cada una.
  var VIEWS = {
    ocupaciones: {
      title: "Ocupaciones",
      tab: "ocupaciones",
      menu: "cartera_ocupaciones",
      part: "ocup",
      subtitle: "Contratos entregados al arrendatario según su fecha de entrega (o el inicio del contrato si no la tiene).",
    },
    por_entregar: {
      title: "Ocupaciones",
      tab: "cartera_por_entregar",
      menu: "cartera_ocupaciones",
      part: "ocup",
      subtitle: "Contratos Por entregar en el mes en que se espera entregar el inmueble: la fecha de entrega si ya se programó, si no la posible entrega de la hoja de cierre o el inicio del contrato.",
    },
    desocupaciones: {
      title: "Desocupaciones",
      tab: "desocupaciones",
      menu: "cartera_desocupaciones",
      part: "desoc",
      subtitle: "Contratos recibidos según su fecha de recibo (o el fin del contrato si no la tiene).",
    },
    comparativo: {
      title: "Ocupaciones vs Desocupaciones",
      tab: "ocupaciones_vs_desocupaciones",
      subtitle: "Balance entre inmuebles que se arriendan y los que se desocupan, con el inventario arrendado al cierre de cada periodo.",
    },
    por_terminar: {
      title: "Desocupaciones",
      tab: "metricas_por_terminar",
      menu: "cartera_desocupaciones",
      part: "desoc",
      subtitle: "Por terminar: todos los contratos vigentes (Entregados o Por recibir) en el mes en que terminan, también los del año que viene. Si ya hay salida confirmada (caso de recibo, carta de terminación o no prórroga contestada, o aviso de desocupación) se usa esa fecha; si no, la fecha fin del contrato. En ámbar, los inmuebles en copropiedad que salen, para bloquear en el programa contable.",
    },
    aumentos: {
      title: "Aumentos",
      tab: "metricas_aumentos",
      subtitle: "Aumentos de canon y administración según las cartas de aumento, con el valor anterior y el nuevo para facturar.",
    },
  };
  // Actividades de cartera abre estas vistas con su propia opción de menú; la URL y el menú deben quedarse ahí.
  var CARTERA_TABS = { ocupaciones: "cartera_ocupaciones", desocupaciones: "cartera_desocupaciones", por_entregar: "cartera_por_entregar", por_terminar: "metricas_por_terminar" };
  var PARTS = {
    ocup: [{ view: "ocupaciones", label: "Realizadas", icon: "login" }, { view: "por_entregar", label: "Pendientes por entrega", icon: "schedule" }],
    desoc: [{ view: "desocupaciones", label: "Realizadas", icon: "logout" }, { view: "por_terminar", label: "Por terminar", icon: "event_busy" }],
  };
  // Vistas que se consultan por mes: abren en el mes en curso.
  var MONTH_VIEWS = { aumentos: true };

  var numberFormat = new Intl.NumberFormat("es-CO");
  var moneyFormat = new Intl.NumberFormat("es-CO", { style: "currency", currency: "COP", maximumFractionDigits: 0 });
  var decimalFormat = new Intl.NumberFormat("es-CO", { maximumFractionDigits: 1 });

  function esc(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }
  // Compara sin mayúsculas ni tildes para los filtros de texto libre.
  function fold(value) {
    return String(value == null ? "" : value).toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").trim();
  }
  function emptyFilters() {
    return { year: String(new Date().getFullYear()), estado: "", funcionario: "", tipo: "", destinacion: "", arrendatario: "", inmueble: "", contrato: "" };
  }
  function num(value) { return numberFormat.format(value || 0); }
  function money(value) { return moneyFormat.format(value || 0); }
  function percent(value) { return value == null ? "" : decimalFormat.format(value) + "%"; }
  function compactMoney(value) {
    var abs = Math.abs(value || 0);
    var sign = value < 0 ? "-" : "";
    if (abs >= 1e9) return sign + "$" + decimalFormat.format(abs / 1e9) + " mil M";
    if (abs >= 1e6) return sign + "$" + decimalFormat.format(abs / 1e6) + " M";
    if (abs >= 1e3) return sign + "$" + decimalFormat.format(abs / 1e3) + " mil";
    return sign + "$" + num(abs);
  }
  function signed(value, formatter) {
    return (value > 0 ? "+" : "") + (formatter || num)(value);
  }
  function formatDate(iso) {
    if (!iso) return "Sin fecha";
    return iso.slice(8, 10) + " " + MONTHS[Number(iso.slice(5, 7)) - 1] + " " + iso.slice(0, 4);
  }
  function todayIso() {
    var now = new Date();
    return now.getFullYear() + "-" + String(now.getMonth() + 1).padStart(2, "0") + "-" + String(now.getDate()).padStart(2, "0");
  }
  function lastDayIso(year, month) {
    var day = new Date(year, month, 0).getDate();
    return year + "-" + String(month).padStart(2, "0") + "-" + String(day).padStart(2, "0");
  }

  function readCache() {
    try {
      var raw = window.sessionStorage.getItem(CACHE_KEY);
      if (!raw) return null;
      var cached = JSON.parse(raw);
      if (!cached || !cached.savedAt || Date.now() - cached.savedAt > CACHE_TTL_MS) return null;
      return cached.snapshot || null;
    } catch (error) {
      return null;
    }
  }
  function writeCache(snapshot) {
    try {
      window.sessionStorage.setItem(CACHE_KEY, JSON.stringify({ savedAt: Date.now(), snapshot: snapshot }));
    } catch (error) {
      // Sin almacenamiento disponible solo se pierde la caché entre recargas.
    }
  }
  function clearCache() {
    try { window.sessionStorage.removeItem(CACHE_KEY); } catch (error) { /* sin caché */ }
  }

  function parseSnapshot(snapshot) {
    var columns = snapshot.columns || [];
    var names = snapshot.funcionarios || {};
    var years = {};
    var options = { funcionario: {}, tipo: {}, destinacion: {} };
    var rows = (snapshot.rows || []).map(function (values) {
      var row = {};
      columns.forEach(function (column, index) { row[column] = values[index]; });
      row.funcionario = row.funcionario ? String(row.funcionario) : "";
      row.estado_simi = row.estado_simi || "";
      row.obs_simi = row.obs_simi || "";
      row.funcionarioNombre = row.funcionario ? names[row.funcionario] || "Funcionario " + row.funcionario : "";
      row.ingY = row.ingreso ? Number(row.ingreso.slice(0, 4)) : 0;
      row.ingM = row.ingreso ? Number(row.ingreso.slice(5, 7)) : 0;
      row.egY = row.egreso ? Number(row.egreso.slice(0, 4)) : 0;
      row.egM = row.egreso ? Number(row.egreso.slice(5, 7)) : 0;
      row.permanencia = row.ingreso && row.egreso
        ? Math.max(0, Math.round((Date.parse(row.egreso) - Date.parse(row.ingreso)) / (30.4375 * 86400000)))
        : null;
      if (row.ingY) years[row.ingY] = true;
      if (row.egY && row.estado === "recibido") years[row.egY] = true;
      if (row.funcionario) options.funcionario[row.funcionario] = row.funcionarioNombre;
      ["tipo", "destinacion"].forEach(function (key) {
        if (row[key]) options[key][row[key]] = row[key];
      });
      return row;
    });
    // Casos de recibo y cartas de aumento toman del contrato lo que no guardan, para usar los mismos filtros.
    var byId = {};
    var byCode = {};
    rows.forEach(function (row) {
      byId[String(row.id)] = row;
      if (row.contrato) byCode[row.contrato] = row;
    });
    function contractOf(item) {
      return byId[item.id_contrato] || byCode[item.contrato] || {};
    }
    function linkToContract(items, dateKey) {
      var itemYears = {};
      var linked = items.map(function (item) {
        var contract = contractOf(item);
        var date = item[dateKey];
        var out = Object.assign({}, item, {
          funcionario: contract.funcionario || "",
          funcionarioNombre: contract.funcionarioNombre || "",
          tipo: contract.tipo || "",
          destinacion: contract.destinacion || "",
          canon: contract.canon || 0,
          admin: contract.admin || 0,
          inmueble: item.inmueble || contract.inmueble || "",
          direccion: item.direccion || contract.direccion || "",
          arrendatario: item.arrendatario || contract.arrendatario || "",
          periodY: Number(date.slice(0, 4)),
          periodM: Number(date.slice(5, 7)),
        });
        itemYears[out.periodY] = true;
        return out;
      });
      return { items: linked, years: Object.keys(itemYears).map(Number).sort(function (a, b) { return b - a; }) };
    }
    // Por terminar: todo contrato vigente (Entregado o Por recibir). Si tiene salida confirmada (recibo abierto, carta
    // contestada o aviso) va en esa fecha; si no, en su fin de contrato. Así salen también los meses del año que viene.
    var plans = {};
    (snapshot.vacates || []).forEach(function (item) {
      if (item.abierto) plans[String(item.id_contrato)] = item;
    });
    var endingYears = {};
    var thisYear = new Date().getFullYear();
    endingYears[thisYear] = true;
    endingYears[thisYear + 1] = true;
    var ending = [];
    var endingUndated = [];
    rows.forEach(function (row) {
      if (row.estado !== "entregado" && row.estado !== "por_recibir") return;
      var plan = plans[String(row.id)] || byCode[row.contrato] && plans[String(byCode[row.contrato].id)] || null;
      var date = plan ? plan.fin : row.fin;
      if (!date) {
        endingUndated.push(row);
        return;
      }
      var item = {
        id_contrato: String(row.id),
        contrato: row.contrato,
        estado: row.estado,
        inmueble: row.inmueble || (plan && plan.inmueble) || "",
        direccion: row.direccion || (plan && plan.direccion) || "",
        arrendatario: row.arrendatario || (plan && plan.arrendatario) || "",
        funcionario: row.funcionario,
        funcionarioNombre: row.funcionarioNombre,
        tipo: row.tipo || "",
        destinacion: row.destinacion || "",
        canon: row.canon || 0,
        admin: row.admin || 0,
        fin: date,
        fin_contrato: row.fin || "",
        salida: !!plan,
        caso: plan ? plan.caso || "" : "",
        origen_label: plan ? plan.origen_label : "Fecha fin del contrato",
        motivo: plan ? plan.motivo || "" : "",
        fuentes: plan ? plan.fuentes || [] : [],
        imprevisto: !!(plan && plan.imprevisto),
        imprevisto_motivo: plan ? plan.imprevisto_motivo || "" : "",
        copropiedad: row.copropiedad || (plan && plan.copropiedad) || "",
        periodY: Number(date.slice(0, 4)),
        periodM: Number(date.slice(5, 7)),
      };
      endingYears[item.periodY] = true;
      ending.push(item);
    });
    // Pendientes por entrega: contratos Por entregar en la fecha prevista de entrega; sin fecha van aparte.
    var deliveryYears = {};
    deliveryYears[thisYear] = true;
    var deliveries = [];
    var deliveriesUndated = [];
    (snapshot.deliveries || []).forEach(function (item) {
      var funcionario = item.funcionario ? String(item.funcionario) : "";
      var out = Object.assign({}, item, {
        funcionario: funcionario,
        funcionarioNombre: funcionario ? names[funcionario] || "Funcionario " + funcionario : "",
        canon: item.canon || 0,
        admin: item.admin || 0,
        periodY: item.fecha ? Number(item.fecha.slice(0, 4)) : 0,
        periodM: item.fecha ? Number(item.fecha.slice(5, 7)) : 0,
      });
      if (funcionario) options.funcionario[funcionario] = out.funcionarioNombre;
      ["tipo", "destinacion"].forEach(function (key) {
        if (out[key]) options[key][out[key]] = out[key];
      });
      if (!out.fecha) {
        deliveriesUndated.push(out);
        return;
      }
      deliveryYears[out.periodY] = true;
      deliveries.push(out);
    });
    var increases = linkToContract(snapshot.increases || [], "fecha");
    var sortedOptions = {};
    Object.keys(options).forEach(function (key) {
      sortedOptions[key] = Object.keys(options[key])
        .map(function (value) { return { value: value, label: options[key][value] }; })
        .sort(function (a, b) { return a.label.localeCompare(b.label, "es"); });
    });
    return {
      rows: rows,
      generatedAt: Number(snapshot.generated_at || 0),
      simiEnabled: !!snapshot.simi_enabled,
      correctable: Array.isArray(snapshot.correctable) ? snapshot.correctable : [],
      years: Object.keys(years).map(Number).sort(function (a, b) { return b - a; }),
      ending: ending,
      endingYears: Object.keys(endingYears).map(Number).sort(function (a, b) { return b - a; }),
      endingUndated: endingUndated,
      deliveries: deliveries,
      deliveryYears: Object.keys(deliveryYears).map(Number).sort(function (a, b) { return b - a; }),
      deliveriesUndated: deliveriesUndated,
      increases: increases.items,
      increaseYears: increases.years,
      options: sortedOptions,
    };
  }

  function eventsOf(rows, kind) {
    var events = [];
    rows.forEach(function (row) {
      if (kind === "ocup" && row.ingreso) {
        events.push({ row: row, date: row.ingreso, y: row.ingY, m: row.ingM });
      } else if (kind === "desoc" && row.estado === "recibido" && row.egreso) {
        events.push({ row: row, date: row.egreso, y: row.egY, m: row.egM });
      }
    });
    return events;
  }
  function summarize(events) {
    var canon = 0;
    events.forEach(function (event) { canon += event.row.canon || 0; });
    return { count: events.length, canon: canon, avg: events.length ? canon / events.length : 0 };
  }
  // Contratos arrendados en una fecha: ya entregados y aún no recibidos.
  function stockAt(rows, iso) {
    var total = 0;
    rows.forEach(function (row) {
      if (!row.ingreso || row.ingreso > iso) return;
      if (row.estado === "recibido" && (!row.egreso || row.egreso <= iso)) return;
      total += 1;
    });
    return total;
  }
  function kpi(label, value, note, tone) {
    return '<article class="scm-cm-kpi' + (tone ? " is-" + tone : "") + '"><span>' + esc(label) + "</span><strong>" +
      esc(value) + "</strong>" + (note ? "<small>" + note + "</small>" : "") + "</article>";
  }
  function card(title, body, extraClass, aside) {
    return '<section class="scm-cm-card' + (extraClass ? " " + extraClass : "") + '"><header><h2>' + esc(title) + "</h2>" +
      (aside || "") + "</header>" + body + "</section>";
  }

  function init(root) {
    var module = root.querySelector("[data-scm-contract-movements]");
    var core = window.SCMAdminCore;
    if (!module || !core || module.dataset.cmInit === "1") return;
    var runtime = core.parseRuntime(root);
    if (!runtime) return;
    module.dataset.cmInit = "1";

    var action = (runtime.actions || {}).contract_movements || "";
    var panel = module.closest(".scm-tab-panel");
    var content = module.querySelector("[data-scm-cm-content]");
    var status = module.querySelector("[data-scm-cm-status]");
    var kpiSlot = module.querySelector("[data-scm-cm-kpis]");
    var titleEl = module.querySelector("[data-scm-cm-title]");
    var subtitleEl = module.querySelector("[data-scm-cm-subtitle]");
    var updatedEl = module.querySelector("[data-scm-cm-updated]");
    var exportBtn = module.querySelector("[data-scm-cm-export]");
    var clearBtn = module.querySelector("[data-scm-cm-clear]");
    var selects = {};
    module.querySelectorAll("[data-scm-cm-filter]").forEach(function (select) {
      selects[select.getAttribute("data-scm-cm-filter")] = select;
    });

    var initialView = VIEWS[module.getAttribute("data-initial-view")] ? module.getAttribute("data-initial-view") : "ocupaciones";
    var state = {
      view: initialView,
      filters: emptyFilters(),
      month: MONTH_VIEWS[initialView] ? new Date().getMonth() + 1 : 0,
      simi: "",
      sub: "",
      page: 1,
      data: null,
      pending: null,
      detailEvents: [],
    };
    if (initialView === "por_terminar") state.filters.year = "proximas";

    // Actualizar la fecha fin de contratos renovados: con el permiso del cargo y la acción publicada en el runtime.
    function canEditEnd() {
      var allowed = runtime.actionPermissions && runtime.actionPermissions.actions;
      return !!(allowed && allowed.contract_end_date_update && (runtime.actions || {}).contract_end_date);
    }

    function setStatus(message, tone) {
      status.textContent = message || "";
      status.hidden = !message;
      status.className = "scm-cm-status" + (tone ? " is-" + tone : "");
    }

    // Único punto de consulta al servidor: sin argumentos carga los contratos; con fields guarda.
    function request(actionName, fields) {
      var body = new FormData();
      body.append("action", actionName || action);
      body.append("nonce", runtime.nonce || "");
      Object.keys(fields || {}).forEach(function (key) { body.append(key, fields[key]); });
      return fetch(runtime.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" })
        .then(function (response) {
          return response.json().catch(function () {
            throw new Error("El servidor devolvió una respuesta no válida.");
          });
        })
        .then(function (json) {
          if (!json || !json.success) {
            throw new Error((json && json.data && json.data.message) || "No se pudieron cargar los contratos.");
          }
          return json.data || {};
        });
    }

    function load(force) {
      if (state.pending) return state.pending;
      if (state.data && !force) {
        render();
        return Promise.resolve();
      }
      var cached = force ? null : readCache();
      if (cached) {
        applySnapshot(cached);
        return Promise.resolve();
      }
      if (force) clearCache();
      setStatus(state.data ? "Actualizando contratos…" : "Cargando contratos…", "loading");
      module.classList.add("is-busy");
      state.pending = request()
        .then(function (snapshot) {
          writeCache(snapshot);
          applySnapshot(snapshot);
          if (panel) panel.setAttribute("data-scm-loaded", "1");
        })
        .catch(function (error) {
          setStatus(error.message || "No se pudieron cargar los contratos.", "error");
        })
        .then(function () {
          state.pending = null;
          module.classList.remove("is-busy");
        });
      return state.pending;
    }

    function applySnapshot(snapshot) {
      state.data = parseSnapshot(snapshot);
      if (!validYear(state.filters.year) && viewYears().length) {
        state.filters.year = String(viewYears()[0]);
      }
      fillSelects();
      setStatus("");
      exportBtn.disabled = false;
      render();
    }

    // Cada vista ofrece los años que tienen datos suyos.
    function viewYears() {
      if (state.view === "por_terminar") return state.data.endingYears;
      if (state.view === "por_entregar") return state.data.deliveryYears;
      if (state.view === "aumentos") return state.data.increaseYears;
      return state.data.years;
    }

    // Por terminar: lo que importa es lo que viene, no el año. Abre en "Próximas salidas" (este mes y los siguientes,
    // también del año que viene) y deja aparte las vencidas sin recibir (meses anteriores).
    var ENDING_PERIODS = { proximas: "Próximas salidas", vencidas: "Vencidas sin recibir" };
    function viewDefaultYear(view) {
      return (view || state.view) === "por_terminar" ? "proximas" : String(new Date().getFullYear());
    }
    function validYear(value) {
      if (!value) return true;
      if (ENDING_PERIODS[value]) return state.view === "por_terminar";
      return viewYears().indexOf(Number(value)) !== -1;
    }
    function specialPeriod() {
      return state.view === "por_terminar" && ENDING_PERIODS[state.filters.year] ? state.filters.year : "";
    }
    function monthKeyNow() {
      var now = new Date();
      return now.getFullYear() * 100 + now.getMonth() + 1;
    }

    function fillYears() {
      var special = state.view === "por_terminar" ? Object.keys(ENDING_PERIODS).map(function (key) {
        return '<option value="' + key + '">' + esc(ENDING_PERIODS[key]) + "</option>";
      }).join("") : "";
      selects.year.innerHTML = special + '<option value="">Todos los años</option>' + viewYears().map(function (year) {
        return '<option value="' + year + '">' + year + "</option>";
      }).join("");
    }

    function fillSelects() {
      var data = state.data;
      fillYears();
      ["funcionario", "tipo", "destinacion"].forEach(function (key) {
        var first = selects[key].options[0] ? selects[key].options[0].outerHTML : '<option value="">Todos</option>';
        selects[key].innerHTML = first + data.options[key].map(function (option) {
          return '<option value="' + esc(option.value) + '">' + esc(option.label) + "</option>";
        }).join("");
      });
      syncSelects();
    }

    function syncSelects() {
      Object.keys(selects).forEach(function (key) {
        // No se reescribe un campo de texto igual para no mover el cursor mientras se escribe.
        if (key !== "month" && selects[key].value !== (state.filters[key] || "")) selects[key].value = state.filters[key] || "";
      });
      // El mes solo tiene sentido dentro de un año.
      if (!selectedYear()) state.month = 0;
      selects.month.value = state.month ? String(state.month) : "";
      selects.month.disabled = !selectedYear();
      var dirty = !!(state.filters.estado || state.filters.funcionario || state.filters.tipo || state.filters.destinacion || state.month ||
        TEXT_FILTERS.some(function (key) { return state.filters[key]; }) ||
        state.filters.year !== viewDefaultYear());
      clearBtn.disabled = !dirty;
    }

    // `pending`: lista de pendientes (por entregar o por terminar) dentro de otra vista; no le aplican estado ni SIMI.
    function baseRows(list, pending) {
      var f = state.filters;
      var tenant = fold(f.arrendatario);
      var property = fold(f.inmueble);
      var contract = fold(f.contrato);
      // El estado actual solo filtra Ocupaciones: separa las que siguen arrendadas de las que ya salieron.
      var estado = state.view === "ocupaciones" && !pending ? f.estado : "";
      // El filtro de auditoría SIMI vive en el detalle de ocupaciones/desocupaciones y también mueve los KPI.
      var simi = state.view === "comparativo" || pending ? "" : state.simi;
      return (list || state.data.rows).filter(function (row) {
        return (!estado || row.estado === estado) &&
          (!simi || (simi === "pendiente" ? !row.estado_simi : row.estado_simi === simi)) &&
          (!f.funcionario || row.funcionario === f.funcionario) &&
          (!f.tipo || row.tipo === f.tipo) &&
          (!f.destinacion || row.destinacion === f.destinacion) &&
          (!tenant || fold(row.arrendatario).indexOf(tenant) !== -1) &&
          (!property || fold(row.inmueble).indexOf(property) !== -1 || fold(row.direccion).indexOf(property) !== -1) &&
          (!contract || fold(row.contrato).indexOf(contract) !== -1);
      });
    }

    function selectedYear() {
      return Number(state.filters.year) || 0;
    }


    function render() {
      if (!state.data) return;
      var view = VIEWS[state.view];
      titleEl.textContent = view.title;
      subtitleEl.textContent = view.subtitle;
      module.querySelectorAll("[data-scm-subview-target]").forEach(function (button) {
        var active = button.getAttribute("data-scm-subview-target") === state.view;
        button.classList.toggle("is-active", active);
        button.setAttribute("aria-selected", active ? "true" : "false");
      });
      updatedEl.textContent = state.data.generatedAt
        ? "Datos de las " + new Date(state.data.generatedAt * 1000).toLocaleTimeString("es-CO", { hour: "2-digit", minute: "2-digit" })
        : "";
      module.querySelectorAll("[data-scm-cm-only]").forEach(function (field) {
        field.hidden = field.getAttribute("data-scm-cm-only") !== state.view;
      });
      syncSelects();
      var html = renderChips();
      html += state.view === "comparativo" ? renderComparison()
        : state.view === "por_terminar" ? renderEnding()
        : state.view === "por_entregar" ? renderDeliveries()
        : state.view === "aumentos" ? renderIncreases()
        : renderMovements(state.view === "ocupaciones" ? "ocup" : "desoc");
      content.innerHTML = html;
      kpiSlot.innerHTML = partsHtml() + (state.kpiHtml || "");
      renderDetail();
    }

    // Realizadas / pendientes de Ocupaciones y Desocupaciones, encima de los KPI.
    function partsHtml() {
      var parts = PARTS[VIEWS[state.view].part];
      if (!parts) return "";
      return '<div class="scm-cm-views scm-cm-parts" role="tablist" aria-label="' + esc(VIEWS[state.view].title) + '">' + parts.map(function (part) {
        var active = part.view === state.view;
        return '<button type="button" role="tab" class="scm-cm-view' + (active ? " is-active" : "") + '" aria-selected="' + (active ? "true" : "false") +
          '" data-scm-subview-target="' + part.view + '"><span class="material-symbols-outlined" aria-hidden="true">' + part.icon + "</span><span>" + esc(part.label) + "</span></button>";
      }).join("") + "</div>";
    }

    function renderChips() {
      var chips = [];
      var year = selectedYear();
      if (year && state.month) {
        chips.push({ key: "month", label: "Mes: " + MONTHS_LONG[state.month - 1] + " " + year });
      }
      Object.keys(FILTER_LABELS).forEach(function (key) {
        var value = state.filters[key];
        if (!value || !String(value).trim()) return;
        if (key === "estado" && state.view !== "ocupaciones") return;
        var label = key === "funcionario"
          ? (state.data.options.funcionario.find(function (o) { return o.value === value; }) || { label: value }).label
          : key === "estado" ? STATE_LABELS[value] || value : String(value).trim();
        chips.push({ key: key, label: FILTER_LABELS[key] + ": " + label });
      });
      if (!chips.length) return "";
      return '<div class="scm-cm-chips" aria-label="Filtros aplicados">' + chips.map(function (chip) {
        return '<button type="button" class="scm-cm-chip" data-scm-cm-unset="' + chip.key + '" aria-label="Quitar ' + esc(chip.label) + '">' +
          esc(chip.label) + '<span class="material-symbols-outlined" aria-hidden="true">close</span></button>';
      }).join("") + "</div>";
    }

    function renderMovements(kind) {
      var isOcup = kind === "ocup";
      var noun = isOcup ? "ocupaciones" : "desocupaciones";
      var rows = baseRows();
      var all = eventsOf(rows, kind);
      var year = selectedYear();
      var period = year ? all.filter(function (event) { return event.y === year; }) : all;
      var shown = year && state.month ? period.filter(function (event) { return event.m === state.month; }) : period;
      var periodLabel = year ? (state.month ? MONTHS_LONG[state.month - 1] + " " + year : String(year)) : "todos los años";
      var current = summarize(shown);
      var html = '<div class="scm-cm-kpis scm-cm-kpis-6">';
      html += kpi(isOcup ? "Total ocupaciones" : "Total desocupaciones", num(current.count),
        esc(year ? periodLabel : "Histórico completo"), isOcup ? "ocup" : "desoc");
      html += kpi("Canon promedio", money(current.avg), esc(current.count ? "Todos los inmuebles del periodo" : "Sin movimientos"));
      var byDestination = function (name) {
        return summarize(shown.filter(function (event) { return event.row.destinacion === name; }));
      };
      var housing = byDestination("Vivienda");
      var commerce = byDestination("Comercio");
      var share = function (part) { return current.count ? Math.round((part / current.count) * 100) + "% del total" : "—"; };
      html += kpi("Vivienda", num(housing.count), esc(share(housing.count)));
      html += kpi("Canon promedio vivienda", housing.count ? money(housing.avg) : "—", esc(housing.count ? num(housing.count) + " inmuebles" : "Sin vivienda"));
      html += kpi("Comercio", num(commerce.count), esc(share(commerce.count)));
      html += kpi("Canon promedio comercio", commerce.count ? money(commerce.avg) : "—", esc(commerce.count ? num(commerce.count) + " inmuebles" : "Sin comercio"));
      html += "</div>";
      // Los KPI van encima de los filtros; el resto del contenido, debajo.
      state.kpiHtml = html;
      html = "";

      html += renderMovementSummary(all, year, isOcup);

      // Un mes: lo más reciente primero. Mes a mes (año entero): de enero a diciembre, como el resumen.
      var ascending = groupedDetail() ? 1 : -1;
      state.detailEvents = shown.slice().sort(function (a, b) { return a.date < b.date ? -ascending : a.date > b.date ? ascending : 0; });
      state.detailKind = kind;
      html += card("Detalle de " + noun + " · " + periodLabel, '<div data-scm-cm-detail></div>', "is-wide",
        '<div class="scm-cm-detail-tools">' +
        '<select class="scm-cm-simi-filter" data-scm-cm-simi-filter aria-label="Filtrar por auditoría SIMI">' + Object.keys(SIMI_FILTERS).map(function (key) {
          return '<option value="' + key + '"' + (state.simi === key ? " selected" : "") + ">" + esc(SIMI_FILTERS[key]) + "</option>";
        }).join("") + "</select>" +
        '<button type="button" class="scm-cm-btn" data-scm-cm-simi-report title="Excel con contrato, inmueble, estado SIMI y observaciones del listado">' +
        '<span class="material-symbols-outlined" aria-hidden="true">table_view</span><span>Informe SIMI</span></button></div>');
      if (!state.data.simiEnabled) {
        html += '<p class="scm-cm-note"><span class="material-symbols-outlined" aria-hidden="true">info</span>' +
          "Para auditar contra SIMI crea en JetEngine los campos estado_simi (Correcto/Incorrecto) y observaciones_estado_simi del CCT Contratos de arrendamiento y pulsa Actualizar.</p>";
      }

      var missing = isOcup
        ? rows.filter(function (row) { return !row.ingreso; })
        : rows.filter(function (row) { return row.estado === "recibido" && !row.egreso; });
      if (missing.length) {
        html += '<p class="scm-cm-note"><span class="material-symbols-outlined" aria-hidden="true">info</span>' +
          esc(num(missing.length) + (missing.length === 1 ? " contrato no se cuenta" : " contratos no se cuentan") +
          " porque no tiene" + (missing.length === 1 ? "" : "n") + " fecha de " + (isOcup ? "entrega ni inicio" : "recibo ni fin") +
          ": " + missing.slice(0, 8).map(function (row) { return row.contrato || "#" + row.id; }).join(", ") + (missing.length > 8 ? "…" : "")) + "</p>";
      }
      return html;
    }

    function yearsAxis(events) {
      var set = {};
      events.forEach(function (event) { set[event.y] = true; });
      var years = Object.keys(set).map(Number).sort(function (a, b) { return a - b; });
      if (!years.length) return [];
      var out = [];
      for (var y = Math.max(years[0], years[years.length - 1] - 14); y <= years[years.length - 1]; y += 1) out.push(y);
      return out;
    }

    // Tabla resumen: con un año elegido, sus doce meses (también los que no tienen nada); con todos los años, un renglón
    // por año con datos. Cada columna calcula su celda con los elementos del periodo ({ y, m, row, pending }).
    // Tocar un periodo abre su detalle debajo.
    function periodSummary(title, firstHint, year, items, columns) {
      var buckets;
      if (year === "months") {
        // Próximas salidas: un renglón por cada mes con contratos, aunque sean de años distintos.
        var keys = {};
        items.forEach(function (item) { if (item.y) keys[item.y * 100 + item.m] = true; });
        buckets = Object.keys(keys).map(Number).sort(function (a, b) { return a - b; }).map(function (key) {
          var y = Math.floor(key / 100);
          var m = key % 100;
          return { label: MONTHS_LONG[m - 1] + " " + y, value: y + "-" + String(m).padStart(2, "0"), pick: "ym", items: items.filter(function (item) { return item.y === y && item.m === m; }) };
        });
      } else if (year) {
        buckets = MONTHS_LONG.map(function (label, index) {
          return { label: label, value: index + 1, pick: "month", items: items.filter(function (item) { return item.y === year && item.m === index + 1; }) };
        });
      } else {
        var years = {};
        items.forEach(function (item) { if (item.y) years[item.y] = true; });
        buckets = Object.keys(years).map(Number).sort(function (a, b) { return a - b; }).map(function (y) {
          return { label: String(y), value: y, pick: "year", items: items.filter(function (item) { return item.y === y; }) };
        });
      }
      if (!buckets.length) return "";
      var shown = [];
      var body = buckets.map(function (bucket) {
        shown = shown.concat(bucket.items);
        var active = bucket.pick === "month" && state.month === bucket.value;
        return '<tr class="' + (active ? "is-active" : "") + (bucket.items.length ? "" : " is-empty") + '"><td><button type="button" class="scm-cm-link" data-scm-cm-pick="' + bucket.pick + '" data-value="' + bucket.value + '">' +
          esc(bucket.label) + "</button></td>" + columns.map(function (column) { return '<td class="is-num">' + column.cell(bucket.items) + "</td>"; }).join("") + "</tr>";
      }).join("");
      var table = '<div class="scm-cm-table-wrap"><table class="scm-cm-table scm-cm-summary"><thead><tr><th>' + (year ? "Mes" : "Año") + "</th>" +
        columns.map(function (column) { return '<th class="is-num"' + (column.hint ? ' title="' + esc(column.hint) + '"' : "") + ">" + esc(column.label) + "</th>"; }).join("") +
        "</tr></thead><tbody>" + body + "</tbody><tfoot><tr><td>Total</td>" +
        columns.map(function (column) { return '<td class="is-num">' + column.cell(shown) + "</td>"; }).join("") + "</tr></tfoot></table></div>";
      // Acordeón cerrado: lo principal es el detalle mes a mes; el resumen se abre si se quiere (y se recuerda abierto).
      return '<details class="scm-cm-card is-wide scm-cm-accordion" data-scm-cm-summary' + (state.summaryOpen ? " open" : "") + "><summary><h2>" +
        esc((year === "months" ? "Resumen por mes · próximas salidas" : year ? "Resumen por mes · " + year : "Resumen por año") + (title ? " · " + title : "")) + '</h2><span class="scm-cm-summary-aside"><span class="scm-cm-hint">Toca un ' +
        (year ? "mes" : "año") + " para ver su detalle" + (firstHint ? " · " + esc(firstHint) : "") + '</span><span class="material-symbols-outlined" aria-hidden="true">expand_more</span></span></summary>' +
        table + "</details>";
    }

    // Celdas del resumen: cero y $0 en gris para que resalten los meses con movimiento.
    function countCell(list) { return list.length ? num(list.length) : '<span class="scm-cm-muted">0</span>'; }
    function canonCell(list) { var total = sumOf(list, "canon"); return total ? money(total) : '<span class="scm-cm-muted">—</span>'; }
    function rowsOf(items, test) {
      return items.filter(function (item) { return !test || test(item); }).map(function (item) { return item.row; });
    }

    // Ocupaciones o desocupaciones realizadas mes a mes, con lo pendiente del mismo periodo (por entregar o por terminar).
    function renderMovementSummary(events, year, isOcup) {
      var pending = baseRows(isOcup ? state.data.deliveries : state.data.ending, true);
      var items = events.map(function (event) { return { y: event.y, m: event.m, row: event.row }; })
        .concat(pending.map(function (row) { return { y: row.periodY, m: row.periodM, row: row, pending: true }; }));
      var done = function (item) { return !item.pending; };
      var ofDestination = function (name) {
        return function (list) { return countCell(rowsOf(list, function (item) { return done(item) && item.row.destinacion === name; })); };
      };
      return periodSummary("", isOcup ? "pendientes en la pestaña Pendientes por entrega" : "pendientes en la pestaña Por terminar", year, items, [
        { label: isOcup ? "Ocupaciones" : "Desocupaciones", cell: function (list) { return countCell(rowsOf(list, done)); } },
        { label: "Vivienda", cell: ofDestination("Vivienda") },
        { label: "Comercio", cell: ofDestination("Comercio") },
        { label: isOcup ? "Canon ingresado" : "Canon retirado", cell: function (list) { return canonCell(rowsOf(list, done)); } },
        {
          label: "Canon promedio",
          cell: function (list) {
            var rows = rowsOf(list, done);
            return rows.length ? money(Math.round(sumOf(rows, "canon") / rows.length)) : '<span class="scm-cm-muted">—</span>';
          },
        },
        isOcup
          ? { label: "Pendientes por entrega", hint: "Contratos Por entregar con fecha prevista en el periodo", cell: function (list) { return countCell(rowsOf(list, function (item) { return item.pending; })); } }
          : { label: "Por terminar", hint: "Contratos vigentes que terminan en el periodo: salida confirmada o fecha fin del contrato", cell: function (list) { return countCell(rowsOf(list, function (item) { return item.pending; })); } },
      ]);
    }

    function sumOf(list, key) {
      return list.reduce(function (sum, row) { return sum + (row[key] || 0); }, 0);
    }

    function periodOf(list) {
      var special = specialPeriod();
      if (special) {
        var start = monthKeyNow();
        var now = new Date();
        return {
          year: 0,
          special: special,
          shown: list.filter(function (row) {
            var key = row.periodY * 100 + row.periodM;
            return special === "proximas" ? key >= start : key < start;
          }),
          label: special === "proximas" ? "próximas salidas desde " + MONTHS_LONG[now.getMonth()].toLowerCase() + " " + now.getFullYear() : "vencidas sin recibir",
        };
      }
      var year = selectedYear();
      var period = year ? list.filter(function (row) { return row.periodY === year; }) : list;
      return {
        year: year,
        shown: year && state.month ? period.filter(function (row) { return row.periodM === state.month; }) : period,
        label: year ? (state.month ? MONTHS_LONG[state.month - 1] + " " + year : String(year)) : "todos los años",
      };
    }

    function subFilterHtml() {
      var options = SUB_FILTERS[state.view];
      return '<div class="scm-cm-detail-tools"><select class="scm-cm-simi-filter" data-scm-cm-sub-filter aria-label="Filtrar el detalle">' + Object.keys(options).map(function (key) {
        return '<option value="' + key + '"' + (state.sub === key ? " selected" : "") + ">" + esc(options[key]) + "</option>";
      }).join("") + "</select>" +
        (state.view === "por_terminar" && canEditEnd()
          ? '<button type="button" class="scm-cm-btn" data-scm-cm-end-import title="Sube un Excel con el contrato y su nueva fecha fin para actualizar varios renovados">' +
            '<span class="material-symbols-outlined" aria-hidden="true">upload_file</span><span>Actualizar fechas con Excel</span></button>'
          : "") + "</div>";
    }

    function renderEnding() {
      var list = baseRows(state.data.ending);
      var scope = periodOf(list);
      var all = scope.shown;
      var today = todayIso();
      var exits = all.filter(function (row) { return row.salida; });
      var expiring = all.filter(function (row) { return !row.salida; });
      var coprop = exits.filter(function (row) { return !!row.copropiedad; }).length;
      var kpis = '<div class="scm-cm-kpis scm-cm-kpis-6">';
      kpis += kpi("Contratos por terminar", num(all.length), esc(scope.special ? scope.label.charAt(0).toUpperCase() + scope.label.slice(1) : scope.year ? scope.label : "Todos los años"), "desoc");
      kpis += kpi("Con salida confirmada", num(exits.length), "Caso de recibo, carta contestada o aviso", "stock");
      kpis += kpi("Sin aviso de salida", num(expiring.length), "Vencen por fecha fin: confirmar renovación o salida");
      kpis += kpi("Canon que sale", compactMoney(sumOf(exits, "canon")), esc(money(sumOf(exits, "canon")) + " mensual con salida confirmada"));
      kpis += kpi("En copropiedad", num(coprop), "Salen: bloquear en el programa contable", coprop ? "coprop" : "");
      kpis += kpi("Imprevistos", num(all.filter(function (row) { return row.imprevisto; }).length), "Multa, permiso o salida anticipada");
      state.kpiHtml = kpis + "</div>";

      state.detailKind = "ending";
      state.detailEvents = all
        .filter(function (row) { return !state.sub || (state.sub === "salida" ? row.salida : !row.salida); })
        .sort(function (a, b) { return a.fin < b.fin ? -1 : a.fin > b.fin ? 1 : a.contrato < b.contrato ? -1 : 1; })
        .map(function (row) { return { row: row, date: row.fin }; });

      var html = "";
      if (coprop) {
        html += '<p class="scm-cm-note is-coprop"><span class="material-symbols-outlined" aria-hidden="true">apartment</span>' +
          esc(num(coprop) + (coprop === 1 ? " inmueble que sale está" : " inmuebles que salen están") + " en copropiedad (filas en ámbar): recuerda bloquear la salida en el programa contable.") + "</p>";
      }
      var stale = all.filter(function (row) { return !row.salida && row.fin < today; });
      if (stale.length) {
        html += '<p class="scm-cm-note"><span class="material-symbols-outlined" aria-hidden="true">info</span>' +
          esc(num(stale.length) + (stale.length === 1 ? " contrato tiene" : " contratos tienen") + " la fecha fin vencida y sigue" + (stale.length === 1 ? "" : "n") +
          " vigente" + (stale.length === 1 ? "" : "s") + " sin aviso de salida: lo más probable es que se prorrogara" + (stale.length === 1 ? "" : "n") + "; actualiza la fecha fin en el contrato.") + "</p>";
      }
      if (scope.special === "proximas") {
        var start = monthKeyNow();
        var overdue = list.filter(function (row) { return row.periodY * 100 + row.periodM < start; }).length;
        if (overdue) {
          html += '<p class="scm-cm-note"><span class="material-symbols-outlined" aria-hidden="true">history</span>' +
            esc(num(overdue) + (overdue === 1 ? " contrato tiene" : " contratos tienen") + " la fecha de salida en meses anteriores y sigue" + (overdue === 1 ? "" : "n") +
            " sin recibir: están en Año › Vencidas sin recibir.") + "</p>";
        }
      }
      html += renderEndingSummary(scope.special ? scope.shown : list, scope.special ? "months" : scope.year);
      html += card("Detalle · " + scope.label, "<div data-scm-cm-detail></div>", "is-wide", subFilterHtml());
      var undated = baseRows(state.data.endingUndated || []);
      if (undated.length) {
        html += '<p class="scm-cm-note"><span class="material-symbols-outlined" aria-hidden="true">info</span>' +
          esc(num(undated.length) + (undated.length === 1 ? " contrato vigente no tiene" : " contratos vigentes no tienen") + " fecha fin y no se pueden ubicar en un mes: " +
          undated.slice(0, 8).map(function (row) { return row.contrato || "#" + row.id; }).join(", ") + (undated.length > 8 ? "…" : "")) + "</p>";
      }
      return html;
    }

    // Resumen de por terminar: los doce meses del año elegido (o año por año) con salidas confirmadas y sin aviso.
    function renderEndingSummary(list, year) {
      var items = list.map(function (row) { return { y: row.periodY, m: row.periodM, row: row }; });
      var exits = function (item) { return item.row.salida; };
      return periodSummary("", "", year, items, [
        { label: "Por terminar", cell: function (part) { return countCell(part); } },
        { label: "Con salida confirmada", cell: function (part) { return countCell(rowsOf(part, exits)); } },
        { label: "Sin aviso de salida", cell: function (part) { return countCell(rowsOf(part, function (item) { return !item.row.salida; })); } },
        { label: "Copropiedad que sale", cell: function (part) { return countCell(rowsOf(part, function (item) { return item.row.salida && !!item.row.copropiedad; })); } },
        { label: "Canon que sale", cell: function (part) { return canonCell(rowsOf(part, exits)); } },
        { label: "Canon que termina", cell: function (part) { return canonCell(rowsOf(part)); } },
      ]);
    }

    // Ocupaciones › Pendientes por entrega: contratos Por entregar en el mes en que se espera entregar el inmueble.
    function renderDeliveries() {
      var list = baseRows(state.data.deliveries);
      var scope = periodOf(list);
      var all = scope.shown;
      var today = todayIso();
      var late = all.filter(function (row) { return row.fecha < today; });
      var unassigned = all.filter(function (row) { return !row.contrato; });
      var ofDestination = function (name) { return all.filter(function (row) { return row.destinacion === name; }).length; };
      var kpis = '<div class="scm-cm-kpis scm-cm-kpis-6">';
      kpis += kpi("Pendientes por entrega", num(all.length), esc(scope.year ? scope.label : "Todos los años"), "ocup");
      kpis += kpi("Atrasadas", num(late.length), "La fecha prevista ya pasó y sigue Por entregar", late.length ? "bad" : "");
      kpis += kpi("Canon por ingresar", compactMoney(sumOf(all, "canon")), esc(money(sumOf(all, "canon")) + " mensual"), "good");
      kpis += kpi("Vivienda", num(ofDestination("Vivienda")), esc(all.length ? Math.round((ofDestination("Vivienda") / all.length) * 100) + "% del total" : "—"));
      kpis += kpi("Comercio", num(ofDestination("Comercio")), esc(all.length ? Math.round((ofDestination("Comercio") / all.length) * 100) + "% del total" : "—"));
      kpis += kpi("Contrato sin crear", num(unassigned.length), "Aún dice No asignado: datos de la hoja de cierre", "stock");
      state.kpiHtml = kpis + "</div>";

      state.detailKind = "delivery";
      state.detailEvents = all.slice()
        .sort(function (a, b) { return a.fecha < b.fecha ? -1 : a.fecha > b.fecha ? 1 : a.id - b.id; })
        .map(function (row) { return { row: row, date: row.fecha }; });

      var html = "";
      if (late.length) {
        html += '<p class="scm-cm-note"><span class="material-symbols-outlined" aria-hidden="true">info</span>' +
          esc(num(late.length) + (late.length === 1 ? " contrato tiene" : " contratos tienen") + " la fecha prevista de entrega vencida: si ya se entregó, registra el acta de entrega; si el negocio no sigue, márcalo como desistido.") + "</p>";
      }
      var items = list.map(function (row) { return { y: row.periodY, m: row.periodM, row: row }; });
      html += periodSummary("", "", scope.year, items, [
        { label: "Pendientes por entrega", cell: function (part) { return countCell(part); } },
        { label: "Atrasadas", cell: function (part) { return countCell(rowsOf(part, function (item) { return item.row.fecha < today; })); } },
        { label: "Vivienda", cell: function (part) { return countCell(rowsOf(part, function (item) { return item.row.destinacion === "Vivienda"; })); } },
        { label: "Comercio", cell: function (part) { return countCell(rowsOf(part, function (item) { return item.row.destinacion === "Comercio"; })); } },
        { label: "Canon por ingresar", cell: function (part) { return canonCell(rowsOf(part)); } },
      ]);
      html += card("Detalle · " + scope.label, "<div data-scm-cm-detail></div>", "is-wide");
      var undated = baseRows(state.data.deliveriesUndated || []);
      if (undated.length) {
        html += '<p class="scm-cm-note"><span class="material-symbols-outlined" aria-hidden="true">info</span>' +
          esc(num(undated.length) + (undated.length === 1 ? " contrato Por entregar no tiene" : " contratos Por entregar no tienen") +
          " fecha de entrega, posible entrega en la hoja de cierre ni inicio, y no se pueden ubicar en un mes: " +
          undated.slice(0, 8).map(deliveryName).join(" · ") + (undated.length > 8 ? "…" : "")) + "</p>";
      }
      return html;
    }

    function deliveryName(row) {
      var name = row.contrato ? "Contrato " + row.contrato : row.arrendatario || row.direccion || "Contrato #" + row.id;
      return name + (row.creado ? " (creado el " + formatDate(row.creado) + ")" : "");
    }

    // Columnas de cada detalle: encabezado, una fila por contrato y cuántas columnas van antes y después de los valores
    // (canon, administración y total), para armar las filas de total del mes y del periodo.
    function deliverySpec() {
      var today = todayIso();
      return {
        head: '<th>Entrega prevista</th><th>Origen de la fecha</th><th>Contrato</th><th>Inmueble</th><th>Dirección</th><th>Arrendatario</th><th>Tipo</th><th>Destinación</th><th>Funcionario</th>' +
          '<th class="is-num">Canon</th><th class="is-num">Administración</th><th class="is-num">Total</th>',
        lead: 9,
        trailing: 0,
        row: function (event) {
          var row = event.row;
          var late = row.fecha < today ? '<small class="scm-cm-source is-bad">Atrasada · sigue Por entregar</small>' : "";
          return "<tr><td>" + esc(formatDate(row.fecha)) + late + "</td><td>" + esc(row.fuente || "—") + (row.cierre ? '<small class="scm-cm-source">Hoja de cierre #' + esc(row.cierre) + "</small>" : "") +
            "</td><td>" + (row.contrato ? esc(row.contrato) : '<span class="scm-cm-muted">Sin crear</span>') + "</td><td>" + (row.inmueble ? esc(row.inmueble) : '<span class="scm-cm-muted">—</span>') +
            '</td><td class="is-address">' + esc(row.direccion) + (row.copropiedad ? '<small class="scm-cm-source">Copropiedad · ' + esc(row.copropiedad) + "</small>" : "") +
            '</td><td class="is-name">' + esc(row.arrendatario) + "</td><td>" + esc(row.tipo || "—") + "</td><td>" + esc(row.destinacion || "—") + "</td><td>" + esc(row.funcionarioNombre || "—") +
            '</td><td class="is-num">' + esc(money(row.canon)) + '</td><td class="is-num">' + (row.admin ? esc(money(row.admin)) : '<span class="scm-cm-muted">No aplica</span>') + '</td><td class="is-num is-total">' + esc(money((row.canon || 0) + (row.admin || 0))) + "</td></tr>";
        },
      };
    }

    // Origen de la fecha (aviso, recibo o carta) y las demás fuentes del mismo contrato como apoyo.
    function originCell(row) {
      var others = (row.fuentes || []).slice(1).map(function (source) { return source.label + " (" + formatDate(source.fecha) + ")"; });
      if (!row.salida) return esc(row.origen_label) + '<small class="scm-cm-source">Sin aviso de salida</small>';
      return esc(row.origen_label || row.caso || "—") +
        (row.motivo ? '<small class="scm-cm-source">' + esc(row.motivo) + "</small>" : "") +
        (row.fin_contrato && row.fin_contrato !== row.fin ? '<small class="scm-cm-source">Fin del contrato: ' + esc(formatDate(row.fin_contrato)) + "</small>" : "") +
        (others.length ? '<small class="scm-cm-source">También: ' + esc(others.join(" · ")) + "</small>" : "");
    }

    function endingSpec() {
      var today = todayIso();
      return {
        head: '<th>Fecha de salida</th><th>Origen</th><th>Contrato</th><th>Inmueble</th><th>Dirección</th><th>Arrendatario</th><th>Tipo</th><th>Destinación</th><th>Funcionario</th>' +
          '<th class="is-num">Canon</th><th class="is-num">Administración</th><th class="is-num">Total</th>',
        lead: 9,
        trailing: 0,
        row: function (event) {
          var row = event.row;
          var late = row.fin < today ? '<small class="scm-cm-source is-bad">' + (row.salida ? "Fecha vencida sin recibir" : "Vencido sin aviso · revisar prórroga") + "</small>" : "";
          // Solo los que no tienen salida confirmada pueden haberse renovado.
          var edit = !row.salida && canEditEnd()
            ? '<button type="button" class="scm-cm-end-btn" data-scm-cm-end="' + esc(row.id_contrato) + '" title="Si el contrato se renovó, pon su nueva fecha fin">' +
              '<span class="material-symbols-outlined" aria-hidden="true">edit_calendar</span>Actualizar fecha fin</button>'
            : "";
          return '<tr' + (row.salida && row.copropiedad ? ' class="is-coprop"' : "") + "><td>" + esc(formatDate(row.fin)) + late + edit +
            (row.imprevisto ? '<span class="scm-cm-badge is-unplanned" title="' + esc(row.imprevisto_motivo) + '">Imprevisto</span>' : "") + "</td><td>" + originCell(row) + "</td><td>" + esc(row.contrato) + (row.estado === "por_recibir" ? '<small class="scm-cm-source">Por recibir</small>' : "") + "</td><td>" + esc(row.inmueble) +
            '</td><td class="is-address">' + esc(row.direccion) + (row.copropiedad ? (row.salida ? '<span class="scm-cm-badge is-coprop">Copropiedad · ' + esc(row.copropiedad) + "</span>" : '<small class="scm-cm-source">Copropiedad · ' + esc(row.copropiedad) + "</small>") : "") +
            '</td><td class="is-name">' + esc(row.arrendatario) + "</td><td>" + esc(row.tipo || "—") + "</td><td>" + esc(row.destinacion || "—") + "</td><td>" + esc(row.funcionarioNombre || "—") +
            '</td><td class="is-num">' + esc(money(row.canon)) + '</td><td class="is-num">' + (row.admin ? esc(money(row.admin)) : '<span class="scm-cm-muted">No aplica</span>') + '</td><td class="is-num is-total">' + esc(money((row.canon || 0) + (row.admin || 0))) + "</td></tr>";
        },
      };
    }

    function renderIncreases() {
      var scope = periodOf(baseRows(state.data.increases));
      var shown = scope.shown;
      var ofType = function (list, type) { return list.filter(function (row) { return row.tipo_aumento === type; }); };
      var canon = ofType(shown, "canon");
      var admin = ofType(shown, "admin");
      var contracts = {};
      shown.forEach(function (row) { contracts[row.id_contrato || row.contrato] = true; });
      var withPercent = shown.filter(function (row) { return row.porcentaje; });
      var kpis = '<div class="scm-cm-kpis scm-cm-kpis-6">';
      kpis += kpi("Contratos con aumento", num(Object.keys(contracts).length), esc(scope.year ? scope.label : "Histórico completo"), "ocup");
      kpis += kpi("Aumentos de canon", num(canon.length), esc("Nuevo total " + compactMoney(sumOf(canon, "nuevo"))));
      kpis += kpi("Aumentos de administración", num(admin.length), esc("Nuevo total " + compactMoney(sumOf(admin, "nuevo"))));
      kpis += kpi("Canon adicional al mes", money(sumOf(canon, "diferencia")), "Diferencia frente al valor anterior", "good");
      kpis += kpi("Administración adicional al mes", money(sumOf(admin, "diferencia")), "Diferencia frente al valor anterior", "good");
      kpis += kpi("Incremento promedio", withPercent.length ? decimalFormat.format(sumOf(withPercent, "porcentaje") / withPercent.length) + "%" : "—", esc(num(withPercent.length) + " con porcentaje"), "stock");
      state.kpiHtml = kpis + "</div>";

      state.detailKind = "increase";
      state.detailEvents = shown.filter(function (row) { return !state.sub || row.tipo_aumento === state.sub; })
        .sort(function (a, b) { return a.fecha < b.fecha ? 1 : a.fecha > b.fecha ? -1 : 0; })
        .map(function (row) { return { row: row, date: row.fecha }; });
      return card("Detalle · " + scope.label, "<div data-scm-cm-detail></div>", "is-wide", subFilterHtml());
    }

    function increaseTableHtml(slice, events) {
      var rows = events.map(function (event) { return event.row; });
      return '<div class="scm-cm-table-wrap"><table class="scm-cm-table scm-cm-detail"><thead><tr><th>Fecha carta</th><th>Rige desde</th><th>Tipo</th><th>Contrato</th><th>Inmueble</th><th>Dirección</th><th>Arrendatario</th><th>Destinación</th><th>Funcionario</th>' +
        '<th class="is-num">Valor anterior</th><th class="is-num">Valor nuevo</th><th class="is-num">Diferencia</th><th class="is-num">%</th><th>Retroactivo</th></tr></thead><tbody>' +
        slice.map(function (event) {
          var row = event.row;
          return "<tr><td>" + esc(formatDate(row.fecha)) + "</td><td>" + esc(formatDate(row.vigencia || row.fecha)) + '</td><td><span class="scm-cm-badge ' + (row.tipo_aumento === "canon" ? "is-entregado" : "is-por_recibir") + '">' + esc(INCREASE_LABELS[row.tipo_aumento]) + "</span></td><td>" + esc(row.contrato) + "</td><td>" + esc(row.inmueble) +
            '</td><td class="is-address">' + esc(row.direccion) + '</td><td class="is-name">' + esc(row.arrendatario) + "</td><td>" + esc(row.destinacion || "—") + "</td><td>" + esc(row.funcionarioNombre || "—") +
            '</td><td class="is-num">' + (row.anterior ? esc(money(row.anterior)) + (row.calculado ? '<small class="scm-cm-source">calculado</small>' : "") : '<span class="scm-cm-muted">Sin dato</span>') + '</td><td class="is-num is-total">' + esc(money(row.nuevo)) +
            '</td><td class="is-num">' + (row.diferencia == null ? '<span class="scm-cm-muted">—</span>' : esc(money(row.diferencia))) + '</td><td class="is-num">' + (row.porcentaje ? esc(decimalFormat.format(row.porcentaje)) + "%" : '<span class="scm-cm-muted">—</span>') +
            '</td><td class="is-simi-obs"' + (row.retroactivo ? ' title="' + esc(row.retroactivo) + '"' : "") + ">" + (row.retroactivo ? esc(row.retroactivo) : '<span class="scm-cm-muted">—</span>') + "</td></tr>";
        }).join("") +
        '</tbody><tfoot><tr><td colspan="9">Total · ' + esc(num(rows.length) + (rows.length === 1 ? " aumento" : " aumentos")) + '</td><td class="is-num">' + esc(money(sumOf(rows, "anterior"))) + '</td><td class="is-num is-total">' + esc(money(sumOf(rows, "nuevo"))) + '</td><td class="is-num">' + esc(money(sumOf(rows, "diferencia"))) + "</td><td></td><td></td></tr></tfoot></table></div>";
    }

    function pagerHtml(total, pages) {
      var html = '<div class="scm-cm-pager"><span>' + esc(num(total) + (total === 1 ? " contrato" : " contratos")) + "</span>";
      if (pages > 1) {
        html += '<div><button type="button" class="scm-cm-btn scm-cm-btn-ghost" data-scm-cm-page="' + (state.page - 1) + '"' + (state.page === 1 ? " disabled" : "") +
          '>Anterior</button><span>Página ' + state.page + " de " + pages + '</span><button type="button" class="scm-cm-btn scm-cm-btn-ghost" data-scm-cm-page="' +
          (state.page + 1) + '"' + (state.page === pages ? " disabled" : "") + ">Siguiente</button></div>";
      }
      return html + "</div>";
    }

    // Lista del detalle (ya con todos los filtros, incluido SIMI); el informe usa la misma.
    function visibleEvents() {
      return state.detailEvents;
    }

    function simiCell(row) {
      var badge = row.estado_simi
        ? '<span class="scm-cm-badge is-simi-' + (row.estado_simi === "Correcto" ? "ok" : "bad") + '">' + esc(row.estado_simi) + "</span>"
        : '<span class="scm-cm-badge is-muted">Sin auditar</span>';
      if (!state.data.simiEnabled) return badge;
      return '<button type="button" class="scm-cm-simi-btn" data-scm-cm-simi="' + row.id + '" title="Auditar contrato ' + esc(row.contrato) + ' en SIMI">' + badge +
        '<span class="material-symbols-outlined" aria-hidden="true">edit</span></button>';
    }

    function movementSpec(isDesoc) {
      return {
        head: (isDesoc ? "<th>Fecha recibo</th><th>Fin contrato</th>" : "<th>Fecha entrega</th>") +
          '<th>Contrato</th><th>Inmueble</th><th>Dirección</th><th>Arrendatario</th><th>Tipo</th><th>Destinación</th><th>Funcionario</th>' +
          '<th class="is-num">Duración</th>' + (isDesoc ? '<th class="is-num">Permanencia</th>' : '<th class="is-num">Días de gracia</th>') +
          '<th class="is-num" title="Derechos inmobiliarios">% Derechos</th><th class="is-num" title="Tasa de administración">% Admin.</th>' +
          '<th class="is-num">Canon</th><th class="is-num">Administración</th><th class="is-num">Total</th>' + (isDesoc ? "" : "<th>Estado actual</th>") + "<th>Estado SIMI</th><th>Observaciones SIMI</th>",
        lead: isDesoc ? 13 : 12,
        trailing: isDesoc ? 2 : 3,
        row: function (event) {
          var row = event.row;
          // Si falta la fecha propia del evento, se contó con la fecha de respaldo (inicio o fin del contrato).
          var first = isDesoc ? row.recibo : row.entrega;
          var firstCell = first ? esc(formatDate(first))
            : esc(formatDate(event.date)) + '<small class="scm-cm-source">' + (isDesoc ? "fin del contrato" : "inicio del contrato") + "</small>";
          var dates = "<td>" + firstCell + "</td>" + (isDesoc ? "<td>" + (row.fin ? esc(formatDate(row.fin)) : '<span class="scm-cm-muted">—</span>') + "</td>" : "");
          return "<tr>" + dates + "<td>" + esc(row.contrato) +
            "</td><td>" + esc(row.inmueble) + '</td><td class="is-address">' + esc(row.direccion) + '</td><td class="is-name">' + esc(row.arrendatario) + "</td><td>" +
            esc(row.tipo || "—") + "</td><td>" + esc(row.destinacion || "—") + "</td><td>" + esc(row.funcionarioNombre || "—") + '</td><td class="is-num">' + (row.meses ? esc(row.meses + " meses") : "—") + "</td>" +
            (isDesoc
              ? '<td class="is-num">' + (row.permanencia == null ? "—" : esc(num(row.permanencia) + " meses")) + "</td>"
              : '<td class="is-num">' + graceCell(row) + "</td>") +
            '<td class="is-num">' + (row.derechos == null ? '<span class="scm-cm-muted">—</span>' : esc(percent(row.derechos))) + "</td>" +
            '<td class="is-num">' + (row.tasa_admin == null ? '<span class="scm-cm-muted">—</span>' : esc(percent(row.tasa_admin))) + "</td>" +
            '<td class="is-num">' + esc(money(row.canon)) + '</td><td class="is-num">' + (row.admin ? esc(money(row.admin)) : '<span class="scm-cm-muted">No aplica</span>') + "</td>" +
            '<td class="is-num is-total">' + esc(money((row.canon || 0) + (row.admin || 0))) + "</td>" +
            (isDesoc ? "" : '<td><span class="scm-cm-badge is-' + row.estado + '">' + esc(STATE_LABELS[row.estado] || row.estado) + "</span></td>") +
            "<td>" + simiCell(row) + '</td><td class="is-simi-obs"' + (row.obs_simi ? ' title="' + esc(row.obs_simi) + '"' : "") + ">" +
            (row.obs_simi ? esc(row.obs_simi) : '<span class="scm-cm-muted">—</span>') + "</td></tr>";
        },
      };
    }

    // Celdas de una fila de total: cantidad de contratos y suma de canon, administración y total.
    function totalCells(spec, events, label) {
      var rows = events.map(function (event) { return event.row; });
      var canon = sumOf(rows, "canon");
      var admin = sumOf(rows, "admin");
      return '<td colspan="' + spec.lead + '"><span class="scm-cm-sticky-label">' + esc(label + " · " + num(rows.length) + (rows.length === 1 ? " contrato" : " contratos")) + '</span></td><td class="is-num">' + esc(money(canon)) +
        '</td><td class="is-num">' + esc(money(admin)) + '</td><td class="is-num is-total">' + esc(money(canon + admin)) + "</td>" + new Array(spec.trailing + 1).join("<td></td>");
    }

    // Ocupaciones y Desocupaciones (realizadas y pendientes) sin un mes elegido: el detalle va mes a mes.
    function groupedDetail() {
      return !state.month && !!PARTS[VIEWS[state.view].part];
    }

    // Detalle de un mes: página a página. Del año entero (o de todos los años): mes a mes en la misma tabla, cada mes con su
    // franja y su fila de total, y al final el total del periodo; así las columnas quedan alineadas entre meses.
    function detailTableHtml(spec, events) {
      var columns = (spec.head.match(/<th[\s>]/g) || []).length;
      var body;
      var pages = 1;
      var grandLabel = "Total";
      if (groupedDetail()) {
        var groups = [];
        var byMonth = {};
        events.forEach(function (event) {
          var key = String(event.date || "").slice(0, 7);
          if (!byMonth[key]) {
            byMonth[key] = { label: key ? MONTHS_LONG[Number(key.slice(5, 7)) - 1] + " " + key.slice(0, 4) : "Sin fecha", events: [] };
            groups.push(byMonth[key]);
          }
          byMonth[key].events.push(event);
        });
        body = groups.map(function (group) {
          return '<tr class="scm-cm-group"><th colspan="' + columns + '" scope="rowgroup"><span class="scm-cm-sticky-label">' + esc(group.label) +
            "<span>" + esc(num(group.events.length) + (group.events.length === 1 ? " contrato" : " contratos")) + "</span></span></th></tr>" +
            group.events.map(spec.row).join("") + '<tr class="scm-cm-subtotal">' + totalCells(spec, group.events, "Total " + group.label) + "</tr>";
        }).join("");
        grandLabel = selectedYear() ? "Total " + selectedYear() : specialPeriod() === "proximas" ? "Total próximas salidas" : specialPeriod() === "vencidas" ? "Total vencidas sin recibir" : "Total general";
      } else {
        pages = Math.max(1, Math.ceil(events.length / PAGE_SIZE));
        state.page = Math.min(Math.max(1, state.page), pages);
        body = events.slice((state.page - 1) * PAGE_SIZE, state.page * PAGE_SIZE).map(spec.row).join("");
      }
      // La fila final suma todos los contratos filtrados, no solo los de la página.
      return '<div class="scm-cm-table-wrap"><table class="scm-cm-table scm-cm-detail' + (pages === 1 && groupedDetail() ? " is-grouped" : "") + '"><thead><tr>' + spec.head + "</tr></thead><tbody>" + body +
        "</tbody><tfoot><tr>" + totalCells(spec, events, grandLabel) + "</tr></tfoot></table></div>" + pagerHtml(events.length, pages);
    }

    function renderDetail() {
      var holder = content.querySelector("[data-scm-cm-detail]");
      if (!holder) return;
      var events = visibleEvents();
      if (!events.length) {
        holder.innerHTML = '<div class="scm-cm-empty">' + (state.simi ? "Ningún contrato coincide con el filtro de auditoría SIMI." : state.detailKind === "ending" ? "Ningún contrato termina en este periodo con estos filtros." : state.detailKind === "delivery" ? "No hay contratos por entregar en este periodo con estos filtros." : state.detailKind === "increase" ? "No hay aumentos en este periodo con estos filtros." : "No hay movimientos en este periodo.") + "</div>";
        return;
      }
      if (state.detailKind === "increase") {
        var pages = Math.max(1, Math.ceil(events.length / PAGE_SIZE));
        state.page = Math.min(Math.max(1, state.page), pages);
        holder.innerHTML = increaseTableHtml(events.slice((state.page - 1) * PAGE_SIZE, state.page * PAGE_SIZE), events) + pagerHtml(events.length, pages);
        return;
      }
      var spec = state.detailKind === "ending" ? endingSpec() : state.detailKind === "delivery" ? deliverySpec() : movementSpec(state.detailKind === "desoc");
      holder.innerHTML = detailTableHtml(spec, events);
    }

    function graceCell(row) {
      if (row.dias_gracia == null) return '<span class="scm-cm-muted">Sin dato</span>';
      var source = row.dias_gracia_fuente && row.dias_gracia_fuente !== "contrato"
        ? '<small class="scm-cm-source">' + (row.dias_gracia_fuente === "cierre" ? "hoja de cierre" : "mandato") + "</small>"
        : "";
      return esc(row.dias_gracia === 1 ? "1 día" : num(row.dias_gracia) + " días") + source;
    }

    // Un contrato renovado: su nueva fecha fin (posterior a la actual). Al guardar se vuelve a consultar Cartera para que
    // el contrato pase al mes de su nueva fecha.
    function openEndDate(contractId) {
      var row = state.data.ending.find(function (item) { return item.id_contrato === String(contractId); });
      var endAction = (runtime.actions || {}).contract_end_date || "";
      if (!row || !window.Swal || !endAction) return;
      var nextYear = row.fin_contrato ? String(Number(row.fin_contrato.slice(0, 4)) + 1) + row.fin_contrato.slice(4) : "";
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
        load(true);
        window.Swal.fire({ icon: "success", title: result.value.message, timer: 2600, showConfirmButton: false });
      });
    }

    // Plantilla con los contratos sin aviso del detalle que se está viendo; "Nueva fecha fin" queda vacía para llenarla.
    function downloadEndTemplate() {
      var rows = visibleEvents().map(function (event) { return event.row; }).filter(function (row) { return !row.salida; });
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
    function openEndImport() {
      var endAction = (runtime.actions || {}).contract_end_date || "";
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
        load(true);
        var errors = result.value.errors || [];
        window.Swal.fire({
          icon: errors.length ? "warning" : "success",
          title: result.value.message,
          html: errors.length ? "<ul class=\"scm-cm-end-errors\">" + errors.map(function (error) { return "<li>Contrato " + esc(error.contrato) + ": " + esc(error.motivo) + "</li>"; }).join("") + "</ul>" : "",
        });
      });
    }

    function openSimiAudit(rowId) {
      var row = state.data.rows.find(function (item) { return item.id === rowId; });
      var auditAction = (runtime.actions || {}).contract_simi_audit || "";
      if (!row || !window.Swal || !auditAction) return;
      var option = function (value, tone) {
        return '<label class="scm-cm-simi-option is-' + tone + '"><input type="radio" name="scm_cm_simi" value="' + value + '"' +
          (row.estado_simi === value ? " checked" : "") + "><span>" + value + "</span></label>";
      };
      // Condiciones que se pueden corregir en la misma auditoría; solo se envían las modificadas.
      var fields = [
        { key: "canon", label: "Canon", value: row.canon, prefix: "$" },
        { key: "admin", label: "Administración", value: row.admin, prefix: "$" },
        { key: "meses", label: "Duración (meses)", value: row.meses },
        { key: "derechos", label: "% derechos", value: row.derechos, suffix: "%" },
        { key: "tasa_admin", label: "% administración", value: row.tasa_admin, suffix: "%" },
        { key: "dias_gracia", label: "Días de gracia", value: row.dias_gracia_fuente === "contrato" ? row.dias_gracia : null,
          hint: row.dias_gracia != null && row.dias_gracia_fuente !== "contrato" ? "Sin dato en el contrato; " + (row.dias_gracia_fuente === "cierre" ? "hoja de cierre" : "mandato") + ": " + row.dias_gracia : "" },
      ].filter(function (field) { return state.data.correctable.indexOf(field.key) !== -1; });
      var initial = function (field) {
        if (field.value == null) return "";
        return field.prefix ? numberFormat.format(Math.round(field.value)) : String(field.value).replace(".", ",");
      };
      var fieldsHtml = fields.length
        ? '<fieldset class="scm-cm-simi-fields"><legend>Condiciones del contrato</legend><div>' + fields.map(function (field) {
          return '<label><span>' + esc(field.label) + "</span><span class=\"scm-cm-simi-input\">" + (field.prefix ? "<b>" + field.prefix + "</b>" : "") +
            '<input type="text" inputmode="' + (field.prefix ? "numeric" : "decimal") + '" data-scm-cm-fix="' + field.key + '"' + (field.prefix ? " data-scm-cm-money" : "") + ' data-initial="' + esc(initial(field)) + '" value="' + esc(initial(field)) + '">' +
            (field.suffix ? "<b>" + field.suffix + "</b>" : "") + "</span>" + (field.hint ? "<small>" + esc(field.hint) + "</small>" : "") + "</label>";
        }).join("") + "</div><small>Corrige solo lo que no coincide con SIMI o con el contrato firmado. El cambio queda en el historial con el valor anterior.</small></fieldset>"
        : "";
      window.Swal.fire({
        title: "Auditoría SIMI · contrato " + row.contrato,
        html: '<div class="scm-cm-simi-form"><p>Inmueble <strong>' + esc(row.inmueble || "—") + "</strong> · " + esc(row.direccion || "") + "<br>" + esc(row.arrendatario || "") + "</p>" +
          '<div class="scm-cm-simi-options" role="radiogroup" aria-label="Estado en SIMI">' + option("Correcto", "ok") + option("Incorrecto", "bad") + "</div>" +
          fieldsHtml +
          '<label class="scm-cm-simi-obs"><span>Observaciones</span><textarea rows="4" maxlength="2000" data-scm-cm-simi-obs placeholder="Qué se revisó o qué se debe corregir en SIMI">' + esc(row.obs_simi) + "</textarea></label>" +
          "<small>Al guardar queda registrado en el historial del inmueble y del contrato.</small></div>",
        width: "min(680px, 96vw)",
        showCloseButton: true,
        showCancelButton: true,
        confirmButtonText: "Guardar auditoría",
        cancelButtonText: "Cancelar",
        focusConfirm: false,
        customClass: { popup: "scm-cm-simi-swal" },
        didOpen: function (popup) {
          // Canon y administración se muestran con separador de miles mientras se escribe.
          popup.addEventListener("input", function (event) {
            var input = event.target;
            if (!input.matches || !input.matches("[data-scm-cm-money]")) return;
            var digitsBefore = input.value.slice(0, input.selectionStart || 0).replace(/\D/g, "").length;
            var digits = input.value.replace(/\D/g, "").replace(/^0+(?=\d)/, "");
            input.value = digits ? numberFormat.format(Number(digits)) : "";
            var caret = 0;
            for (var seen = 0; caret < input.value.length && seen < digitsBefore; caret++) {
              if (/\d/.test(input.value[caret])) seen++;
            }
            input.setSelectionRange(caret, caret);
          });
        },
        preConfirm: function () {
          var popup = window.Swal.getPopup();
          var checked = popup.querySelector('input[name="scm_cm_simi"]:checked');
          if (!checked) {
            window.Swal.showValidationMessage("Selecciona Correcto o Incorrecto.");
            return false;
          }
          var payload = {
            contract_id: String(row.id),
            estado_simi: checked.value,
            observaciones_estado_simi: popup.querySelector("[data-scm-cm-simi-obs]").value,
          };
          popup.querySelectorAll("[data-scm-cm-fix]").forEach(function (input) {
            if (input.value.trim() !== input.getAttribute("data-initial")) {
              payload["corrections[" + input.getAttribute("data-scm-cm-fix") + "]"] = input.value.trim();
            }
          });
          return request(auditAction, payload)
            .catch(function (error) {
              window.Swal.showValidationMessage(error.message || "No se pudo guardar la auditoría.");
              return false;
            });
        },
      }).then(function (result) {
        if (!result.isConfirmed || !result.value) return;
        row.estado_simi = result.value.estado_simi;
        row.obs_simi = result.value.observaciones_estado_simi;
        var values = result.value.values || {};
        Object.keys(values).forEach(function (key) {
          row[key] = values[key];
          if (key === "dias_gracia") row.dias_gracia_fuente = "contrato";
        });
        // La caché guardada ya no refleja el cambio; la próxima carga vuelve a consultar.
        clearCache();
        render();
        window.Swal.fire({ icon: "success", title: result.value.message, timer: 2200, showConfirmButton: false });
      });
    }

    // Excel (.xls en HTML, como el resto de exportaciones del panel) con filas verdes o rojas según SIMI.
    function exportSimiReport() {
      var events = visibleEvents();
      if (!events.length) return;
      var styles = { Correcto: "background:#C6EFCE;mso-pattern:auto none;color:#006100;", Incorrecto: "background:#FFC7CE;mso-pattern:auto none;color:#9C0006;" };
      var cell = function (value, style) {
        return '<td style="mso-number-format:\'\\@\';' + (style || "") + '">' + esc(value) + "</td>";
      };
      var rows = events.map(function (event) {
        var row = event.row;
        var style = styles[row.estado_simi] || "";
        return "<tr>" + cell(row.contrato, style) + cell(row.inmueble, style) +
          cell(row.estado_simi || "Sin auditar", style + (style ? "font-weight:bold;" : "")) + cell(row.obs_simi, style) + "</tr>";
      }).join("");
      var html = '<html><head><meta charset="UTF-8"><style>td,th{border:1px solid #b7b7b7;padding:6px;vertical-align:top}th{background:#0f1e36;color:#fff}</style></head><body>' +
        "<table><thead><tr><th>Contrato</th><th>Inmueble</th><th>Estado SIMI</th><th>Observaciones SIMI</th></tr></thead><tbody>" + rows + "</tbody></table></body></html>";
      var year = selectedYear() || "historico";
      var link = document.createElement("a");
      link.href = URL.createObjectURL(new Blob(["\ufeff" + html], { type: "application/vnd.ms-excel;charset=utf-8" }));
      link.download = "auditoria-simi-" + state.view + "-" + year + (state.month ? "-" + String(state.month).padStart(2, "0") : "") + ".xls";
      document.body.appendChild(link);
      link.click();
      setTimeout(function () {
        URL.revokeObjectURL(link.href);
        link.remove();
      }, 0);
    }

    function comparisonRows(rows, oc, de, buckets) {
      return buckets.map(function (bucket) {
        var o = oc.filter(bucket.match);
        var d = de.filter(bucket.match);
        var so = summarize(o);
        var sd = summarize(d);
        return {
          label: bucket.label,
          value: bucket.value,
          oc: so.count,
          de: sd.count,
          net: so.count - sd.count,
          canonOc: so.canon,
          canonDe: sd.canon,
          canonNet: so.canon - sd.canon,
          ratio: sd.count ? (so.count / sd.count) * 100 : null,
          stock: bucket.closing ? stockAt(rows, bucket.closing) : null,
        };
      });
    }

    function renderComparison() {
      var rows = baseRows();
      var oc = eventsOf(rows, "ocup");
      var de = eventsOf(rows, "desoc");
      var year = selectedYear();
      var today = todayIso();
      var currentYear = new Date().getFullYear();
      var month = year ? state.month : 0;
      var inPeriod = function (event) { return !year || event.y === year && (!month || event.m === month); };
      var so = summarize(oc.filter(inPeriod));
      var sd = summarize(de.filter(inPeriod));
      var closing = !year || year >= currentYear && !month ? today : month ? lastDayIso(year, month) : year + "-12-31";
      if (closing > today) closing = today;
      var stockEnd = stockAt(rows, closing);
      var net = so.count - sd.count;

      var html = '<div class="scm-cm-kpis scm-cm-kpis-6">';
      html += kpi("Ocupaciones", num(so.count), esc(compactMoney(so.canon) + " de canon"), "ocup");
      html += kpi("Desocupaciones", num(sd.count), esc(compactMoney(sd.canon) + " de canon"), "desoc");
      html += kpi("Balance neto", signed(net), net >= 0 ? "Crece la cartera arrendada" : "Se reduce la cartera arrendada", net > 0 ? "good" : net < 0 ? "bad" : "");
      html += kpi("Índice de reposición", sd.count ? Math.round((so.count / sd.count) * 100) + "%" : "—",
        esc(sd.count ? "Ocupaciones por cada 100 desocupaciones" : "Sin desocupaciones en el periodo"));
      html += kpi("Canon neto", compactMoney(so.canon - sd.canon), esc(money(so.canon - sd.canon) + " mensual"), so.canon - sd.canon >= 0 ? "good" : "bad");
      html += kpi("Inventario arrendado", num(stockEnd), esc(closing === today ? "Contratos arrendados hoy" : "Al cierre de " + formatDate(closing)), "stock");
      html += "</div>";
      state.kpiHtml = html;
      html = "";

      var periodRows;
      var exportRows;
      if (year) {
        var lastMonth = year === currentYear ? new Date().getMonth() + 1 : 12;
        periodRows = comparisonRows(rows, oc, de, MONTHS.map(function (label, index) {
          var month = index + 1;
          return {
            label: label,
            value: month,
            match: function (event) { return event.y === year && event.m === month; },
            closing: year > currentYear || month > lastMonth ? null : month === lastMonth && year === currentYear ? today : lastDayIso(year, month),
          };
        }));
        exportRows = periodRows.map(function (row) { return Object.assign({ periodo: MONTHS_LONG[row.value - 1] + " " + year }, row); });
      }
      var years = yearsAxis(oc.concat(de));
      var annualRows = comparisonRows(rows, oc, de, years.map(function (y) {
        return {
          label: String(y),
          value: y,
          match: function (event) { return event.y === y; },
          closing: y >= currentYear ? today : y + "-12-31",
        };
      }));
      if (!year) {
        exportRows = annualRows.map(function (row) { return Object.assign({ periodo: row.label }, row); });
      }

      html += card("Resumen anual", comparisonTable(annualRows.slice().reverse(), "Año", year), "is-wide",
        '<p class="scm-cm-hint">Toca un año para filtrar</p>');
      if (year) html += card("Resumen mensual " + year, comparisonTable(periodRows.filter(function (row) { return row.stock != null || row.oc || row.de; }), "Mes"), "is-wide");
      state.exportRows = exportRows;
      return html;
    }

    function comparisonTable(periodRows, firstColumn, activeYear) {
      if (!periodRows.length) return '<div class="scm-cm-empty">No hay movimientos con estos filtros.</div>';
      var clickable = firstColumn === "Año";
      return '<div class="scm-cm-table-wrap"><table class="scm-cm-table"><thead><tr><th>' + firstColumn +
        '</th><th class="is-num">Ocupaciones</th><th class="is-num">Desocupaciones</th><th class="is-num">Neto</th><th class="is-num">Reposición</th>' +
        '<th class="is-num">Canon ingresado</th><th class="is-num">Canon retirado</th><th class="is-num">Canon neto</th><th class="is-num">Inventario al cierre</th></tr></thead><tbody>' +
        periodRows.map(function (row) {
          var label = clickable
            ? '<button type="button" class="scm-cm-link" data-scm-cm-pick="year" data-value="' + row.value + '">' + esc(row.label) + "</button>"
            : esc(MONTHS_LONG[row.value - 1]);
          return '<tr class="' + (activeYear && row.value === activeYear ? "is-active" : "") + '"><td>' + label + '</td><td class="is-num">' + num(row.oc) +
            '</td><td class="is-num">' + num(row.de) + '</td><td class="is-num ' + (row.net > 0 ? "is-good" : row.net < 0 ? "is-bad" : "") + '">' + signed(row.net) +
            '</td><td class="is-num">' + (row.ratio == null ? "—" : Math.round(row.ratio) + "%") + '</td><td class="is-num">' + money(row.canonOc) +
            '</td><td class="is-num">' + money(row.canonDe) + '</td><td class="is-num ' + (row.canonNet >= 0 ? "is-good" : "is-bad") + '">' + money(row.canonNet) +
            '</td><td class="is-num">' + (row.stock == null ? "—" : num(row.stock)) + "</td></tr>";
        }).join("") + "</tbody></table></div>";
    }

    // Excel del detalle mes a mes: tras los contratos de cada mes, su fila de total; al final, el total del periodo.
    // Una fila por contrato en el mismo orden que el detalle; se suman las columnas Canon, Administracion y Total.
    function withMonthTotals(lines, events) {
      var header = lines[0];
      var sums = ["Canon", "Administracion", "Total"].map(function (title) { return header.indexOf(title); }).filter(function (index) { return index !== -1; });
      var totalLine = function (label, group) {
        var line = header.map(function () { return ""; });
        line[0] = label + " · " + group.length + (group.length === 1 ? " contrato" : " contratos");
        sums.forEach(function (index) { line[index] = group.reduce(function (sum, item) { return sum + (Number(item[index]) || 0); }, 0); });
        return line;
      };
      var out = [header];
      var month = null;
      var group = [];
      var close = function () {
        if (month === null) return;
        out = out.concat(group);
        out.push(totalLine("Total " + (month ? MONTHS_LONG[Number(month.slice(5, 7)) - 1] + " " + month.slice(0, 4) : "sin fecha"), group));
      };
      lines.slice(1).forEach(function (line, index) {
        var key = String((events[index] || {}).date || "").slice(0, 7);
        if (key !== month) {
          close();
          month = key;
          group = [];
        }
        group.push(line);
      });
      close();
      out.push(totalLine(selectedYear() ? "Total " + selectedYear() : "Total general", lines.slice(1)));
      return out;
    }

    function exportExcel() {
      if (!state.data) return;
      var lines;
      var name;
      var year = selectedYear() || "historico";
      if (state.view === "comparativo") {
        lines = [["Periodo", "Ocupaciones", "Desocupaciones", "Neto", "Reposicion %", "Canon ingresado", "Canon retirado", "Canon neto", "Inventario al cierre"]];
        (state.exportRows || []).forEach(function (row) {
          lines.push([row.periodo, row.oc, row.de, row.net, row.ratio == null ? "" : Math.round(row.ratio), row.canonOc, row.canonDe, row.canonNet, row.stock == null ? "" : row.stock]);
        });
        name = "ocupaciones-vs-desocupaciones-" + year;
      } else if (state.view === "por_terminar") {
        lines = [["Fecha de salida", "Situacion", "Fin del contrato", "Origen", "Motivo", "Caso de recibo", "Contrato", "Estado", "Inmueble", "Direccion", "Arrendatario", "Copropiedad", "Imprevisto", "Tipo inmueble", "Destinacion", "Funcionario", "Canon", "Administracion", "Total"]];
        state.detailEvents.forEach(function (event) {
          var row = event.row;
          lines.push([row.fin, row.salida ? "Con salida confirmada" : "Sin aviso de salida", row.fin_contrato || "", row.origen_label || "", row.motivo || "", row.caso || "", row.contrato, STATE_LABELS[row.estado] || row.estado, row.inmueble, row.direccion, row.arrendatario, row.copropiedad || "", row.imprevisto ? row.imprevisto_motivo : "", row.tipo, row.destinacion, row.funcionarioNombre, row.canon, row.admin || 0, (row.canon || 0) + (row.admin || 0)]);
        });
        name = "contratos-por-terminar-" + year + (state.month ? "-" + String(state.month).padStart(2, "0") : "");
      } else if (state.view === "por_entregar") {
        lines = [["Entrega prevista", "Origen de la fecha", "Hoja de cierre", "Contrato", "Inmueble", "Direccion", "Arrendatario", "Copropiedad", "Tipo inmueble", "Destinacion", "Funcionario", "Canon", "Administracion", "Total"]];
        state.detailEvents.forEach(function (event) {
          var row = event.row;
          lines.push([row.fecha, row.fuente, row.cierre, row.contrato || "Sin crear", row.inmueble, row.direccion, row.arrendatario, row.copropiedad || "", row.tipo, row.destinacion, row.funcionarioNombre, row.canon, row.admin || 0, (row.canon || 0) + (row.admin || 0)]);
        });
        name = "pendientes-por-entrega-" + year + (state.month ? "-" + String(state.month).padStart(2, "0") : "");
      } else if (state.view === "aumentos") {
        lines = [["Fecha carta", "Rige desde", "Tipo", "Contrato", "Inmueble", "Direccion", "Arrendatario", "Destinacion", "Funcionario", "Valor anterior", "Valor anterior calculado", "Valor nuevo", "Diferencia", "Porcentaje", "Retroactivo"]];
        state.detailEvents.forEach(function (event) {
          var row = event.row;
          lines.push([row.fecha, row.vigencia || row.fecha, INCREASE_LABELS[row.tipo_aumento], row.contrato, row.inmueble, row.direccion, row.arrendatario, row.destinacion, row.funcionarioNombre, row.anterior || "", row.calculado ? "Si" : "No", row.nuevo, row.diferencia == null ? "" : row.diferencia, row.porcentaje == null ? "" : row.porcentaje, row.retroactivo]);
        });
        name = "aumentos-" + year + (state.month ? "-" + String(state.month).padStart(2, "0") : "");
      } else {
        var isDesoc = state.view === "desocupaciones";
        lines = [["Fecha del movimiento", "Fecha entrega", "Fecha recibo", "Fin contrato", "Contrato", "Inmueble", "Direccion", "Arrendatario",
          "Tipo inmueble", "Destinacion", "Funcionario", "Estado", "Duracion meses", "Dias de gracia", "Fuente dias de gracia", "Canon", "Administracion", "Total", "Permanencia meses", "% Derechos", "% Administracion", "Estado SIMI", "Observaciones SIMI"]];
        state.detailEvents.forEach(function (event) {
          var row = event.row;
          lines.push([event.date, row.entrega || "", row.recibo || "", row.fin || "", row.contrato, row.inmueble, row.direccion, row.arrendatario,
            row.tipo, row.destinacion, row.funcionarioNombre, STATE_LABELS[row.estado] || row.estado, row.meses || "",
            row.dias_gracia == null ? "" : row.dias_gracia, row.dias_gracia == null ? "" : row.dias_gracia_fuente, row.canon, row.admin || 0,
            (row.canon || 0) + (row.admin || 0), row.permanencia == null ? "" : row.permanencia, row.derechos == null ? "" : row.derechos, row.tasa_admin == null ? "" : row.tasa_admin, row.estado_simi, row.obs_simi]);
        });
        name = state.view + "-" + year + (state.month ? "-" + String(state.month).padStart(2, "0") : "");
      }
      if (state.view !== "comparativo" && state.view !== "aumentos" && groupedDetail()) lines = withMonthTotals(lines, state.detailEvents);
      // Excel (.xls en HTML, como la auditoría SIMI): números como valores y el resto como texto para conservar ceros iniciales.
      var cell = function (value) {
        if (typeof value === "number" && isFinite(value)) return "<td>" + value + "</td>";
        return '<td style="mso-number-format:\'\\@\';">' + esc(value == null ? "" : value) + "</td>";
      };
      var html = '<html><head><meta charset="UTF-8"><style>td,th{border:1px solid #b7b7b7;padding:6px;vertical-align:top}th{background:#0f1e36;color:#fff}</style></head><body><table><thead><tr>' +
        lines[0].map(function (title) { return "<th>" + esc(title) + "</th>"; }).join("") + "</tr></thead><tbody>" +
        lines.slice(1).map(function (line) { return "<tr>" + line.map(cell).join("") + "</tr>"; }).join("") + "</tbody></table></body></html>";
      var link = document.createElement("a");
      link.href = URL.createObjectURL(new Blob(["\ufeff" + html], { type: "application/vnd.ms-excel;charset=utf-8" }));
      link.download = name + ".xls";
      document.body.appendChild(link);
      link.click();
      setTimeout(function () {
        URL.revokeObjectURL(link.href);
        link.remove();
      }, 0);
    }

    // Mantiene la URL y el menú superior alineados cuando se cambia de vista desde el panel.
    // Ocupaciones y Desocupaciones están en Actividades de cartera y en Métricas: se recuerda de cuál se llegó para que
    // al cambiar entre realizadas y pendientes la URL y la opción marcada sigan en ese menú.
    function syncLocation() {
      var url = null;
      try { url = new URL(window.location.href); } catch (error) { /* URL no disponible */ }
      var current = url ? url.searchParams.get("tab") || "" : "";
      // Las URL de las partes pendientes sirven a los dos menús: no cambian el de origen (si no se sabe, Cartera).
      if (["cartera_ocupaciones", "cartera_desocupaciones", "metricas_aumentos"].indexOf(current) !== -1) state.family = "cartera";
      else if (["ocupaciones", "desocupaciones", "ocupaciones_vs_desocupaciones", "metricas"].indexOf(current) !== -1) state.family = "metricas";
      else if (!state.family) state.family = "cartera";
      var tab = state.family === "cartera" && CARTERA_TABS[state.view] ? CARTERA_TABS[state.view] : VIEWS[state.view].tab;
      if (url && current !== tab) {
        url.searchParams.set("tab", tab);
        window.history.replaceState({}, "", url.toString());
      }
      // Las partes pendientes (por entregar, por terminar) dejan marcada su opción del menú: Ocupaciones o Desocupaciones.
      var part = VIEWS[state.view].part;
      var menuKey = !part ? tab : state.family === "metricas" ? (part === "ocup" ? "ocupaciones" : "desocupaciones") : VIEWS[state.view].menu;
      var item = document.querySelector('.nav-tab-dropdown-item[data-tab-key="' + menuKey + '"]');
      var menu = item ? item.closest("[data-scm-dropdown-menu]") : null;
      if (!menu) return;
      menu.querySelectorAll(".nav-tab-dropdown-item").forEach(function (pill) {
        var active = pill === item;
        pill.classList.toggle("bg-[#0f1e36]", active);
        pill.classList.toggle("text-white", active);
        pill.classList.toggle("font-semibold", active);
        pill.classList.toggle("text-slate-700", !active);
        pill.classList.toggle("font-medium", !active);
        if (active) pill.setAttribute("aria-current", "page");
        else pill.removeAttribute("aria-current");
        var icon = pill.querySelector(".material-symbols-outlined");
        if (icon) {
          icon.classList.toggle("text-white", active);
          icon.classList.toggle("text-slate-500", !active);
        }
      });
    }

    function resetDrill() {
      state.page = 1;
      state.simi = "";
      state.sub = "";
    }

    function enterView(view) {
      var leavingMonthView = MONTH_VIEWS[state.view];
      state.view = view;
      if (MONTH_VIEWS[view]) {
        state.filters.year = String(new Date().getFullYear());
        state.month = new Date().getMonth() + 1;
      } else if (leavingMonthView) {
        state.month = 0;
      }
      if (state.data) {
        // Al pasar de realizadas a pendientes se conserva el periodo si esa parte tiene datos en ese año.
        // Por terminar siempre abre en las próximas salidas, aunque sean del año que viene.
        if (view === "por_terminar") {
          state.filters.year = "proximas";
          state.month = 0;
        } else if (!validYear(state.filters.year)) {
          state.filters.year = String(new Date().getFullYear());
          state.month = 0;
        }
        fillYears();
      }
    }

    module.addEventListener("click", function (event) {
      var viewButton = event.target.closest("[data-scm-subview-target]");
      if (viewButton) {
        var view = viewButton.getAttribute("data-scm-subview-target");
        if (VIEWS[view] && view !== state.view) {
          enterView(view);
          resetDrill();
          syncLocation();
          if (state.data) render();
          else load(false);
        }
        return;
      }
      if (!state.data) {
        if (event.target.closest("[data-scm-cm-refresh]")) load(true);
        return;
      }
      if (event.target.closest("[data-scm-cm-refresh]")) {
        load(true);
        return;
      }
      if (event.target.closest("[data-scm-cm-export]")) {
        exportExcel();
        return;
      }
      var endButton = event.target.closest("[data-scm-cm-end]");
      if (endButton) {
        openEndDate(endButton.getAttribute("data-scm-cm-end"));
        return;
      }
      if (event.target.closest("[data-scm-cm-end-import]")) {
        openEndImport();
        return;
      }
      var simiButton = event.target.closest("[data-scm-cm-simi]");
      if (simiButton) {
        openSimiAudit(Number(simiButton.getAttribute("data-scm-cm-simi")));
        return;
      }
      if (event.target.closest("[data-scm-cm-simi-report]")) {
        exportSimiReport();
        return;
      }
      if (event.target.closest("[data-scm-cm-clear]")) {
        state.filters = emptyFilters();
        state.filters.year = viewDefaultYear();
        if (!validYear(state.filters.year)) state.filters.year = String(viewYears()[0] || "");
        state.month = 0;
        resetDrill();
        render();
        return;
      }
      var pick = event.target.closest("[data-scm-cm-pick]");
      if (pick) {
        var value = Number(pick.getAttribute("data-value"));
        if (pick.getAttribute("data-scm-cm-pick") === "ym") {
          // Un mes de las próximas salidas: abre ese mes de su año.
          var ym = pick.getAttribute("data-value");
          state.filters.year = ym.slice(0, 4);
          state.month = Number(ym.slice(5, 7));
        } else if (pick.getAttribute("data-scm-cm-pick") === "month") {
          state.month = state.month === value ? 0 : value;
        } else {
          state.filters.year = String(value);
          state.month = 0;
        }
        resetDrill();
        render();
        if (state.month) {
          var detail = content.querySelector("[data-scm-cm-detail]");
          if (detail) detail.scrollIntoView({ behavior: "smooth", block: "nearest" });
        }
        return;
      }
      var unset = event.target.closest("[data-scm-cm-unset]");
      if (unset) {
        var key = unset.getAttribute("data-scm-cm-unset");
        if (key === "month") state.month = 0;
        else state.filters[key] = "";
        resetDrill();
        render();
        return;
      }
      var page = event.target.closest("[data-scm-cm-page]");
      if (page && !page.disabled) {
        state.page = Number(page.getAttribute("data-scm-cm-page")) || 1;
        renderDetail();
      }
    });

    module.addEventListener("change", function (event) {
      if (event.target.matches("[data-scm-cm-simi-filter]")) {
        state.simi = event.target.value;
        state.page = 1;
        render();
        return;
      }
      if (event.target.matches("[data-scm-cm-sub-filter]")) {
        state.sub = event.target.value;
        state.page = 1;
        render();
        return;
      }
      var select = event.target.closest("[data-scm-cm-filter]");
      if (!select || !state.data || select.hasAttribute("data-scm-cm-text")) return;
      var key = select.getAttribute("data-scm-cm-filter");
      if (key === "month") {
        state.month = Number(select.value) || 0;
        resetDrill();
        render();
        return;
      }
      state.filters[key] = select.value;
      if (key === "year") state.month = 0;
      resetDrill();
      render();
    });

    var textTimer = 0;
    module.addEventListener("input", function (event) {
      var textFilter = event.target.closest("[data-scm-cm-text]");
      if (textFilter) {
        var key = textFilter.getAttribute("data-scm-cm-filter");
        var text = textFilter.value;
        window.clearTimeout(textTimer);
        textTimer = window.setTimeout(function () {
          if (!state.data) return;
          state.filters[key] = text;
          state.page = 1;
          render();
        }, 250);
        return;
      }
    });

    module.addEventListener("toggle", function (event) {
      if (event.target.matches && event.target.matches("[data-scm-cm-summary]")) state.summaryOpen = event.target.open;
    }, true);

    module.addEventListener("scm:load-contract-movements", function () {
      load(false);
    });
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
