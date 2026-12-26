(function () {
  "use strict";

  // Configuración › grupos (Avisos y responsables, Casos, Módulos, Guías), como en el panel comercial: cada grupo es un
  // popup con una pestaña por sección. Cada sección sigue siendo su propio modal (con su guardado y sus permisos); este
  // archivo abre la primera sección permitida, le monta encima la barra de pestañas del grupo y, al cambiar de pestaña,
  // cierra el modal actual y abre el otro. El botón de cada sección sigue en el menú (oculto, data-scm-config-sources):
  // los permisos lo ocultan y su módulo lo escucha para abrir el modal (includes/footer.php y cada módulo).

  var menu = document.getElementById("global-config-dropdown-menu");
  var menuBtn = document.getElementById("btn-global-configuracion");
  if (!menu) return;

  function esc(value) {
    return String(value == null ? "" : value).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function visible(el) {
    if (!el || el.hidden || !el.isConnected) return false;
    var style = window.getComputedStyle(el);
    return style.display !== "none" && style.visibility !== "hidden";
  }
  function clickFirst(scope, selector) {
    var button = scope.querySelector(selector);
    if (button) button.click();
  }

  // Dónde está cada sección cuando está abierta (dialog: donde va la barra) y cómo se cierra.
  function classModal(id, dialogSelector, closeSelector) {
    return function () {
      var overlay = document.getElementById(id);
      if (!overlay || !overlay.classList.contains("open") || !visible(overlay)) return null;
      return { dialog: overlay.querySelector(dialogSelector) || overlay, close: function () { clickFirst(overlay, closeSelector); } };
    };
  }
  // Modales de admin-tools.js y admin-owner-credits.js: .scm-cia-modal con su atributo de cierre.
  function ciaModal(closeAttr, matches) {
    return function () {
      var overlays = document.querySelectorAll(".scm-cia-modal");
      for (var i = 0; i < overlays.length; i++) {
        var overlay = overlays[i];
        if (!overlay.querySelector("[" + closeAttr + "]") || !visible(overlay) || (matches && !matches(overlay))) continue;
        return {
          dialog: overlay.querySelector("section") || overlay,
          close: function () { clickFirst(overlay, "button[" + closeAttr + "], [" + closeAttr + "]"); },
        };
      }
      return null;
    };
  }
  function swalModal() {
    if (!window.Swal || !window.Swal.isVisible()) return null;
    var popup = window.Swal.getPopup();
    return popup ? { dialog: popup, close: function () { window.Swal.close(); }, swal: true } : null;
  }

  var SECTIONS = {
    notifications: classModal("scm-internal-notifications-modal", ".scm-tw-dialog", "#scm-close-internal-notifications"),
    "guardian-settings": classModal("scm-pqr-settings-modal", ".scm-tw-dialog", "#scm-close-pqr-settings"),
    "employee-settings-transfer": ciaModal("data-employee-settings-close"),
    "due-settings": swalModal,
    "ticket-topic-settings": classModal("scm-ticket-topic-settings-modal", ".scm-tw-dialog", "#scm-close-ticket-topic-settings"),
    "case-catalog-settings": classModal("scm-case-catalog-settings-modal", ".scm-tw-dialog", "#scm-close-case-catalog-settings"),
    "legal-case-settings": function () {
      var card = document.querySelector('.scm-lc-modal-card[aria-label="Configuración de casos jurídicos"]');
      var holder = card && card.closest(".scm-lc-modal");
      if (!holder || !visible(holder)) return null;
      return { dialog: card, close: function () { clickFirst(card, "[data-scm-lc-close]"); } };
    },
    "calendar-category-settings": ciaModal("data-calcat-close"),
    "quote-fee-settings": ciaModal("data-quote-fee-close"),
    "closing-policy-settings": ciaModal("data-cpp-close"),
    "owner-credit-settings": ciaModal("data-owner-credit-dismiss", function (overlay) {
      var title = overlay.querySelector("[data-owner-credit-title]");
      return !!title && title.textContent.trim() === "Configuración de créditos";
    }),
    "cleaning-settings": ciaModal("data-cleaning-settings-close"),
    "survey-settings": ciaModal("data-survey-settings-close"),
    "actas-guide": swalModal,
    guide: classModal("scm-guide-modal", ".scm-go-dialog", "#scm-close-guide"),
  };

  function source(action) {
    return menu.querySelector('[data-scm-config-sources] [data-scm-config-action="' + action + '"]');
  }
  // Los permisos ocultan el botón de la sección (regla CSS del runtime, style.display o hidden).
  function permitted(action) {
    var button = source(action);
    return !!button && !!SECTIONS[action] && !button.hidden && window.getComputedStyle(button).display !== "none";
  }
  function groupTabs(button) {
    var tabs = [];
    try {
      tabs = JSON.parse(button.getAttribute("data-scm-config-group-tabs") || "[]");
    } catch (_error) {
      tabs = [];
    }
    return tabs.filter(function (tab) { return permitted(tab[0]); });
  }

  // Un grupo sin secciones permitidas no sale en el menú.
  function refreshMenu() {
    menu.querySelectorAll("[data-scm-config-group-open]").forEach(function (button) {
      button.style.display = groupTabs(button).length ? "" : "none";
    });
  }
  if (menuBtn) menuBtn.addEventListener("click", function () { window.setTimeout(refreshMenu, 0); });
  refreshMenu();

  var state = null;
  var timer = 0;

  var stage = null;
  var framed = null;

  // Quita la barra y el tamaño común del modal en que estaban.
  function removeBars() {
    document.querySelectorAll("[data-scm-cfg-group-bar]").forEach(function (bar) { bar.remove(); });
    if (framed) framed.classList.remove("scm-cfg-framed");
    framed = null;
  }
  // Mientras llega la sección siguiente, este marco ocupa el lugar del modal: la ventana no parece cerrarse.
  function hideStage() {
    if (stage) stage.remove();
    stage = null;
  }
  function showStage() {
    hideStage();
    stage = document.createElement("div");
    stage.className = "scm-cfg-stage";
    stage.setAttribute("data-scm-cfg-stage", "");
    stage.innerHTML = '<div class="scm-cfg-framed scm-cfg-stage-frame" role="dialog" aria-modal="true" aria-label="' + esc(state.title) + '"><button type="button" class="scm-cfg-stage-close" data-scm-cfg-stage-close aria-label="Cerrar">&times;</button><p role="status">Cargando…</p></div>';
    stage.firstChild.insertBefore(buildBar(), stage.firstChild.firstChild);
    document.body.appendChild(stage);
  }
  function stop() {
    state = null;
    window.clearInterval(timer);
    timer = 0;
    hideStage();
    removeBars();
    document.documentElement.classList.remove("scm-cfg-group-open");
  }

  function mount(dialog) {
    var current = dialog.querySelector(":scope > [data-scm-cfg-group-bar]");
    if (current && current.getAttribute("data-active") === state.active) return;
    removeBars();
    framed = dialog;
    dialog.classList.add("scm-cfg-framed");
    dialog.insertBefore(buildBar(), dialog.firstChild);
  }
  function buildBar() {
    var bar = document.createElement("div");
    bar.className = "scm-cfg-group-bar";
    bar.setAttribute("data-scm-cfg-group-bar", "");
    bar.setAttribute("data-active", state.active);
    bar.innerHTML = '<span class="scm-cfg-group-eyebrow">Configuración · ' + esc(state.title) + "</span>" +
      '<div class="scm-cfg-group-tabs" role="tablist" aria-label="' + esc(state.title) + '">' + state.tabs.map(function (tab) {
        var active = tab[0] === state.active;
        return '<button type="button" role="tab" aria-selected="' + (active ? "true" : "false") + '" data-scm-cfg-tab="' + esc(tab[0]) + '">' + esc(tab[1]) + "</button>";
      }).join("") + "</div>";
    return bar;
  }

  function tick() {
    if (!state) return;
    var found = SECTIONS[state.active]();
    if (found) {
      // Otro popup (un aviso de guardado o una confirmación) no es la sección: no lleva barra ni su tamaño.
      if (found.swal && state.seen && framed && framed !== found.dialog) { stop(); return; }
      state.seen = true;
      state.missing = 0;
      mount(found.dialog);
      hideStage();
      return;
    }
    // Cerrado con su X o Esc (o no abrió): se deja de seguir el grupo.
    if (state.seen) {
      state.missing += 1;
      if (state.missing > 3) stop();
    } else if (Date.now() - state.started > 15000) {
      stop();
    }
  }

  // Hasta que abre, se revisa en cada cuadro y no cada 300 ms: el cambio se ve inmediato.
  function waitForOpen(waiting) {
    if (!state || state !== waiting.state || state.active !== waiting.action || state.seen) return;
    tick();
    window.requestAnimationFrame(function () { waitForOpen(waiting); });
  }

  function go(action) {
    if (!state || !permitted(action)) return;
    if (state.active && state.active !== action) {
      var current = SECTIONS[state.active]();
      if (current) {
        current.close();
        // Si el módulo pidió confirmar los cambios sin guardar y el funcionario se quedó, no se cambia de pestaña.
        if (!current.swal && SECTIONS[state.active]()) return;
      }
    }
    removeBars();
    state.active = action;
    state.seen = false;
    state.missing = 0;
    state.started = Date.now();
    var button = source(action);
    if (button) button.click();
    tick();
    if (!state || state.seen) return;
    showStage();
    waitForOpen({ state: state, action: action });
  }

  function openGroup(button) {
    var tabs = groupTabs(button);
    menu.classList.add("hidden");
    if (menuBtn) menuBtn.setAttribute("aria-expanded", "false");
    if (!tabs.length) return;
    stop();
    state = { title: button.getAttribute("data-scm-config-group-title") || "", tabs: tabs, active: "", seen: false, missing: 0, started: Date.now() };
    timer = window.setInterval(tick, 300);
    document.documentElement.classList.add("scm-cfg-group-open");
    go(tabs[0][0]);
  }

  menu.addEventListener("click", function (event) {
    var button = event.target.closest("[data-scm-config-group-open]");
    if (!button) return;
    event.preventDefault();
    openGroup(button);
  });
  // En captura: algunos modales detienen la propagación de sus clics.
  document.addEventListener("click", function (event) {
    if (event.target.closest && event.target.closest("[data-scm-cfg-stage-close]")) { stop(); return; }
    var tab = event.target.closest && event.target.closest("[data-scm-cfg-tab]");
    if (!tab) return;
    event.preventDefault();
    event.stopPropagation();
    if (state && tab.getAttribute("data-scm-cfg-tab") !== state.active) go(tab.getAttribute("data-scm-cfg-tab"));
  }, true);

  var style = document.createElement("style");
  // scm-cfg-framed: todas las secciones de un grupo con el mismo tamaño y lugar. El selector repetido gana a los
  // !important de cada módulo.
  var F = ".scm-cfg-framed.scm-cfg-framed.scm-cfg-framed";
  var FRAMED = "html.scm-cfg-group-open:root " + F + ",html.scm-cfg-group-open #scm-app#scm-app#scm-app " + F;
  style.textContent = [
    "html.scm-cfg-group-open,html.scm-cfg-group-open body{overflow:hidden!important}",
    FRAMED + "{position:fixed!important;inset:0!important;margin:auto!important;box-sizing:border-box!important;width:min(1180px,calc(100vw - 24px))!important;max-width:none!important;height:min(860px,calc(100dvh - 32px))!important;max-height:none!important;min-height:0!important;align-content:start}",
    // Sin animación de entrada: al cambiar de pestaña se vería como cerrar y abrir.
    FRAMED + ",html.scm-cfg-group-open .swal2-container,html.scm-cfg-group-open .swal2-popup{animation:none!important;transition:none!important}",
    ".scm-cfg-stage{position:fixed;inset:0;z-index:2147483000;background:rgba(6,29,73,.62);-webkit-backdrop-filter:blur(12px);backdrop-filter:blur(12px);font-family:Poppins,system-ui,sans-serif}",
    ".scm-cfg-stage-frame{display:flex;flex-direction:column;overflow:hidden;border-radius:14px;background:#f6f8fa;box-shadow:0 25px 60px rgba(6,29,73,.36)}",
    ".scm-cfg-stage-frame>p{margin:auto;color:#5a6a85;font-size:13px}",
    ".scm-cfg-stage-close{position:absolute;top:8px;right:14px;width:34px;height:34px;padding:0;border:0;border-radius:8px;background:rgba(255,255,255,.12);color:#fff;font-size:20px;line-height:1;cursor:pointer}",
    ".scm-cfg-group-bar{display:flex;flex-wrap:wrap;align-items:center;gap:6px 14px;flex:0 0 auto;margin:0;padding:10px 60px 10px 18px;background:#0b1a36;border-bottom:1px solid rgba(255,255,255,.08);text-align:left;font-family:inherit;line-height:1.2;box-sizing:border-box;width:100%}",
    ".scm-cfg-group-eyebrow{color:#9fb0d0;font-size:10px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;white-space:nowrap}",
    ".scm-cfg-group-tabs{display:flex;flex-wrap:wrap;gap:3px;padding:3px;border-radius:11px;background:rgba(255,255,255,.08);max-width:100%}",
    ".scm-cfg-group-tabs button{margin:0;padding:6px 12px;border:0;border-radius:8px;background:transparent;color:#dbe3ee;font:inherit;font-size:12px;font-weight:600;cursor:pointer;white-space:nowrap}",
    ".scm-cfg-group-tabs button:hover{color:#fff;background:rgba(255,255,255,.12)}",
    ".scm-cfg-group-tabs button[aria-selected=true]{background:#f8cf4a;color:#061d49;box-shadow:0 1px 3px rgba(0,0,0,.25)}",
    ".scm-cfg-group-tabs button:focus-visible{outline:2px solid #fff;outline-offset:1px}",
    ".swal2-popup>.scm-cfg-group-bar{grid-column:1/-1;border-radius:inherit;border-bottom-left-radius:0;border-bottom-right-radius:0}",
    "@media (max-width:640px){.scm-cfg-group-bar{padding:8px 52px 8px 12px}.scm-cfg-group-tabs{flex-wrap:nowrap;overflow-x:auto}}",
  ].join("\n");
  document.head.appendChild(style);
})();
