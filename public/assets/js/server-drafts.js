// Copia en el servidor de los borradores del panel (borrador.php → tabla scm_form_drafts, la misma del panel comercial).
// Cada formulario sigue guardando su copia local (con fotos y archivos); esta capa envía la misma información sin
// archivos para recuperarla en otro equipo. Uso: ScmServerDrafts.put(clave, datos), .get(clave), .remove(clave) y
// .pick(local, servidor, fecha) para quedarse con la más reciente (en empate gana la local, que trae las fotos).
// Sin sesión o sin conexión no hace nada: el borrador local sigue funcionando igual.
(function () {
  "use strict";
  if (window.ScmServerDrafts) return;
  var script = document.currentScript;
  var endpoint = (function () {
    try { return new URL("../../borrador.php", script && script.src ? script.src : window.location.href).href; }
    catch (error) { return "borrador.php"; }
  })();
  var DELAY = 1500;
  var KEEPALIVE_LIMIT = 60000;
  var pending = {};
  var chains = {};
  var disabled = false;

  function isBinary(value) {
    return (typeof Blob !== "undefined" && value instanceof Blob) || (typeof ArrayBuffer !== "undefined" && value instanceof ArrayBuffer);
  }

  // Quita fotos y archivos: un Blob/File o un objeto que lo envuelve ({blob, name, …}) sale de las listas.
  function plain(value) {
    if (value === null || typeof value !== "object") return typeof value === "function" ? undefined : value;
    if (isBinary(value)) return undefined;
    if (Array.isArray(value)) {
      var list = [];
      value.forEach(function (item) {
        if (isBinary(item) || (item && typeof item === "object" && !Array.isArray(item) && isBinary(item.blob))) return;
        var clean = plain(item);
        if (clean !== undefined) list.push(clean);
      });
      return list;
    }
    var out = {};
    Object.keys(value).forEach(function (name) {
      var clean = plain(value[name]);
      if (clean !== undefined) out[name] = clean;
    });
    return out;
  }

  function request(body, keepalive) {
    if (disabled) return Promise.resolve(null);
    var text = JSON.stringify(body);
    return fetch(endpoint, {
      method: "POST",
      credentials: "same-origin",
      keepalive: !!keepalive && text.length < KEEPALIVE_LIMIT,
      headers: { "Content-Type": "application/json", Accept: "application/json", "X-SCM-Draft": "1" },
      body: text,
    }).then(function (response) {
      // Sin sesión (página pública o sesión vencida): se queda en el navegador sin volver a intentar en esta página.
      if (response.status === 401 || response.status === 404) disabled = true;
      return response.ok ? response.json() : null;
    }).then(function (json) {
      return json && json.success ? json.data : null;
    }).catch(function () { return null; });
  }

  // Una petición a la vez por clave: un guardado lento no puede llegar después de borrar.
  function queue(key, task) {
    var next = (chains[key] || Promise.resolve()).then(task, task);
    chains[key] = next.then(function () {}, function () {});
    return next;
  }

  function flush(key, keepalive) {
    var item = pending[key];
    if (!item) return Promise.resolve(null);
    window.clearTimeout(item.timer);
    delete pending[key];
    return queue(key, function () { return request({ operation: "save", key: key, data: item.data }, keepalive); });
  }

  function put(key, data) {
    if (!key || disabled || !data || typeof data !== "object") return;
    var clean = plain(data);
    var item = pending[key] || (pending[key] = {});
    item.data = clean;
    window.clearTimeout(item.timer);
    item.timer = window.setTimeout(function () { flush(key, false); }, DELAY);
  }

  function get(key) {
    if (!key) return Promise.resolve(null);
    var timeout = new Promise(function (resolve) { window.setTimeout(function () { resolve(null); }, 5000); });
    var load = queue(key, function () { return request({ operation: "get", key: key }); }).then(function (data) {
      return data && data.draft && typeof data.draft === "object" ? data.draft : null;
    });
    return Promise.race([load, timeout]);
  }

  function remove(key) {
    if (!key) return Promise.resolve(null);
    if (pending[key]) { window.clearTimeout(pending[key].timer); delete pending[key]; }
    return queue(key, function () { return request({ operation: "delete", key: key }); });
  }

  // { value, fromServer }: la copia más reciente según la fecha que devuelve `time` (milisegundos).
  function pick(local, server, time) {
    var at = function (value) { var t = value ? Number(time(value)) : 0; return isFinite(t) ? t : 0; };
    if (server && at(server) > at(local)) return { value: server, fromServer: true };
    return { value: local || null, fromServer: false };
  }

  function flushAll() { Object.keys(pending).forEach(function (key) { flush(key, true); }); }
  window.addEventListener("pagehide", flushAll);
  document.addEventListener("visibilitychange", function () { if (document.hidden) flushAll(); });

  window.ScmServerDrafts = { put: put, get: get, remove: remove, pick: pick, plain: plain, flush: flushAll };
})();
