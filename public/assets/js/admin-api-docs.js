(function () {
  "use strict";

  // Métricas › Contratos › API de contratos: arma la URL y el comando curl de ?reporte=contratos
  // con el periodo y los filtros elegidos. No llama a la API ni conoce el token.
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
    try { document.execCommand("copy"); done(); } catch (error) { /* el usuario puede copiar a mano */ }
    document.body.removeChild(area);
  }

  function init(root) {
    if (root.getAttribute("data-scm-api-docs-ready") === "1") return;
    root.setAttribute("data-scm-api-docs-ready", "1");
    var endpoint = root.getAttribute("data-endpoint") || "";
    var builder = root.querySelector("[data-scm-api-docs-builder]");
    var outputs = {
      url: root.querySelector('[data-scm-api-docs-out="url"]'),
      curl: root.querySelector('[data-scm-api-docs-out="curl"]'),
    };
    function field(name) { return builder.querySelector('[data-api-field="' + name + '"]'); }

    function build() {
      var period = field("periodo").value;
      builder.querySelectorAll("[data-api-period]").forEach(function (label) {
        label.hidden = label.getAttribute("data-api-period") !== period;
      });
      var params = [["reporte", "contratos"]];
      if (period === "mes") params.push(["mes", field("mes").value]);
      if (period === "anio") params.push(["anio", field("anio").value]);
      if (period === "rango") {
        params.push(["desde", field("desde").value]);
        params.push(["hasta", field("hasta").value]);
      }
      ["destinacion", "estado", "auditoria_simi", "funcionario", "tipo", "arrendatario", "inmueble", "contrato"].forEach(function (name) {
        var value = field(name).value.trim();
        if (value) params.push([name, value]);
      });
      if (field("detalle").checked) params.push(["detalle", "1"]);
      var query = params.filter(function (pair) { return pair[1]; }).map(function (pair) {
        return pair[0] + "=" + encodeURIComponent(pair[1]);
      }).join("&");
      var url = endpoint + "?" + query;
      outputs.url.textContent = url;
      outputs.curl.textContent = 'curl -H "X-Api-Key: TU_TOKEN" "' + url + '"';
    }

    builder.addEventListener("input", build);
    builder.addEventListener("change", build);
    root.addEventListener("click", function (event) {
      var direct = event.target.closest("[data-scm-api-docs-copy]");
      if (direct) {
        copyText(direct.getAttribute("data-scm-api-docs-copy"), direct);
        return;
      }
      var target = event.target.closest("[data-scm-api-docs-copy-target]");
      if (target) {
        copyText(outputs[target.getAttribute("data-scm-api-docs-copy-target")].textContent, target);
      }
    });
    build();
  }

  function boot() {
    document.querySelectorAll("[data-scm-api-docs]").forEach(init);
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})();
