/*
 * Sesión cerrada sin perder el trabajo. Este archivo y scm-session.css son iguales en el panel comercial y en el
 * inmobiliario: un cambio se copia tal cual en el otro. Vigila las peticiones a las API del panel (data-apis):
 * si la sesión se cerró, abre una ventana para entrar de nuevo encima de lo que haya (sin recargar: siguen los textos, los
 * archivos y las ventanas abiertas) y, al entrar, repite sola la petición que se quedó esperando. Si la persona ya volvió
 * a entrar en otra pestaña, solo renueva el token y sigue, sin preguntar.
 * También avisa sin esperar a que se guarde: al volver a la pestaña, y cada 5 minutos mientras se usa (eso mantiene viva
 * la sesión). El servidor rechaza esas peticiones antes de hacer nada, así que repetirlas no duplica registros.
 * Se incluye con SessionGuardView::tags, antes de los demás scripts. Dentro de un iframe del panel usa la del panel.
 */
(function () {
  "use strict";
  if (window.SCMSession || typeof window.fetch !== "function") return;
  var data = (document.currentScript && document.currentScript.dataset) || {};
  var nativeFetch = window.fetch.bind(window);
  var host = null;
  // Solo la del mismo panel: el otro tiene sus propios tokens.
  try { if (window.parent !== window && window.parent.SCMSession && window.parent.SCMSession.url === data.url) host = window.parent.SCMSession; } catch (_error) {}
  var apis = String(data.apis || "api").split(",");
  var tokens = null, pending = null, dialog = null, recheck = null;
  var quietUntil = 0, lastCheck = Date.now(), lastActivity = Date.now();

  function kindOf(input) {
    try {
      var url = new URL(typeof input === "string" ? input : input.url || String(input), window.location.href);
      var name = url.origin === window.location.origin ? (url.pathname.match(/([^/]+)\.php$/) || [])[1] : "";
      return apis.indexOf(name) === -1 ? "" : (name === "precaptacion-api" ? "precaptacion" : "panel");
    } catch (_error) { return ""; }
  }

  // Los módulos guardan el token con que se abrió la página: si se renovó, aquí se pone el nuevo.
  function withToken(options, kind) {
    var token = tokens && tokens[kind];
    if (!token || !options) return options;
    var next = Object.assign({}, options), body = next.body;
    if ((body instanceof FormData || body instanceof URLSearchParams) && body.has("nonce")) body.set("nonce", token);
    if (next.headers) {
      var headers = new Headers(next.headers);
      if (headers.has("X-SCM-Nonce")) { headers.set("X-SCM-Nonce", token); next.headers = headers; }
    }
    return next;
  }

  // Los formularios que se envían sin fetch (exportar a Excel) también salen con el token nuevo.
  function freshForm(form) {
    var kind = tokens ? kindOf(form.getAttribute("action") || window.location.href) : "";
    var input = kind && form.querySelector('input[name="nonce"]');
    if (input && tokens[kind]) input.value = tokens[kind];
  }
  document.addEventListener("submit", function (event) { freshForm(event.target); }, true);
  var nativeSubmit = HTMLFormElement.prototype.submit;
  HTMLFormElement.prototype.submit = function () { freshForm(this); return nativeSubmit.call(this); };

  function call(options) {
    lastCheck = Date.now();
    return nativeFetch(data.url + (options ? "" : "?persona=" + encodeURIComponent(data.persona || "")), Object.assign({ credentials: "same-origin", cache: "no-store" }, options || {}))
      .then(function (response) { return response.json(); });
  }
  function accept(state) { tokens = state.tokens; return tokens; }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
  }

  /** Ventana para entrar de nuevo: se cumple con los tokens nuevos, o con null si la persona la cierra. */
  function ask(state) {
    return new Promise(function (resolve) {
      var csrf = state.csrf || "";
      dialog = el("dialog", "scm-session");
      dialog.setAttribute("aria-labelledby", "scm-session-title");
      dialog.innerHTML = '<form class="scm-session-card" novalidate><div class="scm-session-head"><span class="scm-session-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg></span><div>'
        + '<h2 id="scm-session-title"></h2><p data-text></p></div></div>'
        + '<p class="scm-session-safe">Lo que estabas haciendo sigue aquí. Al entrar continúas donde ibas.</p>'
        + '<label>Usuario<input name="username" type="text" autocomplete="username" required></label>'
        + '<label>Contraseña<input name="password" type="password" autocomplete="current-password" required></label>'
        + '<p class="scm-session-error" role="alert" hidden></p>'
        + '<div class="scm-session-actions"><button type="button" class="scm-session-later">Ahora no</button><button type="submit" class="scm-session-enter">Entrar y continuar</button></div></form>';
      var form = dialog.querySelector("form"), user = form.elements.username, pass = form.elements.password;
      var error = dialog.querySelector(".scm-session-error"), enter = dialog.querySelector(".scm-session-enter");
      dialog.querySelector("h2").textContent = state.abierta ? "Entró otra persona en este navegador" : "Tu sesión se cerró";
      dialog.querySelector("[data-text]").textContent = state.abierta
        ? "Ahora está " + (state.nombre || "otro usuario") + " y esta página es de " + (data.nombre || "otra persona") + "."
        : "Entra de nuevo" + (data.nombre ? ", " + data.nombre : "") + ".";
      user.value = data.usuario || "";
      function finish(result) {
        if (!dialog) return;
        var node = dialog; dialog = null; recheck = null;
        if (node.open) node.close();
        node.remove();
        if (!result) quietUntil = Date.now() + 30000;
        resolve(result);
      }
      function fail(message) { error.textContent = message; error.hidden = false; }
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        if (!user.value.trim() || !pass.value) { fail("Escribe tu usuario y tu contraseña."); return; }
        var body = new FormData(form);
        body.set("_csrf_token", csrf); body.set("persona", data.persona || "");
        error.hidden = true; enter.disabled = true; enter.textContent = "Entrando…";
        call({ method: "POST", body: body }).then(function (answer) {
          var info = answer.data || {};
          if (answer.success && info.misma) { finish(accept(info)); return; }
          csrf = info.csrf || csrf; pass.value = ""; pass.focus();
          fail(info.message || "No se pudo entrar. Intenta de nuevo.");
        }).catch(function () { fail("No hay conexión con el servidor. Intenta de nuevo."); })
          .then(function () { enter.disabled = false; enter.textContent = "Entrar y continuar"; });
      });
      dialog.querySelector(".scm-session-later").addEventListener("click", function () { finish(null); });
      dialog.addEventListener("cancel", function (event) { event.preventDefault(); });
      // Las ventanas de debajo (SweetAlert, modales) escuchan Escape, Tab y Enter en toda la página.
      dialog.addEventListener("keydown", function (event) { event.stopPropagation(); });
      // Si entró en otra pestaña mientras tanto, esta sigue sola al volver.
      recheck = function () { call().then(function (answer) { var info = answer.data || {}; if (info.misma) finish(accept(info)); else csrf = info.csrf || csrf; }).catch(function () {}); };
      document.body.appendChild(dialog);
      dialog.showModal();
      (user.value ? pass : user).focus();
    });
  }

  /** Tokens que sirven ahora: si hace falta, pide entrar de nuevo. Una sola ventana aunque fallen varias peticiones. */
  function renew() {
    if (host) return host.renew().then(function (result) { if (result) tokens = result; return result; });
    if (pending) return pending;
    if (Date.now() < quietUntil) return Promise.resolve(null);
    pending = call().then(function (answer) {
      var state = answer.data || {};
      return state.misma ? accept(state) : ask(state);
    });
    var clear = function () { pending = null; };
    pending.then(clear, clear);
    return pending;
  }

  window.fetch = function (input, options) {
    var kind = kindOf(input);
    if (!kind) return nativeFetch(input, options);
    return nativeFetch(input, withToken(options, kind)).then(function (response) {
      if (response.status !== 401 && response.headers.get("X-SCM-Auth") !== "csrf-expired") return response;
      var since = Date.now(), aborted = options && options.signal && options.signal.aborted;
      return renew().then(function (result) {
        if (!result) return response;
        var again = withToken(options, kind);
        // El tiempo límite de la petición corrió mientras la persona escribía su contraseña: no cuenta para la repetición.
        if (!aborted && again && again.signal && again.signal.aborted && Date.now() - since > 1000) { again = Object.assign({}, again); delete again.signal; }
        return nativeFetch(input, again);
      }, function () { return response; });
    });
  };
  window.SCMSession = { renew: renew, url: data.url || "" };
  function onActivity(callback) {
    ["pointerdown", "keydown", "input"].forEach(function (name) { document.addEventListener(name, callback, { passive: true, capture: true }); });
  }
  if (host) {
    // La actividad dentro del iframe no llega al panel: se le avisa (una vez por minuto) para que mantenga viva la sesión.
    var told = 0;
    onActivity(function () {
      if (Date.now() - told < 60000) return;
      told = Date.now();
      window.parent.postMessage({ type: "scm-session-activity" }, window.location.origin);
    });
    return;
  }
  if (!data.url) return;

  function check() {
    if (pending) { if (recheck) recheck(); return; }
    if (Date.now() < quietUntil) return;
    renew().catch(function () { /* Sin conexión no es sesión cerrada: se vuelve a mirar después. */ });
  }
  onActivity(function () { lastActivity = Date.now(); });
  function back() { if (document.visibilityState === "visible" && (recheck || Date.now() - lastCheck > 60000)) check(); }
  document.addEventListener("visibilitychange", back);
  window.addEventListener("focus", back);
  window.addEventListener("message", function (event) {
    if (event.origin === window.location.origin && event.data && event.data.type === "scm-session-activity") lastActivity = Date.now();
  });
  window.setInterval(function () {
    if (document.visibilityState === "visible" && Date.now() - lastActivity < 600000 && Date.now() - lastCheck > 290000) check();
  }, 60000);
})();
