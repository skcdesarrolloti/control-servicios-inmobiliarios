(function () {
  "use strict";

  // Métricas › Documentación API externas (MetricsApiDocsView): cambia de apartado desde las pestañas o el menú
  // superior y arma la URL y el comando curl de cada reporte. No llama a la API ni conoce el token.
  var MENU_VIEWS = {
    api_docs_casos: "casos",
    api_docs_mantenimiento: "mantenimiento",
    api_docs_servicios: "servicios",
    api_docs_contratos: "contratos",
    api_docs_presupuesto: "presupuesto",
  };

  function copyText(text, button) {
    var done = function () {
      if (!button) return;
      button.classList.add("is-copied");
      setTimeout(function () { button.classList.remove("is-copied"); }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done);
      return;
    }
    var area = document.createElement("textarea");
    area.value = text;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.opacity = "0";
    document.body.appendChild(area);
    area.select();
    try { document.execCommand("copy"); done(); } catch (error) { /* se puede copiar a mano */ }
    document.body.removeChild(area);
  }

  function initBuilder(builder, endpoint) {
    var report = builder.getAttribute("data-report");
    var outputs = {
      url: builder.querySelector('[data-scm-api-docs-out="url"]'),
      curl: builder.querySelector('[data-scm-api-docs-out="curl"]'),
    };
    function field(name) { return builder.querySelector('[data-api-field="' + name + '"]'); }

    function build() {
      var params = [["reporte", report]];
      var period = field("periodo");
      if (period) {
        builder.querySelectorAll("[data-api-period]").forEach(function (label) {
          label.hidden = label.getAttribute("data-api-period") !== period.value;
        });
        if (period.value === "mes") params.push(["mes", field("mes").value]);
        if (period.value === "anio") params.push(["anio", field("anio").value]);
        if (period.value === "rango") {
          params.push(["desde", field("desde").value]);
          params.push(["hasta", field("hasta").value]);
        }
      } else if (field("anio") && field("mes")) {
        // Presupuesto: año y mes de Reportes, sin periodo libre.
        params.push(["anio", field("anio").value]);
        params.push(["mes", field("mes").value]);
      }
      builder.querySelectorAll("[data-api-param]").forEach(function (input) {
        var name = input.getAttribute("data-api-param");
        if (input.type === "checkbox") {
          if (input.checked) params.push([name, "1"]);
          return;
        }
        var value = String(input.value || "").trim();
        if (value) params.push([name, value]);
      });
      var query = params.filter(function (pair) { return pair[1]; }).map(function (pair) {
        return pair[0] + "=" + encodeURIComponent(pair[1]);
      }).join("&");
      var url = endpoint + "?" + query;
      outputs.url.textContent = url;
      outputs.curl.textContent = 'curl -H "X-Api-Key: TU_TOKEN" "' + url + '"';
    }

    builder.addEventListener("input", build);
    builder.addEventListener("change", build);
    builder.addEventListener("click", function (event) {
      var target = event.target.closest("[data-scm-api-docs-copy-target]");
      if (target) copyText(outputs[target.getAttribute("data-scm-api-docs-copy-target")].textContent, target);
    });
    build();
  }

  function init(root) {
    if (root.getAttribute("data-scm-api-docs-ready") === "1") return;
    root.setAttribute("data-scm-api-docs-ready", "1");
    var endpoint = root.getAttribute("data-endpoint") || "";
    root.querySelectorAll("[data-scm-api-docs-builder]").forEach(function (builder) { initBuilder(builder, endpoint); });

    function show(view, syncUrl) {
      var panel = root.querySelector('[data-scm-api-docs-panel="' + view + '"]');
      if (!panel) return;
      root.querySelectorAll("[data-scm-api-docs-panel]").forEach(function (item) { item.hidden = item !== panel; });
      var tabKey = "";
      root.querySelectorAll("[data-scm-api-docs-view]").forEach(function (tab) {
        var active = tab.getAttribute("data-scm-api-docs-view") === view;
        tab.setAttribute("aria-selected", active ? "true" : "false");
        if (active) tabKey = tab.getAttribute("data-tab-key") || "";
      });
      if (syncUrl && tabKey) {
        try {
          var url = new URL(window.location.href);
          url.searchParams.set("tab", tabKey);
          window.history.replaceState({}, "", url.toString());
        } catch (error) { /* URL no disponible */ }
      }
    }

    // Exportar PDF: lo genera el servidor (scm_metrics_api_docs_pdf) y se ve en un popup del panel con Descargar.
    var modal = root.querySelector("[data-scm-api-docs-modal]");
    var modalBody = root.querySelector("[data-scm-api-docs-pdf-body]");
    var scope = root.querySelector("[data-scm-api-docs-pdf-scope]");
    var download = root.querySelector("[data-scm-api-docs-pdf-download]");
    var pdfUrl = "";
    var pdfRequest = 0;
    function message(text, isError) {
      modalBody.innerHTML = "";
      var p = document.createElement("p");
      p.className = "scm-apidoc-modal-msg" + (isError ? " is-error" : "");
      p.textContent = text;
      modalBody.appendChild(p);
    }
    function loadPdf() {
      var app = document.getElementById("scm-app");
      var core = window.SCMAdminCore;
      var runtime = core && app ? core.parseRuntime(app) : null;
      if (pdfUrl) { URL.revokeObjectURL(pdfUrl); pdfUrl = ""; }
      download.hidden = true;
      if (!runtime) { message("No se pudo leer la configuración del panel. Recarga la página.", true); return; }
      var request = ++pdfRequest;
      message("Generando el PDF…", false);
      var body = new FormData();
      body.append("action", "scm_metrics_api_docs_pdf");
      body.append("nonce", runtime.nonce || "");
      body.append("apartado", scope.value);
      fetch(runtime.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" }).then(function (response) {
        if ((response.headers.get("Content-Type") || "").indexOf("application/pdf") === 0) return response.blob();
        return response.json().then(function (json) {
          throw new Error((json && json.data && json.data.message) || "No se pudo generar el PDF.");
        }, function () { throw new Error("No se pudo generar el PDF."); });
      }).then(function (blob) {
        if (request !== pdfRequest) return;
        pdfUrl = URL.createObjectURL(blob);
        modalBody.innerHTML = "";
        var frame = document.createElement("iframe");
        frame.title = "Documentación API externas";
        frame.src = pdfUrl;
        modalBody.appendChild(frame);
        download.href = pdfUrl;
        download.download = "documentacion-api-" + (scope.value || "completa") + ".pdf";
        download.hidden = false;
      }).catch(function (error) {
        if (request === pdfRequest) message(error.message, true);
      });
    }
    function closeModal() {
      modal.hidden = true;
      pdfRequest++;
      modalBody.innerHTML = "";
      if (pdfUrl) { URL.revokeObjectURL(pdfUrl); pdfUrl = ""; }
    }
    scope.addEventListener("change", loadPdf);
    modal.addEventListener("click", function (event) {
      if (event.target === modal || event.target.closest("[data-scm-api-docs-pdf-close]")) closeModal();
    });
    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape" && !modal.hidden) closeModal();
    });

    root.addEventListener("click", function (event) {
      if (event.target.closest("[data-scm-api-docs-pdf]")) {
        modal.hidden = false;
        loadPdf();
        return;
      }
      var tab = event.target.closest("[data-scm-api-docs-view]");
      if (tab) {
        show(tab.getAttribute("data-scm-api-docs-view"), true);
        return;
      }
      var direct = event.target.closest("[data-scm-api-docs-copy]");
      if (direct) copyText(direct.getAttribute("data-scm-api-docs-copy"), direct);
    });
    // Opción del menú Métricas › Documentación API externas (footer.php emite el evento con su data-tab-key).
    document.addEventListener("scm:menu-tab-selected", function (event) {
      var view = MENU_VIEWS[String((event.detail && event.detail.tab) || "")];
      if (view) show(view, false);
    });
    // Al hacer clic en el menú el evento llega 200 ms después: se cambia antes para no mostrar el apartado anterior.
    document.addEventListener("click", function (event) {
      var item = event.target.closest(".nav-tab-pill[data-tab-key]");
      var view = item ? MENU_VIEWS[item.getAttribute("data-tab-key")] : "";
      if (view) show(view, false);
    }, true);
  }

  function boot() {
    document.querySelectorAll("[data-scm-api-docs]").forEach(init);
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})();
