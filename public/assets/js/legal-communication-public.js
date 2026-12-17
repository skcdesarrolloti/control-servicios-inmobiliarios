(function () {
  "use strict";
  var dialog = document.querySelector("[data-lcp-dialog]");
  var body = dialog.querySelector("[data-lcp-body]");
  var trigger = null;
  var objectUrl = "";

  function message(text) {
    var p = document.createElement("p");
    p.textContent = text;
    body.replaceChildren(p);
  }

  function show(url, mime, name) {
    if (mime === "application/pdf") {
      message("Cargando documento…");
      // file.php responde con CSP sandbox, que impide al visor de PDF abrirlo directo en un iframe.
      fetch(url).then(function (response) {
        if (!response.ok) throw new Error("No disponible");
        return response.blob();
      }).then(function (blob) {
        objectUrl = URL.createObjectURL(new Blob([blob], { type: "application/pdf" }));
        var frame = document.createElement("iframe");
        frame.title = name;
        frame.src = objectUrl;
        body.replaceChildren(frame);
      }).catch(function () { message("No se pudo mostrar el documento. Usa el botón Descargar."); });
      return;
    }
    if (mime.indexOf("image/") === 0) {
      var image = document.createElement("img");
      image.alt = name;
      image.src = url;
      body.replaceChildren(image);
      return;
    }
    message("Este archivo no se puede ver aquí. Usa el botón Descargar.");
  }

  document.addEventListener("click", function (event) {
    if (event.target.closest("[data-lcp-print]")) return window.print();
    var file = event.target.closest("[data-lcp-file]");
    if (file) {
      trigger = file;
      var url = file.getAttribute("data-lcp-file");
      var name = file.getAttribute("data-lcp-name");
      dialog.querySelector("[data-lcp-title]").textContent = name;
      dialog.querySelector("[data-lcp-download]").href = url;
      show(url, file.getAttribute("data-lcp-mime"), name);
      dialog.showModal();
    }
    if (event.target.closest("[data-lcp-close]")) dialog.close();
    return undefined;
  });
  var reply = document.querySelector("[data-lcp-reply]");
  if (reply) {
    reply.addEventListener("submit", function (event) {
      event.preventDefault();
      var status = reply.querySelector("[data-lcp-reply-status]");
      var button = reply.querySelector('[type="submit"]');
      var text = reply.elements.respuesta.value.trim();
      status.className = "lcp-reply-status";
      if (text.length < 3) {
        status.textContent = "Escribe tu respuesta.";
        status.classList.add("is-error");
        return;
      }
      var body = new FormData();
      body.append("numero", reply.getAttribute("data-numero"));
      body.append("expires", reply.getAttribute("data-expires"));
      body.append("sig", reply.getAttribute("data-sig"));
      body.append("respuesta", text);
      button.disabled = true;
      status.textContent = "Enviando…";
      fetch("comunicacion-caso-respuesta.php", { method: "POST", body: body, credentials: "same-origin" })
        .then(function (response) { return response.json().catch(function () { return { ok: false, message: "No fue posible registrar tu respuesta. Intenta nuevamente." }; }); })
        .then(function (data) {
          status.textContent = data.message || "";
          if (!data.ok) {
            status.classList.add("is-error");
            button.disabled = false;
            return;
          }
          status.classList.add("is-ok");
          reply.elements.respuesta.value = "";
          reply.elements.respuesta.disabled = true;
        })
        .catch(function () {
          status.textContent = "No fue posible registrar tu respuesta. Revisa tu conexión e intenta nuevamente.";
          status.classList.add("is-error");
          button.disabled = false;
        });
    });
  }
  dialog.addEventListener("close", function () {
    body.replaceChildren();
    if (objectUrl) URL.revokeObjectURL(objectUrl);
    objectUrl = "";
    if (trigger) trigger.focus();
  });
})();
