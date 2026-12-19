(function () {
  "use strict";

  document.querySelectorAll("[data-acta-print]").forEach(function (button) {
    button.addEventListener("click", function () {
      window.print();
    });
  });

  var galleryItems = Array.prototype.slice.call(
    document.querySelectorAll("[data-acta-gallery-item]")
  );
  var gallery = null;
  var galleryImage = null;
  var galleryCaption = null;
  var galleryCount = null;
  var galleryPrev = null;
  var galleryNext = null;
  var galleryClose = null;
  var currentGalleryIndex = 0;
  var lastGalleryTrigger = null;

  function ensureGallery() {
    if (gallery) return;
    gallery = document.createElement("div");
    gallery.className = "scm-acta-gallery";
    gallery.setAttribute("role", "dialog");
    gallery.setAttribute("aria-modal", "true");
    gallery.setAttribute("aria-labelledby", "scm-acta-gallery-title");
    gallery.innerHTML =
      '<div class="scm-acta-gallery-dialog">' +
      '<div class="scm-acta-gallery-head">' +
      '<p class="scm-acta-gallery-title" id="scm-acta-gallery-title">Evidencia fotográfica <span class="scm-acta-gallery-count"></span></p>' +
      '<button type="button" class="scm-acta-gallery-close" aria-label="Cerrar galería">×</button>' +
      "</div>" +
      '<div class="scm-acta-gallery-stage">' +
      '<button type="button" class="scm-acta-gallery-nav scm-acta-gallery-prev" aria-label="Foto anterior">‹</button>' +
      '<div class="scm-acta-gallery-image-wrap"><img class="scm-acta-gallery-image" alt=""></div>' +
      '<button type="button" class="scm-acta-gallery-nav scm-acta-gallery-next" aria-label="Foto siguiente">›</button>' +
      "</div>" +
      '<p class="scm-acta-gallery-caption"></p>' +
      "</div>";
    document.body.appendChild(gallery);
    galleryImage = gallery.querySelector(".scm-acta-gallery-image");
    galleryCaption = gallery.querySelector(".scm-acta-gallery-caption");
    galleryCount = gallery.querySelector(".scm-acta-gallery-count");
    galleryPrev = gallery.querySelector(".scm-acta-gallery-prev");
    galleryNext = gallery.querySelector(".scm-acta-gallery-next");
    galleryClose = gallery.querySelector(".scm-acta-gallery-close");

    gallery.addEventListener("click", function (event) {
      if (event.target === gallery) closeGallery();
    });
    galleryClose.addEventListener("click", closeGallery);
    galleryPrev.addEventListener("click", function () {
      showGallery(currentGalleryIndex - 1);
    });
    galleryNext.addEventListener("click", function () {
      showGallery(currentGalleryIndex + 1);
    });
  }

  function showGallery(index) {
    if (!galleryItems.length) return;
    ensureGallery();
    currentGalleryIndex =
      (index + galleryItems.length) % galleryItems.length;
    var item = galleryItems[currentGalleryIndex];
    var src = item.getAttribute("data-full-src") || "";
    var caption = item.getAttribute("data-caption") || "Evidencia fotográfica";
    galleryImage.src = src;
    galleryImage.alt = caption;
    galleryCaption.textContent = caption;
    galleryCount.textContent =
      String(currentGalleryIndex + 1) + " de " + String(galleryItems.length);
    galleryPrev.hidden = galleryItems.length < 2;
    galleryNext.hidden = galleryItems.length < 2;
    gallery.classList.add("is-open");
    document.body.style.overflow = "hidden";
    galleryClose.focus();
  }

  function closeGallery() {
    if (!gallery) return;
    gallery.classList.remove("is-open");
    galleryImage.removeAttribute("src");
    document.body.style.overflow = "";
    if (lastGalleryTrigger && typeof lastGalleryTrigger.focus === "function") {
      lastGalleryTrigger.focus();
    }
  }

  galleryItems.forEach(function (item, index) {
    item.addEventListener("click", function () {
      lastGalleryTrigger = item;
      showGallery(index);
    });
  });

  document.addEventListener("keydown", function (event) {
    if (!gallery || !gallery.classList.contains("is-open")) return;
    if (event.key === "Escape") {
      event.preventDefault();
      closeGallery();
    } else if (event.key === "ArrowLeft") {
      event.preventDefault();
      showGallery(currentGalleryIndex - 1);
    } else if (event.key === "ArrowRight") {
      event.preventDefault();
      showGallery(currentGalleryIndex + 1);
    }
  });

  var form = document.querySelector("[data-acta-sign-form]");
  if (!form) return;

  var busy = false;
  var codeButton = document.querySelector("[data-acta-request-code]");
  var codeStatus = document.querySelector("[data-acta-otp-status]");
  var channelSelect = document.querySelector("[data-acta-otp-channel]");
  var signStatus = form.querySelector("[data-acta-sign-status]");
  var submitButton = form.querySelector('button[type="submit"]');
  var submitLabel = submitButton ? submitButton.textContent : "";

  // Paso a paso (SCM\Support\SigningSteps): el paso 2 (código) aparece al pedir el código o con «Ya tengo un código»; el
  // paso 3 (datos y firma) al escribir los 6 dígitos. Sin JavaScript se ve todo.
  var stepCode = form.querySelector('[data-sign-step="2"]');
  var stepSign = form.querySelector('[data-sign-step="3"]');
  var stepRequest = document.querySelector('[data-sign-step="1"]');
  var haveCode = document.querySelector("[data-acta-have-code]");
  var currentStep = 1;
  var codeKey = form.getAttribute("data-acta-remember") ? "scm-firma-codigo:" + form.getAttribute("data-acta-remember") : "";
  function showStep(step, scroll) {
    if (!stepCode || !stepSign) return;
    currentStep = Math.max(currentStep, step);
    stepCode.hidden = currentStep < 2;
    stepSign.hidden = currentStep < 3;
    if (stepRequest) stepRequest.classList.toggle("is-done", currentStep >= 2);
    if (haveCode) haveCode.hidden = currentStep >= 2;
    document.querySelectorAll("[data-sign-guide-step]").forEach(function (item) {
      var number = Number(item.getAttribute("data-sign-guide-step"));
      item.classList.toggle("is-done", number < currentStep);
      item.classList.toggle("is-current", number === currentStep);
      if (number === currentStep) item.setAttribute("aria-current", "step"); else item.removeAttribute("aria-current");
    });
    var target = currentStep >= 3 ? stepSign : currentStep === 2 ? stepCode : null;
    if (scroll && target && typeof target.scrollIntoView === "function") target.scrollIntoView({ behavior: "smooth", block: "start" });
  }
  function rememberCodeRequested() {
    var store = rememberStore();
    if (codeKey && store) { try { store.setItem(codeKey, String(Date.now())); } catch (error) {} }
  }
  function codeRecentlyRequested() {
    var store = rememberStore();
    if (!codeKey || !store) return false;
    try { return Date.now() - Number(store.getItem(codeKey) || 0) < 10 * 60 * 1000; } catch (error) { return false; }
  }
  function codeReady() {
    var field = form.elements.otp_code;
    return !!field && /^\d{6}$/.test(String(field.value || "").trim());
  }
  if (stepCode && stepSign) {
    // Ya se pidió un código vigente (el servidor lo dice al volver a abrir el enlace, o este equipo lo recuerda), o hubo un
    // error al firmar sin JavaScript: se sigue desde ahí.
    var serverError = document.querySelector(".scm-acta-notice[role=alert]");
    var alreadySent = !!(codeStatus && String(codeStatus.textContent || "").trim()) || codeRecentlyRequested();
    showStep(serverError ? 3 : alreadySent ? (codeReady() ? 3 : 2) : 1, false);
    if (haveCode) {
      haveCode.addEventListener("click", function () {
        showStep(2, true);
        if (form.elements.otp_code) form.elements.otp_code.focus();
      });
    }
    if (form.elements.otp_code) {
      form.elements.otp_code.addEventListener("input", function () {
        var field = form.elements.otp_code;
        var digits = String(field.value || "").replace(/\D/g, "").slice(0, 6);
        if (field.value !== digits) field.value = digits;
        if (codeReady()) showStep(3, true);
      });
    }
  }

  var feedbackDialog = null;
  var feedbackTitle = null;
  var feedbackMessage = null;
  var feedbackPrimary = null;
  var feedbackClose = null;
  var lastFeedbackFocus = null;

  // data-acta-remember: lo escrito en los campos [data-acta-remember-field] se guarda en este equipo, para no perderlo si
  // quien firma cierra la página (p. ej. el navegador de WhatsApp para ver el código) y vuelve a abrir el enlace.
  var rememberKey = form.getAttribute("data-acta-remember") ? "scm-firma:" + form.getAttribute("data-acta-remember") : "";
  function rememberStore() {
    try { return window.localStorage; } catch (error) { return null; }
  }
  function forgetFields() {
    var store = rememberStore();
    if (rememberKey && store) { try { store.removeItem(rememberKey); } catch (error) {} }
  }
  if (rememberKey && rememberStore()) {
    var rememberFields = Array.prototype.slice.call(form.querySelectorAll("[data-acta-remember-field][name]"));
    try {
      var saved = JSON.parse(rememberStore().getItem(rememberKey) || "{}");
      rememberFields.forEach(function (field) {
        if (typeof saved[field.name] === "string" && saved[field.name] !== "") field.value = saved[field.name];
      });
    } catch (error) {}
    form.addEventListener("input", function (event) {
      if (!event.target.hasAttribute("data-acta-remember-field")) return;
      var values = {};
      rememberFields.forEach(function (field) { values[field.name] = field.value; });
      try { rememberStore().setItem(rememberKey, JSON.stringify(values)); } catch (error) {}
    });
  }

  function ensureFeedbackDialog() {
    if (feedbackDialog) return;
    feedbackDialog = document.createElement("div");
    feedbackDialog.className = "scm-acta-feedback";
    feedbackDialog.setAttribute("role", "dialog");
    feedbackDialog.setAttribute("aria-modal", "true");
    feedbackDialog.setAttribute("aria-labelledby", "scm-acta-feedback-title");
    feedbackDialog.innerHTML =
      '<div class="scm-acta-feedback-card">' +
      '<span class="scm-acta-feedback-icon" aria-hidden="true">!</span>' +
      '<h2 id="scm-acta-feedback-title">No se pudo firmar</h2>' +
      '<p data-acta-feedback-message></p>' +
      '<div class="scm-acta-feedback-actions">' +
      '<button type="button" class="scm-acta-button" data-acta-feedback-primary>Solicitar nuevo código</button>' +
      '<button type="button" class="scm-acta-button scm-acta-secondary" data-acta-feedback-close>Cerrar</button>' +
      '</div>' +
      '</div>';
    document.body.appendChild(feedbackDialog);
    feedbackTitle = feedbackDialog.querySelector("#scm-acta-feedback-title");
    feedbackMessage = feedbackDialog.querySelector("[data-acta-feedback-message]");
    feedbackPrimary = feedbackDialog.querySelector("[data-acta-feedback-primary]");
    feedbackClose = feedbackDialog.querySelector("[data-acta-feedback-close]");
    feedbackClose.addEventListener("click", closeFeedback);
    feedbackDialog.addEventListener("click", function (event) {
      if (event.target === feedbackDialog) closeFeedback();
    });
  }

  function closeFeedback() {
    if (!feedbackDialog) return;
    feedbackDialog.classList.remove("is-open");
    document.body.style.overflow = gallery && gallery.classList.contains("is-open") ? "hidden" : "";
    if (lastFeedbackFocus && typeof lastFeedbackFocus.focus === "function") {
      lastFeedbackFocus.focus();
    }
  }

  function showFeedback(options) {
    ensureFeedbackDialog();
    lastFeedbackFocus = document.activeElement;
    feedbackTitle.textContent = options.title || "No se pudo firmar";
    feedbackMessage.textContent = options.message || "Revisa los datos e inténtalo nuevamente.";
    feedbackPrimary.textContent = options.primaryLabel || "Entendido";
    // Si la acción principal ya es "Cerrar", no se repite el botón de cerrar.
    feedbackClose.hidden = (options.primaryLabel || "") === "Cerrar";
    feedbackPrimary.onclick = function () {
      closeFeedback();
      if (typeof options.onPrimary === "function") options.onPrimary();
    };
    feedbackPrimary.hidden = options.primaryLabel === "";
    feedbackDialog.classList.add("is-open");
    document.body.style.overflow = "hidden";
    feedbackPrimary.hidden ? feedbackClose.focus() : feedbackPrimary.focus();
  }

  async function request(data) {
    var controller = new AbortController();
    var timeout = window.setTimeout(function () {
      controller.abort();
    }, 30000);
    try {
      var response = await fetch(window.location.href, {
        method: "POST",
        body: data,
        credentials: "same-origin",
        headers: { Accept: "application/json" },
        signal: controller.signal
      });
      var result = await response.json();
      if (!result || !result.ok) {
        var error = new Error((result && result.message) || "No se pudo completar la operación.");
        error.code = (result && result.code) || "";
        throw error;
      }
      return result;
    } finally {
      window.clearTimeout(timeout);
    }
  }

  async function requestVerificationCode() {
    if (!codeButton || busy) return;
      if (busy) return;
      codeButton.disabled = true;
      if (codeStatus) codeStatus.textContent = "Solicitando código…";
      var data = new FormData();
      data.set("operation", "request_code");
      data.set("channel", channelSelect ? channelSelect.value : "email");
      data.set("_csrf_token", form.elements._csrf_token.value);
      try {
        var result = await request(data);
        if (codeStatus) codeStatus.textContent = result.message;
        rememberCodeRequested();
        showStep(2, true);
        if (form.elements.otp_code) form.elements.otp_code.focus();
      } catch (error) {
        var text = error.name === "AbortError"
          ? "No se confirmó el envío. Revisa tu correo o WhatsApp antes de solicitar otro código."
          : error.message;
        if (codeStatus) {
          codeStatus.textContent = text;
        }
        // Si el código ya se había enviado (o no se confirmó el envío), puede que ya le haya llegado: se muestra el paso 2.
        if (/^Ya te enviamos un código/.test(text) || error.name === "AbortError") showStep(2, false);
        showFeedback({
          title: /^Ya te enviamos un código/.test(text) ? "Código ya enviado" : "No se pudo enviar el código",
          message: text,
          primaryLabel: "Cerrar",
          onPrimary: function () { if (codeButton) codeButton.focus(); },
        });
      } finally {
        codeButton.disabled = false;
      }
  }

  if (codeButton) {
    codeButton.addEventListener("click", function () {
      requestVerificationCode();
    });
  }
  if (form.elements.otp_code) {
    form.elements.otp_code.addEventListener("input", function () {
      form.elements.otp_code.removeAttribute("aria-invalid");
      if (signStatus) signStatus.textContent = "";
    });
  }

  form.addEventListener("submit", async function (event) {
    event.preventDefault();
    if (busy) return;
    if (typeof form.reportValidity === "function" && !form.reportValidity()) {
      return;
    }
    var data = new FormData(form);
    var button = form.querySelector('button[type="submit"]');
    busy = true;
    if (button) {
      button.disabled = true;
      button.textContent = "Registrando firma…";
    }
    if (codeButton) codeButton.disabled = true;
    var overlay = document.createElement("div");
    overlay.className = "scm-acta-busy";
    overlay.setAttribute("role", "status");
    overlay.setAttribute("aria-live", "polite");
    // Cada documento puede describir lo que hace al firmar (el acta cierra el caso; el pagaré solo genera su PDF).
    var busyTitle = form.getAttribute("data-acta-busy-title") || "Guardando tu firma";
    var busyText = form.getAttribute("data-acta-busy-text") || "Estamos generando el PDF y registrando el cierre. No cierres esta página.";
    overlay.innerHTML = '<div><span class="scm-acta-spinner" aria-hidden="true"></span><strong></strong><p></p></div>';
    overlay.querySelector("strong").textContent = busyTitle;
    overlay.querySelector("p").textContent = busyText;
    document.body.appendChild(overlay);
    form.setAttribute("aria-busy", "true");
    try {
      var result = await request(data);
      forgetFields();
      if (result.redirect_url) {
        window.location.assign(result.redirect_url);
      } else {
        window.location.reload();
      }
    } catch (error) {
      var text =
        error.name === "AbortError"
          ? "No se confirmó la respuesta. Recarga para consultar si la firma quedó registrada antes de reintentar: no quedará firmada dos veces."
          : error.message;
      if (signStatus) {
        signStatus.textContent = text;
      }
      var code = error.code || "";
      // El error señala el campo que lo causa: el código, el nombre o el documento.
      var lowerText = String(text || "").toLowerCase();
      var culprit = /^OTP_/.test(code) ? form.elements.otp_code
        : (/nombre/.test(lowerText) && form.elements.signature_name) || (/documento/.test(lowerText) && form.elements.document) || form.elements.otp_code;
      if (culprit) {
        culprit.setAttribute("aria-invalid", "true");
      }
      if (code === "OTP_REQUIRED") {
        showFeedback({
          title: "El código venció o no está vigente",
          message: "Solicita un nuevo código de verificación y usa el último recibido antes de firmar.",
          primaryLabel: "Solicitar nuevo código",
          onPrimary: requestVerificationCode,
        });
      } else if (code === "OTP_INVALID") {
        showFeedback({
          title: "Código incorrecto",
          message: "Revisa el último código recibido. Después de 5 intentos se bloquea la verificación durante una hora.",
          primaryLabel: "Corregir código",
          onPrimary: function () {
            if (form.elements.otp_code) form.elements.otp_code.focus();
          },
        });
      } else if (code === "OTP_LIMIT") {
        showFeedback({
          title: "Límite de verificación alcanzado",
          message: "Por seguridad, espera una hora antes de solicitar o intentar otro código.",
          primaryLabel: "Cerrar",
          onPrimary: function () {
            if (form.elements.otp_code) form.elements.otp_code.focus();
          },
        });
      } else {
        showFeedback({
          title: "No se pudo firmar",
          message: text,
          primaryLabel: "Revisar datos",
          onPrimary: function () {
            if (culprit) culprit.focus();
          },
        });
      }
    } finally {
      overlay.remove();
      busy = false;
      if (button) {
        button.disabled = false;
        button.textContent = submitLabel || "Firmar";
      }
      if (codeButton) codeButton.disabled = false;
      form.removeAttribute("aria-busy");
    }
  });

  document.addEventListener("keydown", function (event) {
    if (!feedbackDialog || !feedbackDialog.classList.contains("is-open")) return;
    if (event.key === "Escape") {
      event.preventDefault();
      closeFeedback();
    }
  });
})();
