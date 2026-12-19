(function () {
  "use strict";

  function parseRuntime(root) {
    if (root && root._scmRuntime && typeof root._scmRuntime === "object") {
      return root._scmRuntime;
    }
    var raw = root.getAttribute("data-scm-runtime") || "";
    if (!raw) {
      return null;
    }

    try {
      var parsed = JSON.parse(raw);
      if (root) {
        root._scmRuntime = parsed;
      }
      return parsed;
    } catch (err) {
      console.error("SCM runtime parse error:", err);
      return null;
    }
  }

  function persistRuntime(root, runtime) {
    if (!root || !runtime || typeof runtime !== "object") {
      return runtime || null;
    }
    root._scmRuntime = runtime;
    try {
      root.setAttribute("data-scm-runtime", JSON.stringify(runtime));
    } catch (err) {
      console.warn("SCM runtime persist error:", err);
    }
    return runtime;
  }

  function pickFuncionarioOptions(data) {
    var filterOptions = data && data.filter_options ? data.filter_options : {};
    var cotizacionOptions =
      data && data.cotizacion_options ? data.cotizacion_options : {};
    if (
      Array.isArray(filterOptions.funcionarios) &&
      filterOptions.funcionarios.length
    ) {
      return filterOptions.funcionarios;
    }
    if (
      Array.isArray(cotizacionOptions.funcionarios) &&
      cotizacionOptions.funcionarios.length
    ) {
      return cotizacionOptions.funcionarios;
    }
    return [];
  }

  function hasFuncionarioOptions(runtime) {
    return (
      runtime &&
      Array.isArray(runtime.funcionarios) &&
      runtime.funcionarios.length > 0
    );
  }

  function filterPanelFuncionarios(runtime, rows) {
    rows = Array.isArray(rows) ? rows : [];
    var allowedIds =
      runtime &&
      runtime.config &&
      Array.isArray(runtime.config.calendar_allowed_employee_ids)
        ? runtime.config.calendar_allowed_employee_ids
        : [];
    var allowedMap = {};
    allowedIds.forEach(function (id) {
      var clean = String(id || "").trim();
      if (clean) {
        allowedMap[clean] = true;
      }
    });
    if (!Object.keys(allowedMap).length) {
      return rows;
    }
    return rows.filter(function (row) {
      var id = String(
        (row && (row.id || row.id_empleado || row.employee_id)) || "",
      ).trim();
      return !!allowedMap[id];
    });
  }

  function loadFuncionarioOptions(root) {
    var runtime = root ? parseRuntime(root) || {} : {};
    if (hasFuncionarioOptions(runtime)) {
      runtime.funcionarios = filterPanelFuncionarios(
        runtime,
        runtime.funcionarios,
      );
      persistRuntime(root, runtime);
      return Promise.resolve(runtime.funcionarios);
    }
    if (root && root._scmFuncionarioOptionsPromise) {
      return root._scmFuncionarioOptionsPromise;
    }
    var action =
      (runtime.actions && runtime.actions.dashboard_filter_options) ||
      "scm_dashboard_filter_options";
    var ajaxUrl = runtime.ajaxUrl || "api.php";
    var fd = new FormData();
    fd.set("action", action);
    fd.set("nonce", runtime.nonce || "");
    if (root) {
      root._scmFuncionarioOptionsPromise = fetch(ajaxUrl, {
        method: "POST",
        body: fd,
        credentials: "same-origin",
        headers: { Accept: "application/json" },
      })
        .then(function (response) {
          return response.json();
        })
        .then(function (json) {
          if (!json || !json.success || !json.data) {
            throw new Error("No se pudieron cargar los funcionarios.");
          }
          var funcionarios = filterPanelFuncionarios(
            runtime,
            pickFuncionarioOptions(json.data),
          );
          runtime.funcionarios = funcionarios;
          if (json.data.config && typeof json.data.config === "object") {
            runtime.config = Object.assign(
              runtime.config || {},
              json.data.config,
            );
          }
          persistRuntime(root, runtime);
          if (!funcionarios.length) {
            throw new Error("No hay funcionarios activos disponibles.");
          }
          return funcionarios;
        })
        .catch(function (err) {
          if (root) {
            root._scmFuncionarioOptionsPromise = null;
          }
          throw err;
        });
      return root._scmFuncionarioOptionsPromise;
    }
    return Promise.reject(new Error("No se pudo ubicar el panel del sistema."));
  }

  function escHtml(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/\"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  var SCM_TOAST_ICONS = {
    success: '<path d="M20 6 9 17l-5-5"/>',
    warning: '<path d="M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
    error: '<circle cx="12" cy="12" r="10"/><path d="m15 9-6 6m0-6 6 6"/>',
  };

  // Non-blocking notifications: a modal SweetAlert here used to cover (and close)
  // the dialog the user was working in, even for "Consultando..." progress notes.
  // Closes "Procesando" toasts once the request they describe has finished.
  function scmNotifyDone() {
    var stack = document.getElementById("scm-toast-stack");
    if (!stack) return;
    stack.querySelectorAll(".scm-toast.is-info").forEach(function (node) {
      if (typeof node._scmDismiss === "function") node._scmDismiss(); else node.remove();
    });
  }

  function scmNotify(type, message, title) {
    var kind = ["success", "info", "warning", "error"].indexOf(type) !== -1 ? type : "success";
    if (!document.body) {
      if (kind === "error") alert(message || "No se pudo completar la operación.");
      return Promise.resolve();
    }
    var stack = document.getElementById("scm-toast-stack");
    if (!stack) {
      stack = document.createElement("div");
      stack.id = "scm-toast-stack";
      stack.className = "scm-toast-stack";
      document.body.appendChild(stack);
    }
    // Progress notes are superseded by whatever comes next.
    scmNotifyDone();
    var defaults = { success: "Listo", info: "Procesando", warning: "Atención", error: "No se pudo completar" };
    var icon = kind === "info"
      ? '<span class="scm-toast-spinner" aria-hidden="true"></span>'
      : '<svg class="scm-toast-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + SCM_TOAST_ICONS[kind] + "</svg>";
    var toast = document.createElement("div");
    toast.className = "scm-toast is-" + kind;
    toast.setAttribute("role", kind === "error" ? "alert" : "status");
    toast.innerHTML = icon
      + '<div class="scm-toast-copy"><strong>' + escHtml(title || defaults[kind]) + "</strong>"
      + (message ? "<span>" + escHtml(message) + "</span>" : "") + "</div>"
      + '<button type="button" class="scm-toast-close" aria-label="Cerrar notificación">&times;</button>';
    stack.appendChild(toast);
    return new Promise(function (resolve) {
      var done = false;
      var dismiss = function () {
        if (done) return;
        done = true;
        toast.classList.add("is-leaving");
        window.setTimeout(function () { toast.remove(); resolve(); }, 180);
      };
      toast._scmDismiss = dismiss;
      toast.querySelector(".scm-toast-close").addEventListener("click", dismiss);
      window.setTimeout(dismiss, { success: 3200, info: 4000, warning: 5500, error: 8000 }[kind]);
    });
  }

  var imageLightboxState = {
    overlay: null,
    image: null,
    caption: null,
    counter: null,
    original: null,
    prev: null,
    next: null,
    items: [],
    index: 0,
    previousFocus: null,
  };

  function isImageUrl(url) {
    var raw = String(url || "").trim();
    if (!raw) return false;
    if (/^(data:image\/|blob:)/i.test(raw)) return true;
    try {
      var parsed = new URL(raw, window.location.href);
      return /\.(?:jpe?g|png|gif|webp|bmp|svg|avif)$/i.test(
        parsed.pathname || "",
      );
    } catch (_error) {
      return /\.(?:jpe?g|png|gif|webp|bmp|svg|avif)(?:[?#].*)?$/i.test(raw);
    }
  }

  function imageLinkFromEventTarget(target) {
    if (!target || !target.closest) return null;
    var anchor = target.closest("a[href]");
    if (!anchor || anchor.closest(".scm-image-lightbox")) return null;
    if (
      anchor.hasAttribute("download") ||
      anchor.hasAttribute("data-scm-no-lightbox")
    ) {
      return null;
    }
    if (anchor.getAttribute("data-scm-lightbox") === "1") return anchor;
    return isImageUrl(anchor.getAttribute("href") || anchor.href)
      ? anchor
      : null;
  }

  function imageCaptionFromAnchor(anchor) {
    var image = anchor ? anchor.querySelector("img") : null;
    var text =
      (anchor && anchor.getAttribute("data-scm-lightbox-title")) ||
      (image && image.getAttribute("alt")) ||
      (anchor && anchor.getAttribute("title")) ||
      (anchor && anchor.textContent) ||
      "";
    text = String(text || "")
      .replace(/\s+/g, " ")
      .trim();
    if (text) return text;
    try {
      var parsed = new URL(anchor.href, window.location.href);
      var name = decodeURIComponent(
        (parsed.pathname || "").split("/").pop() || "",
      );
      return name || "Imagen adjunta";
    } catch (_error) {
      return "Imagen adjunta";
    }
  }

  function imageItemFromAnchor(anchor) {
    if (!anchor) return null;
    var image = anchor.querySelector("img");
    var url =
      anchor.getAttribute("href") || anchor.href || (image ? image.src : "");
    if (!url && image) url = image.src || image.currentSrc || "";
    if (!url) return null;
    if (!image && !isImageUrl(url)) return null;
    return {
      url: url,
      caption: imageCaptionFromAnchor(anchor),
    };
  }

  function imageGalleryScope(anchor) {
    if (!anchor || !anchor.closest) return document.body;
    return (
      anchor.closest(
        ".scm-cotizacion-media-grid, .scm-acta-gallery-grid, .scm-acta-detail-photos, .scm-case-submodal-body, #scm-case-body, .scm-case-dialog, .swal2-popup, .scm-tab-panel, #scm-app",
      ) || document.body
    );
  }

  function imageGalleryFromAnchor(anchor) {
    var scope = imageGalleryScope(anchor);
    var links = Array.prototype.slice.call(scope.querySelectorAll("a[href]"));
    var items = [];
    var seen = {};
    var activeIndex = 0;
    links.forEach(function (link) {
      var imageLink =
        link.getAttribute("data-scm-lightbox") === "1" ||
        isImageUrl(link.getAttribute("href") || link.href);
      if (
        !imageLink ||
        link.hasAttribute("download") ||
        link.hasAttribute("data-scm-no-lightbox")
      ) {
        return;
      }
      var item = imageItemFromAnchor(link);
      if (!item || seen[item.url]) return;
      seen[item.url] = true;
      if (link === anchor) activeIndex = items.length;
      items.push(item);
    });
    if (!items.length) {
      var single = imageItemFromAnchor(anchor);
      if (single) items.push(single);
      activeIndex = 0;
    }
    return { items: items, index: activeIndex };
  }

  function ensureImageLightbox() {
    if (imageLightboxState.overlay) return imageLightboxState.overlay;
    var overlay = document.createElement("div");
    overlay.className = "scm-image-lightbox";
    overlay.setAttribute("aria-hidden", "true");
    overlay.innerHTML =
      '<div class="scm-image-lightbox-dialog" role="dialog" aria-modal="true" aria-label="Vista ampliada de imagen">' +
      '<div class="scm-image-lightbox-head">' +
      '<div><strong>Vista de evidencia</strong><span class="scm-image-lightbox-counter"></span></div>' +
      '<div class="scm-image-lightbox-actions">' +
      '<a class="scm-image-lightbox-original" href="#" target="_blank" rel="noopener noreferrer">Abrir original</a>' +
      '<button type="button" class="scm-image-lightbox-close" aria-label="Cerrar visor">&times;</button>' +
      "</div>" +
      "</div>" +
      '<button type="button" class="scm-image-lightbox-nav scm-image-lightbox-prev" aria-label="Imagen anterior">&lsaquo;</button>' +
      '<figure class="scm-image-lightbox-stage"><img alt=""><figcaption></figcaption></figure>' +
      '<button type="button" class="scm-image-lightbox-nav scm-image-lightbox-next" aria-label="Imagen siguiente">&rsaquo;</button>' +
      "</div>";
    document.body.appendChild(overlay);
    imageLightboxState.overlay = overlay;
    imageLightboxState.image = overlay.querySelector(
      ".scm-image-lightbox-stage img",
    );
    imageLightboxState.caption = overlay.querySelector("figcaption");
    imageLightboxState.counter = overlay.querySelector(
      ".scm-image-lightbox-counter",
    );
    imageLightboxState.original = overlay.querySelector(
      ".scm-image-lightbox-original",
    );
    imageLightboxState.prev = overlay.querySelector(".scm-image-lightbox-prev");
    imageLightboxState.next = overlay.querySelector(".scm-image-lightbox-next");

    overlay.addEventListener("click", function (event) {
      if (event.target === overlay) closeImageLightbox();
    });
    overlay
      .querySelector(".scm-image-lightbox-close")
      .addEventListener("click", closeImageLightbox);
    imageLightboxState.prev.addEventListener("click", function () {
      moveImageLightbox(-1);
    });
    imageLightboxState.next.addEventListener("click", function () {
      moveImageLightbox(1);
    });
    return overlay;
  }

  function renderImageLightbox() {
    var state = imageLightboxState;
    var item = state.items[state.index] || {};
    var total = state.items.length;
    if (state.image) {
      state.image.src = item.url || "";
      state.image.alt = item.caption || "Imagen adjunta";
    }
    if (state.caption)
      state.caption.textContent = item.caption || "Imagen adjunta";
    if (state.counter)
      state.counter.textContent =
        total > 1 ? state.index + 1 + " de " + total : "1 imagen";
    if (state.original) state.original.href = item.url || "#";
    if (state.prev) state.prev.disabled = total < 2;
    if (state.next) state.next.disabled = total < 2;
  }

  function moveImageLightbox(delta) {
    var total = imageLightboxState.items.length;
    if (total < 2) return;
    imageLightboxState.index =
      (imageLightboxState.index + delta + total) % total;
    renderImageLightbox();
  }

  function openImageLightbox(items, index) {
    if (!Array.isArray(items) || !items.length) return;
    ensureImageLightbox();
    imageLightboxState.items = items;
    imageLightboxState.index = Math.max(
      0,
      Math.min(Number(index) || 0, items.length - 1),
    );
    imageLightboxState.previousFocus = document.activeElement;
    renderImageLightbox();
    imageLightboxState.overlay.classList.add("is-open");
    imageLightboxState.overlay.setAttribute("aria-hidden", "false");
    document.body.classList.add("scm-image-lightbox-open");
    var close = imageLightboxState.overlay.querySelector(
      ".scm-image-lightbox-close",
    );
    if (close && typeof close.focus === "function") close.focus();
  }

  function closeImageLightbox() {
    var state = imageLightboxState;
    if (!state.overlay || !state.overlay.classList.contains("is-open")) return;
    state.overlay.classList.remove("is-open");
    state.overlay.setAttribute("aria-hidden", "true");
    document.body.classList.remove("scm-image-lightbox-open");
    if (state.image) state.image.removeAttribute("src");
    if (
      state.previousFocus &&
      typeof state.previousFocus.focus === "function"
    ) {
      state.previousFocus.focus();
    }
  }

  function handleImageLightboxClick(event) {
    if (
      event.defaultPrevented ||
      event.button !== 0 ||
      event.metaKey ||
      event.ctrlKey ||
      event.shiftKey ||
      event.altKey
    ) {
      return;
    }
    var anchor = imageLinkFromEventTarget(event.target);
    if (!anchor) return;
    var gallery = imageGalleryFromAnchor(anchor);
    if (!gallery.items.length) return;
    event.preventDefault();
    openImageLightbox(gallery.items, gallery.index);
  }

  function handleImageLightboxKeydown(event) {
    if (
      !imageLightboxState.overlay ||
      !imageLightboxState.overlay.classList.contains("is-open")
    )
      return;
    if (event.key === "Escape") {
      event.preventDefault();
      closeImageLightbox();
    } else if (event.key === "ArrowLeft") {
      event.preventDefault();
      moveImageLightbox(-1);
    } else if (event.key === "ArrowRight") {
      event.preventDefault();
      moveImageLightbox(1);
    }
  }

  function bindGlobalImageLightbox() {
    if (document.documentElement.dataset.scmImageLightboxBound === "1") return;
    document.documentElement.dataset.scmImageLightboxBound = "1";
    document.addEventListener("click", handleImageLightboxClick);
    document.addEventListener("keydown", handleImageLightboxKeydown);
  }

  function bindTabs(root, runtime) {
    var tabs = root.querySelectorAll(".scm-tab[data-tab]");
    if (!tabs.length) {
      return;
    }

    function activateOpenTopic(target) {
      if (!target) {
        return false;
      }
      var openWrap = root.querySelector("#scm-panel-abiertos .scm-open-bucket");
      if (!openWrap) {
        return false;
      }
      var targetPanel = openWrap.querySelector(
        '.scm-open-topic-panel[data-open-topic="' + target + '"]',
      );
      if (!targetPanel) {
        return false;
      }
      openWrap.querySelectorAll(".scm-open-topic-tab").forEach(function (tab) {
        tab.classList.toggle(
          "active",
          tab.getAttribute("data-open-target") === target,
        );
      });
      openWrap
        .querySelectorAll(".scm-open-topic-panel")
        .forEach(function (panel) {
          panel.classList.toggle(
            "active",
            panel.getAttribute("data-open-topic") === target,
          );
        });
      return true;
    }

    function activateTab(target) {
      if (!target) {
        return false;
      }

      var panelTarget = root.querySelector("#" + target);
      if (!panelTarget) {
        return false;
      }

      tabs.forEach(function (item) {
        item.classList.toggle("active", item.dataset.tab === target);
      });

      root.querySelectorAll(".scm-tab-panel").forEach(function (panel) {
        panel.classList.toggle("active", panel.id === target);
      });

      var ticketHeaderWrap = root.querySelector("#scm-tickets-header-wrap");
      var ticketStatusNav = root.querySelector(
        "#scm-ticket-status-nav, .scm-ticket-status-nav",
      );
      var isTicketPanel =
        [
          "scm-panel-abiertos",
          "scm-panel-mis-tickets",
          "scm-panel-postergados",
          "scm-panel-cerrados",
        ].indexOf(target) !== -1;

      if (ticketHeaderWrap) {
        ticketHeaderWrap.style.display = isTicketPanel ? "" : "none";
      }
      if (ticketStatusNav) {
        ticketStatusNav
          .querySelectorAll("[data-ticket-status-target]")
          .forEach(function (pill) {
            pill.classList.toggle(
              "active",
              pill.getAttribute("data-ticket-status-target") === target,
            );
          });
      }

      return true;
    }

    function preloadFuncionariosForActivePanel() {
      var activePanel = root.querySelector(".scm-tab-panel.active");
      if (
        !activePanel ||
        activePanel.id === "scm-panel-inicio" ||
        hasFuncionarioOptions(parseRuntime(root) || {})
      ) {
        return;
      }
      loadFuncionarioOptions(root).catch(function (err) {
        console.warn("SCM funcionarios preload:", (err && err.message) || err);
      });
    }

    root.querySelectorAll(".scm-open-topic-tab").forEach(function (tab) {
      tab.addEventListener("click", function () {
        activateOpenTopic(tab.getAttribute("data-open-target") || "");
        preloadFuncionariosForActivePanel();
      });
    });

    root
      .querySelectorAll("[data-ticket-status-target]")
      .forEach(function (btn) {
        btn.addEventListener("click", function (e) {
          e.preventDefault();
          var targetPanel = this.getAttribute("data-ticket-status-target");
          var nativeTabBtn = root.querySelector(
            '.scm-main-tabs .scm-tab[data-tab="' + targetPanel + '"]',
          );
          if (nativeTabBtn) {
            nativeTabBtn.click();
          } else {
            activateTab(targetPanel);
          }
        });
      });

    tabs.forEach(function (tab) {
      tab.addEventListener("click", function () {
        if (activateTab(tab.dataset.tab || "")) {
          preloadFuncionariosForActivePanel();
        }
      });
    });

    var initialTab = "";
    if (runtime && typeof runtime.initialTab === "string") {
      initialTab = runtime.initialTab.trim();
    }

    if (!initialTab) {
      try {
        var params = new URL(window.location.href).searchParams;
        initialTab = (params.get("scm_tab") || params.get("tab") || "").trim();
      } catch (_e) {}
    }

    if (initialTab && activateTab(initialTab)) {
      preloadFuncionariosForActivePanel();
      if (runtime && typeof runtime.initialOpenTopic === "string") {
        activateOpenTopic(runtime.initialOpenTopic.trim());
      }
      var iframeMode = !!(runtime && runtime.iframeMode);
      if (iframeMode) {
        var tabsBar = root.querySelector(".scm-tabs");
        if (tabsBar) {
          tabsBar.style.display = "none";
        }
        var guideBar = root.querySelector(".scm-guide-bar");
        if (guideBar) {
          guideBar.style.display = "none";
        }
      }
    }

    preloadFuncionariosForActivePanel();
  }

  window.scmToggleTL = function (btn) {
    if (!btn) {
      return;
    }
    var tr = btn.closest("tr");
    if (!tr) {
      return;
    }
    var next = tr.nextElementSibling;
    if (!next || !next.classList.contains("scm-tl-row")) {
      return;
    }

    var hidden = next.style.display === "none" || next.style.display === "";
    next.style.display = hidden ? "table-row" : "none";
    btn.innerHTML = hidden ? "&#9650; Timeline" : "&#9660; Timeline";
  };

  function findRootFromNode(node) {
    if (!node || !node.closest) {
      return null;
    }
    var root = node.closest("#scm-app.scm-wrap[data-scm-runtime]");
    if (!root && !node.isConnected) {
      // El botón del caso puede quedar desconectado (tarjeta refrescada o proxy temporal)
      // mientras el popup sigue abierto; sus acciones deben seguir funcionando.
      root = document.querySelector("#scm-app.scm-wrap[data-scm-runtime]");
    }
    return root;
  }

  function getCaseModal(root) {
    if (!root) {
      return null;
    }
    return root.querySelector("#scm-case-modal");
  }

  function openIframeModal(url, title, compact) {
    if (!url || /^\s*(javascript|data|vbscript):/i.test(String(url))) {
      return;
    }
    document
      .querySelectorAll(".scm-iframe-overlay")
      .forEach(function (existingOverlay) {
        existingOverlay.remove();
      });
    var overlay = document.createElement("div");
    var compactMode = compact === true || compact === "1";
    var previouslyFocused = document.activeElement;
    overlay.className =
      "scm-iframe-overlay" + (compactMode ? " scm-iframe-overlay-compact" : "");
    overlay.style.zIndex = "2147483000";
    overlay.innerHTML =
      '<div class="scm-iframe-box" role="dialog" aria-modal="true" aria-label="' +
      escHtml(title || "Detalle") +
      '">' +
      '<div class="scm-iframe-toolbar">' +
      '<span class="scm-iframe-toolbar-title">' +
      escHtml(title) +
      "</span>" +
      '<div class="scm-iframe-toolbar-actions">' +
      '<a class="scm-iframe-open-tab" href="#" target="_blank" rel="noopener noreferrer">Ver en grande</a>' +
      '<button type="button" class="scm-iframe-close" aria-label="Cerrar">&times;</button>' +
      "</div>" +
      "</div>" +
      '<div class="scm-iframe-loader"><div class="scm-iframe-spinner"></div></div>' +
      '<iframe class="scm-iframe-frame" src="" allowfullscreen></iframe>' +
      "</div>";
    document.documentElement.appendChild(overlay);
    var iframeEl = overlay.querySelector(".scm-iframe-frame");
    var loaderEl = overlay.querySelector(".scm-iframe-loader");
    var openTabLink = overlay.querySelector(".scm-iframe-open-tab");
    if (openTabLink) {
      openTabLink.setAttribute("href", url);
    }
    iframeEl.addEventListener("load", function () {
      if (compactMode) {
        try {
          var frameDocument = iframeEl.contentDocument;
          if (frameDocument && frameDocument.head) {
            var compactStyle = frameDocument.createElement("style");
            compactStyle.setAttribute("data-scm-compact-ticket", "1");
            compactStyle.textContent =
              "#wpadminbar,header,footer,.site-header,.site-footer,.elementor-location-header,.elementor-location-footer,.jet-mobile-menu-cover,.jet-mobile-menu__container{display:none!important}" +
              "html{margin-top:0!important}body{padding-top:0!important;background:#f6f8fb!important}" +
              "main,.site-main,#content,.site-content{margin-top:0!important;padding-top:12px!important}";
            frameDocument.head.appendChild(compactStyle);
          }
        } catch (error) {
          // Cross-origin tickets still work; they simply keep their original chrome.
        }
      }
      if (loaderEl) {
        loaderEl.style.display = "none";
      }
    });
    iframeEl.src = url;
    function destroyOverlay() {
      if (overlay.parentNode) {
        overlay.parentNode.removeChild(overlay);
      }
      if (previouslyFocused && typeof previouslyFocused.focus === "function") {
        previouslyFocused.focus();
      }
    }
    var closeButton = overlay.querySelector(".scm-iframe-close");
    closeButton.addEventListener("click", destroyOverlay);
    closeButton.focus();
  }

  function closeCaseModal(modal) {
    if (!modal) {
      return;
    }

    var sub = modal.querySelector(".scm-case-submodal");
    var dirtyTicket = "";
    if (sub) {
      dirtyTicket = sub._scmCaseDirtyTicket || "";
      sub._scmCaseDirtyTicket = "";
      sub.classList.remove("open");
      sub.setAttribute("aria-hidden", "true");
      sub._scmReturnView = null;
      var subBody = sub.querySelector(".scm-case-submodal-body");
      if (subBody) subBody.innerHTML = "";
    }

    modal.classList.remove("open");
    modal.setAttribute("aria-hidden", "true");
    document.body.classList.remove("scm-modal-open");

    var body = modal.querySelector("#scm-case-body");
    if (body) {
      body.innerHTML = "";
    }
    var headActions = modal.querySelector("#scm-case-head-actions");
    if (headActions) {
      headActions.innerHTML = "";
    }

    modal.dispatchEvent(new CustomEvent("scm:case-modal-closed", {
      bubbles: true,
      detail: { reason: "close" },
    }));
    if (dirtyTicket) {
      var dirtyRoot = findRootFromNode(modal);
      if (dirtyRoot) dirtyRoot.dispatchEvent(new CustomEvent("scm:refresh-active-tab"));
    }
  }

  function ensureCaseSubmodal(modal) {
    if (!modal) {
      return null;
    }
    var existing = modal.querySelector(".scm-case-submodal");
    if (existing) {
      existing._scmReturnView = null;
      existing.classList.remove(
        "scm-case-submodal--property-history",
        "scm-case-submodal--property-tech",
        "scm-case-submodal--transfer",
        "scm-case-submodal--schedule",
        "scm-case-submodal--contacts",
        "scm-case-submodal--workflow",
        "scm-case-submodal--reply",
        "scm-case-submodal--postpone",
        "scm-case-submodal--quote",
        "scm-case-submodal--contract",
        "scm-case-submodal--review",
      );
      return existing;
    }

    var wrap = document.createElement("div");
    wrap.className = "scm-case-submodal";
    wrap.setAttribute("aria-hidden", "true");
    wrap.innerHTML =
      '<div class="scm-case-submodal-dialog" role="dialog" aria-modal="true">' +
      '<button type="button" class="scm-case-submodal-close" aria-label="Cerrar detalle">&times;</button>' +
      '<div class="scm-case-submodal-head"><h4 class="scm-case-submodal-title">Detalle</h4><p class="scm-case-submodal-meta"></p></div>' +
      '<div class="scm-case-submodal-body"></div>' +
      "</div>";

    modal.querySelector(".scm-case-dialog").appendChild(wrap);

    function closeSub() {
      closeCaseSubmodalElement(wrap);
    }

    var closeBtn = wrap.querySelector(".scm-case-submodal-close");
    if (closeBtn) {
      closeBtn.addEventListener("click", closeSub);
    }
    wrap.addEventListener("click", function (event) {
      var target = event.target;
      var iframeBtn =
        target && typeof target.closest === "function"
          ? target.closest("[data-scm-open-iframe]")
          : null;
      if (!iframeBtn || !wrap.contains(iframeBtn)) {
        return;
      }
      event.preventDefault();
      event.stopPropagation();
      openIframeModal(
        iframeBtn.dataset.iframeUrl || "",
        iframeBtn.dataset.iframeTitle || "",
        iframeBtn.hasAttribute("data-scm-compact-iframe"),
      );
    });

    return wrap;
  }

  function closeCaseSubmodalElement(sub) {
    if (!sub) return;
    if (typeof sub._scmReturnView === "function") {
      var returnView = sub._scmReturnView;
      sub._scmReturnView = null;
      returnView();
      return;
    }
    sub.classList.remove("open");
    sub.setAttribute("aria-hidden", "true");
    // Acciones que guardan sin cerrar el subpopup (p. ej. el acta) refrescan el caso al salir.
    var dirtyTicket = sub._scmCaseDirtyTicket || "";
    if (dirtyTicket) {
      sub._scmCaseDirtyTicket = "";
      dispatchCaseActionSaved(findRootFromNode(sub), dirtyTicket === "-" ? "" : dirtyTicket, sub);
    }
  }

  function closeCaseSubmodal(modal) {
    var sub = modal ? modal.querySelector(".scm-case-submodal") : null;
    closeCaseSubmodalElement(sub);
  }

  function dispatchCaseActionSaved(root, ticketPk, fromNode) {
    if (!root || typeof window.CustomEvent !== "function") return;
    ticketPk = String(ticketPk || "").trim();
    if (ticketPk) {
      root.dispatchEvent(
        new CustomEvent("scm:case-action-saved", {
          detail: { ticketPk: ticketPk, fromNode: fromNode || root },
        }),
      );
      return;
    }
    root.dispatchEvent(new CustomEvent("scm:refresh-active-tab"));
  }

  function getCasePropertyCode(caseBtn, fallbackNode) {
    var value = "";
    if (caseBtn && caseBtn.dataset) {
      value = String(caseBtn.dataset.idInmuebleWeb || "").trim();
    }
    if (!value && fallbackNode && fallbackNode.dataset) {
      value = String(fallbackNode.dataset.idInmuebleWeb || "").trim();
    }
    if (!value || value === "-") {
      return "";
    }
    return value;
  }

  function setCaseSubmodalMeta(sub, caseBtn) {
    if (!sub) {
      return;
    }
    var meta = sub.querySelector(".scm-case-submodal-meta");
    if (!meta) {
      return;
    }
    var propertyCode = getCasePropertyCode(
      caseBtn,
      sub.closest(".scm-case-modal"),
    );
    if (!propertyCode) {
      meta.textContent = "";
      meta.style.display = "none";
      return;
    }
    meta.textContent = "Código inmueble web: " + propertyCode;
    meta.style.display = "";
  }

  function renderCaseWorkflowMeta(caseBtn, modal, extraItems) {
    var propertyCode = getCasePropertyCode(caseBtn, modal) || "-";
    var logicalTicket = String(
      (caseBtn && caseBtn.dataset
        ? caseBtn.dataset.ticket || caseBtn.dataset.idTicket || ""
        : "") || "",
    )
      .replace(/^#+/, "")
      .trim();
    var statusLabel = String(
      caseBtn && caseBtn.dataset ? caseBtn.dataset.estado || "" : "",
    ).trim();
    var items = [
      '<span><span class="material-symbols-outlined">domain</span><b>Código inmueble web:</b> <strong>' +
        escHtml(propertyCode) +
        "</strong></span>",
    ];
    if (logicalTicket) {
      items.push(
        '<span><span class="material-symbols-outlined">confirmation_number</span><b>Caso activo</b> #' +
          escHtml(logicalTicket) +
          "</span>",
      );
    }
    if (statusLabel) {
      items.push(
        '<span><span class="material-symbols-outlined">radio_button_checked</span>' +
          escHtml(statusLabel) +
          "</span>",
      );
    }
    if (Array.isArray(extraItems)) {
      extraItems.forEach(function (item) {
        if (item) items.push(item);
      });
    }
    return '<div class="scm-transfer-meta-row scm-workflow-meta-row">' + items.join("") + "</div>";
  }

  function cleanCaseValue(value) {
    value = String(value || "").trim();
    return value === "-" ? "" : value;
  }

  function readCaseValue(caseBtn, fallbackNode, key) {
    if (caseBtn && caseBtn.dataset && caseBtn.dataset[key]) {
      return cleanCaseValue(caseBtn.dataset[key]);
    }
    if (fallbackNode && fallbackNode.dataset && fallbackNode.dataset[key]) {
      return cleanCaseValue(fallbackNode.dataset[key]);
    }
    return "";
  }

  function getCaseLocationPayload(caseBtn, fallbackNode) {
    return {
      propertyCode: readCaseValue(caseBtn, fallbackNode, "idInmuebleWeb"),
      propertyRowId: readCaseValue(caseBtn, fallbackNode, "idInmuebleData"),
      googleMapsUrl: readCaseValue(
        caseBtn,
        fallbackNode,
        "ubicacionGoogleMaps",
      ),
      direccion: readCaseValue(caseBtn, fallbackNode, "direccion"),
    };
  }

  function parseCoord(value) {
    var num = parseFloat(String(value || "").replace(",", "."));
    return isFinite(num) ? num : null;
  }

  function parseLatLngPair(text) {
    var match = String(text || "").match(
      /(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/,
    );
    if (!match) {
      return null;
    }
    var lat = parseCoord(match[1]);
    var lng = parseCoord(match[2]);
    if (lat === null || lng === null) {
      return null;
    }
    return { lat: lat, lng: lng };
  }

  function parseCoordsFromUrl(url) {
    url = String(url || "");
    if (!url) {
      return null;
    }
    var decoded = url;
    try {
      decoded = decodeURIComponent(url);
    } catch (e) {}

    var patterns = [
      /@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/,
      /[?&](?:q|ll|query|destination|marker)=(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/,
      /[?&]mlat=(-?\d+(?:\.\d+)?).*?[?&]mlon=(-?\d+(?:\.\d+)?)/,
      /#map=\d+\/(-?\d+(?:\.\d+)?)\/(-?\d+(?:\.\d+)?)/,
    ];
    for (var i = 0; i < patterns.length; i++) {
      var match = decoded.match(patterns[i]);
      if (match) {
        var lat = parseCoord(match[1]);
        var lng = parseCoord(match[2]);
        if (lat !== null && lng !== null) {
          return { lat: lat, lng: lng };
        }
      }
    }
    return parseLatLngPair(decoded);
  }

  function buildOpenStreetMapEmbedUrl(lat, lng) {
    var delta = 0.0035;
    var left = (lng - delta).toFixed(6);
    var right = (lng + delta).toFixed(6);
    var top = (lat + delta).toFixed(6);
    var bottom = (lat - delta).toFixed(6);
    return (
      "https://www.openstreetmap.org/export/embed.html?bbox=" +
      left +
      "%2C" +
      bottom +
      "%2C" +
      right +
      "%2C" +
      top +
      "&layer=mapnik&marker=" +
      lat.toFixed(6) +
      "%2C" +
      lng.toFixed(6)
    );
  }

  function buildCaseLocationInfo(caseBtn, fallbackNode) {
    var payload = getCaseLocationPayload(caseBtn, fallbackNode);
    var googleUrl = payload.googleMapsUrl;
    var googleIsUrl = /^https?:\/\//i.test(googleUrl);
    var osmUrl = "";
    var coords = null;
    if (!coords && googleUrl) {
      coords = parseCoordsFromUrl(googleUrl);
    }

    if (googleIsUrl && /openstreetmap\.org/i.test(googleUrl)) {
      osmUrl = googleUrl;
      googleUrl = "";
    }

    if (coords) {
      if (!googleUrl) {
        googleUrl =
          "https://www.google.com/maps?q=" + coords.lat + "," + coords.lng;
      }
      if (!osmUrl) {
        osmUrl =
          "https://www.openstreetmap.org/?mlat=" +
          coords.lat +
          "&mlon=" +
          coords.lng +
          "#map=18/" +
          coords.lat +
          "/" +
          coords.lng;
      }
    }

    var searchText = payload.direccion;
    if (!googleUrl && searchText) {
      googleUrl =
        "https://www.google.com/maps/search/?api=1&query=" +
        encodeURIComponent(searchText);
    }
    if (!osmUrl && searchText) {
      osmUrl =
        "https://www.openstreetmap.org/search?query=" +
        encodeURIComponent(searchText);
    }

    return {
      payload: payload,
      hasLocation: !!(googleUrl || osmUrl || coords),
      googleUrl: googleUrl,
      osmUrl: osmUrl,
      embedUrl: coords
        ? buildOpenStreetMapEmbedUrl(coords.lat, coords.lng)
        : "",
      coordsLabel: coords
        ? coords.lat.toFixed(6) + ", " + coords.lng.toFixed(6)
        : "",
    };
  }

  function normalizeCaseFieldLabel(value) {
    return String(value || "")
      .normalize ? String(value || "")
          .normalize("NFD")
          .replace(/[\u0300-\u036f]/g, "")
          .toLowerCase()
          .replace(/[^a-z0-9]+/g, " ")
          .trim()
      : String(value || "")
          .toLowerCase()
          .replace(/[^a-z0-9]+/g, " ")
          .trim();
  }

  function collectCaseSectionFields(fallbackNode, sectionId) {
    var out = {};
    if (!fallbackNode || !fallbackNode.querySelector || !sectionId) {
      return out;
    }
    var section = fallbackNode.querySelector("#" + sectionId);
    if (!section) {
      return out;
    }
    section.querySelectorAll(".scm-case-history-detail p").forEach(function (p) {
      var strong = p.querySelector("strong");
      if (!strong) {
        return;
      }
      var label = normalizeCaseFieldLabel(strong.textContent || "");
      if (!label) {
        return;
      }
      var value = (p.textContent || "").replace(strong.textContent || "", "");
      value = cleanCaseValue(value.replace(/^:\s*/, ""));
      if (value) {
        out[label] = value;
      }
    });
    return out;
  }

  function firstCaseSectionValue(fields, labels, fallback) {
    for (var i = 0; i < labels.length; i++) {
      var value = fields[normalizeCaseFieldLabel(labels[i])];
      if (cleanCaseValue(value)) {
        return cleanCaseValue(value);
      }
    }
    return cleanCaseValue(fallback || "");
  }

  function buildPropertyWebUrl(code) {
    code = cleanCaseValue(code);
    if (!code) {
      return "";
    }
    return (
      "https://sucasainmobiliaria.com.co/inmuebles/inmueble-" +
      encodeURIComponent(code)
    );
  }

  function formatPropertyMoney(value) {
    value = cleanCaseValue(value);
    if (!value) return "-";
    var digits = value.replace(/\D/g, "");
    var numeric = parseInt(digits || "0", 10);
    if (!isFinite(numeric)) return value;
    return "$" + numeric.toLocaleString("es-CO");
  }

  function formatPropertyArea(value) {
    value = cleanCaseValue(value);
    if (!value) return "-";
    return /\bm(?:2|²)\b/i.test(value) ? value : value + " m²";
  }

  function formatPropertyLevel(value) {
    value = cleanCaseValue(value);
    if (!value) return "-";
    return /^nivel\b/i.test(value) ? value : "Nivel " + value;
  }

  function renderPropertyMapPreview(info, label, webCode) {
    var codeLabel = cleanCaseValue(webCode) ? "#" + cleanCaseValue(webCode) : "";
    if (info && info.embedUrl) {
      return (
        '<div class="scm-property-mini-map"><iframe loading="lazy" referrerpolicy="no-referrer-when-downgrade" src="' +
        escHtml(info.embedUrl) +
        '" title="Mapa del inmueble"></iframe></div>'
      );
    }
    return (
      '<div class="scm-property-mini-map scm-property-mini-map-fallback" role="img" aria-label="Mapa de referencia del inmueble">' +
      '<div class="scm-property-map-roads"><span></span><span></span><span></span></div>' +
      '<div class="scm-property-map-pin"><strong>' +
      escHtml(codeLabel ? "Inmueble " + codeLabel : "Inmueble") +
      '</strong><span class="material-symbols-outlined">store</span></div>' +
      '<div class="scm-property-map-address"><span class="material-symbols-outlined">location_on</span>' +
      escHtml(cleanCaseValue(label) || "Ubicacion pendiente por confirmar") +
      "</div>" +
      "</div>"
    );
  }

  function renderPropertyMetric(label, value, helper, icon, accent) {
    return (
      '<div class="scm-property-metric' +
      (accent ? " is-accent" : "") +
      '">' +
      '<span class="scm-property-metric-label">' +
      escHtml(label) +
      "</span>" +
      '<strong class="scm-property-metric-value">' +
      escHtml(cleanCaseValue(value) || "-") +
      "</strong>" +
      '<span class="scm-property-metric-help">' +
      (icon
        ? '<span class="material-symbols-outlined">' +
          escHtml(icon) +
          "</span>"
        : "") +
      escHtml(helper || "") +
      "</span>" +
      "</div>"
    );
  }

  function renderPropertyDetailItem(label, value, icon) {
    value = cleanCaseValue(value);
    if (!value) {
      return "";
    }
    return (
      '<div class="scm-property-detail-item">' +
      '<span class="scm-property-detail-label">' +
      (icon
        ? '<span class="material-symbols-outlined">' +
          escHtml(icon) +
          "</span>"
        : "") +
      escHtml(label) +
      "</span>" +
      '<strong class="scm-property-detail-value">' +
      escHtml(value) +
      "</strong>" +
      "</div>"
    );
  }

  function renderPropertyTechnicalCard(caseBtn, fallbackNode, options) {
    options = options || {};
    var fields = collectCaseSectionFields(fallbackNode, "scm-sec-inmueble");
    var info = buildCaseLocationInfo(caseBtn, fallbackNode);
    var payload = info.payload || {};
    var simiCode = firstCaseSectionValue(fields, ["ID inmueble"], options.inmuebleId);
    var webCode =
      cleanCaseValue(options.webId || payload.propertyCode) ||
      firstCaseSectionValue(fields, ["Codigo inmueble web", "Codigo"], "");
    var barrio = firstCaseSectionValue(fields, ["Barrio"], options.barrio);
    var direccion = firstCaseSectionValue(
      fields,
      ["Direccion"],
      options.direccion || payload.direccion,
    );
    var contrato = cleanCaseValue(options.contratoId || "");
    var estado = firstCaseSectionValue(fields, ["Estado"], "");
    var ciudad = firstCaseSectionValue(fields, ["Ciudad"], "");
    var tipo = firstCaseSectionValue(fields, ["Tipo"], "");
    var negocio = firstCaseSectionValue(fields, ["Negocio"], "");
    var destino = firstCaseSectionValue(fields, ["Destinacion"], "");
    var canon = formatPropertyMoney(firstCaseSectionValue(fields, ["Canon", "Precio arriendo"], ""));
    var admin = formatPropertyMoney(firstCaseSectionValue(fields, ["Administracion"], ""));
    var areaConst = formatPropertyArea(firstCaseSectionValue(fields, ["Area construida"], ""));
    var areaPrivada = formatPropertyArea(firstCaseSectionValue(fields, ["Area privada"], ""));
    var habitaciones = firstCaseSectionValue(fields, ["Habitaciones"], "");
    var banos = firstCaseSectionValue(fields, ["Banos"], "");
    var estrato = formatPropertyLevel(firstCaseSectionValue(fields, ["Estrato"], ""));
    var webUrl = buildPropertyWebUrl(webCode);
    var locationLabel =
      cleanCaseValue(payload.manualLocation) ||
      cleanCaseValue(payload.googleMapsUrl) ||
      direccion ||
      barrio ||
      "Sin ubicacion registrada";

    var html = '<div class="scm-sidebar-card scm-property-tech-card">';
    html +=
      '<div class="scm-property-tech-head"><div class="scm-property-tech-title"><span class="material-symbols-outlined">real_estate_agent</span><div><strong>Ficha Técnica de Inmueble</strong><small>Control inmobiliario</small></div></div><div class="scm-property-tech-badges">';
    if (webCode) {
      html += '<span class="scm-property-code-chip">#' + escHtml(webCode) + "</span>";
    }
    if (estado) {
      html += '<span class="scm-property-status-chip">' + escHtml(estado) + "</span>";
    }
    html += "</div></div>";

    html += '<div class="scm-property-metrics">';
    html += renderPropertyMetric("Canon arriendo", canon, "COP / Mes", "payments", true);
    html += renderPropertyMetric("Administración", admin, "Cuota admin", "receipt_long", false);
    html += renderPropertyMetric("Área const.", areaConst, "Superficie", "square_foot", false);
    html += renderPropertyMetric("Área privada", areaPrivada, "Área útil", "straighten", false);
    html += renderPropertyMetric("Habitaciones", habitaciones, "Ambientes", "bed", false);
    html += renderPropertyMetric("Baños", banos, "Servicios", "bathroom", false);
    html += renderPropertyMetric("Estrato", estrato, "Nivel", "domain", false);
    html += "</div>";

    html += '<div class="scm-property-detail-grid">';
    html += renderPropertyDetailItem("Inmueble simi", simiCode ? "#" + simiCode : "", "tag");
    html += renderPropertyDetailItem("Contrato asociado", contrato ? "#" + contrato : "", "contract");
    html += renderPropertyDetailItem("Barrio / sector", barrio, "location_city");
    html += renderPropertyDetailItem("Ciudad / municipio", ciudad, "map");
    html += renderPropertyDetailItem("Dirección completa base", direccion, "place");
    html += renderPropertyDetailItem("Tipo de inmueble", tipo, "apartment");
    html += renderPropertyDetailItem("Tipo de negocio", negocio, "handshake");
    html += renderPropertyDetailItem("Destinación autorizada", destino, "storefront");
    html += "</div>";

    html +=
      '<div class="scm-property-geo-block"><div class="scm-property-geo-head"><span><span class="material-symbols-outlined">map</span> Geolocalización y ubicación cartográfica</span><strong>' +
      (info.hasLocation ? "Georreferenciado" : "Sin georreferencia") +
      "</strong></div>";
    html +=
      '<div class="scm-property-geo-summary"><span class="material-symbols-outlined">location_on</span><span>' +
      escHtml(locationLabel) +
      "</span></div>";
    html += '<div class="scm-property-map-actions">';
    if (info.osmUrl) {
      html +=
        '<a class="scm-property-map-link" href="' +
        escHtml(info.osmUrl) +
        '" target="_blank" rel="noopener noreferrer"><span class="material-symbols-outlined">public</span> OpenStreetMap</a>';
    }
    if (info.googleUrl) {
      html +=
        '<a class="scm-property-map-link" href="' +
        escHtml(info.googleUrl) +
        '" target="_blank" rel="noopener noreferrer"><span class="material-symbols-outlined">travel_explore</span> Google Maps</a>';
    }
    html +=
      '<button type="button" class="scm-property-map-link" data-scm-view-property-map><span class="material-symbols-outlined">edit_location_alt</span> Actualizar ubicación</button>';
    html += "</div>";
    html += renderPropertyMapPreview(info, locationLabel, webCode);
    html += "</div>";

    html += '<div class="scm-property-footer-actions">';
    if (webUrl) {
      html +=
        '<a class="scm-property-web-btn" href="' +
        escHtml(webUrl) +
        '" target="_blank" rel="noopener noreferrer"><span class="material-symbols-outlined">open_in_new</span> Ver inmueble publicado en la web</a>';
    }
    html += "</div></div>";
    return html;
  }

  function openPropertyTechnicalSubmodal(modal, caseBtn, options) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    sub.classList.add("scm-case-submodal--property-tech");
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    if (title) {
      title.textContent = "Ficha Técnica de Inmueble";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML = renderPropertyTechnicalCard(caseBtn, modal, options || {});
      body.querySelectorAll("[data-scm-view-property-map]").forEach(function (mapBtn) {
        mapBtn.addEventListener("click", function () {
          openPropertyLocationEditor(modal, caseBtn, {
            returnToPropertyTechnical: true,
            propertyOptions: options || {},
          });
        });
      });
      body.querySelectorAll("[data-scm-open-section]").forEach(function (detailBtn) {
        detailBtn.addEventListener("click", function () {
          var targetId = detailBtn.getAttribute("data-scm-open-section") || "";
          if (targetId) {
            openCaseSubmodal(modal, detailBtn, targetId);
          }
        });
      });
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function renderCaseLocationPanel(caseBtn, fallbackNode, compact) {
    var info = buildCaseLocationInfo(caseBtn, fallbackNode);
    var payload = info.payload;
    var locationLabel =
      cleanCaseValue(payload.googleMapsUrl) ||
      cleanCaseValue(payload.direccion) ||
      "Sin ubicacion registrada";
    var html =
      '<section class="scm-case-location-panel scm-property-geo-block' +
      (compact ? " is-compact" : "") +
      '">' +
      '<div class="scm-property-geo-head"><span><span class="material-symbols-outlined">map</span> Geolocalización y ubicación cartográfica</span><strong>' +
      (info.hasLocation ? "Georreferenciado" : "Sin georreferencia") +
      "</strong></div>" +
      '<div class="scm-property-geo-summary"><span class="material-symbols-outlined">location_on</span><span>' +
      escHtml(locationLabel) +
      "</span></div>";

    html += '<div class="scm-property-map-actions">';
    if (info.osmUrl) {
      html +=
        '<a class="scm-property-map-link" href="' +
        escHtml(info.osmUrl) +
        '" target="_blank" rel="noopener noreferrer"><span class="material-symbols-outlined">public</span> OpenStreetMap</a>';
    }
    if (info.googleUrl) {
      html +=
        '<a class="scm-property-map-link" href="' +
        escHtml(info.googleUrl) +
        '" target="_blank" rel="noopener noreferrer"><span class="material-symbols-outlined">travel_explore</span> Google Maps</a>';
    }
    if (!info.osmUrl && !info.googleUrl) {
      html +=
        '<span class="scm-case-location-empty">No hay ubicacion registrada todavia.</span>';
    }
    html += "</div>";
    html += renderPropertyMapPreview(info, locationLabel, payload.propertyCode);

    html += "</section>";
    return html;
  }

  function prependCaseLocationPanel(container, caseBtn, fallbackNode) {
    return;
  }

  function renderPropertyLocationEditorHtml(caseBtn, fallbackNode) {
    var locationInfo = buildCaseLocationInfo(caseBtn, fallbackNode);
    var payload = locationInfo.payload;
    return (
      renderCaseLocationPanel(caseBtn, fallbackNode, false) +
      '<form class="scm-property-location-form scm-property-location-editor" method="post" autocomplete="off">' +
      '<input type="hidden" name="ticket_pk" value="' +
      escHtml(
        readCaseValue(caseBtn, fallbackNode, "ticketPk") ||
          readCaseValue(caseBtn, fallbackNode, "ticket"),
      ) +
      '">' +
      '<input type="hidden" name="property_row_id" value="' +
      escHtml(payload.propertyRowId || "") +
      '">' +
      '<input type="hidden" name="property_code" value="' +
      escHtml(payload.propertyCode || "") +
      '">' +
      '<label class="scm-seg-field scm-property-location-field"><span>Actualizar enlace o coordenadas</span><textarea name="manual_location" rows="3" placeholder="Pega un enlace de Google Maps, OpenStreetMap, coordenadas lat,lng o una dirección normalizada...">' +
      escHtml(payload.googleMapsUrl || "") +
      "</textarea></label>" +
      '<div class="scm-property-location-foot"><p class="scm-muted"><span class="material-symbols-outlined">info</span> También tomamos como apoyo la dirección y las coordenadas actuales del inmueble cuando existen.</p>' +
      '<div class="scm-seg-actions"><button type="submit" class="scm-btn-primary"><span class="material-symbols-outlined">save</span> ' +
      (locationInfo.hasLocation
        ? "Guardar ubicacion manual"
        : "Agregar ubicacion manual") +
      '</button><span class="scm-seg-msg" aria-live="polite"></span></div></div>' +
      "</form>"
    );
  }

  function openPropertyLocationEditor(modal, caseBtn, options) {
    options = options || {};
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    if (options.returnToPropertyTechnical) {
      sub._scmReturnView = function () {
        openPropertyTechnicalSubmodal(
          modal,
          caseBtn,
          options.propertyOptions || {},
        );
      };
    }
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");

    if (title) {
      title.textContent = "Ubicacion del inmueble";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML = renderPropertyLocationEditorHtml(caseBtn, modal);
    }

    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openPropertyLocationStandaloneEditor(root, caseBtn) {
    if (!root || !caseBtn) {
      return;
    }
    openStandaloneDetail(root, {
      title: "Ubicacion del inmueble",
      html: renderPropertyLocationEditorHtml(caseBtn, null),
      caseBtn: caseBtn,
    });
  }

  function fallbackCaseSectionSource(modal, targetId) {
    var caseBtn = (modal && modal._scmCurrentCaseButton) || (modal ? modal.querySelector(".scm-btn-case") : null);
    if (!caseBtn) {
      return null;
    }
    var titles = {
      "scm-sec-documentos": "Adjuntos del caso",
      "scm-sec-contrato": "Contrato",
      "scm-sec-inmueble": "Inmueble",
      "scm-sec-hist-inmueble": "Historial del inmueble",
    };
    if (!Object.prototype.hasOwnProperty.call(titles, targetId)) {
      return null;
    }
    var rows = [];
    function pushRow(label, value) {
      value = String(value || "").trim();
      if (!value || value === "-") {
        return;
      }
      rows.push("<p><strong>" + escHtml(label) + ":</strong> " + escHtml(value) + "</p>");
    }
    if (targetId === "scm-sec-contrato") {
      pushRow("Contrato", caseBtn.dataset.contrato || "");
      pushRow("Propietario", (caseBtn.dataset.propietario || "") + (caseBtn.dataset.copropietarios && caseBtn.dataset.propietario ? " · " + caseBtn.dataset.copropietarios : ""));
      pushRow("Arrendatario", caseBtn.dataset.arrendatario || "");
      pushRow("Inmueble", caseBtn.dataset.inmueble || caseBtn.dataset.idInmuebleWeb || "");
      pushRow("Direccion", caseBtn.dataset.direccion || "");
    } else if (targetId === "scm-sec-inmueble") {
      pushRow("Inmueble", caseBtn.dataset.inmueble || "");
      pushRow("Codigo inmueble web", caseBtn.dataset.idInmuebleWeb || "");
      pushRow("Direccion", caseBtn.dataset.direccion || "");
      pushRow("Barrio", caseBtn.dataset.barrio || "");
      pushRow("Departamento", caseBtn.dataset.departamento || "");
    }
    var section = document.createElement("section");
    section.className = "scm-case-history";
    section.innerHTML =
      "<h4>" + escHtml(titles[targetId]) + "</h4>" +
      (rows.length
        ? '<article class="scm-case-history-item"><div class="scm-case-history-detail">' + rows.join("") + "</div></article>"
        : '<p class="scm-case-history-empty">Sin datos disponibles para esta vista.</p>');
    return section;
  }

  function openCaseSubmodal(modal, triggerBtn, targetId) {
    if (!modal || !targetId) {
      return;
    }
    var source = modal.querySelector("#" + targetId);
    if (!source) {
      source = fallbackCaseSectionSource(modal, targetId);
    }
    if (!source) {
      scmNotify("error", "No se pudo abrir este detalle del caso.", "Detalle no disponible");
      return;
    }

    var sub = ensureCaseSubmodal(modal);
    if (!sub) {
      return;
    }
    sub.classList.remove(
      "scm-case-submodal--transfer",
      "scm-case-submodal--contacts",
      "scm-case-submodal--property-tech",
      "scm-case-submodal--contract",
    );
    sub.classList.toggle(
      "scm-case-submodal--property-history",
      targetId === "scm-sec-hist-inmueble",
    );
    sub.classList.toggle(
      "scm-case-submodal--contract",
      targetId === "scm-sec-contrato",
    );

    var clone = source.cloneNode(true);
    clone.removeAttribute("id");
    clone.style.display = "";
    var cloneSuffix =
      String(Date.now()) + "-" + String(Math.floor(Math.random() * 10000));
    clone
      .querySelectorAll(".scm-case-history-list[id]")
      .forEach(function (list, index) {
        var oldId = list.getAttribute("id") || "";
        if (!oldId) {
          return;
        }
        var newId = oldId + "-clone-" + cloneSuffix + "-" + String(index);
        list.setAttribute("id", newId);
        clone
          .querySelectorAll('[data-target="' + oldId + '"]')
          .forEach(function (pager) {
            pager.setAttribute("data-target", newId);
          });
      });
    clone.querySelectorAll("[id]").forEach(function (el) {
      if (el.classList && el.classList.contains("scm-case-history-list")) {
        return;
      }
      el.removeAttribute("id");
    });

    var title = "Detalle";
    var titleNode = source.querySelector("h4");
    if (titleNode && titleNode.textContent) {
      title = titleNode.textContent.trim();
    } else if (triggerBtn && triggerBtn.textContent) {
      title = triggerBtn.textContent.trim();
    }

    var subTitle = sub.querySelector(".scm-case-submodal-title");
    var subBody = sub.querySelector(".scm-case-submodal-body");
    if (subTitle) {
      subTitle.textContent = title || "Detalle";
    }
    var caseBtn = modal._scmCurrentCaseButton || modal.querySelector(".scm-btn-case");
    setCaseSubmodalMeta(sub, caseBtn);
    if (subBody) {
      subBody.innerHTML = "";
      subBody.appendChild(clone);
      if (targetId !== "scm-sec-contrato") {
        prependCaseLocationPanel(subBody, caseBtn, modal);
      }
      initCotizacionResponseFields(subBody);
    }

    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function renderCaseDamageItems(items) {
    if (!Array.isArray(items) || !items.length) {
      return '<p class="scm-muted">Sin da&ntilde;os detallados para esta revision.</p>';
    }

    return (
      '<ul class="scm-damage-items">' +
      items
        .map(function (item) {
          var fields = item.fields || {};
          var photos = Array.isArray(item.photos) ? item.photos : [];
          var areas =
            Array.isArray(item.areas) && item.areas.length
              ? item.areas.join(", ")
              : [
                  fields.area_afectada_1,
                  fields.area_afectada_2,
                  fields.area_afectada_3,
                  fields.area_afectada_4,
                ]
                  .filter(Boolean)
                  .join(", ");
          var photoHtml = photos.length
            ? '<div class="scm-damage-photo-grid">' +
              photos
                .map(function (photo) {
                  return (
                    '<a href="' +
                    escHtml(photo.url) +
                    '" target="_blank" rel="noopener noreferrer">' +
                    '<img src="' +
                    escHtml(photo.url) +
                    '" alt="Registro fotografico ' +
                    escHtml(photo.id || "") +
                    '" loading="lazy">' +
                    "</a>"
                  );
                })
                .join("") +
              "</div>"
            : "";

          return (
            '<li class="scm-damage-item-rich">' +
            "<p><b>Indice:</b> " +
            escHtml(fields.indice || item.label || "Dano registrado") +
            "</p>" +
            (areas
              ? "<p><b>Area afectada:</b> " + escHtml(areas) + "</p>"
              : "") +
            (fields.a_quien_corresponde
              ? "<p><b>A quien corresponde este dano:</b> " +
                escHtml(fields.a_quien_corresponde) +
                "</p>"
              : "") +
            (photoHtml
              ? "<p><b>Registro fotografico:</b></p>" + photoHtml
              : "") +
            (fields.registro_foto_dano && !photos.length
              ? "<p><b>Registro fotografico:</b> " +
                escHtml(fields.registro_foto_dano) +
                "</p>"
              : "") +
            (fields.descripcion_dano
              ? "<p><b>Descripcion de dano:</b><br>" +
                escHtml(fields.descripcion_dano) +
                "</p>"
              : "") +
            (fields.consecuencia
              ? "<p><b>Consecuencia:</b><br>" +
                escHtml(fields.consecuencia) +
                "</p>"
              : "") +
            (fields.nivel_dano || fields.tiempo_atencion
              ? '<div class="scm-damage-item-duo">' +
                (fields.nivel_dano
                  ? "<p><b>Nivel del dano:</b> " +
                    escHtml(fields.nivel_dano) +
                    "</p>"
                  : "") +
                (fields.tiempo_atencion
                  ? "<p><b>Tiempo de atencion:</b> " +
                    escHtml(fields.tiempo_atencion) +
                    "</p>"
                  : "") +
                "</div>"
              : "") +
            "</li>"
          );
        })
        .join("") +
      "</ul>"
    );
  }

  function renderCaseDamage(ticket) {
    var m = (ticket && ticket.magnitud) || {};
    var matrix = Array.isArray(ticket && ticket.matriz) ? ticket.matriz : [];
    var matrixHtml = matrix
      .map(function (row) {
        return (
          '<div class="scm-ticket-matrix-row"><span>' +
          escHtml(row.factor) +
          "</span><strong>" +
          escHtml(row.nivel) +
          "</strong><small>" +
          escHtml(row.criterio) +
          "</small></div>"
        );
      })
      .join("");

    return (
      '<section class="scm-case-damage-detail">' +
      '<div class="scm-damage-modal-head"><div><span class="scm-ticket-id">#' +
      escHtml(ticket.id_ticket || ticket.ticket_row_id || "") +
      '</span><h3>Magnitud del da&ntilde;o</h3></div><span class="scm-badge scm-badge-' +
      escHtml(m.key || "medio") +
      '">' +
      escHtml(m.label || "") +
      "</span></div>" +
      '<div class="scm-score-explain">' +
      "<div><span>Score</span><strong>" +
      escHtml(m.score || 0) +
      "</strong></div>" +
      "<div><span>Hallazgos</span><strong>" +
      escHtml(m.items || 0) +
      "</strong></div>" +
      "<div><span>Indicadores criticos</span><strong>" +
      escHtml(m.critical_hits || 0) +
      "</strong></div>" +
      "<div><span>Indicadores altos</span><strong>" +
      escHtml(m.high_hits || 0) +
      "</strong></div>" +
      "</div>" +
      '<div class="scm-score-guide scm-score-guide-compact">' +
      "<div><h4>Formula</h4><p>(Criticos x 6) + (Altos x 4) + (Medios x 2) + (Bajos x 1). Si la prioridad es urgente suma +3.</p></div>" +
      "<div><h4>Ajustes</h4><ul><li>3 o mas hallazgos suman +1.</li><li>6 o mas hallazgos suman +3.</li><li>Los niveles escritos en la revision pesan mas que una palabra suelta.</li></ul></div>" +
      "<div><h4>Lectura</h4><ul><li>Critico: indicador critico o score 18+.</li><li>Alto: indicador alto o score 11+.</li><li>Medio: indicador medio o score 5+.</li></ul></div>" +
      "</div>" +
      "<h4>Matriz de interpretacion</h4>" +
      '<div class="scm-ticket-matrix">' +
      matrixHtml +
      "</div>" +
      "<h4>Danos detectados</h4>" +
      renderCaseDamageItems(ticket.danos_detectados || []) +
      "<h4>Recomendacion</h4><p>" +
      escHtml(m.recommendation || "") +
      "</p>" +
      "</section>"
    );
  }

  function normalizeMagnitudeKey(value) {
    var key = String(value || "")
      .trim()
      .toLowerCase();
    if (key === "crítico") {
      key = "critico";
    }
    return ["critico", "alto", "medio", "bajo"].indexOf(key) >= 0 ? key : "";
  }

  function magnitudeLabel(key) {
    var labels = {
      critico: "Critico",
      alto: "Alto",
      medio: "Medio",
      bajo: "Bajo",
    };
    return labels[key] || "Sin clasificar";
  }

  function renderMagnitudeBadge(value) {
    var key = normalizeMagnitudeKey(value);
    if (!key) {
      return '<span class="scm-magnitude-badge scm-magnitude-empty">Sin clasificar</span>';
    }
    return (
      '<span class="scm-magnitude-badge scm-magnitude-' +
      escHtml(key) +
      '">' +
      escHtml(magnitudeLabel(key)) +
      "</span>"
    );
  }

  function saveManualCaseMagnitude(root, ticketPk, magnitud, onDone) {
    var runtime = parseRuntime(root) || {};
    var fd = new FormData();
    fd.set(
      "action",
      (runtime.actions && runtime.actions.save_case_magnitude) ||
        "scm_guardar_magnitud_caso",
    );
    fd.set("nonce", runtime.nonce || "");
    fd.set("ticket_pk", ticketPk || "");
    fd.set("magnitud", magnitud || "");

    return fetch(runtime.ajaxUrl || "api.php", {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (json) {
        if (!json || !json.success) {
          throw new Error(
            (json && json.data && json.data.message) ||
              "No se pudo guardar la magnitud.",
          );
        }
        if (typeof onDone === "function") {
          onDone(json.data || {});
        }
        return json.data || {};
      });
  }

  function openCaseDamageSubmodal(
    modal,
    triggerBtn,
    root,
    caseBtn,
    revisionType,
  ) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    if (title) {
      title.textContent =
        revisionType === "preventiva"
          ? "Magnitud daños preventiva"
          : "Magnitud daños correctiva";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML =
        '<p class="scm-muted">Consultando magnitud del da&ntilde;o...</p>';
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");

    var runtime = parseRuntime(root) || {};
    var fd = new FormData();
    fd.set(
      "action",
      (runtime.actions && runtime.actions.damage_magnitude) ||
        "damage_magnitude_tickets",
    );
    fd.set("nonce", runtime.nonce || "");
    fd.set("ticket", caseBtn.dataset.ticket || caseBtn.dataset.ticketPk || "");
    fd.set("revision_type", revisionType);
    fd.set("limit", "50");
    fd.set("offset", "0");

    fetch(runtime.ajaxUrl || "api.php", {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (json) {
        if (!json || !(json.success || json.ok)) {
          throw new Error(
            (json && json.data && json.data.message) ||
              json.message ||
              "No se pudo consultar la magnitud.",
          );
        }
        var tickets = (json.data && json.data.tickets) || [];
        if (!tickets.length) {
          body.innerHTML =
            '<p class="scm-muted">Este caso no tiene magnitud calculable para esa revision.</p>';
          prependCaseLocationPanel(body, caseBtn, modal);
          return;
        }
        body.innerHTML = renderCaseDamage(tickets[0]);
        prependCaseLocationPanel(body, caseBtn, modal);
      })
      .catch(function (err) {
        body.innerHTML =
          '<p class="scm-error">No se pudo cargar la magnitud: ' +
          escHtml(err.message || "error") +
          "</p>";
        prependCaseLocationPanel(body, caseBtn, modal);
      });
  }

  function openCaseMagnitudeEditor(modal, root, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;

    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    var current = normalizeMagnitudeKey(caseBtn.dataset.magnitudCaso || "");
    var options = ["critico", "alto", "medio", "bajo"];

    if (title) {
      title.textContent = "Editar magnitud del caso";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML =
        '<div class="scm-case-magnitude-popup" data-ticket-pk="' +
        escHtml(ticketPk) +
        '">' +
        '<p class="scm-muted">Esta magnitud es manual y queda guardada en el caso.</p>' +
        '<div class="scm-case-magnitude-options">' +
        options
          .map(function (key) {
            return (
              '<button type="button" class="scm-magnitude-choice ' +
              (current === key ? "is-active" : "") +
              '" data-magnitude="' +
              escHtml(key) +
              '">' +
              renderMagnitudeBadge(key) +
              "</button>"
            );
          })
          .join("") +
        "</div>" +
        '<small class="scm-case-magnitude-msg"></small>' +
        "</div>";
      prependCaseLocationPanel(body, caseBtn, modal);
    }

    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");

    sub.querySelectorAll(".scm-magnitude-choice").forEach(function (choice) {
      choice.addEventListener("click", function () {
        var value = choice.getAttribute("data-magnitude") || "";
        var msg = sub.querySelector(".scm-case-magnitude-msg");
        if (!ticketPk || !value) return;
        sub.querySelectorAll(".scm-magnitude-choice").forEach(function (btn) {
          btn.disabled = true;
        });
        if (msg) {
          msg.textContent = "Guardando...";
        }
        saveManualCaseMagnitude(root, ticketPk, value, function (data) {
          caseBtn.dataset.magnitudCaso = data.label || magnitudeLabel(value);
          sub.querySelectorAll(".scm-magnitude-choice").forEach(function (btn) {
            btn.classList.toggle(
              "is-active",
              btn.getAttribute("data-magnitude") === value,
            );
            btn.disabled = false;
          });
          var summaryBadge = modal.querySelector(
            "[data-scm-case-magnitude-badge]",
          );
          if (summaryBadge) {
            summaryBadge.innerHTML = renderMagnitudeBadge(value);
          }
          if (msg) {
            msg.textContent = "Guardado";
          }
        })
          .then(function (data) {
            scmNotify(
              "success",
              data && data.message
                ? data.message
                : "Magnitud del caso guardada.",
              "Magnitud actualizada",
            );
            if (root && typeof window.CustomEvent === "function") {
              root.dispatchEvent(
                new CustomEvent("scm:case-action-saved", {
                  detail: { ticketPk: ticketPk, fromNode: sub },
                }),
              );
            }
            setTimeout(function () {
              sub.classList.remove("open");
              sub.setAttribute("aria-hidden", "true");
            }, 350);
          })
          .catch(function (err) {
            sub
              .querySelectorAll(".scm-magnitude-choice")
              .forEach(function (btn) {
                btn.disabled = false;
              });
            if (msg) {
              msg.textContent =
                err && err.message ? err.message : "No se pudo guardar.";
            }
            scmNotify(
              "error",
              err && err.message
                ? err.message
                : "No se pudo guardar la magnitud.",
            );
          });
      });
    });
  }

  function postCaseDataEdit(root, payload) {
    var runtime = parseRuntime(root) || {};
    var fd = new FormData();
    fd.set(
      "action",
      (runtime.actions && runtime.actions.edit_case_data) ||
        "scm_editar_datos_caso",
    );
    fd.set("nonce", runtime.nonce || "");
    Object.keys(payload).forEach(function (key) {
      fd.set(key, payload[key]);
    });
    return fetch(runtime.ajaxUrl || "api.php", {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (json) {
        if (!json || !json.success) {
          throw new Error(
            (json && json.data && json.data.message) ||
              "No se pudo procesar la edición del caso.",
          );
        }
        return json.data || {};
      });
  }

  function refreshCaseHeaderData(modal, caseBtn) {
    var ticketNum = caseBtn.dataset.ticket || caseBtn.dataset.ticketPk || "-";
    var title = modal.querySelector("#scm-case-title");
    if (title) {
      title.innerHTML =
        '<span class="scm-case-title-num">Caso #' +
        escHtml(ticketNum) +
        "</span>: " +
        escHtml(caseBtn.dataset.asunto || "Caso de servicios inmobiliarios");
    }
    var breadcrumbDept = modal.querySelector("#scm-case-breadcrumb-dept");
    if (breadcrumbDept && caseBtn.dataset.departamento) {
      breadcrumbDept.textContent = caseBtn.dataset.departamento;
    }
    var prioridadChip = null;
    modal
      .querySelectorAll("#scm-case-meta .scm-chip-warning")
      .forEach(function (chip) {
        if (/prioridad/i.test(chip.textContent || "")) prioridadChip = chip;
      });
    var prioridad = String(caseBtn.dataset.prioridad || "").trim();
    if (prioridadChip && prioridad) {
      prioridadChip.innerHTML =
        '<span class="material-symbols-outlined text-[14px]">bolt</span> Prioridad ' +
        escHtml(prioridad.replace(/^prioridad\s+/i, ""));
    }
  }

  function caseExecutorLabel(value) {
    return String(value || "").trim() || "Sin definir";
  }

  function refreshCaseExecutorSide(modal, caseBtn) {
    modal.querySelectorAll("[data-scm-case-executor-value]").forEach(function (el) {
      el.textContent = caseExecutorLabel(caseBtn.dataset.ejecutado);
    });
    modal.querySelectorAll("[data-scm-case-executor-sub]").forEach(function (el) {
      el.textContent = "Actual: " + caseExecutorLabel(caseBtn.dataset.ejecutado);
    });
  }

  // "¿Quién ejecuta?" (campo ejecutado): lo cuentan los KPI; ver docs/ejecutado-caso.md.
  function openCaseExecutorEditor(modal, root, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    if (title) title.textContent = "Editar quién ejecuta";
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) body.innerHTML = '<p class="scm-muted">Cargando...</p>';
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
    if (!body || !ticketPk) return;

    postCaseDataEdit(root, { ticket_pk: ticketPk, op: "load", scope: "executor" })
      .then(function (data) {
        var values = data.values || {};
        var options = data.options || {};
        if (!("ejecutado" in values)) {
          body.innerHTML = '<p class="scm-muted">Este caso no tiene el campo "Ejecutado por".</p>';
          return;
        }
        var list = (options.ejecutado || []).slice();
        var current = values.ejecutado || (options.ejecutado_sugerido || [])[0] || "";
        if (current && list.indexOf(current) < 0) list.unshift(current);
        body.innerHTML =
          '<form data-scm-case-executor-form style="display:flex;flex-direction:column;gap:12px;">' +
          '<p class="scm-muted">Indica quién ejecuta (y paga) la reparación. Es el dato que cuentan los indicadores "¿Quién ejecuta?". El cambio queda como nota interna.</p>' +
          '<label class="scm-seg-field"><span>¿Quién ejecuta?</span><select name="ejecutado"><option value="">Sin definir</option>' +
          list
            .map(function (value) {
              return '<option value="' + escHtml(value) + '"' + (value === current ? " selected" : "") + ">" + escHtml(value) + "</option>";
            })
            .join("") +
          "</select>" +
          (!values.ejecutado && current
            ? '<small class="scm-muted">Tomado de la última cotización; se guardará en el caso al confirmar.</small>'
            : "") +
          "</label>" +
          '<div style="display:flex;justify-content:flex-end;gap:8px;align-items:center;">' +
          '<small class="scm-case-data-edit-msg"></small>' +
          '<button type="button" class="btn btn-outline btn-sm" data-scm-case-executor-cancel>Cancelar</button>' +
          '<button type="submit" class="btn btn-primary btn-sm">Guardar</button>' +
          "</div></form>";
        var form = body.querySelector("[data-scm-case-executor-form]");
        var msg = body.querySelector(".scm-case-data-edit-msg");
        body.querySelector("[data-scm-case-executor-cancel]").addEventListener("click", function () {
          sub.classList.remove("open");
          sub.setAttribute("aria-hidden", "true");
        });
        form.addEventListener("submit", function (event) {
          event.preventDefault();
          var submitBtn = form.querySelector('button[type="submit"]');
          if (submitBtn) submitBtn.disabled = true;
          if (msg) msg.textContent = "Guardando...";
          postCaseDataEdit(root, { ticket_pk: ticketPk, op: "save", scope: "executor", ejecutado: form.elements.ejecutado.value })
            .then(function (result) {
              var saved = result.values || {};
              caseBtn.dataset.ejecutado = saved.ejecutado || "";
              refreshCaseExecutorSide(modal, caseBtn);
              scmNotify("success", result.message || "Quién ejecuta el caso actualizado.", "Caso actualizado");
              if (result.changes && result.changes.length && root && typeof window.CustomEvent === "function") {
                root.dispatchEvent(new CustomEvent("scm:case-action-saved", { detail: { ticketPk: ticketPk, fromNode: sub } }));
              }
              sub.classList.remove("open");
              sub.setAttribute("aria-hidden", "true");
            })
            .catch(function (err) {
              if (submitBtn) submitBtn.disabled = false;
              var text = err && err.message ? err.message : "No se pudo guardar.";
              if (msg) msg.textContent = text;
              scmNotify("error", text);
            });
        });
      })
      .catch(function (err) {
        body.innerHTML = '<p class="scm-muted">' + escHtml(err && err.message ? err.message : "No se pudo cargar.") + "</p>";
      });
  }

  function openCaseDataEditor(modal, root, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    if (title) {
      title.textContent = "Editar datos del caso";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML = '<p class="scm-muted">Cargando datos del caso...</p>';
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
    if (!body || !ticketPk) return;

    function selectHtml(name, label, values, current) {
      var list = (values || []).slice();
      if (current && list.indexOf(current) < 0) list.unshift(current);
      return (
        '<label class="scm-seg-field"><span>' +
        escHtml(label) +
        '</span><select name="' +
        escHtml(name) +
        '" required>' +
        (current ? "" : '<option value="">Selecciona...</option>') +
        list
          .map(function (value) {
            return (
              '<option value="' +
              escHtml(value) +
              '"' +
              (value === current ? " selected" : "") +
              ">" +
              escHtml(value) +
              "</option>"
            );
          })
          .join("") +
        "</select></label>"
      );
    }

    postCaseDataEdit(root, { ticket_pk: ticketPk, op: "load" })
      .then(function (data) {
        var values = data.values || {};
        var options = data.options || {};
        var fields = "";
        if ("asunto" in values) {
          fields +=
            '<label class="scm-seg-field"><span>Asunto</span><input type="text" name="asunto" maxlength="200" required value="' +
            escHtml(values.asunto || "") +
            '"></label>';
        }
        if ("tema_ayuda" in values) {
          fields += selectHtml("tema_ayuda", "Tema de ayuda", options.tema_ayuda, values.tema_ayuda || "");
        }
        if ("prioridad" in values) {
          fields += selectHtml("prioridad", "Prioridad", options.prioridad, values.prioridad || "");
        }
        if ("departamento" in values) {
          fields += selectHtml("departamento", "Departamento", options.departamento, values.departamento || "");
        }
        body.innerHTML =
          '<form class="scm-case-data-edit-form" data-scm-case-data-form style="display:flex;flex-direction:column;gap:12px;">' +
          '<p class="scm-muted">Los cambios quedan registrados como nota interna del caso.</p>' +
          fields +
          '<div style="display:flex;justify-content:flex-end;gap:8px;align-items:center;">' +
          '<small class="scm-case-data-edit-msg"></small>' +
          '<button type="button" class="btn btn-outline btn-sm" data-scm-case-data-cancel>Cancelar</button>' +
          '<button type="submit" class="btn btn-primary btn-sm">Guardar cambios</button>' +
          "</div></form>";

        var form = body.querySelector("[data-scm-case-data-form]");
        var msg = body.querySelector(".scm-case-data-edit-msg");
        var cancelBtn = body.querySelector("[data-scm-case-data-cancel]");
        if (cancelBtn) {
          cancelBtn.addEventListener("click", function () {
            sub.classList.remove("open");
            sub.setAttribute("aria-hidden", "true");
          });
        }
        form.addEventListener("submit", function (event) {
          event.preventDefault();
          var payload = { ticket_pk: ticketPk, op: "save" };
          Array.prototype.forEach.call(form.elements, function (el) {
            if (el.name) payload[el.name] = el.value;
          });
          if ("asunto" in payload && !String(payload.asunto).trim()) {
            if (msg) msg.textContent = "El asunto es obligatorio.";
            return;
          }
          var submitBtn = form.querySelector('button[type="submit"]');
          if (submitBtn) submitBtn.disabled = true;
          if (msg) msg.textContent = "Guardando...";
          postCaseDataEdit(root, payload)
            .then(function (result) {
              var saved = result.values || {};
              if (saved.asunto) caseBtn.dataset.asunto = saved.asunto;
              if (saved.tema_ayuda) caseBtn.dataset.tema = saved.tema_ayuda;
              if (saved.prioridad) caseBtn.dataset.prioridad = saved.prioridad;
              if (saved.departamento) caseBtn.dataset.departamento = saved.departamento;
              refreshCaseHeaderData(modal, caseBtn);
              scmNotify(
                "success",
                result.message || "Datos del caso actualizados.",
                "Caso actualizado",
              );
              if (
                result.changes &&
                result.changes.length &&
                root &&
                typeof window.CustomEvent === "function"
              ) {
                root.dispatchEvent(
                  new CustomEvent("scm:case-action-saved", {
                    detail: { ticketPk: ticketPk, fromNode: sub },
                  }),
                );
              }
              sub.classList.remove("open");
              sub.setAttribute("aria-hidden", "true");
            })
            .catch(function (err) {
              if (submitBtn) submitBtn.disabled = false;
              var text = err && err.message ? err.message : "No se pudo guardar.";
              if (msg) msg.textContent = text;
              scmNotify("error", text);
            });
        });
      })
      .catch(function (err) {
        body.innerHTML =
          '<p class="scm-error">No se pudieron cargar los datos: ' +
          escHtml(err && err.message ? err.message : "error") +
          "</p>";
      });
  }

  function openTrasladarCasoEditor(modal, caseBtn, runtime) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    var currentEmpId = String(caseBtn.dataset.empleadoId || "").trim();
    var funcionarios =
      runtime && Array.isArray(runtime.funcionarios)
        ? runtime.funcionarios
        : [];
    funcionarios = filterPanelFuncionarios(runtime || {}, funcionarios);
    var root =
      findRootFromNode(modal) ||
      findRootFromNode(caseBtn) ||
      document.querySelector("#scm-app.scm-wrap[data-scm-runtime]");
    var currentEmpName = String(
      caseBtn.dataset.empleado ||
        caseBtn.dataset.asignado ||
        caseBtn.dataset.nombreEmpleado ||
        "",
    ).trim();
    var currentDept = String(caseBtn.dataset.departamento || "").trim();
    var currentEmpLabel =
      currentEmpId || currentEmpName
        ? (currentEmpId ? currentEmpId + " - " : "") +
          (currentEmpName || "Sin nombre") +
          (currentDept ? " (" + currentDept + ")" : "")
        : "Sin funcionario asignado";
    var propertyCode = getCasePropertyCode(caseBtn, modal) || "-";
    var logicalTicket = String(
      caseBtn.dataset.ticket || caseBtn.dataset.idTicket || ticketPk || "",
    )
      .replace(/^#+/, "")
      .trim();
    var statusLabel = String(caseBtn.dataset.estado || "").trim();

    if (title) title.textContent = "Trasladar caso a otro funcionario";
    setCaseSubmodalMeta(sub, caseBtn);

    if (!funcionarios.length) {
      if (body) {
        body.innerHTML =
          '<div class="scm-inline-loader">' +
          "<strong>Cargando funcionarios...</strong>" +
          "<p>Estamos consultando los funcionarios activos antes de abrir el traslado.</p>" +
          "</div>";
        prependCaseLocationPanel(body, caseBtn, modal);
      }
      sub.classList.add("open");
      sub.setAttribute("aria-hidden", "false");

      loadFuncionarioOptions(root)
        .then(function (loadedFuncionarios) {
          var updatedRuntime = root
            ? parseRuntime(root) || runtime || {}
            : runtime || {};
          updatedRuntime.funcionarios = loadedFuncionarios;
          openTrasladarCasoEditor(modal, caseBtn, updatedRuntime);
        })
        .catch(function (err) {
          if (body) {
            body.innerHTML =
              '<p class="scm-error">No se pudieron cargar los funcionarios: ' +
              escHtml((err && err.message) || "error") +
              "</p>";
            prependCaseLocationPanel(body, caseBtn, modal);
          }
          scmNotify(
            "error",
            (err && err.message) || "No se pudieron cargar los funcionarios.",
            "Funcionarios",
          );
        });
      return;
    }

    var empOptions = '<option value="">Seleccionar funcionario…</option>';
    funcionarios.forEach(function (func) {
      var id = String((func && func.id) || "").trim();
      var label = String((func && func.label) || id).trim();
      if (!id) return;
      var sel = id === currentEmpId ? " selected" : "";
      empOptions +=
        '<option value="' +
        escHtml(id) +
        '"' +
        sel +
        ">" +
        escHtml(label) +
        "</option>";
    });

    if (body) {
      sub.classList.add("scm-case-submodal--transfer");
      var transferNotifyTargets = renderNotifyTargets(["empleado"]).replace(
        'class="scm-notify-targets"',
        'class="scm-notify-targets scm-transfer-email-targets"',
      );
      body.innerHTML =
        '<form class="scm-trasladar-form scm-transfer-form-modern" method="post" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        '<div class="scm-transfer-meta-row">' +
        '<span><i class="scm-transfer-chip-dot" aria-hidden="true"></i><b>Código inmueble web:</b> <strong>' +
        escHtml(propertyCode) +
        "</strong></span>" +
        (logicalTicket
          ? '<span><i class="scm-transfer-chip-dot" aria-hidden="true"></i><b>Caso activo</b> #' +
            escHtml(logicalTicket) +
            "</span>"
          : "") +
        (statusLabel
          ? '<span><i class="scm-transfer-chip-dot" aria-hidden="true"></i>' +
            escHtml(statusLabel) +
            "</span>"
          : "") +
        "</div>" +
        '<div class="scm-transfer-warning"><span aria-hidden="true">i</span><p>Al confirmar el traslado, el seguimiento operativo y los compromisos del caso pasarán al funcionario receptor. Esta acción quedará registrada en la bitácora de auditoría del inmueble.</p></div>' +
        '<div class="scm-transfer-current"><span>Funcionario actual a cargo:</span><strong><i></i>' +
        escHtml(currentEmpLabel) +
        "</strong></div>" +
        '<label class="scm-seg-field scm-transfer-field"><span>Nuevo funcionario responsable <em>*</em></span><div class="scm-transfer-select-wrap"><select name="new_empleado_id" required>' +
        empOptions +
        "</select></div><small>El nuevo funcionario recibirá las alertas de trazabilidad de forma instantánea.</small></label>" +
        '<fieldset class="scm-notify-targets scm-notify-traslado scm-transfer-responsible-alert"><legend>Funcionario responsable</legend>' +
        '<label class="scm-seg-check"><input type="checkbox" name="notify_funcionario" value="1" checked> Notificar al funcionario responsable <small>Envío de alerta en la plataforma web, app móvil y recordatorio de agenda.</small></label>' +
        "</fieldset>" +
        transferNotifyTargets +
        '<label class="scm-seg-field scm-transfer-field"><span>Motivo o notas del traslado <em>Opcional</em></span><textarea name="observacion" rows="3" placeholder="Ej: Reasignación por turno laboral, especialidad en garantías o redistribución de carga..."></textarea></label>' +
        '<div class="scm-seg-actions">' +
        '<button type="button" class="scm-btn-secondary" data-scm-case-submodal-cancel>Cancelar</button>' +
        '<button type="submit" class="scm-btn-primary">Trasladar caso</button>' +
        '<span class="scm-seg-msg" aria-live="polite"></span>' +
        "</div>" +
        "</form>";
      var cancelBtn = body.querySelector("[data-scm-case-submodal-cancel]");
      if (cancelBtn) {
        cancelBtn.addEventListener("click", function () {
          closeCaseSubmodal(modal);
        });
      }
      var notifyFieldset = body.querySelector(".scm-transfer-email-targets");
      if (notifyFieldset) {
        var noneCheckbox = notifyFieldset.querySelector(
          '.scm-seg-check--none input[type="checkbox"]',
        );
        var recipientCheckboxes = Array.prototype.slice.call(
          notifyFieldset.querySelectorAll(
            'input[name="notify_recipients[]"]:not([value="none"])',
          ),
        );
        if (noneCheckbox) {
          noneCheckbox.addEventListener("change", function () {
            if (noneCheckbox.checked) {
              recipientCheckboxes.forEach(function (cb) {
                cb.checked = false;
              });
            }
          });
        }
        recipientCheckboxes.forEach(function (cb) {
          cb.addEventListener("change", function () {
            if (cb.checked && noneCheckbox) {
              noneCheckbox.checked = false;
            } else if (
              noneCheckbox &&
              recipientCheckboxes.every(function (item) {
                return !item.checked;
              })
            ) {
              noneCheckbox.checked = true;
            }
          });
        });
      }
    }

    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openCaseNoteEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;

    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    var isPublicPqr = (caseBtn.dataset.caseKind || "") === "public-pqr";

    if (title) {
      title.textContent = isPublicPqr
        ? "Agregar nota a la solicitud"
        : "Agregar nota al caso";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML =
        '<form class="scm-note-form" method="post" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        '<label class="scm-seg-field"><span>Nota</span><textarea name="observacion" rows="6" required placeholder="' +
        (isPublicPqr
          ? "Escribe una nota interna para la solicitud..."
          : "Escribe una nota interna para el caso...") +
        '"></textarea></label>' +
        '<div class="scm-seg-actions">' +
        '<button type="submit" class="scm-btn-primary">Guardar nota</button>' +
        '<span class="scm-seg-msg" aria-live="polite"></span>' +
        "</div>" +
        "</form>";
      prependCaseLocationPanel(body, caseBtn, modal);
    }

    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openPostponeTicketEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;

    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    var isPublicPqr = (caseBtn.dataset.caseKind || "") === "public-pqr";

    if (title) {
      title.textContent = isPublicPqr
        ? "Postergar solicitud"
        : "Postergar caso";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      sub.classList.add(
        "scm-case-submodal--workflow",
        "scm-case-submodal--postpone",
      );
      var postponeNotifyTargets = renderNotifyTargets(
        isPublicPqr ? ["arrendatario", "propietario"] : [],
      ).replace(
        'class="scm-notify-targets"',
        'class="scm-notify-targets scm-workflow-email-targets"',
      );
      body.innerHTML =
        '<form class="scm-postpone-ticket-form scm-transfer-form-modern scm-workflow-form-modern" method="post" enctype="multipart/form-data" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        renderCaseWorkflowMeta(caseBtn, modal) +
        '<div class="scm-transfer-warning"><span class="material-symbols-outlined">info</span><p>Esta acci&oacute;n mantendr&aacute; ' +
        (isPublicPqr ? "la solicitud" : "el caso") +
        " abierta y marcar&aacute; el estado administrativo como Postergado.</p></div>" +
        '<label class="scm-seg-field scm-transfer-field"><span>Motivo de postergaci&oacute;n <em>*</em></span><textarea name="observacion" rows="6" required placeholder="' +
        (isPublicPqr
          ? "Describe por qu&eacute; se posterga la solicitud..."
          : "Describe por qu&eacute; se posterga el caso...") +
        '"></textarea></label>' +
        '<label class="scm-seg-field scm-transfer-field"><span>Imagenes / Evidencias <em>Opcional</em></span><input type="file" name="evidencia[]" accept="image/jpeg,image/png,image/gif,image/webp,image/bmp,image/heic,image/heif,image/tiff" multiple></label>' +
        renderPasteEvidenceBox("evidencia[]") +
        renderTicketDocumentFields() +
        postponeNotifyTargets +
        '<div class="scm-seg-actions"><button type="button" class="scm-btn-secondary" data-scm-case-submodal-cancel>Cancelar</button><button type="submit" class="scm-btn-primary"><span class="material-symbols-outlined">event_repeat</span> Guardar postergaci&oacute;n</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
        "</form>";
      prependCaseLocationPanel(body, caseBtn, modal);
      var cancelBtn = body.querySelector("[data-scm-case-submodal-cancel]");
      if (cancelBtn) {
        cancelBtn.addEventListener("click", function () {
          closeCaseSubmodal(modal);
        });
      }
    }

    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function renderTicketDocumentRow() {
    return (
      '<div class="scm-ticket-document-row">' +
      '<label class="scm-seg-field"><span>Titulo del documento</span><input type="text" name="documento_nombre[]" placeholder="Ej: Cotizacion, soporte, factura..."></label>' +
      '<label class="scm-seg-field"><span>Documento</span><input type="file" name="documento[]" accept="image/jpeg,image/png,application/pdf,application/msword,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip,application/x-rar-compressed,text/html,text/plain,text/csv"></label>' +
      '<button type="button" class="btn btn-outline btn-sm scm-remove-ticket-document" data-remove-ticket-document>Quitar</button>' +
      "</div>"
    );
  }

  function renderPasteEvidenceBox(inputName) {
    return (
      '<div class="scm-paste-evidence" tabindex="0" role="button" data-scm-paste-evidence data-file-input-name="' +
      escHtml(inputName || "evidencia[]") +
      '">' +
      "<strong>Pegar captura</strong>" +
      "<span>Haz clic aqui y presiona Ctrl+V para adjuntar una imagen copiada.</span>" +
      "<ul data-scm-paste-list></ul>" +
      "</div>"
    );
  }

  function renderTicketDocumentFields() {
    return (
      '<div class="scm-ticket-documents-zone" data-ticket-documents-zone>' +
      '<div class="scm-ticket-documents-label">Documentos opcionales</div>' +
      '<div class="scm-ticket-documents" data-ticket-documents></div>' +
      '<button type="button" class="btn btn-outline scm-add-ticket-document" data-add-ticket-document>+ Agregar documento</button>' +
      "</div>"
    );
  }

  function caseHasCotizacion(caseBtn) {
    return !!(
      caseBtn &&
      ((caseBtn.dataset.cotizacionUrl || "").trim() ||
        (caseBtn.dataset.cotizacionId || "").trim())
    );
  }

  function caseCotizacionCanRespond(caseBtn) {
    return caseHasCotizacion(caseBtn);
  }

  function caseCanGenerateRepairFollowup(caseBtn) {
    return !!(
      caseBtn &&
      caseHasCotizacion(caseBtn) &&
      caseCotizacionCanRespond(caseBtn) &&
      String(
        caseBtn.dataset.cotSeguimientoReparacionesDisponible || "",
      ).trim() === "1"
    );
  }

  function renderCotizacionInlineFields(hasCotizacion, cotizacionId) {
    if (!hasCotizacion) {
      return '<input type="hidden" name="estado_cotizacion" value="__keep__">';
    }
    return (
      '<section class="scm-cotizacion-response-inline" data-scm-cotizacion-response-fields>' +
      '<input type="hidden" name="id_cotizacion" value="' +
      escHtml(cotizacionId || "") +
      '">' +
      '<div class="scm-cotizacion-response-head"><strong>Respuesta de cotizaci&oacute;n</strong><span>Opcional: si respondes aqu&iacute;, tambi&eacute;n se actualiza la cotizaci&oacute;n asociada.</span></div>' +
      '<div class="scm-seg-grid">' +
      '<label class="scm-seg-field"><span>Estado cotizaci&oacute;n</span><select name="estado_cotizacion"><option value="__keep__">Sin cambio</option><option value="Aprobada">Aprobada</option><option value="Desaprobada">Desaprobada</option></select></label>' +
      '<label class="scm-seg-field scm-cotizacion-motivo" style="display:none;"><span>Motivo</span><select name="motivo_cotizacion"><option value="">Elige un motivo</option><option value="Por costo">Por costo</option><option value="Ejecucción por cuenta propia">Ejecucción por cuenta propia</option></select></label>' +
      '<label class="scm-seg-field scm-cotizacion-financiacion" style="display:none;"><span>Financiaci&oacute;n</span><select name="financiacion_cotizacion"><option value="">No aplica / sin respuesta</option><option value="Si">Si</option><option value="No">No</option></select></label>' +
      "</div>" +
      '<label class="scm-seg-field"><span>Observaci&oacute;n cotizaci&oacute;n</span><textarea name="observacion_cotizacion" rows="4" placeholder="Escribe la respuesta u observaci&oacute;n de la cotizaci&oacute;n..."></textarea></label>' +
      "</section>"
    );
  }

  function syncCotizacionResponseBox(box) {
    if (!box) return;
    var estado = box.querySelector(
      'select[name="estado_cotizacion"], select[name="estado"]',
    );
    var motivoWrap = box.querySelector(".scm-cotizacion-motivo");
    var motivoInput = box.querySelector(
      'select[name="motivo_cotizacion"], select[name="motivo"]',
    );
    var financiacionWrap = box.querySelector(".scm-cotizacion-financiacion");
    var financiacionInput = box.querySelector(
      'select[name="financiacion_cotizacion"], select[name="financiacion"]',
    );
    if (
      !estado ||
      !motivoWrap ||
      !motivoInput ||
      !financiacionWrap ||
      !financiacionInput
    ) {
      return;
    }
    var showMotivo = estado.value === "Desaprobada";
    var showFinanciacion = estado.value === "Aprobada";
    motivoWrap.style.display = showMotivo ? "" : "none";
    motivoInput.required = showMotivo;
    if (!showMotivo) motivoInput.value = "";
    financiacionWrap.style.display = showFinanciacion ? "" : "none";
    if (!showFinanciacion) financiacionInput.value = "";
    syncCotizacionFinancingTerm(box);
  }

  // Financiación "Sí" al aprobar: se pregunta a cuántos meses, hasta el máximo del propietario (lo calcula el
  // servidor con la cotización o, si el formulario no la tiene, con el caso).
  function loadCotizacionFinancingTermLimit(node, params) {
    var appRoot = document.querySelector("#scm-app.scm-wrap[data-scm-runtime]");
    var runtime = (appRoot && parseRuntime(appRoot)) || {};
    var fd = new FormData();
    fd.set("action", "scm_cotizacion_financing_term");
    fd.set("nonce", runtime.nonce || "");
    Object.keys(params).forEach(function (key) {
      fd.set(key, params[key] || "");
    });
    return fetch(runtime.ajaxUrl || "api.php", { method: "POST", credentials: "same-origin", body: fd })
      .then(function (response) { return response.json(); })
      .then(function (json) {
        var data = json && json.success ? json.data || {} : {};
        return { max: Number(data.max) || 0, preview: data.preview || null };
      })
      .catch(function () { return { max: 0, preview: null }; });
  }

  // Simulación de la financiación (cuota de cada plazo y plan de pagos) debajo del campo de meses.
  function attachCotizacionFinancingPreview(anchor, input, preview) {
    if (!window.SCMQuoteFinancingPreview || !preview) return null;
    return window.SCMQuoteFinancingPreview.attach(anchor, input, preview);
  }

  function syncCotizacionFinancingTerm(box) {
    if (!box) return;
    var estado = box.querySelector('select[name="estado_cotizacion"], select[name="estado"]');
    var financiacion = box.querySelector('select[name="financiacion_cotizacion"], select[name="financiacion"]');
    var financiacionWrap = box.querySelector(".scm-cotizacion-financiacion");
    if (!estado || !financiacion || !financiacionWrap) return;
    var wrap = box.querySelector(".scm-cotizacion-plazo");
    if (!wrap) {
      wrap = document.createElement("label");
      wrap.className = financiacionWrap.className.replace("scm-cotizacion-financiacion", "scm-cotizacion-plazo");
      wrap.innerHTML = '<span>&iquest;A cu&aacute;ntos meses? <em>*</em></span><input type="number" name="plazo_financiacion" min="1" step="1" inputmode="numeric" placeholder="Escribe los meses"><small data-scm-cotizacion-plazo-hint></small>';
      financiacionWrap.insertAdjacentElement("afterend", wrap);
    }
    var input = wrap.querySelector('input[name="plazo_financiacion"]');
    var financed = estado.value === "Aprobada" && financiacion.value === "Si";
    wrap.style.display = financed ? "" : "none";
    if (wrap._scmPreview) wrap._scmPreview.setVisible(financed);
    input.required = financed;
    input.disabled = !financed;
    if (!financed) {
      input.value = "";
      return;
    }
    if (wrap.dataset.scmTermLoaded) return;
    wrap.dataset.scmTermLoaded = "1";
    var form = box.closest("form") || box;
    var quoteInput = form.querySelector('[name="id_cotizacion"]');
    var ticketInput = form.querySelector('[name="ticket_pk"]');
    var quoteNode = box.closest("[data-cotizacion-id]");
    var ticketNode = box.closest("[data-ticket-pk]");
    var hint = wrap.querySelector("[data-scm-cotizacion-plazo-hint]");
    hint.textContent = "Calculando el plazo máximo…";
    loadCotizacionFinancingTermLimit(box, {
      id_cotizacion: (quoteInput && quoteInput.value) || (quoteNode && quoteNode.getAttribute("data-cotizacion-id")) || "",
      ticket_pk: (ticketInput && ticketInput.value) || (ticketNode && ticketNode.getAttribute("data-ticket-pk")) || "",
    }).then(function (limit) {
      var max = limit.max;
      if (max > 0) input.max = String(max);
      hint.textContent = max > 0 ? "Puede pedir hasta " + max + " meses. Si cumple con el plazo de su contrato se verifica al estudiar el crédito, que queda sujeto a estudio, verificación y aprobación." : "";
      wrap._scmPreview = attachCotizacionFinancingPreview(wrap, input, limit.preview);
      if (wrap._scmPreview) wrap._scmPreview.setVisible(wrap.style.display !== "none");
    });
  }

  // Si escriben más meses que el máximo, el aviso reemplaza la ayuda del campo y el formulario no lo acepta.
  document.addEventListener("input", function (event) {
    var input = event.target;
    if (!input || !input.matches || !input.matches('.scm-cotizacion-plazo input[name="plazo_financiacion"], [data-scm-composer-cot-plazo-input]')) return;
    var hint = input.parentNode.querySelector("[data-scm-cotizacion-plazo-hint], [data-scm-composer-cot-plazo-hint]");
    var max = Number(input.getAttribute("max")) || 0;
    var message = max > 0 && (Number(input.value) || 0) > max ? "El plazo máximo para financiar esta cotización es de " + max + " meses." : "";
    input.setCustomValidity(message);
    if (!hint) return;
    if (!hint.hasAttribute("data-scm-term-help")) hint.setAttribute("data-scm-term-help", hint.textContent);
    hint.textContent = message || hint.getAttribute("data-scm-term-help");
    hint.style.color = message ? "#b91c1c" : "";
  });

  document.addEventListener("change", function (event) {
    var target = event.target;
    if (!target || !target.matches || !target.matches('select[name="estado_cotizacion"], select[name="estado"], select[name="financiacion_cotizacion"], select[name="financiacion"]')) return;
    var box = target.closest("[data-scm-cotizacion-response-fields]");
    if (box) syncCotizacionFinancingTerm(box);
  });

  function initCotizacionResponseFields(scope) {
    if (!scope || !scope.querySelectorAll) return;
    scope
      .querySelectorAll("[data-scm-cotizacion-response-fields]")
      .forEach(function (box) {
        var estado = box.querySelector(
          'select[name="estado_cotizacion"], select[name="estado"]',
        );
        if (estado && !estado.dataset.scmCotizacionBind) {
          estado.dataset.scmCotizacionBind = "1";
          estado.addEventListener("change", function () {
            syncCotizacionResponseBox(box);
          });
        }
        syncCotizacionResponseBox(box);
      });
  }

  function previewPreventiveReviewUrl(id) {
    return "revision-preventiva.php?numero=" + encodeURIComponent(String(id || ""));
  }

  function previewDeliveryReviewUrl(id) {
    return "revision-entrega.php?numero=" + encodeURIComponent(String(id || ""));
  }

  // Casos de entrega de inmueble (pestaña Entrega o tema de entrega): tienen la revisión antes de la ocupación.
  function isEntregaCase(caseBtn) {
    if (!caseBtn || !caseBtn.dataset) return false;
    if (String(caseBtn.dataset.idRevisionEntrega || "").trim()) return true;
    if (String(caseBtn.dataset.tabKey || "").toLowerCase() === "entrega") return true;
    var tema = String(caseBtn.dataset.tema || "")
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .toLowerCase()
      .trim();
    return /^entregas? de inmuebles?$|^entrega$/.test(tema);
  }

  // Casos de recibo de inmueble: permiten el inventario anterior cuando el contrato no tiene.
  function isReciboCase(caseBtn) {
    if (!caseBtn || !caseBtn.dataset) return false;
    if (String(caseBtn.dataset.tabKey || "").toLowerCase() === "recibo") return true;
    var tema = String(caseBtn.dataset.tema || "")
      .normalize("NFD")
      .replace(/[̀-ͯ]/g, "")
      .toLowerCase()
      .trim();
    return /^recibos? de inmuebles?$/.test(tema);
  }

  function isPreventivaCase(caseBtn) {
    if (!caseBtn || !caseBtn.dataset) return false;
    var values = [
      caseBtn.dataset.tabKey,
      caseBtn.dataset.ticketMode,
      caseBtn.dataset.asunto,
      caseBtn.dataset.tema,
      caseBtn.dataset.idRevisionPreventiva,
    ].join(" ");
    return /preventiva/i.test(values);
  }

  // Las constancias por no autorización solo aplican mientras no exista la revisión preventiva.
  function caseNeedsPreventivaNoAccessNotice(caseBtn) {
    return (
      isPreventivaCase(caseBtn) &&
      !String((caseBtn.dataset && caseBtn.dataset.idRevisionPreventiva) || "").trim()
    );
  }

  function isMaintenanceCase(caseBtn) {
    if (!caseBtn || !caseBtn.dataset) return false;
    var tabKey = String(caseBtn.dataset.tabKey || "")
      .trim()
      .toLowerCase();
    return tabKey === "mantenimiento";
  }

  // "Ejecutado por" aplica siempre en Mantenimiento y en Preventiva solo con cotización (docs/ejecutado-caso.md).
  function caseExecutorApplies(caseBtn) {
    return (
      isMaintenanceCase(caseBtn) ||
      (isPreventivaCase(caseBtn) && caseHasCotizacion(caseBtn))
    );
  }

  function scmIsYesLike(value) {
    var text = String(value || "")
      .trim()
      .toLowerCase();
    return (
      ["si", "sí", "1", "true", "yes", "con daños", "con danos"].indexOf(
        text,
      ) !== -1
    );
  }

  function caseCanCreateMaintenanceQuote(caseBtn) {
    if (
      !caseBtn ||
      !caseBtn.dataset ||
      (!isMaintenanceCase(caseBtn) && !isPreventivaCase(caseBtn))
    )
      return false;
    if (String(caseBtn.dataset.idRevisionCorrectiva || "").trim()) {
      return true;
    }
    if (!String(caseBtn.dataset.idRevisionPreventiva || "").trim()) {
      return false;
    }
    return scmIsYesLike(caseBtn.dataset.prevEncontroDanos || "");
  }

  function syncPreventivaNoAccessBox(scope) {
    if (!scope) return;
    var select = scope.querySelector('select[name="estado_administrativo"]');
    var input = scope.querySelector(
      'input[name="generar_acta_no_acceso_preventiva"]',
    );
    if (!input) return;
    if (input.checked && select && select.value !== "En espera de respuesta") {
      select.value = "En espera de respuesta";
    }
  }

  function initPreventivaNoAccessBox(scope) {
    if (!scope) return;
    var select = scope.querySelector('select[name="estado_administrativo"]');
    var input = scope.querySelector(
      'input[name="generar_acta_no_acceso_preventiva"]',
    );
    if (input && !input.dataset.scmNoAccessBind) {
      input.dataset.scmNoAccessBind = "1";
      input.addEventListener("change", function () {
        if (input.checked && select) {
          select.value = "En espera de respuesta";
        }
      });
    }
    if (select && !select.dataset.scmNoAccessBind) {
      select.dataset.scmNoAccessBind = "1";
      select.addEventListener("change", function () {
        if (
          input &&
          input.checked &&
          select.value !== "En espera de respuesta"
        ) {
          input.checked = false;
        }
      });
    }
    syncPreventivaNoAccessBox(scope);
  }

  function renderComposerAdminStateOptions() {
    return [
      "Nuevo",
      "En espera de respuesta",
      "Por inspeccionar",
      "Inspeccionado",
      "Cotizado",
      "En ejecucion",
      "Finalizado",
      "Trasladado",
      "Entregado",
      "Recibido",
      "Desistido",
    ]
      .map(function (state) {
        return (
          '<option value="' +
          escHtml(state) +
          '">' +
          escHtml(state) +
          "</option>"
        );
      })
      .join("");
  }

  // "Ejecutado por" junto a respuesta/seguimiento: el cambio queda como nota interna (docs/ejecutado-caso.md).
  function renderComposerExecutorField(caseBtn, isPublicPqr) {
    if (isPublicPqr || !caseBtn || !caseExecutorApplies(caseBtn)) return "";
    var root = findRootFromNode(caseBtn);
    var runtime = root ? parseRuntime(root) || {} : {};
    var allowed = runtime.actionPermissions && runtime.actionPermissions.actions;
    if (allowed && allowed.case_edit_executor !== true) return "";
    var options = Array.isArray(runtime.caseExecutorOptions) && runtime.caseExecutorOptions.length
      ? runtime.caseExecutorOptions
      : ["Propietario", "Arrendatario", "Copropiedad", "Inmobiliaria", "Externo"];
    return (
      '<div class="scm-composer-response-options scm-composer-executor-options" data-scm-composer-executor-wrap>' +
      '<label class="scm-composer-response-field">' +
      "<span>Ejecutado por <em>Actual: " +
      escHtml(String(caseBtn.dataset.ejecutado || "").trim() || "Sin definir") +
      "</em></span>" +
      '<select class="scm-select scm-composer-response-select" data-scm-composer-executor>' +
      '<option value="__keep__">Sin cambio</option>' +
      options
        .map(function (value) {
          return '<option value="' + escHtml(value) + '">' + escHtml(value) + "</option>";
        })
        .join("") +
      '<option value="">Sin definir</option>' +
      "</select></label></div>"
    );
  }

  function renderComposerResponseOptions(caseBtn, isPublicPqr, statusBucket) {
    var currentAdmin =
      caseBtn && caseBtn.dataset
        ? String(caseBtn.dataset.admin || "").trim()
        : "";
    if (!currentAdmin || currentAdmin === "-") currentAdmin = "Sin asignar";
    var canClose = statusBucket !== "cerrados";
    var adminSelect = isPublicPqr
      ? ""
      : '<label class="scm-composer-response-field scm-composer-response-field-admin">' +
        "<span>Estado administrativo <em>Actual: " +
        escHtml(currentAdmin) +
        "</em></span>" +
        '<select class="scm-select scm-composer-response-select" name="composer_estado_administrativo" data-scm-composer-admin-state>' +
        '<option value="__keep__">Sin cambio</option>' +
        renderComposerAdminStateOptions() +
        "</select>" +
        "</label>";
    var closeLabel = isPublicPqr
      ? "Cerrar solicitud al responder"
      : "Cerrar caso al responder";
    return (
      '<div class="scm-composer-response-options" data-scm-composer-response-options>' +
      adminSelect +
      (canClose
        ? '<label class="scm-composer-close-check"><input type="checkbox" name="composer_cerrar_ticket" value="1" data-scm-composer-close-ticket><span class="material-symbols-outlined text-[16px]">check_circle</span><span>' +
          closeLabel +
          "</span></label>"
        : "") +
      "</div>"
    );
  }

  function openTicketCompletionEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    var root = findRootFromNode(caseBtn);
    if (!sub || !root) return;
    var runtime = parseRuntime(root) || {};
    var body = sub.querySelector(".scm-case-submodal-body");
    sub._scmActaOnClose = caseBtn._scmActaOnClose || null;
    caseBtn._scmActaOnClose = null;
    var actaRun = (sub._scmActaRun || 0) + 1;
    sub._scmActaRun = actaRun;
    sub.querySelector(".scm-case-submodal-title").textContent =
      "Acta de solución y satisfacción";
    setCaseSubmodalMeta(sub, caseBtn);
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
    body.innerHTML =
      '<div class="scm-acta"><p role="status">Cargando actas, firmantes y tarifa administrativa…</p></div>';
    var busy = false;
    sub._scmActaReturnFocus = modal.querySelector(
      "[data-scm-open-ticket-acta]",
    );
    if (!sub._scmActaFocusBound) {
      sub._scmActaFocusBound = true;
      sub.addEventListener("keydown", function (event) {
        if (!sub.classList.contains("open") || !sub.querySelector(".scm-acta"))
          return;
        if (event.key === "Escape") {
          event.preventDefault();
          event.stopPropagation();
          sub.querySelector(".scm-case-submodal-close").click();
        } else if (event.key === "Tab") {
          var controls = Array.from(
            sub.querySelectorAll(
              "button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), summary",
            ),
          ).filter(function (el) {
            return el.getClientRects().length > 0;
          });
          var first = controls[0],
            last = controls[controls.length - 1];
          if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
          } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
          }
        }
      });
      sub
        .querySelector(".scm-case-submodal-close")
        .addEventListener("click", function () {
          if (sub.querySelector(".scm-acta") && sub._scmActaReturnFocus)
            sub._scmActaReturnFocus.focus();
          var onClose = sub._scmActaOnClose;
          sub._scmActaOnClose = null;
          if (typeof onClose === "function") onClose();
        });
    }

    function message(text, error, scroll) {
      var target = body.querySelector("[data-acta-message]");
      if (!target) return;
      target.textContent = text;
      target.classList.toggle("is-error", !!error);
      target.setAttribute("role", error ? "alert" : "status");
      if (scroll !== false) target.scrollIntoView({ block: "nearest" });
    }

    function request(operation, data) {
      if (busy) return Promise.resolve();
      busy = true;
      var controller = new AbortController();
      var timeout = window.setTimeout(function () {
        controller.abort();
      }, 30000);
      data = data || new FormData();
      data.set("action", "scm_ticket_acta");
      data.set("nonce", runtime.nonce || "");
      data.set("ticket_pk", caseBtn.dataset.ticketPk || "");
      data.set("operation", operation);
      if (
        ["read", "create", "update", "resend", "cancel", "archive", "delete"].includes(operation) &&
        String(caseBtn.dataset.cotizacionId || "").trim() &&
        String(caseBtn.dataset.cotEstado || "")
          .trim()
          .toLowerCase() === "aprobada"
      ) {
        data.set("source_flow", "approved_quote");
        data.set(
          "source_cotizacion_id",
          String(caseBtn.dataset.cotizacionId || "").trim(),
        );
      }
      body.querySelectorAll("button").forEach(function (button) {
        button.disabled = true;
      });
      message(
        operation === "read" ? "Cargando…" : "Guardando, espera por favor…",
        false,
      );
      return fetch(runtime.ajaxUrl || "api.php", {
        method: "POST",
        body: data,
        credentials: "same-origin",
        signal: controller.signal,
        headers: { Accept: "application/json" },
      })
        .then(function (response) {
          return response.json();
        })
        .then(async function (json) {
          if (sub._scmActaRun !== actaRun) return;
          if (!json || !json.success || !json.data)
            throw new Error(
              (json && json.data && json.data.message) ||
                "No se pudo completar la operación.",
            );
          if (operation === "create" && json.data.redirect_url) {
            sub.dataset.scmActaDashboardUrl = json.data.redirect_url;
            if (json.data.message) {
              scmNotify(
                json.data.queued === false ? "error" : "success",
                json.data.message,
                "Acta de satisfacción",
              );
            }
          }
          if (operation === "create" || operation === "update") {
            var savedActForm = body.querySelector("[data-acta-create]");
            if (savedActForm && savedActForm._actaState) await savedActForm._actaState.clear();
          }
          body.innerHTML = json.data.html;
          bind();
          if (json.data.message && (operation !== "resend" || !window.Swal))
            message(json.data.message, json.data.queued === false);
          if (operation === "resend" && window.Swal) {
            window.Swal.fire({
              icon: json.data.queued === false ? "warning" : "success",
              title: json.data.queued === false ? "No se pudo completar el reenvío" : (json.data.sent === true ? "Acta reenviada al firmante" : "Reenvío solicitado al firmante"),
              text: json.data.queued === false
                ? "Revisa el estado de los canales del acta y vuelve a intentar el envío pendiente."
                : (json.data.sent === true ? "El acta se envió por los canales seleccionados." : "La solicitud quedó registrada. Los envíos pendientes se reintentarán automáticamente."),
              confirmButtonText: "Aceptar",
            });
          }
          if (operation !== "read")
            sub._scmCaseDirtyTicket = String(caseBtn.dataset.ticketPk || "").trim() || "-";
          if (operation === "read") {
            var first = body.querySelector("select, a, button");
            if (first) first.focus();
          }
        })
        .catch(function (error) {
          if (sub._scmActaRun !== actaRun) return;
          if (!body.querySelector("[data-acta-message]")) {
            body.innerHTML =
              '<div class="scm-acta"><p data-acta-message></p><button type="button" class="scm-acta-button" data-acta-retry>Reintentar carga</button></div>';
            body
              .querySelector("[data-acta-retry]")
              .addEventListener("click", function () {
                request("read");
              });
          }
          message(
            error.name === "AbortError"
              ? "La solicitud tardó demasiado. Cierra y vuelve a consultar las actas antes de repetir la operación."
              : error.message ||
                  "No se pudo conectar. Consulta el acta antes de volver a generar.",
            true,
          );
        })
        .finally(function () {
          window.clearTimeout(timeout);
          busy = false;
          if (sub._scmActaRun !== actaRun) return;
          body.querySelectorAll("button").forEach(function (button) {
            button.disabled = false;
          });
        });
    }

    function bind() {
      var MAX_SOURCE_PHOTO_BYTES = 25 * 1024 * 1024;

      function photoError(text, input) {
        if (input) input.focus();
        message(text, true, false);
        scmNotify("error", text, "Fotos del acta");
      }

      function selectedPhotos(input) {
        return Array.isArray(input._actaFiles)
          ? input._actaFiles.slice()
          : Array.from(input.files || []);
      }

      function syncPhotoInput(input, files) {
        if (typeof DataTransfer === "undefined") return false;
        var transfer = new DataTransfer();
        files.forEach(function (file) {
          transfer.items.add(file);
        });
        input.files = transfer.files;
        input._actaFiles = files.slice();
        return true;
      }

      function totalSelectedPhotos(form, exceptInput) {
        return Array.from(form.querySelectorAll("[data-acta-photos]")).reduce(
          function (sum, input) {
            return (
              sum + (input === exceptInput ? 0 : selectedPhotos(input).length)
            );
          },
          0,
        );
      }

      function photoKey(file) {
        return [file.name, file.size, file.type, file.lastModified].join("|");
      }

      function photoPreview(input) {
        (input._actaPreviewUrls || []).forEach(function (url) {
          URL.revokeObjectURL(url);
        });
        input._actaPreviewUrls = [];
        var preview = input
          .closest("[data-acta-item]")
          .querySelector("[data-acta-photo-preview]");
        var files = selectedPhotos(input);
        preview.innerHTML = "";
        files.forEach(function (file, index) {
          var url = URL.createObjectURL(file);
          input._actaPreviewUrls.push(url);
          var figure = document.createElement("figure");
          var image = document.createElement("img");
          image.src = url;
          image.alt = "Vista previa de evidencia " + (index + 1);
          var caption = document.createElement("figcaption");
          caption.textContent =
            file.name +
            " · " +
            Math.max(1, Math.round(file.size / 1024)) +
            " KB";
          var remove = document.createElement("button");
          remove.type = "button";
          remove.className = "scm-acta-photo-remove";
          remove.dataset.actaRemovePhoto = String(index);
          remove.setAttribute(
            "aria-label",
            "Quitar foto " + (index + 1) + ": " + file.name,
          );
          remove.innerHTML = '<span aria-hidden="true">×</span>';
          figure.appendChild(image);
          figure.appendChild(caption);
          figure.appendChild(remove);
          preview.appendChild(figure);
        });
        preview.setAttribute(
          "aria-label",
          files.length
            ? files.length + " fotos seleccionadas"
            : "Sin fotos seleccionadas",
        );
      }

      function addPhotos(input, incoming) {
        var form = input.closest("form");
        var current = Array.isArray(input._actaFiles)
          ? input._actaFiles.slice()
          : [];
        var known = new Set(current.map(photoKey));
        var additions = [];
        for (var index = 0; index < incoming.length; index++) {
          var file = incoming[index];
          if (
            !["image/jpeg", "image/png", "image/webp"].includes(file.type) ||
            file.size > MAX_SOURCE_PHOTO_BYTES
          ) {
            syncPhotoInput(input, current);
            photoError(
              "Usa únicamente fotos JPG, PNG o WebP de máximo 25 MB cada una.",
              input,
            );
            return false;
          }
          var key = photoKey(file);
          if (!known.has(key)) {
            known.add(key);
            additions.push(file);
          }
        }
        var next = current.concat(additions);
        if (!syncPhotoInput(input, next)) {
          input.value = "";
          input._actaFiles = [];
          photoPreview(input);
          photoError(
            "Tu navegador no permite combinar o quitar fotos. Actualiza Chrome e inténtalo nuevamente.",
            input,
          );
          return false;
        }
        photoPreview(input);
        return true;
      }

      function pastedPhotos(event) {
        var clipboard = event.clipboardData || window.clipboardData;
        var items =
          clipboard && clipboard.items ? Array.from(clipboard.items) : [];
        return items.reduce(function (files, item, index) {
          if (!item || !/^image\//i.test(item.type || "")) return files;
          var blob = item.getAsFile();
          if (!blob) return files;
          var subtype = (blob.type.split("/")[1] || "png").replace(
            "jpeg",
            "jpg",
          );
          files.push(
            new File(
              [blob],
              "captura-" + Date.now() + "-" + (index + 1) + "." + subtype,
              {
                type: blob.type || "image/png",
                lastModified: Date.now(),
              },
            ),
          );
          return files;
        }, []);
      }
      // Compresión compartida y tolerante a fallos en celulares (assets/js/scm-photo-compress.js).
      function compressPhoto(file) {
        return window.ScmPhotoCompress
          ? window.ScmPhotoCompress.compress(file)
          : Promise.resolve(file);
      }
      // Las fotos que el navegador no pudo comprimir las reduce el servidor (máx. 1,5 MB).
      function uploadBytes(file) {
        return window.ScmPhotoCompress
          ? window.ScmPhotoCompress.uploadBytes(file)
          : file.size;
      }
      function compressedFormData(form) {
        var bytes = 0,
          data = new FormData(form),
          inputs = Array.from(form.querySelectorAll("[data-acta-photos], [data-acta-corrective-wrap]:not([hidden]) [data-corrective-photos]"));
        return Promise.all(
          inputs.map(function (input) {
            var name = input.name;
            data.delete(name);
            return Promise.all(
              selectedPhotos(input).map(compressPhoto),
            ).then(function (files) {
              files.forEach(function (file) {
                bytes += uploadBytes(file);
                data.append(name, file, file.name);
              });
            });
          }),
        ).then(function () {
          if (bytes > 8 * 1000 * 1000)
            throw new Error(
              "Las fotos superan 8 MB después de comprimir. Retira algunas evidencias.",
            );
          return data;
        });
      }
      var form = body.querySelector("[data-acta-create]");
      if (form) {
        var sequence = Array.from(form.querySelectorAll("[data-acta-item]"))
          .reduce(function (next, item) {
            var field = item.querySelector("[name$='[damage]']");
            var match = field && field.name.match(/^items\[(\d+)\]/);
            return match ? Math.max(next, Number(match[1]) + 1) : next;
          }, 0);
        var signer = form.querySelector("[data-acta-signer]");
        signer.addEventListener("change", function () {
          var option = signer.selectedOptions[0];
          form.querySelector("[data-acta-signer-name]").value =
            option.dataset.name || "";
          form.querySelector("[data-acta-signer-email]").value =
            option.dataset.email || "";
          form.querySelector("[data-acta-signer-phone]").value =
            option.dataset.phone || "";
        });
        function total() {
          var fee = Number(form.querySelector("[data-acta-fee]").value) || 0;
          var transport =
            Number(form.querySelector("[data-acta-transport]").value) || 0;
          var totalField = form.querySelector("[data-acta-total]");
          if (!totalField) return;
          totalField.textContent = new Intl.NumberFormat("es-CO", {
            style: "currency",
            currency: "COP",
            maximumFractionDigits: 0,
          }).format(fee + transport);
        }
        form.querySelector("[data-acta-fee]").addEventListener("input", total);
        total();
        function syncActaCorrectiveArea(item) {
          if (!item) return;
          var indice = item.querySelector("[data-corrective-indice]");
          var value = (indice ? indice.value : "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase();
          var key = value.includes("estructurales") ? "area_afectada_2" : value.includes("otros inconvenientes") ? "area_afectada_3" : value.includes("servicios publicos") ? "area_afectada_4" : "area_afectada_1";
          item.querySelectorAll("[data-corrective-area-group]").forEach(function (group) {
            var active = group.dataset.correctiveAreaFor === key;
            group.hidden = !active;
            group.querySelectorAll("[data-corrective-area-field]").forEach(function (field) { field.disabled = !active; field.required = active; });
          });
        }
        function syncActaDamageSummary(item) {
          if (!item) return;
          var wrap = item.querySelector("[data-acta-corrective-wrap]");
          var fields = wrap && wrap.querySelector("[data-acta-corrective-fields]");
          if (!wrap || wrap.hidden || !fields || fields.disabled) return;
          var damage = item.querySelector("[name$='[damage]']");
          if (!damage) return;
          var value = function (name) {
            var field = fields.querySelector("[name$='[" + name + "]']");
            return field ? field.value.replace(/[ \t\u00a0]+/g, " ").replace(/\r?\n\s*/g, "\n").trim() : "";
          };
          var area = fields.querySelector("[data-corrective-area-field]:not([disabled])");
          var parts = [
            ["Área afectada", area ? area.value.trim() : ""],
            ["Descripción del daño", value("descripcion_dano")],
            ["Consecuencia", value("consecuencia")],
            ["Nivel del daño", value("nivel_dano")],
            ["Tiempo de atención", value("tiempo_atencion")],
          ];
          damage.value = parts.filter(function (part) { return part[1]; })
            .map(function (part) { return part[0] + ": " + part[1]; }).join("\n");
          damage.readOnly = true;
        }
        function previewActaDamagePhotos(input) {
          var preview = input.closest("[data-acta-item]").querySelector("[data-corrective-photo-preview]");
          if (!preview) return;
          preview.querySelectorAll("[data-acta-new-damage-photo]").forEach(function (image) { URL.revokeObjectURL(image.src); image.remove(); });
          Array.from(input.files || []).forEach(function (file) {
            var image = document.createElement("img");
            image.src = URL.createObjectURL(file);
            image.alt = "Nueva evidencia del daño";
            image.dataset.actaNewDamagePhoto = "";
            preview.appendChild(image);
          });
        }
        form
          .querySelector("[data-acta-add-item]")
          .addEventListener("click", function () {
            var items = form.querySelector("[data-acta-items]");
            if (items.children.length >= 30) {
              message("El acta admite hasta 30 daños y soluciones.", true);
              return;
            }
            var item = items.firstElementChild.cloneNode(true);
            item.querySelectorAll("[name]").forEach(function (field) {
              field.name = field.name.replace(/items\[\d+\]/, "items[" + sequence + "]");
            });
            var syncField = item.querySelector("[name$='[corrective_sync_id]']");
            if (syncField) syncField.remove();
            var correctiveWrap = item.querySelector("[data-acta-corrective-wrap]");
            if (correctiveWrap) {
              correctiveWrap.hidden = false;
              correctiveWrap.querySelector("[data-acta-corrective-fields]").disabled = false;
              correctiveWrap.querySelectorAll("input, select, textarea").forEach(function (field) {
                if (field.type === "file") { field.name = "acta_damage_photos_" + sequence + "[]"; field.value = ""; }
                else if (field.type !== "hidden") field.value = "";
              });
              correctiveWrap.querySelectorAll("[data-corrective-existing-photo]").forEach(function (photo) { photo.remove(); });
              syncActaCorrectiveArea(item);
              syncActaDamageSummary(item);
            }
            item.querySelectorAll("textarea").forEach(function (field) {
              field.name = field.name.replace(
                /items\[\d+\]/,
                "items[" + sequence + "]",
              );
              field.value = "";
            });
            var photoInput = item.querySelector("[data-acta-photos]");
            photoInput.name = "acta_item_photos_" + sequence + "[]";
            photoInput.value = "";
            photoInput._actaFiles = [];
            var photoHelp = item.querySelector("[data-acta-photo-help]");
            var helpId = "acta-photo-help-" + sequence;
            if (photoHelp) photoHelp.id = helpId;
            photoInput.setAttribute("aria-describedby", helpId);
            item.querySelector("[data-acta-photo-preview]").innerHTML = "";
            item.querySelectorAll("[data-acta-existing-photo]").forEach(function (photo) { photo.remove(); });
            sequence++;
            items.appendChild(item);
            item.querySelector("textarea").focus();
          });
        form.addEventListener("click", function (event) {
          var photoButton = event.target.closest("[data-acta-remove-photo]");
          if (photoButton) {
            var photoItem = photoButton.closest("[data-acta-item]");
            var photoInput = photoItem.querySelector("[data-acta-photos]");
            var files = selectedPhotos(photoInput);
            var removedIndex = Number(photoButton.dataset.actaRemovePhoto);
            if (
              Number.isInteger(removedIndex) &&
              removedIndex >= 0 &&
              removedIndex < files.length
            ) {
              files.splice(removedIndex, 1);
              if (syncPhotoInput(photoInput, files)) {
                photoPreview(photoInput);
              } else {
                photoError(
                  "No se pudo quitar la foto en este navegador. Actualiza Chrome e inténtalo nuevamente.",
                  photoInput,
                );
              }
            }
            return;
          }
          var button = event.target.closest("[data-acta-remove-item]");
          if (!button) return;
          if (form.querySelectorAll("[data-acta-item]").length === 1) {
            message("Debes conservar al menos un daño y su solución.", true);
            return;
          }
          var item = button.closest("[data-acta-item]");
          var input = item.querySelector("[data-acta-photos]");
          (input._actaPreviewUrls || []).forEach(function (url) {
            URL.revokeObjectURL(url);
          });
          item.remove();
        });
        form.addEventListener("change", function (event) {
          if (event.target.matches("[data-acta-photos]"))
            addPhotos(event.target, Array.from(event.target.files || []));
          if (event.target.matches("[data-corrective-indice]"))
            syncActaCorrectiveArea(event.target.closest("[data-acta-item]"));
          if (event.target.closest("[data-acta-corrective-wrap]"))
            syncActaDamageSummary(event.target.closest("[data-acta-item]"));
          if (event.target.matches("[data-corrective-photos]"))
            previewActaDamagePhotos(event.target);
        });
        form.addEventListener("input", function (event) {
          if (event.target.closest("[data-acta-corrective-wrap]"))
            syncActaDamageSummary(event.target.closest("[data-acta-item]"));
        });
        form.addEventListener("paste", function (event) {
          var pasteButton =
            event.target.closest &&
            event.target.closest("[data-acta-photo-paste]");
          if (!pasteButton) return;
          var input = pasteButton
            .closest("[data-acta-item]")
            .querySelector("[data-acta-photos]");
          var files = pastedPhotos(event);
          event.preventDefault();
          if (!files.length) {
            photoError(
              "No se encontró una imagen en el portapapeles. Copia una captura y vuelve a presionar Ctrl+V.",
              input,
            );
            return;
          }
          addPhotos(input, files);
        });
        form.querySelectorAll("[data-acta-item]").forEach(function (item) { syncActaCorrectiveArea(item); syncActaDamageSummary(item); });
        if (window.ScmActaFormState) window.ScmActaFormState.bind(form, {compress: compressPhoto});
        form.addEventListener("submit", function (event) {
          event.preventDefault();
          message("Comprimiendo las fotos antes de guardar…", false);
          compressedFormData(form)
            .then(function (data) {
              var operation = form.dataset.actaOperation || "create";
              if (operation === "update") data.set("act_id", form.dataset.actaId || "");
              message("Guardando el acta y enviando la solicitud de firma…", false);
              return request(operation, data);
            })
            .catch(function (error) {
              photoError(error.message || "No se pudieron preparar las fotos.");
            });
        });
      }
      body.querySelectorAll("[data-acta-preview]").forEach(function (link) {
        link.addEventListener("click", function (event) {
          event.preventDefault();
          openIframeModal(link.href, "Acta de satisfacción");
        });
      });
      body.querySelectorAll("[data-acta-edit]").forEach(function (link) {
        link.addEventListener("click", function (event) {
          event.preventDefault();
          var fd = new FormData();
          fd.set("act_id", link.dataset.actaEdit);
          if (link.dataset.actaSigned === "1" && window.Swal) {
            window.Swal.fire({icon: "warning", title: "Editar acta firmada", text: "Al guardar los cambios el acta quedará sin firmar, el caso se reabrirá y se solicitará una nueva firma. Se conservará la versión firmada anterior.", showCancelButton: true, confirmButtonText: "Continuar edición", cancelButtonText: "Cancelar"}).then(function (result) {
              if (result.isConfirmed) request("read", fd);
            });
          } else request("read", fd);
        });
      });
      body.querySelectorAll("[data-acta-resend]").forEach(function (button) {
        button.addEventListener("click", function () {
          var fd = new FormData();
          fd.set("act_id", button.dataset.actaResend);
          if (window.Swal) {
            window.Swal.fire({icon: "question", title: button.textContent.trim(), text: "Se reenviará al firmante mediante los canales registrados en el acta.", showCancelButton: true, confirmButtonText: "Reenviar", cancelButtonText: "Cancelar"}).then(function (result) {
              if (result.isConfirmed) request("resend", fd);
            });
          } else if (window.confirm("¿Reenviar al firmante por los canales registrados?")) request("resend", fd);
        });
      });
      body.querySelectorAll("[data-acta-archive]").forEach(function (button) {
        button.addEventListener("click", function (event) {
          event.preventDefault();
          event.stopPropagation();
          var actId = button.dataset.actaArchive || "";
          function archiveAct(reason) {
            reason = String(reason || "").trim();
            if (!reason) {
              scmNotify(
                "error",
                "Escribe un motivo para archivar el acta.",
                "Acta de satisfacción",
              );
              return;
            }
            var fd = new FormData();
            fd.set("act_id", actId);
            fd.set("reason", reason);
            request("archive", fd);
          }
          if (window.Swal && typeof window.Swal.fire === "function") {
            window.Swal.fire({
              icon: "warning",
              title: "Archivar acta #" + actId + "?",
              text: "El acta saldrá de pendientes. No se cerrará el caso ni se generará cobro.",
              input: "textarea",
              inputLabel: "Motivo",
              showCancelButton: true,
              confirmButtonText: "Archivar",
              cancelButtonText: "Cancelar",
              confirmButtonColor: "#b42318",
              inputValidator: function (value) {
                return String(value || "").trim()
                  ? undefined
                  : "Escribe el motivo del archivo.";
              },
            }).then(function (result) {
              if (result && result.isConfirmed) archiveAct(result.value);
            });
            return;
          }
          if (
            window.confirm(
              "¿Archivar acta #" +
                actId +
                "? No se cerrará el caso ni se generará cobro.",
            )
          ) {
            archiveAct(window.prompt("Motivo para archivar:", "") || "");
          }
        });
      });
      body.querySelectorAll("[data-acta-delete]").forEach(function (button) {
        button.addEventListener("click", function (event) {
          event.preventDefault();
          event.stopPropagation();
          var actId = button.dataset.actaDelete || "";
          function deleteAct() {
            var fd = new FormData();
            fd.set("act_id", actId);
            request("delete", fd);
          }
          if (window.Swal && typeof window.Swal.fire === "function") {
            window.Swal.fire({
              icon: "warning",
              title: "Eliminar acta #" + actId + "?",
              text: "Esta acción borra permanentemente el acta y retira sus soportes internos asociados.",
              input: "text",
              inputLabel: "Escribe ELIMINAR para confirmar",
              showCancelButton: true,
              confirmButtonText: "Eliminar",
              cancelButtonText: "Cancelar",
              confirmButtonColor: "#b42318",
              inputValidator: function (value) {
                return String(value || "")
                  .trim()
                  .toUpperCase() === "ELIMINAR"
                  ? undefined
                  : "Escribe ELIMINAR para confirmar.";
              },
            }).then(function (result) {
              if (result && result.isConfirmed) deleteAct();
            });
            return;
          }
          if (
            window.confirm(
              "¿Eliminar acta #" +
                actId +
                "? Esta acción no se puede deshacer.",
            )
          ) {
            var typed =
              window.prompt("Escribe ELIMINAR para confirmar:", "") || "";
            if (typed.trim().toUpperCase() === "ELIMINAR") deleteAct();
          }
        });
      });
      body
        .querySelectorAll("[data-acta-cancel]")
        .forEach(function (cancelForm) {
          cancelForm.addEventListener("submit", function (event) {
            event.preventDefault();
            if (
              !window.confirm(
                "¿Anular esta acta? Su enlace dejará de permitir la firma y podrás generar una nueva versión.",
              )
            )
              return;
            var fd = new FormData(cancelForm);
            fd.set("act_id", cancelForm.dataset.actaCancel);
            request("cancel", fd);
          });
        });
    }
    request("read");
  }

  var DAMAGE_REVIEW_KINDS = {
    correctiva: {
      label: "Revisión correctiva",
      lower: "revisión correctiva",
      actionKey: "revision_correctiva",
      action: "scm_revision_correctiva",
      formSelector: "[data-corrective-review-create], [data-corrective-review-edit]",
      editAttr: "data-corrective-edit-review",
      deleteAttr: "data-corrective-delete-review",
      cancelAttr: "data-corrective-cancel-edit",
      editFormAttr: "data-corrective-review-edit",
      versionAttr: "data-corrective-review-version",
      draftPrefix: "revision-correctiva-draft",
    },
    preventiva: {
      label: "Revisión preventiva",
      lower: "revisión preventiva",
      actionKey: "revision_preventiva",
      action: "scm_revision_preventiva",
      formSelector: "[data-preventive-review-form]",
      editAttr: "data-preventive-edit-review",
      deleteAttr: "data-preventive-delete-review",
      cancelAttr: "data-preventive-cancel-edit",
      editFormAttr: "data-preventive-review-edit",
      versionAttr: "data-preventive-review-version",
      draftPrefix: "revision-preventiva-draft",
      wizard: true,
    },
    entrega: {
      label: "Revisión antes de la ocupación",
      lower: "revisión antes de la ocupación",
      actionKey: "revision_entrega",
      action: "scm_revision_entrega",
      formSelector: "[data-delivery-review-form]",
      editAttr: "data-delivery-edit-review",
      deleteAttr: "data-delivery-delete-review",
      cancelAttr: "data-delivery-cancel-edit",
      editFormAttr: "data-delivery-review-edit",
      versionAttr: "data-delivery-review-version",
      draftPrefix: "revision-entrega-draft",
      deleteText: "La revisión deja de estar disponible (queda en la papelera) y se desvincula del caso, del contrato, de la ficha del inmueble y del inventario.",
      wizard: true,
      extras: bindDeliveryReviewForm,
    },
    inventario: {
      label: "Inventario del inmueble",
      lower: "información del inventario",
      actionKey: "inventario",
      action: "scm_inventario",
      formSelector: "[data-inventory-form]",
      editAttr: "data-inventory-edit",
      deleteAttr: "data-inventory-delete",
      cancelAttr: "data-inventory-list",
      newAttr: "data-inventory-new",
      deleteTitle: "¿Eliminar el inventario #",
      deleteText: "El inventario deja de estar disponible y se desvincula del caso y del contrato. Si su reporte administrativo no se ha exportado ni pagado, también se elimina.",
      customForm: true,
    },
    acta: {
      label: "Acta de entrega",
      lower: "acta de entrega",
      actionKey: "acta_entrega",
      action: "scm_acta_entrega",
      formSelector: "[data-delivery-act-form]",
      editAttr: "data-delivery-act-edit-btn",
      deleteAttr: "data-delivery-act-delete",
      cancelAttr: "data-delivery-act-list",
      newAttr: "data-delivery-act-new",
      editFormAttr: "data-delivery-act-edit",
      versionAttr: "data-delivery-act-version",
      draftPrefix: "acta-entrega-draft",
      extras: bindDeliveryActForm,
    },
    // Recibo (docs/recibo-inmueble-nativo.md): revisión antes de la desocupación (con su acta) y acta de recibo.
    recibo_revision: {
      label: "Revisión antes de la desocupación",
      lower: "revisión antes de la desocupación",
      actionKey: "revision_recibo",
      action: "scm_revision_recibo",
      formSelector: "[data-receipt-review-form]",
      editAttr: "data-receipt-review-edit-btn",
      deleteAttr: "data-receipt-review-delete",
      cancelAttr: "data-receipt-review-list",
      newAttr: "data-receipt-review-new",
      editFormAttr: "data-receipt-review-edit",
      versionAttr: "data-receipt-review-version",
      draftPrefix: "revision-recibo-draft",
      wizard: true,
      extras: bindReceiptForm,
    },
    acta_recibo: {
      label: "Acta de recibo",
      lower: "acta de recibo",
      actionKey: "acta_recibo",
      action: "scm_acta_recibo",
      formSelector: "[data-receipt-act-form]",
      editAttr: "data-receipt-act-edit-btn",
      deleteAttr: "data-receipt-act-delete",
      cancelAttr: "data-receipt-act-list",
      newAttr: "data-receipt-act-new",
      editFormAttr: "data-receipt-act-edit",
      versionAttr: "data-receipt-act-version",
      draftPrefix: "acta-recibo-draft",
      extras: bindReceiptForm,
    },
    // Recibo con la aseguradora (acta manual en físico): cierra el caso como Recibido. Ver docs/recibo-inmueble-nativo.md.
    recibo_aseguradora: {
      label: "Recibo con la aseguradora",
      lower: "recibo con la aseguradora",
      actionKey: "recibo_aseguradora",
      action: "scm_recibo_aseguradora",
      formSelector: "[data-receipt-insurer-form]",
      editAttr: "data-receipt-insurer-edit-btn",
      deleteAttr: "data-receipt-insurer-delete",
      cancelAttr: "data-receipt-insurer-list",
      newAttr: "data-receipt-insurer-new",
      editFormAttr: "data-receipt-insurer-edit",
      versionAttr: "data-receipt-insurer-version",
      draftPrefix: "recibo-aseguradora-draft",
      extras: bindReceiptInsurerForm,
    },
    // Cobro manual de servicio y/o transporte en casos de entrega y de recibo. Ver docs/cobro-manual-entrega-recibo.md.
    cobro_manual: {
      label: "Cobro manual",
      lower: "cobro manual",
      actionKey: "cobro_manual",
      action: "scm_cobro_manual",
      formSelector: "[data-manual-charge-form]",
      editAttr: "data-manual-charge-edit-btn",
      deleteAttr: "data-manual-charge-delete",
      cancelAttr: "data-manual-charge-list",
      newAttr: "data-manual-charge-new",
      editFormAttr: "data-manual-charge-edit",
      versionAttr: "data-manual-charge-version",
      draftPrefix: "cobro-manual-draft",
      extras: bindManualChargeForm,
    },
  };

  // Servicios públicos marcados (acta de entrega, acta de recibo y revisión antes de la desocupación): el NIC, la póliza,
  // el contrato y el medidor deben ser reales (no 0, x, xx, «no aplica»…) y las lecturas un número mayor que 0. Las
  // mismas reglas que valida el servidor (SCM\Modules\DeliveryAct\ServiceData). Devuelve el primer campo con relleno.
  var SERVICE_NO_DATA = ["NA", "NOAPLICA", "NOTIENE", "NOHAY", "SINDATO", "SINDATOS", "SININFORMACION", "SININFO", "NINGUNO", "NINGUNA", "PENDIENTE", "SD", "SN", "NOSE", "NOSABE", "NULL", "NONE", "NADA", "NR", "NOREGISTRA", "OTRO"];
  function serviceFieldError(form) {
    var fields = Array.from(form.querySelectorAll("[data-service-rule]"));
    for (var i = 0; i < fields.length; i++) {
      var field = fields[i];
      if (field.closest("[hidden]")) continue;
      var value = String(field.value || "").trim();
      var bad;
      if (field.getAttribute("data-service-rule") === "reading") {
        var digits = value.replace(/[ .,]/g, "");
        bad = !/^\d+$/.test(digits) || /^0+$/.test(digits);
      } else {
        var clean = value.normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/[^0-9A-Za-z]/g, "").toUpperCase();
        bad = clean.length < 3 || /^[0X]+$/.test(clean) || /^(.)\1+$/.test(clean) || SERVICE_NO_DATA.indexOf(clean) !== -1;
      }
      if (!bad) continue;
      var label = field.closest("label") && field.closest("label").querySelector("span");
      var group = field.closest(".scm-act-service, fieldset");
      var title = group && group.querySelector("h4, legend");
      var name = String(label ? label.textContent : "El dato").replace("*", "").trim();
      var where = title && title.textContent.trim() !== name ? " (" + title.textContent.trim() + ")" : "";
      return {
        field: field,
        text: value
          ? name + where + " no es un dato válido («" + value.slice(0, 20) + "»): escribe el dato real, no 0, x, xx ni «no aplica». Si el inmueble no tiene el servicio, desmárcalo."
          : "Falta: " + name + where + ".",
      };
    }
    return null;
  }
  // Primer dato obligatorio vacío o mal escrito (visible) del acta de recibo: se avisa antes de la confirmación.
  // A quién le llega el acta a firma (el delegado si lo hay): se dice en la confirmación antes de guardar.
  function actSignerText(form) {
    var value = function (name) { var field = form.querySelector('[name="' + name + '"]'); return field ? String(field.value || "").trim() : ""; };
    var delegate = form.querySelector('[name="tiene_delegado"][value="Si"]:checked');
    var name = delegate ? value("delegado") : value("arrendatario");
    var email = delegate ? value("correo_delegado") : value("correo_arrendatario");
    var phone = delegate ? value("celular_delegado") : value("celular_arrendatario");
    if (!name) return "";
    var ways = [email ? "correo (" + email + ")" : "", phone ? "WhatsApp (" + phone + ")" : ""].filter(Boolean).join(" y ");
    return " Se envía de una vez a firma a " + name + (delegate ? " (delegado)" : "") + (ways ? " por " + ways : "") + ".";
  }

  function receiptFieldProblem(form) {
    var problem = null;
    var seen = {};
    var labelOf = function (field) {
      var box = field.closest("label");
      var text = box && box.querySelector("span") ? box.querySelector("span").textContent : "";
      if (!text) {
        var group = field.closest("fieldset");
        text = group && group.querySelector("legend") ? group.querySelector("legend").textContent : field.name;
      }
      return String(text).replace(/\s*\*\s*$/, "").trim();
    };
    form.querySelectorAll("input[required], select[required], textarea[required]").forEach(function (field) {
      if (problem || field.disabled || field.type === "hidden" || field.closest("[hidden]")) return;
      if (field.type === "radio") {
        if (seen[field.name]) return;
        seen[field.name] = true;
        if (!form.querySelector('[name="' + field.name + '"]:checked')) problem = { field: field, text: "Responde: " + labelOf(field) + "." };
        return;
      }
      if (!String(field.value || "").trim()) problem = { field: field, text: "Falta: " + labelOf(field) + "." };
    });
    if (problem) return problem;
    form.querySelectorAll('input[name^="correo_"]').forEach(function (field) {
      var value = String(field.value || "").trim();
      if (!problem && value && !field.closest("[hidden]") && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) problem = { field: field, text: labelOf(field) + ": el correo no es válido." };
    });
    form.querySelectorAll('input[name^="celular_"]').forEach(function (field) {
      var value = String(field.value || "").replace(/\D+/g, "");
      if (!problem && value && !field.closest("[hidden]") && value.length < 10) problem = { field: field, text: labelOf(field) + ": escribe los 10 dígitos (le llega el enlace de firma por WhatsApp)." };
    });
    return problem;
  }

  function reportServiceField(problem, helpers) {
    if (helpers && typeof helpers.message === "function") helpers.message(problem.text, true);
    problem.field.scrollIntoView({ block: "center", behavior: "smooth" });
    problem.field.focus({ preventScroll: true });
  }

  // Cobro manual: según lo que se cobra se muestran los valores de servicio y transporte, y el total del reporte.
  function bindManualChargeForm(form) {
    var digits = function (value) { return Number(String(value || "").replace(/\D+/g, "")) || 0; };
    var money = function (value) { return "$" + String(value).replace(/\B(?=(\d{3})+(?!\d))/g, "."); };
    function sync() {
      // Entrega: solo transporte (campo oculto); recibo: el elegido.
      var picked = form.querySelector('input[name="cobro"]:checked') || form.querySelector('input[type="hidden"][name="cobro"]');
      var mode = picked ? picked.value : "servicio_transporte";
      var total = 0;
      form.querySelectorAll("[data-charge-when]").forEach(function (label) {
        var key = label.getAttribute("data-charge-when");
        var on = mode === "servicio_transporte" || mode === key;
        label.hidden = !on;
        if (on) total += digits(label.querySelector("input").value);
      });
      var out = form.querySelector("[data-charge-total]");
      if (out) out.textContent = money(total);
    }
    form.addEventListener("change", sync);
    form.addEventListener("input", function (event) {
      if (event.target.matches("[data-charge-money]")) {
        var n = digits(event.target.value);
        event.target.value = n ? String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ".") : "";
      }
      sync();
    });
    sync();
  }

  // Recibo con la aseguradora: fotos (se comprimen al elegirlas) o PDF del acta manual, elegidos, arrastrados o pegados,
  // con su lista para quitarlos; y confirmación antes de guardar (cierra el caso como Recibido).
  function bindReceiptInsurerForm(form, helpers) {
    var input = form.querySelector("[data-insurer-files]");
    var drop = form.querySelector("[data-insurer-drop]");
    var list = form.querySelector("[data-insurer-list]");
    if (!input || !drop || !list) return;
    var MAX = 10;
    var files = [];
    var urls = [];
    var accepted = ["image/jpeg", "image/png", "image/webp", "application/pdf"];
    function say(text, error) {
      if (helpers && typeof helpers.message === "function") helpers.message(text, !!error);
    }
    function sync() {
      if (typeof DataTransfer !== "undefined") {
        var transfer = new DataTransfer();
        files.forEach(function (file) { transfer.items.add(file); });
        input.files = transfer.files;
      }
      urls.forEach(function (url) { URL.revokeObjectURL(url); });
      urls = [];
      list.innerHTML = files.map(function (file, index) {
        var pdf = file.type === "application/pdf";
        var url = pdf ? "" : URL.createObjectURL(file);
        if (url) urls.push(url);
        return '<li class="scm-file-item">' + (pdf ? '<span class="scm-file-pdf" aria-hidden="true">PDF</span>' : '<img src="' + url + '" alt="">') +
          '<span class="scm-file-name">' + escHtml(file.name) + " · " + Math.max(1, Math.round(file.size / 1024)) + " KB</span>" +
          '<button type="button" class="scm-file-remove" data-insurer-remove="' + index + '" aria-label="Quitar ' + escHtml(file.name) + '">×</button></li>';
      }).join("");
      drop.classList.toggle("has-files", files.length > 0);
    }
    function add(incoming) {
      var picked = Array.from(incoming || []).filter(function (file) {
        if (accepted.indexOf(file.type) === -1) {
          say("«" + file.name + "» no es una foto (JPG, PNG, WebP) ni un PDF.", true);
          return false;
        }
        return true;
      });
      if (!picked.length) return;
      if (files.length + picked.length > MAX) {
        say("Sube máximo " + MAX + " archivos del acta manual.", true);
        picked = picked.slice(0, Math.max(0, MAX - files.length));
      }
      say("Preparando archivos…", false);
      Promise.all(picked.map(function (file) {
        return file.type !== "application/pdf" && window.ScmPhotoCompress ? window.ScmPhotoCompress.compress(file) : Promise.resolve(file);
      })).then(function (ready) {
        files = files.concat(ready);
        sync();
        say("", false);
      }).catch(function () {
        say("No se pudieron preparar las fotos. Inténtalo de nuevo.", true);
      });
    }
    form.addEventListener("click", function (event) {
      if (event.target.closest("[data-insurer-pick]")) {
        event.preventDefault();
        input.click();
        return;
      }
      var remove = event.target.closest("[data-insurer-remove]");
      if (remove) {
        event.preventDefault();
        files.splice(Number(remove.getAttribute("data-insurer-remove")), 1);
        sync();
      }
    });
    input.addEventListener("change", function () {
      var chosen = Array.from(input.files || []);
      // Lo elegido se suma a lo que ya había (el input se reemplaza en sync).
      input.value = "";
      add(chosen);
    });
    ["dragenter", "dragover"].forEach(function (type) {
      drop.addEventListener(type, function (event) { event.preventDefault(); drop.classList.add("is-over"); });
    });
    ["dragleave", "drop"].forEach(function (type) {
      drop.addEventListener(type, function () { drop.classList.remove("is-over"); });
    });
    drop.addEventListener("drop", function (event) {
      event.preventDefault();
      add(event.dataTransfer && event.dataTransfer.files);
    });
    drop.addEventListener("keydown", function (event) {
      if (event.key === "Enter" || event.key === " ") { event.preventDefault(); input.click(); }
    });
    form.addEventListener("paste", function (event) {
      var pasted = Array.from((event.clipboardData && event.clipboardData.files) || []);
      if (pasted.length) { event.preventDefault(); add(pasted); }
    });
    form.addEventListener("submit", function (event) {
      if (form._scmInsurerConfirmed) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      if (!files.length) {
        say("Sube las fotos o el PDF del acta manual firmada.", true);
        drop.focus();
        return;
      }
      var insurer = form.querySelector('[name="aseguradora"]');
      if (!insurer || !insurer.value.trim()) {
        say("Escribe el nombre de la aseguradora.", true);
        if (insurer) insurer.focus();
        return;
      }
      var proceed = function () {
        sync();
        form._scmInsurerConfirmed = true;
        if (typeof form.requestSubmit === "function") form.requestSubmit();
        else form.dispatchEvent(new Event("submit", { cancelable: true }));
        form._scmInsurerConfirmed = false;
      };
      var text = "El caso se cerrará como Recibido, el contrato quedará Recibido / Ex y el inmueble sin el arrendatario. Se crea el cobro y se avisa al propietario y al arrendatario.";
      if (window.Swal && typeof window.Swal.fire === "function") {
        window.Swal.fire({ icon: "question", title: "¿Registrar el recibo con la aseguradora?", text: text, showCancelButton: true, confirmButtonText: "Registrar y cerrar", cancelButtonText: "Cancelar" }).then(function (result) {
          if (result && result.isConfirmed) proceed();
        });
      } else if (window.confirm(text + " ¿Continuar?")) {
        // Fuera del evento: requestSubmit() durante el mismo submit se ignora.
        setTimeout(proceed, 0);
      }
    }, true);
  }

  // Recibo: bloques que dependen de una respuesta o de un servicio marcado (data-delivery-when="campo=valor"),
  // «Todo igual al inventario» en cada espacio, dictado en las observaciones y, al crear el acta de recibo, confirmación
  // (cierra el caso como Recibido).
  function bindReceiptForm(form, helpers) {
    function sync() {
      form.querySelectorAll("[data-delivery-when]").forEach(function (block) {
        var rule = String(block.getAttribute("data-delivery-when") || "").split("=");
        var on = Array.from(form.querySelectorAll('[name="' + rule[0] + '"], [name="' + rule[0] + '[]"]')).some(function (input) {
          return input.checked && input.value === rule[1];
        });
        block.hidden = !on;
      });
    }
    form.addEventListener("change", sync);
    sync();
    // Lectura final menor que la inicial: aviso suave (no bloquea) por si se escribió mal.
    form.addEventListener("input", function (event) {
      var match = String(event.target.name || "").match(/^lectura_final_(luz|agua|gas)$/);
      if (!match) return;
      var initial = form.querySelector('[name="lectura_inicial_' + match[1] + '"]');
      var box = event.target.closest("label");
      if (!initial || !box) return;
      var hint = box.querySelector("[data-reading-hint]");
      if (!hint) {
        hint = document.createElement("small");
        hint.setAttribute("data-reading-hint", "");
        hint.className = "scm-reading-hint";
        box.appendChild(hint);
      }
      var from = String(initial.value || "").trim();
      var to = String(event.target.value || "").trim();
      hint.textContent = /^\d+$/.test(from) && /^\d+$/.test(to) && Number(to) < Number(from) ? "Es menor que la lectura inicial (" + from + "): revisa que esté bien escrita." : "";
    });
    // Un borrador restaurado marca radios y casillas sin disparar change: los bloques (delegado, servicios…) se recalculan.
    var previousAfterRestore = form._scmAfterDraftRestore;
    form._scmAfterDraftRestore = function () {
      if (typeof previousAfterRestore === "function") previousAfterRestore();
      sync();
    };
    form.addEventListener("click", function (event) {
      var same = event.target.closest("[data-receipt-same]");
      if (!same) return;
      event.preventDefault();
      // Marca en cada elemento el mismo estado del inventario (si existe entre los estados); luego se cambia lo distinto.
      same.closest("fieldset").querySelectorAll("[data-receipt-row]").forEach(function (row) {
        var initial = row.querySelector("[data-receipt-initial]");
        if (!initial) return;
        var value = initial.getAttribute("data-receipt-initial") || "";
        var radio = Array.from(row.querySelectorAll('input[type="radio"]')).find(function (input) { return input.value === value; });
        if (radio) {
          radio.checked = true;
          radio.dispatchEvent(new Event("change", { bubbles: true }));
        }
      });
      if (helpers && typeof helpers.scheduleSave === "function") helpers.scheduleSave();
    });
    if (typeof bindObservationDictation === "function") bindObservationDictation(form, helpers);
    // Servicios marcados con datos reales (no 0, x, xx…), antes de la confirmación y del envío.
    form.addEventListener("submit", function (event) {
      var problem = serviceFieldError(form);
      if (!problem) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      reportServiceField(problem, helpers);
    }, true);
    if (!form.hasAttribute("data-receipt-act-form")) return;
    // Fecha y hora de recibo (al final): trae la hora actual; si quien diligencia no la cambia, toma la de guardar.
    var receivedAt = form.querySelector("[data-receipt-now]");
    if (receivedAt) {
      // Solo cuenta lo que cambia quien diligencia (el campo con el foco), no lo que restaura un borrador.
      var markTouched = function () { if (document.activeElement === receivedAt) receivedAt._scmTouched = true; };
      receivedAt.addEventListener("input", markTouched);
      receivedAt.addEventListener("change", markTouched);
    }
    var refreshReceivedAt = function () {
      if (!receivedAt || receivedAt._scmTouched) return;
      var now = new Date();
      var pad = function (n) { return String(n).padStart(2, "0"); };
      receivedAt.value = now.getFullYear() + "-" + pad(now.getMonth() + 1) + "-" + pad(now.getDate()) + "T" + pad(now.getHours()) + ":" + pad(now.getMinutes());
    };
    form.addEventListener("submit", function (event) {
      var problem = receiptFieldProblem(form);
      if (problem) {
        event.preventDefault();
        event.stopImmediatePropagation();
        reportServiceField(problem, helpers);
        return;
      }
      if (form.hasAttribute("data-receipt-act-edit")) return;
      refreshReceivedAt();
      if (form._scmReceiptConfirmed) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      var proceed = function () {
        form._scmReceiptConfirmed = true;
        if (typeof form.requestSubmit === "function") form.requestSubmit();
        else form.dispatchEvent(new Event("submit", { cancelable: true }));
        form._scmReceiptConfirmed = false;
      };
      var text = "El caso se cerrará como Recibido y el contrato quedará Recibido. El inmueble queda sin el arrendatario y pasa a Por publicar." + actSignerText(form);
      if (window.Swal && typeof window.Swal.fire === "function") {
        window.Swal.fire({ icon: "question", title: "¿Guardar el acta de recibo?", text: text, showCancelButton: true, confirmButtonText: "Guardar y recibir", cancelButtonText: "Cancelar" }).then(function (result) {
          if (result && result.isConfirmed) proceed();
        });
      } else if (window.confirm(text + " ¿Continuar?")) {
        // Fuera del evento: requestSubmit() durante el mismo submit se ignora.
        setTimeout(proceed, 0);
      }
    }, true);
  }

  // Acta de entrega: bloques que dependen de una respuesta (parqueadero, depósito, delegado, servicios y acuerdos),
  // campos obligatorios visibles y confirmación antes de crearla (cierra el caso como Entregado).
  function bindDeliveryActForm(form, helpers) {
    function chosen(name, value) {
      return Array.from(form.querySelectorAll('[name="' + name + '"], [name="' + name + '[]"]')).some(function (input) {
        return input.checked && input.value === value;
      });
    }
    function sync() {
      form.querySelectorAll("[data-act-when]").forEach(function (block) {
        block.hidden = !chosen(block.getAttribute("data-act-when"), block.getAttribute("data-act-value") || "");
      });
    }
    function missing() {
      var empty = null;
      ["tiene_parqueadero", "tiene_deposito", "tiene_delegado"].forEach(function (name) {
        if (!empty && !form.querySelector('[name="' + name + '"]:checked')) empty = form.querySelector('[name="' + name + '"]');
      });
      form.querySelectorAll("[data-act-required]").forEach(function (field) {
        if (empty || field.closest("[hidden]")) return;
        if (!String(field.value || "").trim()) empty = field;
      });
      return empty;
    }
    form.addEventListener("change", sync);
    form.addEventListener("submit", function (event) {
      var empty = missing();
      if (empty) {
        event.preventDefault();
        event.stopImmediatePropagation();
        var label = empty.closest("label, fieldset");
        var text = label ? (label.querySelector("span, legend") || label).textContent : "un campo obligatorio";
        helpers.message("Falta: " + String(text).replace("*", "").trim() + ".", true);
        empty.scrollIntoView({ block: "center", behavior: "smooth" });
        empty.focus({ preventScroll: true });
        return;
      }
      var serviceProblem = serviceFieldError(form);
      if (serviceProblem) {
        event.preventDefault();
        event.stopImmediatePropagation();
        reportServiceField(serviceProblem, helpers);
        return;
      }
      if (form.hasAttribute("data-delivery-act-edit") || form._scmActConfirmed) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      var proceed = function () {
        form._scmActConfirmed = true;
        if (typeof form.requestSubmit === "function") form.requestSubmit();
        else form.dispatchEvent(new Event("submit", { cancelable: true }));
        form._scmActConfirmed = false;
      };
      var text = "El caso se cerrará como Entregado, el contrato quedará Entregado y el inmueble Arrendado (despublicado)." + actSignerText(form);
      if (window.Swal && typeof window.Swal.fire === "function") {
        window.Swal.fire({
          icon: "question",
          title: "¿Guardar el acta de entrega?",
          text: text,
          showCancelButton: true,
          confirmButtonText: "Guardar y entregar",
          cancelButtonText: "Cancelar",
        }).then(function (result) {
          if (result && result.isConfirmed) proceed();
        });
      } else if (window.confirm(text + " ¿Continuar?")) {
        // Fuera del evento: requestSubmit() durante el mismo submit se ignora.
        setTimeout(proceed, 0);
      }
    });
    form._scmAfterDraftRestore = sync;
    sync();
  }

  // Revisión antes de la ocupación: campos condicionales, filas repetibles (linderos y espacios),
  // fichas de habitaciones y baños según la cantidad indicada y resumen antes de guardar.
  function bindDeliveryReviewForm(form, helpers) {
    var maxFloors = 10;
    function lists() {
      return Array.from(form.querySelectorAll("[data-delivery-list]"));
    }
    function listOf(key) {
      return form.querySelector('[data-delivery-list="' + key + '"]');
    }
    function rowsOf(list) {
      return list
        ? Array.from(list.children).filter(function (node) {
            return node.hasAttribute("data-delivery-row");
          })
        : [];
    }
    function fromTemplate(selector, replacements) {
      var template = form.querySelector(selector);
      if (!template) return null;
      var html = template.innerHTML;
      Object.keys(replacements).forEach(function (token) {
        html = html.split(token).join(replacements[token]);
      });
      var wrap = document.createElement("div");
      wrap.innerHTML = html;
      return wrap.firstElementChild;
    }
    // Las filas se numeran siempre 0..n-1 para que el borrador se restaure con los mismos nombres.
    function renumber(list) {
      var rows = rowsOf(list);
      rows.forEach(function (row, index) {
        row.querySelectorAll("[name]").forEach(function (field) {
          field.name = field.name.replace(/^((?:linderos|espacios)\[[a-z0-9_]+\])\[\d+\]/, "$1[" + index + "]");
        });
        var title = row.querySelector("[data-delivery-row-title]");
        if (title) {
          var base = title.getAttribute("data-base") || title.textContent;
          title.setAttribute("data-base", base);
          title.textContent = rows.length > 1 ? base + " #" + (index + 1) : base;
        }
      });
      var group = list.closest("[data-delivery-space]");
      var counter = group && group.querySelector("[data-delivery-space-count]");
      if (counter) {
        counter.textContent = rows.length
          ? rows.length + " registrado(s)"
          : "No aplica: agrégalo si el " + (list.closest("[data-delivery-floor]") ? "piso" : "inmueble") + " lo tiene";
      }
    }
    // Habitaciones y baños usan una plantilla por tipo de espacio con el piso como variable.
    function addRow(key, silent) {
      var list = listOf(key);
      if (!list) return null;
      if (rowsOf(list).length >= 30) {
        if (!silent) helpers.message("Máximo 30 filas por sección.", true);
        return null;
      }
      var floorMatch = key.match(/^(esp-[a-z_]+)_p(\d+)$/);
      var index = String(rowsOf(list).length);
      var row = floorMatch
        ? fromTemplate('template[data-delivery-template="' + floorMatch[1] + '"]', { __FLOOR__: floorMatch[2], __INDEX__: index })
        : fromTemplate('template[data-delivery-template="' + key + '"]', { __INDEX__: index });
      if (!row) return null;
      list.appendChild(row);
      renumber(list);
      if (floorMatch) defaultTypes(list);
      return row;
    }
    function rowIsEmpty(row) {
      return !Array.from(row.querySelectorAll("input, textarea, select")).some(function (field) {
        if (field.type === "checkbox" || field.type === "radio") return field.checked;
        if (field.hasAttribute("data-auto")) return false;
        return String(field.value || "").trim() !== "";
      });
    }
    // Tipo sugerido: la primera habitación/baño del piso 1 es la principal; las demás, secundaria o social.
    function defaultTypes(list) {
      var firstFloor = /_p1$/.test(list.getAttribute("data-delivery-list") || "");
      rowsOf(list).forEach(function (row, index) {
        var type = row.querySelector("select[data-delivery-type]");
        if (!type || type.value) return;
        type.selectedIndex = firstFloor && index === 0 ? 1 : 2;
        type.setAttribute("data-auto", "1");
      });
    }
    function setRowCount(key, count) {
      var list = listOf(key);
      if (!list) return;
      while (rowsOf(list).length < count && addRow(key, true)) {}
      var rows = rowsOf(list);
      while (rows.length > count) rows.pop().remove();
      renumber(list);
    }
    // Fila quitada que aún se puede recuperar con "Deshacer".
    var undoState = null;
    function clearUndo() {
      if (undoState && undoState.box.isConnected) undoState.box.remove();
      undoState = null;
    }
    // Al quitar o recuperar una ficha de habitación o baño, la cantidad del piso (paso Inmueble) sigue a las fichas.
    function syncCountInput(list) {
      var key = (list.getAttribute("data-delivery-list") || "").replace(/^esp-/, "");
      if (!/^(habitacion|bano)_p\d+$/.test(key)) return;
      var input = form.querySelector('[data-delivery-count="' + key + '"]');
      if (input) input.value = String(rowsOf(list).length);
    }
    // Ajusta las fichas a la cantidad indicada: agrega las que falten y solo quita fichas vacías.
    function syncCount(input) {
      var key = "esp-" + input.getAttribute("data-delivery-count");
      var list = listOf(key);
      var target = Math.max(0, Math.min(30, parseInt(input.value, 10) || 0));
      if (!list) return;
      while (rowsOf(list).length < target && addRow(key, true)) {}
      var rows = rowsOf(list);
      for (var i = rows.length - 1; i >= target; i--) {
        if (rowIsEmpty(rows[i])) rows[i].remove();
      }
      renumber(list);
      defaultTypes(list);
    }
    function floorBlocks() {
      return Array.from(form.querySelectorAll("[data-delivery-floor]"));
    }
    function floorCounts() {
      return Array.from(form.querySelectorAll("[data-delivery-floor-count]"));
    }
    // Un bloque de habitaciones y baños (y su cantidad) por piso. Un piso con datos no se quita solo.
    function ensureFloors(total, force) {
      total = Math.max(1, Math.min(maxFloors, total || 1));
      var countsBox = form.querySelector("[data-delivery-floor-counts]");
      var floorsBox = form.querySelector("[data-delivery-floors]");
      if (!countsBox || !floorsBox) return total;
      for (var floor = floorBlocks().length + 1; floor <= total; floor++) {
        var block = fromTemplate("template[data-delivery-floor-template]", { __FLOOR__: String(floor) });
        var counts = fromTemplate("template[data-delivery-floor-count-template]", { __FLOOR__: String(floor) });
        if (block) floorsBox.appendChild(block);
        if (counts) countsBox.appendChild(counts);
      }
      var kept = [];
      floorBlocks().slice(total).reverse().forEach(function (block) {
        var floor = block.getAttribute("data-delivery-floor");
        var hasData = Array.from(block.querySelectorAll("[data-delivery-row]")).some(function (row) {
          return !rowIsEmpty(row);
        });
        if (hasData && !force) {
          kept.push(floor);
          return;
        }
        block.remove();
        var counts = form.querySelector('[data-delivery-floor-count="' + floor + '"]');
        if (counts) counts.remove();
      });
      var actual = floorBlocks().length;
      if (kept.length) {
        var input = form.querySelector("[data-delivery-floors-input]");
        if (input) input.value = String(actual);
        helpers.message("El piso " + kept.reverse().join(" y ") + " tiene datos registrados. Quítalos en el paso Espacios antes de reducir los pisos.", true);
      }
      countsBox.classList.toggle("is-single", actual === 1);
      floorBlocks().forEach(function (block) {
        var title = block.querySelector("[data-delivery-floor-title]");
        if (title) title.textContent = actual === 1 ? "Espacios interiores" : "Piso " + block.getAttribute("data-delivery-floor");
      });
      return actual;
    }
    function radioValue(name) {
      var checked = form.querySelector('input[type="radio"][name="' + name + '"]:checked');
      return checked ? checked.value : "";
    }
    function syncConditions() {
      form.querySelectorAll("[data-delivery-when]").forEach(function (box) {
        var rule = (box.getAttribute("data-delivery-when") || "").split("=");
        box.hidden = radioValue(rule[0]) !== rule[1];
      });
      form.querySelectorAll("[data-delivery-service-toggle]").forEach(function (toggle) {
        var box = form.querySelector('[data-delivery-service="' + toggle.getAttribute("data-delivery-service-toggle") + '"]');
        if (box) box.hidden = !toggle.checked;
      });
      // Linderos de conjunto y torre: "Registrar linderos" los muestra u oculta (apagado no se guardan).
      form.querySelectorAll("[data-delivery-boundary-toggle]").forEach(function (toggle) {
        var body = form.querySelector('[data-delivery-boundary-body="' + toggle.getAttribute("data-delivery-boundary-toggle") + '"]');
        if (body) body.hidden = !toggle.checked;
      });
    }
    function renderSummary() {
      var box = form.querySelector("[data-delivery-summary]");
      if (!box) return;
      function sum(selector) {
        return Array.from(form.querySelectorAll(selector)).reduce(function (total, field) {
          return total + (parseInt(field.value, 10) || 0);
        }, 0);
      }
      function cards(prefix) {
        return lists()
          .filter(function (list) {
            return (list.getAttribute("data-delivery-list") || "").indexOf(prefix) === 0;
          })
          .reduce(function (total, list) {
            return total + rowsOf(list).length;
          }, 0);
      }
      var rooms = sum('input[name^="hab_piso["]');
      var baths = sum('input[name^="ban_piso["]');
      var floors = floorBlocks().length;
      var spaces = 0;
      var notes = [];
      form.querySelectorAll("[data-delivery-space]").forEach(function (group) {
        rowsOf(group.querySelector("[data-delivery-list]")).forEach(function (row) {
          spaces++;
          var obs = row.querySelector("textarea");
          var text = obs ? obs.value.trim() : "";
          if (text && !/^ningun[ao]$/i.test(text)) {
            var title = row.querySelector("[data-delivery-row-title]");
            var block = row.closest("[data-delivery-floor]");
            notes.push((title ? title.textContent : "Espacio") + (block && floors > 1 ? " (piso " + block.getAttribute("data-delivery-floor") + ")" : "") + ": " + text);
          }
        });
      });
      var services = Array.from(form.querySelectorAll("[data-delivery-service-toggle]:checked")).map(function (toggle) {
        return toggle.getAttribute("data-label") || toggle.value;
      });
      var html =
        "<strong>Resumen antes de guardar</strong><ul>" +
        "<li>Pisos: " + floors + " · Habitaciones: " + rooms + " (" + cards("esp-habitacion_") + " ficha(s)) · Baños: " + baths + " (" + cards("esp-bano_") + " ficha(s))</li>" +
        "<li>Parqueadero: " + (radioValue("tiene_parqueadero") || "falta responder") + " · Depósito: " + (radioValue("tiene_deposito") || "falta responder") + "</li>" +
        "<li>Espacios con registro fotográfico: " + spaces + "</li>" +
        "<li>Servicios públicos activos: " + escHtml(services.length ? services.join(", ") : "ninguno") + "</li></ul>";
      if (cards("esp-habitacion_") < rooms || cards("esp-bano_") < baths) {
        html += '<p class="scm-prev-warning">Hay menos fichas que habitaciones o baños indicados. Revisa el paso Espacios.</p>';
      }
      if (notes.length) {
        html += "<strong>Observaciones registradas</strong><ul>" + notes.slice(0, 10).map(function (text) {
          return "<li>" + escHtml(text) + "</li>";
        }).join("") + (notes.length > 10 ? "<li>…y " + (notes.length - 10) + " más</li>" : "") + "</ul>";
      }
      box.innerHTML = html;
    }

    form.addEventListener("click", function (event) {
      var add = event.target.closest("[data-delivery-add]");
      if (add) {
        event.preventDefault();
        clearUndo();
        var row = addRow(add.getAttribute("data-delivery-add"), false);
        if (row) {
          var first = row.querySelector("select, input:not([type=checkbox]), textarea");
          if (first) first.focus();
          helpers.scheduleSave();
        }
        return;
      }
      var remove = event.target.closest("[data-delivery-remove]");
      if (remove) {
        event.preventDefault();
        var current = remove.closest("[data-delivery-row]");
        var list = current.parentElement;
        clearUndo();
        // La ficha se puede recuperar: queda un aviso con "Deshacer" en su lugar hasta el siguiente cambio.
        var undoBox = document.createElement("div");
        undoBox.className = "scm-delivery-undo";
        undoBox.setAttribute("data-delivery-undo-box", "");
        undoBox.setAttribute("role", "status");
        undoBox.innerHTML = "<span>Se quitó " + escHtml((current.querySelector("[data-delivery-row-title]") || {}).textContent || "la fila") + ".</span>" +
          '<button type="button" class="scm-delivery-link" data-delivery-undo>Deshacer</button>';
        list.insertBefore(undoBox, current);
        undoState = { row: current, list: list, box: undoBox };
        current.remove();
        renumber(list);
        syncCountInput(list);
        helpers.scheduleSave();
        return;
      }
      if (event.target.closest("[data-delivery-undo]")) {
        event.preventDefault();
        if (undoState && undoState.box.isConnected) {
          undoState.list.insertBefore(undoState.row, undoState.box);
          renumber(undoState.list);
          syncCountInput(undoState.list);
          helpers.scheduleSave();
        }
        clearUndo();
        return;
      }
      var all = event.target.closest("[data-delivery-all]");
      if (all) {
        event.preventDefault();
        var boxes = all.closest("[data-delivery-row]").querySelectorAll(".scm-delivery-chips input[type=checkbox]");
        var mark = Array.from(boxes).some(function (box) {
          return !box.checked;
        });
        boxes.forEach(function (box) {
          box.checked = mark;
        });
        helpers.scheduleSave();
        return;
      }
      var none = event.target.closest("[data-delivery-none]");
      if (none) {
        event.preventDefault();
        var area = none.closest("[data-delivery-row]").querySelector("textarea");
        if (area) area.value = "Ninguna";
        helpers.scheduleSave();
      }
    });
    form.addEventListener("input", clearUndo);
    form.addEventListener("change", function (event) {
      clearUndo();
      if (event.target.matches("[data-delivery-floors-input]")) ensureFloors(parseInt(event.target.value, 10) || 1, false);
      if (event.target.matches("[data-delivery-count]")) syncCount(event.target);
      if (event.target.matches("[data-delivery-type]")) event.target.removeAttribute("data-auto");
      if (event.target.matches('input[type="radio"], [data-delivery-service-toggle], [data-delivery-boundary-toggle]')) syncConditions();
    });
    form._scmStepShown = function (step) {
      if (step.getAttribute("data-prev-step") === "resumen") renderSummary();
    };
    // «Otros» en "qué contiene": se escribe a mano, queda como chip marcado y, al guardar, el servidor lo agrega al
    // glosario del espacio (campo [nuevos][]) para que la próxima vez salga como opción.
    function chipKey(value) {
      return String(value || "").trim().replace(/\s+/g, " ").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");
    }
    function chipName(chips) {
      var any = chips.querySelector('input[type="checkbox"][name$="[contiene][]"]');
      return any ? any.name : (chips.getAttribute("data-delivery-prefix") || "") + "[contiene][]";
    }
    // Bien escrito: primera letra en mayúscula y el resto en minúscula; siglas conocidas en mayúscula (como el servidor).
    function chipLabel(value) {
      var acronyms = ["TV", "LED", "PVC", "USB", "HDMI", "AC", "DVD", "RCA", "UPS"];
      var text = String(value || "").trim().replace(/\s+/g, " ").split(" ").map(function (word) {
        return acronyms.indexOf(word.toUpperCase()) !== -1 ? word.toUpperCase() : word.toLowerCase();
      }).join(" ");
      return text ? text.charAt(0).toUpperCase() + text.slice(1) : "";
    }
    function addCustomChip(chips, value) {
      value = chipLabel(value).slice(0, 60);
      if (!value) return false;
      var existing = Array.from(chips.querySelectorAll('input[type="checkbox"]')).find(function (box) {
        return chipKey(box.value) === chipKey(value);
      });
      if (existing) {
        existing.checked = true;
        return true;
      }
      var name = chipName(chips);
      var label = document.createElement("label");
      label.setAttribute("data-delivery-custom", "");
      var box = document.createElement("input");
      box.type = "checkbox";
      box.name = name;
      box.value = value;
      box.checked = true;
      var text = document.createElement("span");
      text.textContent = value;
      var learn = document.createElement("input");
      learn.type = "hidden";
      learn.name = name.replace(/\[contiene\]\[\]$/, "[nuevos][]");
      learn.value = value;
      label.append(box, text, learn);
      chips.insertBefore(label, chips.querySelector("[data-delivery-other]") || chips.querySelector(".scm-delivery-other-editor"));
      return true;
    }
    function closeOtherEditor(chips) {
      var editor = chips.querySelector(".scm-delivery-other-editor");
      if (editor) editor.remove();
      var other = chips.querySelector("[data-delivery-other]");
      if (other) other.hidden = false;
    }
    function openOtherEditor(chips) {
      var editor = chips.querySelector(".scm-delivery-other-editor");
      if (!editor) {
        editor = document.createElement("span");
        editor.className = "scm-delivery-other-editor";
        editor.innerHTML =
          '<input type="text" maxlength="60" placeholder="Escribe el elemento" aria-label="Otro elemento" data-delivery-other-input>' +
          '<button type="button" class="scm-prev-quick" data-delivery-other-add>Agregar</button>' +
          '<button type="button" class="scm-delivery-other-cancel" data-delivery-other-cancel aria-label="Cancelar">×</button>';
        chips.appendChild(editor);
      }
      var other = chips.querySelector("[data-delivery-other]");
      if (other) other.hidden = true;
      editor.querySelector("input").focus();
    }
    function commitOtherEditor(chips) {
      var input = chips.querySelector("[data-delivery-other-input]");
      if (!input) return;
      if (!input.value.trim()) {
        input.focus();
        return;
      }
      addCustomChip(chips, input.value);
      closeOtherEditor(chips);
      helpers.scheduleSave();
    }
    form.addEventListener("click", function (event) {
      var other = event.target.closest("[data-delivery-other]");
      var add = event.target.closest("[data-delivery-other-add]");
      var cancel = event.target.closest("[data-delivery-other-cancel]");
      var target = other || add || cancel;
      if (!target) return;
      event.preventDefault();
      var chips = target.closest(".scm-delivery-chips");
      if (!chips) return;
      if (other) openOtherEditor(chips);
      else if (add) commitOtherEditor(chips);
      else closeOtherEditor(chips);
    });
    form.addEventListener("keydown", function (event) {
      if (!event.target.matches("[data-delivery-other-input]")) return;
      var chips = event.target.closest(".scm-delivery-chips");
      if (event.key === "Enter") {
        event.preventDefault();
        commitOtherEditor(chips);
      } else if (event.key === "Escape") {
        event.preventDefault();
        closeOtherEditor(chips);
      }
    });
    form._scmDraftExtra = function () {
      var counts = {};
      lists().forEach(function (list) {
        counts[list.getAttribute("data-delivery-list")] = rowsOf(list).length;
      });
      // Los chips escritos con «Otros» se rearman antes de restaurar los campos.
      var others = Array.from(form.querySelectorAll("[data-delivery-custom] input[type=checkbox]")).map(function (box) {
        return { name: box.name, value: box.value };
      });
      return { floors: floorBlocks().length, rows: counts, others: others };
    };
    form._scmBeforeDraftRestore = function (extra) {
      clearUndo();
      if (extra && extra.floors) ensureFloors(Number(extra.floors) || 1, true);
      var counts = (extra && extra.rows) || {};
      Object.keys(counts).forEach(function (key) {
        setRowCount(key, Math.max(0, Math.min(30, Number(counts[key]) || 0)));
      });
      form.querySelectorAll("[data-delivery-custom]").forEach(function (label) {
        label.remove();
      });
      ((extra && extra.others) || []).forEach(function (chip) {
        var twin = Array.from(form.querySelectorAll('.scm-delivery-chips input[type="checkbox"]')).find(function (box) {
          return box.name === chip.name;
        });
        var prefix = String(chip.name || "").replace(/\[contiene\]\[\]$/, "");
        var chips = twin ? twin.closest(".scm-delivery-chips") : form.querySelector('.scm-delivery-chips[data-delivery-prefix="' + prefix.replace(/"/g, '\\"') + '"]');
        if (chips) addCustomChip(chips, chip.value);
      });
    };
    form._scmAfterDraftRestore = function () {
      syncConditions();
    };
    lists().forEach(renumber);
    syncConditions();
    bindObservationDictation(form, helpers);
  }

  // Dictado de observaciones de la revisión antes de la ocupación: micrófono dentro de cada campo de observación
  // (espacios y servicios). Graba, el servidor solo transcribe (scm_inventario_voz con solo_texto=1, target revision)
  // y el texto se pone en ese campo; sin la clave del servidor usa el reconocimiento de voz del navegador.
  function bindObservationDictation(form, helpers) {
    var OBS_DICTATION_FIELDS = ".scm-delivery-obs textarea, .scm-delivery-field--obs input[type=text]";
    var runtime = (helpers && helpers.runtime) || {};
    var serverVoice = form.hasAttribute("data-delivery-voice") && !!(navigator.mediaDevices && window.MediaRecorder);
    var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition || null;
    if (!serverVoice && !Recognition) return;
    var active = null;
    function decorate(scope) {
      (scope.matches && scope.matches(OBS_DICTATION_FIELDS) ? [scope] : Array.from(scope.querySelectorAll(OBS_DICTATION_FIELDS))).forEach(function (field) {
        if (field.closest("template") || (field.parentNode && field.parentNode.classList && field.parentNode.classList.contains("scm-obs-dictation"))) return;
        var wrap = document.createElement("span");
        wrap.className = "scm-obs-dictation" + (field.tagName === "TEXTAREA" ? " is-area" : "");
        field.parentNode.insertBefore(wrap, field);
        wrap.appendChild(field);
        var button = document.createElement("button");
        button.type = "button";
        button.className = "scm-obs-mic";
        button.setAttribute("data-obs-dictate", "");
        button.textContent = "🎤";
        wrap.appendChild(button);
        paint(button, "");
      });
    }
    function paint(button, mode) {
      var label = mode === "processing" ? "Escribiendo lo dictado…" : mode === "recording" ? "Terminar el dictado" : "Dictar la observación";
      button.classList.toggle("is-recording", mode === "recording");
      button.classList.toggle("is-processing", mode === "processing");
      button.disabled = mode === "processing";
      button.setAttribute("aria-label", label);
      button.title = label;
    }
    function apply(field, text) {
      var value = String(text || "").trim().replace(/\s+/g, " ");
      if (!value) return false;
      value = value.charAt(0).toUpperCase() + value.slice(1);
      var current = String(field.value || "").trim();
      var none = /^(ninguna?|n\/?a|sin novedad)\.?$/i.test(current);
      var next = !current || none ? value : current.replace(/[\s.]+$/, "") + ". " + value;
      var max = Number(field.getAttribute("maxlength")) || 2000;
      field.value = next.slice(0, max);
      field.dispatchEvent(new Event("input", { bubbles: true }));
      return true;
    }
    function finish(text, error) {
      var state = active;
      active = null;
      if (!state) return;
      if (state.stream) state.stream.getTracks().forEach(function (track) { track.stop(); });
      if (state.timer) window.clearTimeout(state.timer);
      paint(state.button, "");
      if (error) { helpers.message(error, true); return; }
      if (!apply(state.field, text)) helpers.message("No se escuchó nada. Intenta otra vez.", true);
    }
    function microphoneError(error) {
      var name = error && error.name;
      if (name === "NotAllowedError" || name === "SecurityError") return "El navegador bloqueó el micrófono. Toca el candado junto a la dirección de la página, permite el micrófono y vuelve a tocar el micrófono.";
      if (name === "NotFoundError" || name === "OverconstrainedError") return "No se encontró un micrófono en este equipo. Escribe la observación.";
      if (name === "NotReadableError" || name === "AbortError") return "Otra aplicación está usando el micrófono. Ciérrala y vuelve a intentarlo.";
      return "No se pudo usar el micrófono. Revisa el permiso del navegador.";
    }
    function start(button) {
      var field = button.parentNode.querySelector("textarea, input");
      if (!field) return;
      if (serverVoice) {
        active = { button: button, field: field };
        paint(button, "recording");
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
          if (!active || active.button !== button) { stream.getTracks().forEach(function (t) { t.stop(); }); return; }
          var chunks = [];
          var recorder = new MediaRecorder(stream);
          active.stream = stream;
          active.recorder = recorder;
          recorder.ondataavailable = function (event) { if (event.data && event.data.size) chunks.push(event.data); };
          recorder.onstop = function () {
            if (!active || active.recorder !== recorder) return;
            paint(button, "processing");
            stream.getTracks().forEach(function (track) { track.stop(); });
            scmVoiceToWav(new Blob(chunks, { type: recorder.mimeType })).then(function (wav) {
              var data = new FormData();
              data.set("action", (runtime.actions && runtime.actions.inventory_voice) || "scm_inventario_voz");
              data.set("nonce", runtime.nonce || "");
              var ticket = form.querySelector('input[name="ticket_pk"]');
              data.set("case_ticket", ticket ? ticket.value : "");
              data.set("target", "revision");
              data.set("solo_texto", "1");
              data.set("audio", new File([wav], "observacion.wav", { type: "audio/wav" }));
              return fetch(runtime.ajaxUrl || "api.php", { method: "POST", body: data, credentials: "same-origin", headers: { Accept: "application/json" } }).then(function (response) { return response.json(); });
            }).then(function (json) {
              if (!json || !json.success || !json.data || json.data.transcription_failed) throw new Error((json && json.data && json.data.message) || "");
              finish(json.data.text, "");
            }).catch(function (error) { finish("", (error && error.message) || "No se pudo escribir lo dictado. Intenta otra vez o escríbelo."); });
          };
          recorder.start();
          active.timer = window.setTimeout(function () { if (recorder.state === "recording") recorder.stop(); }, 60000);
        }).catch(function (error) { finish("", microphoneError(error)); });
        return;
      }
      var recognition = new Recognition();
      recognition.lang = "es-CO";
      recognition.continuous = true;
      recognition.interimResults = false;
      var heard = "";
      var failed = "";
      recognition.onresult = function (event) {
        for (var i = event.resultIndex; i < event.results.length; i++) if (event.results[i].isFinal) heard += " " + event.results[i][0].transcript;
      };
      recognition.onerror = function (event) {
        var code = event && event.error;
        failed = microphoneError({ name: code === "not-allowed" || code === "service-not-allowed" ? "NotAllowedError" : code === "audio-capture" ? "NotFoundError" : "" });
      };
      recognition.onend = function () { if (active && active.recognition === recognition) finish(heard, failed); };
      active = { button: button, field: field, recognition: recognition };
      paint(button, "recording");
      recognition.start();
    }
    function stop() {
      if (!active) return;
      if (active.recognition) active.recognition.stop();
      else if (active.recorder && active.recorder.state === "recording") active.recorder.stop();
    }
    form.addEventListener("click", function (event) {
      var button = event.target.closest("[data-obs-dictate]");
      if (!button || !form.contains(button)) return;
      event.preventDefault();
      if (active && active.button === button) stop();
      else if (!active) start(button);
      else helpers.message("Termina primero el dictado que está en curso.", true);
    });
    decorate(form);
    // Las filas nuevas (más habitaciones, baños o pisos) salen de plantillas: también llevan su micrófono.
    new MutationObserver(function (records) {
      records.forEach(function (record) {
        record.addedNodes.forEach(function (node) { if (node.nodeType === 1) decorate(node); });
      });
    }).observe(form, { childList: true, subtree: true });
  }
  // Algunos servicios de transcripción no aceptan el webm que graban los navegadores: se envía WAV mono de 16 kHz.
  function scmVoiceToWav(blob) {
    var Context = window.AudioContext || window.webkitAudioContext;
    return blob.arrayBuffer().then(function (buffer) {
      var context = new Context();
      return context.decodeAudioData(buffer).then(function (decoded) { context.close(); return decoded; });
    }).then(function (decoded) {
      var offline = new OfflineAudioContext(1, Math.max(1, Math.ceil(decoded.duration * 16000)), 16000);
      var source = offline.createBufferSource();
      source.buffer = decoded;
      source.connect(offline.destination);
      source.start();
      return offline.startRendering();
    }).then(function (rendered) {
      var samples = rendered.getChannelData(0);
      var view = new DataView(new ArrayBuffer(44 + samples.length * 2));
      function text(offset, value) { for (var i = 0; i < value.length; i++) view.setUint8(offset + i, value.charCodeAt(i)); }
      text(0, "RIFF"); view.setUint32(4, 36 + samples.length * 2, true); text(8, "WAVE"); text(12, "fmt ");
      view.setUint32(16, 16, true); view.setUint16(20, 1, true); view.setUint16(22, 1, true); view.setUint32(24, 16000, true);
      view.setUint32(28, 32000, true); view.setUint16(32, 2, true); view.setUint16(34, 16, true); text(36, "data"); view.setUint32(40, samples.length * 2, true);
      for (var i = 0; i < samples.length; i++) {
        var value = Math.max(-1, Math.min(1, samples[i]));
        view.setInt16(44 + i * 2, value < 0 ? value * 32768 : value * 32767, true);
      }
      return view.buffer;
    });
  }

  // Asistente paso a paso de la revisión preventiva (checklist, daños y cobro).
  function bindPreventiveWizard(form, helpers) {
    var steps = Array.from(form.querySelectorAll("[data-prev-step]"));
    var stepButtons = Array.from(form.querySelectorAll("[data-prev-goto]"));
    var back = form.querySelector("[data-prev-back]");
    var next = form.querySelector("[data-prev-next]");
    var submit = form.querySelector("[data-prev-submit]");
    var progress = form.querySelector("[data-prev-progress]");
    var current = 0;
    var visited = {};

    function money(value) {
      return "$" + Math.round(Number(value) || 0).toLocaleString("es-CO");
    }
    function stepIndex(key) {
      for (var i = 0; i < steps.length; i++) {
        if (steps[i].getAttribute("data-prev-step") === key) return i;
      }
      return -1;
    }
    function scrollTop() {
      var scroller = form.closest(".scm-case-submodal-body") || form.parentElement;
      if (scroller && typeof scroller.scrollTo === "function") scroller.scrollTo({ top: 0, behavior: "smooth" });
      else form.scrollIntoView({ block: "start" });
    }
    function show(index, focus) {
      current = Math.max(0, Math.min(steps.length - 1, index));
      visited[current] = true;
      steps.forEach(function (step, i) {
        step.hidden = i !== current;
      });
      stepButtons.forEach(function (button, i) {
        if (i === current) button.setAttribute("aria-current", "step");
        else button.removeAttribute("aria-current");
        button.classList.toggle("is-done", !!visited[i] && i !== current && !firstInvalid(steps[i]));
      });
      if (back) back.hidden = current === 0;
      if (next) next.hidden = current === steps.length - 1;
      if (submit) submit.hidden = current !== steps.length - 1;
      if (progress) progress.style.width = Math.round(((current + 1) / steps.length) * 100) + "%";
      if (steps[current].getAttribute("data-prev-step") === "cobro") renderReview();
      if (typeof form._scmStepShown === "function") form._scmStepShown(steps[current]);
      if (focus) {
        scrollTop();
        var heading = steps[current].querySelector("h3");
        if (heading) {
          heading.setAttribute("tabindex", "-1");
          heading.focus({ preventScroll: true });
        }
      }
    }
    function radioGroupMissing(field) {
      if (field.type !== "radio" || !field.required) return false;
      return !form.querySelector('input[type="radio"][name="' + CSS.escape(field.name) + '"]:checked');
    }
    function firstInvalid(step) {
      var fields = step.querySelectorAll("input, select, textarea");
      for (var i = 0; i < fields.length; i++) {
        var field = fields[i];
        if (field.disabled || field.type === "hidden" || field.type === "file") continue;
        if (field.closest("[hidden]") && field.closest("[hidden]") !== step) continue;
        if (field.type === "radio" ? radioGroupMissing(field) : !field.checkValidity()) return field;
      }
      return null;
    }
    function reportInvalid(field) {
      var step = field.closest("[data-prev-step]");
      var index = steps.indexOf(step);
      if (index !== current) show(index, false);
      stepButtons.forEach(function (button, i) {
        button.classList.toggle("has-error", i === index);
      });
      window.setTimeout(function () {
        field.scrollIntoView({ block: "center", behavior: "smooth" });
        if (field.type === "radio") {
          field.focus();
          var group = field.closest(".scm-prev-choice, [role=\"radiogroup\"]");
          helpers.message("Responde: " + (group && group.getAttribute("aria-label") ? group.getAttribute("aria-label") : "la pregunta obligatoria") + ".", true);
        } else if (typeof field.reportValidity === "function") {
          field.reportValidity();
        }
      }, 60);
    }
    function validateStep(index) {
      var invalid = firstInvalid(steps[index]);
      if (invalid) {
        reportInvalid(invalid);
        return false;
      }
      stepButtons[index] && stepButtons[index].classList.remove("has-error");
      return true;
    }
    form._scmPrevValidateAll = function () {
      for (var i = 0; i < steps.length; i++) {
        var invalid = firstInvalid(steps[i]);
        if (invalid) {
          reportInvalid(invalid);
          return false;
        }
      }
      return true;
    };

    function syncQuestion(question) {
      var checked = question.querySelector("input:checked");
      var alert = question.getAttribute("data-prev-alert") || "";
      question.classList.toggle("is-alert", !!checked && alert !== "" && checked.value === alert);
      question.classList.toggle("is-ok", !!checked && alert !== "" && checked.value !== alert);
    }
    function syncDamages() {
      var found = form.querySelector("[data-prev-found]:checked");
      var box = form.querySelector("[data-prev-damages]");
      if (!box) return;
      var active = !!found && found.value === "Si";
      box.hidden = !active;
      box.querySelectorAll("input, select, textarea, button").forEach(function (field) {
        field.disabled = !active;
      });
      if (active) box.querySelectorAll("[data-corrective-item]").forEach(helpers.syncAreas);
    }
    function syncTotal() {
      var feeNode = form.querySelector("[data-prev-fee]");
      var transport = form.querySelector("[data-prev-transport]");
      var total = form.querySelector("[data-prev-total]");
      if (!feeNode || !total) return;
      total.textContent = money(Number(feeNode.getAttribute("data-prev-fee") || 0) + Number(transport ? transport.value : 0));
    }
    function renderReview() {
      var box = form.querySelector("[data-prev-review]");
      if (!box) return;
      var questions = Array.from(form.querySelectorAll(".scm-prev-question[data-prev-alert]"));
      var unanswered = questions.filter(function (question) {
        return !question.querySelector("input:checked");
      }).length;
      var alerts = questions.filter(function (question) {
        return question.classList.contains("is-alert");
      }).map(function (question) {
        return question.querySelector("span").textContent;
      });
      var found = form.querySelector("[data-prev-found]:checked");
      var damages = found && found.value === "Si" ? form.querySelectorAll("[data-corrective-item]").length : 0;
      var html = "<strong>Resumen antes de guardar</strong><ul>" +
        "<li>Preguntas respondidas: " + (questions.length - unanswered) + " de " + questions.length + (unanswered ? " (" + unanswered + " sin responder)" : "") + "</li>" +
        "<li>Hallazgos que requieren atención: " + alerts.length + "</li>" +
        "<li>Daños registrados: " + (found ? (found.value === "Si" ? damages : "No se encontraron daños") : "Falta responder") + "</li></ul>";
      if (alerts.length) {
        html += "<ul>" + alerts.slice(0, 8).map(function (text) {
          return "<li>" + escHtml(text) + "</li>";
        }).join("") + (alerts.length > 8 ? "<li>…y " + (alerts.length - 8) + " más</li>" : "") + "</ul>";
      }
      box.innerHTML = html;
    }

    form.addEventListener("click", function (event) {
      var goto = event.target.closest("[data-prev-goto]");
      if (goto) {
        event.preventDefault();
        var target = stepIndex(goto.getAttribute("data-prev-goto"));
        // Hacia adelante no se salta un paso con algo obligatorio sin llenar: se revisan el actual y los intermedios.
        for (var stepAt = current; stepAt < target; stepAt++) {
          if (!validateStep(stepAt)) return;
        }
        show(target, true);
        return;
      }
      if (event.target.closest("[data-prev-next]")) {
        event.preventDefault();
        if (validateStep(current)) show(current + 1, true);
        return;
      }
      if (event.target.closest("[data-prev-back]")) {
        event.preventDefault();
        show(current - 1, true);
        return;
      }
      var allOk = event.target.closest("[data-prev-all-ok]");
      if (allOk) {
        event.preventDefault();
        var group = allOk.closest(".scm-prev-group");
        group.querySelectorAll(".scm-prev-question[data-prev-alert]").forEach(function (question) {
          var alert = question.getAttribute("data-prev-alert") || "";
          if (!alert) return;
          var good = question.querySelector('input[type="radio"]:not([value="' + alert + '"])');
          if (good && !question.querySelector("input:checked")) {
            good.checked = true;
            syncQuestion(question);
          }
        });
        helpers.message("Marqué como sin novedad las preguntas pendientes de esta sección. Ajusta las que tengan hallazgos.", false);
        helpers.scheduleSave();
      }
    });
    form.addEventListener("change", function (event) {
      var question = event.target.closest(".scm-prev-question[data-prev-alert]");
      if (question) syncQuestion(question);
      if (event.target.matches("[data-prev-found]")) syncDamages();
      if (event.target.matches("[data-prev-transport]")) syncTotal();
    });
    var extraAfterRestore = form._scmAfterDraftRestore;
    form._scmAfterDraftRestore = function () {
      form.querySelectorAll(".scm-prev-question[data-prev-alert]").forEach(syncQuestion);
      syncDamages();
      syncTotal();
      if (typeof extraAfterRestore === "function") extraAfterRestore();
    };
    form.querySelectorAll(".scm-prev-question[data-prev-alert]").forEach(syncQuestion);
    syncDamages();
    syncTotal();
    show(0, false);
  }

  function openCorrectiveReviewEditor(modal, caseBtn) {
    openDamageReviewEditor(modal, caseBtn, "correctiva");
  }

  function openPreventiveReviewEditor(modal, caseBtn) {
    openDamageReviewEditor(modal, caseBtn, "preventiva");
  }

  function openPreventiveReviewSender(modal, caseBtn) {
    openDamageReviewEditor(modal, caseBtn, "preventiva", {
      operation: "send_form",
      reviewId: (caseBtn.dataset.idRevisionPreventiva || "").trim(),
    });
  }

  function openDamageReviewEditor(modal, caseBtn, kind, initial) {
    var cfg = DAMAGE_REVIEW_KINDS[kind] || DAMAGE_REVIEW_KINDS.correctiva;
    var sub = ensureCaseSubmodal(modal);
    var root = findRootFromNode(caseBtn);
    if (!sub || !root || !caseBtn) return;
    var runtime = parseRuntime(root) || {};
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var busy = false;
    if (title) title.textContent = cfg.label;
    // Más ancho y con su propio diseño (10-review-forms.css).
    sub.classList.add("scm-case-submodal--review");
    setCaseSubmodalMeta(sub, caseBtn);
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
    body.innerHTML =
      '<div class="scm-acta scm-corrective-review"><p role="status">Cargando datos del caso…</p></div>';

    function message(text, error) {
      var target = body.querySelector("[data-corrective-review-message]");
      if (!target) return;
      target.textContent = text || "";
      target.classList.toggle("is-error", !!error);
      target.setAttribute("role", error ? "alert" : "status");
    }

    function request(operation, data) {
      if (busy) return Promise.resolve();
      busy = true;
      data = data || new FormData();
      data.set(
        "action",
        (runtime.actions && runtime.actions[cfg.actionKey]) || cfg.action,
      );
      data.set("nonce", runtime.nonce || "");
      data.set("ticket_pk", caseBtn.dataset.ticketPk || "");
      data.set("operation", operation);
      body.querySelectorAll("button").forEach(function (button) {
        button.disabled = true;
      });
      if (operation === "delete") {
        message("Eliminando " + cfg.lower + "…", false);
      } else if (operation === "edit" || operation === "new" || operation === "send_form") {
        message("Cargando…", false);
      } else if (operation === "send") {
        message("Enviando " + cfg.lower + "…", false);
      } else if (operation === "sign_form") {
        message("Cargando…", false);
      } else if (operation === "sign_send") {
        message("Enviando…", false);
      } else if (operation === "sign_void") {
        message("Anulando el envío…", false);
      } else if (operation !== "read") {
        message("Guardando " + cfg.lower + "…", false);
      }
      return fetch(runtime.ajaxUrl || "api.php", {
        method: "POST",
        body: data,
        credentials: "same-origin",
        headers: { Accept: "application/json" },
      })
        .then(function (response) {
          return response.json();
        })
        .then(function (json) {
          if (!json || !json.success || !json.data)
            throw new Error(
              (json && json.data && json.data.message) ||
                "No se pudo completar la operación.",
            );
          if (operation === "create" || operation === "update") {
            var savedCorrectiveForm = body.querySelector(cfg.formSelector);
            if (
              savedCorrectiveForm &&
              typeof savedCorrectiveForm._scmCorrectiveClearDraft === "function"
            ) {
              savedCorrectiveForm._scmCorrectiveClearDraft();
            }
          }
          body.innerHTML = json.data.html;
          bind();
          if (json.data.message) {
            message(json.data.message, false);
            scmNotify("success", json.data.message, cfg.label);
          }
          if (
            operation === "create" ||
            operation === "update" ||
            operation === "delete" ||
            operation === "send" ||
            operation === "sign_send" ||
            operation === "sign_void"
          ) {
            dispatchCaseActionSaved(root, caseBtn.dataset.ticketPk || "", sub);
          }
        })
        .catch(function (error) {
          if (operation === "create" || operation === "update") {
            var activeCorrectiveForm = body.querySelector(cfg.formSelector);
            if (
              activeCorrectiveForm &&
              typeof activeCorrectiveForm._scmCorrectiveSaveDraft === "function"
            ) {
              activeCorrectiveForm._scmCorrectiveSaveDraft();
            }
          }
          if (!body.querySelector("[data-corrective-review-message]")) {
            body.innerHTML =
              '<div class="scm-acta scm-corrective-review"><p data-corrective-review-message></p><button type="button" class="scm-acta-button" data-corrective-retry>Reintentar</button></div>';
            var retry = body.querySelector("[data-corrective-retry]");
            if (retry)
              retry.addEventListener("click", function () {
                request("read");
              });
          }
          message(
            error.message || "No se pudo guardar la " + cfg.lower + ".",
            true,
          );
          scmNotify(
            "error",
            error.message || "No se pudo guardar la " + cfg.lower + ".",
            cfg.label,
          );
        })
        .finally(function () {
          busy = false;
          body.querySelectorAll("button").forEach(function (button) {
            button.disabled = false;
          });
        });
    }

    function bind() {
      var MAX_SOURCE_BYTES = 25 * 1024 * 1024;

      if (body._scmCorrectiveClickHandler) {
        body.removeEventListener("click", body._scmCorrectiveClickHandler);
      }
      body._scmCorrectiveClickHandler = function (event) {
        if (cfg.newAttr && event.target.closest("[" + cfg.newAttr + "]")) {
          event.preventDefault();
          request("new");
          return;
        }
        var editBtn = event.target.closest("[" + cfg.editAttr + "]");
        if (editBtn && body.contains(editBtn)) {
          event.preventDefault();
          var editData = new FormData();
          editData.set("review_id", editBtn.getAttribute(cfg.editAttr) || "");
          request("edit", editData);
          return;
        }
        // Firma propia (inventario y acta de entrega): anular el envío pendiente, con confirmación y motivo.
        var voidBtn = event.target.closest("[data-esign-void]");
        if (voidBtn && body.contains(voidBtn)) {
          event.preventDefault();
          var voidId = voidBtn.getAttribute("data-esign-void") || "";
          var sendVoid = function (reason) {
            var voidData = new FormData();
            voidData.set("review_id", voidId);
            voidData.set("motivo", reason);
            request("sign_void", voidData);
          };
          if (window.Swal && typeof window.Swal.fire === "function") {
            window.Swal.fire({
              icon: "warning",
              title: "¿Anular el envío a firma?",
              text: "El enlace que recibió quien firma deja de servir. Después lo puedes enviar de nuevo.",
              input: "text",
              inputPlaceholder: "Motivo",
              inputValidator: function (value) {
                return String(value || "").trim().length < 5 ? "Escribe el motivo (mínimo 5 caracteres)." : undefined;
              },
              showCancelButton: true,
              confirmButtonText: "Anular envío",
              cancelButtonText: "Cancelar",
            }).then(function (result) {
              if (result && result.isConfirmed) sendVoid(String(result.value || "").trim());
            });
          } else {
            var reason = window.prompt("Motivo para anular el envío a firma (el enlace deja de servir):", "");
            if (reason && reason.trim().length >= 5) sendVoid(reason.trim());
          }
          return;
        }
        // Firma propia (inventario y acta de entrega): enviar o reenviar a quien recibe.
        var signBtn = event.target.closest("[data-esign-open]");
        if (signBtn && body.contains(signBtn)) {
          event.preventDefault();
          var signData = new FormData();
          signData.set("review_id", signBtn.getAttribute("data-esign-id") || "");
          signData.set("mode", signBtn.getAttribute("data-esign-open") || "send");
          request("sign_form", signData);
          return;
        }
        var signCancel = event.target.closest("[data-esign-cancel]");
        if (signCancel && body.contains(signCancel)) {
          event.preventDefault();
          request("read");
          return;
        }
        var sendBtn = event.target.closest("[data-preventive-send-review]");
        if (sendBtn && body.contains(sendBtn)) {
          event.preventDefault();
          var sendFormData = new FormData();
          sendFormData.set(
            "review_id",
            sendBtn.getAttribute("data-preventive-send-review") || "",
          );
          request("send_form", sendFormData);
          return;
        }
        var sendCancel = event.target.closest("[data-preventive-send-cancel]");
        if (sendCancel && body.contains(sendCancel)) {
          event.preventDefault();
          request("read");
          return;
        }
        var cancelEdit = event.target.closest("[" + cfg.cancelAttr + "]");
        if (cancelEdit && body.contains(cancelEdit)) {
          event.preventDefault();
          request("read");
          return;
        }
        var deleteBtn = event.target.closest("[" + cfg.deleteAttr + "]");
        if (deleteBtn && body.contains(deleteBtn)) {
          event.preventDefault();
          var reviewId = deleteBtn.getAttribute(cfg.deleteAttr) || "";
          function deleteReview() {
            var deleteData = new FormData();
            deleteData.set("review_id", reviewId);
            request("delete", deleteData);
          }
          if (window.Swal && typeof window.Swal.fire === "function") {
            window.Swal.fire({
              icon: "warning",
              title: cfg.deleteTitle ? cfg.deleteTitle + reviewId + "?" : "Eliminar revisión #" + reviewId + "?",
              text: cfg.deleteText ||
                "Esta acción borra el registro de la " +
                cfg.lower +
                " del caso" +
                (kind === "preventiva"
                  ? " y su cobro administrativo pendiente."
                  : ".") +
                (cfg.deleteNote || ""),
              input: "text",
              inputLabel: "Escribe ELIMINAR para confirmar",
              showCancelButton: true,
              confirmButtonText: "Eliminar",
              cancelButtonText: "Cancelar",
              confirmButtonColor: "#b42318",
              inputValidator: function (value) {
                return String(value || "")
                  .trim()
                  .toUpperCase() === "ELIMINAR"
                  ? undefined
                  : "Escribe ELIMINAR para confirmar.";
              },
            }).then(function (result) {
              if (result && result.isConfirmed) deleteReview();
            });
            return;
          }
          if (
            window.confirm(
              "¿Eliminar la revisión #" +
                reviewId +
                "? Esta acción no se puede deshacer.",
            )
          ) {
            var typed =
              window.prompt("Escribe ELIMINAR para confirmar:", "") || "";
            if (typed.trim().toUpperCase() === "ELIMINAR") deleteReview();
          }
        }
      };
      body.addEventListener("click", body._scmCorrectiveClickHandler);

      body
        .querySelectorAll("[data-preventive-send-form]")
        .forEach(bindPreventiveSendForm);

      body.querySelectorAll("[data-esign-form]").forEach(bindSignatureForm);

      Array.from(body.querySelectorAll(cfg.formSelector)).forEach(function (form) {
        if (form._scmCorrectiveBound) return;
        form._scmCorrectiveBound = true;
        if (cfg.customForm) {
          window.ScmInventoryForm.bind(form, { request: request, message: message, runtime: runtime, caseBtn: caseBtn });
          return;
        }

        function filesOf(input) {
          return Array.isArray(input._scmFiles)
            ? input._scmFiles.slice()
            : Array.from(input.files || []);
        }
        function syncInput(input, files) {
          if (typeof DataTransfer === "undefined") return false;
          var transfer = new DataTransfer();
          files.forEach(function (file) {
            transfer.items.add(file);
          });
          input.files = transfer.files;
          input._scmFiles = files.slice();
          return true;
        }
        function totalPhotos(except) {
          return Array.from(
            form.querySelectorAll("[data-corrective-photos]"),
          ).reduce(function (sum, input) {
            return sum + (input === except ? 0 : filesOf(input).length);
          }, form.querySelectorAll("input[name$='[existing_fotos][]']").length);
        }
        function preview(input) {
          (input._scmPreviewUrls || []).forEach(function (url) {
            URL.revokeObjectURL(url);
          });
          input._scmPreviewUrls = [];
          var box = input
            .closest("[data-corrective-item]")
            .querySelector("[data-corrective-photo-preview]");
          box
            .querySelectorAll("[data-corrective-new-photo]")
            .forEach(function (node) {
              node.remove();
            });
          filesOf(input).forEach(function (file, index) {
            var url = URL.createObjectURL(file);
            input._scmPreviewUrls.push(url);
            var fig = document.createElement("figure");
            fig.setAttribute("data-corrective-new-photo", "1");
            fig.innerHTML =
              '<img alt="Evidencia ' +
              (index + 1) +
              '"><figcaption></figcaption><button type="button" class="scm-acta-photo-remove" data-corrective-remove-photo="' +
              index +
              '" aria-label="Quitar foto">×</button>';
            fig.querySelector("img").src = url;
            fig.querySelector("figcaption").textContent =
              file.name +
              " · " +
              Math.max(1, Math.round(file.size / 1024)) +
              " KB";
            box.appendChild(fig);
          });
        }
        function addFiles(input, incoming) {
          var current = filesOf(input);
          var existing = new Set(
            current.map(function (file) {
              return [file.name, file.size, file.type, file.lastModified].join(
                "|",
              );
            }),
          );
          var additions = [];
          for (var i = 0; i < incoming.length; i++) {
            var file = incoming[i];
            if (
              !["image/jpeg", "image/png", "image/webp"].includes(file.type) ||
              file.size > MAX_SOURCE_BYTES
            ) {
              syncInput(input, current);
              message(
                "Usa fotos JPG, PNG o WebP de máximo 25 MB cada una.",
                true,
              );
              scmNotify(
                "error",
                "Usa fotos JPG, PNG o WebP de máximo 25 MB cada una.",
                "Fotos",
              );
              return false;
            }
            var key = [file.name, file.size, file.type, file.lastModified].join(
              "|",
            );
            if (!existing.has(key)) {
              existing.add(key);
              additions.push(file);
            }
          }
          var next = current.concat(additions);
          if (!syncInput(input, next)) {
            message(
              "Tu navegador no permite administrar las fotos seleccionadas. Actualiza Chrome e inténtalo de nuevo.",
              true,
            );
            return false;
          }
          preview(input);
          return true;
        }
        // Compresión compartida y tolerante a fallos en celulares (assets/js/scm-photo-compress.js).
        function compressPhoto(file) {
          return window.ScmPhotoCompress
            ? window.ScmPhotoCompress.compress(file)
            : Promise.resolve(file);
        }
        function compressedFormData() {
          var data = new FormData(form);
          var inputs = Array.from(
            form.querySelectorAll("[data-corrective-photos]"),
          );
          return Promise.all(
            inputs.map(function (input) {
              var name = input.name;
              data.delete(name);
              return Promise.all(filesOf(input).map(compressPhoto)).then(
                function (files) {
                  files.forEach(function (file) {
                    data.append(name, file, file.name);
                  });
                },
              );
            }),
          ).then(function () {
            return data;
          });
        }
        function nextItemIndex() {
          var next = 0;
          form.querySelectorAll("[name^='items[']").forEach(function (field) {
            var match = field.name.match(/^items\[(\d+)\]/);
            if (match) next = Math.max(next, Number(match[1]) + 1);
          });
          return next;
        }
        function normalizeCorrectiveIndice(value) {
          return String(value || "").normalize
            ? String(value || "")
                .normalize("NFD")
                .replace(/[\u0300-\u036f]/g, "")
                .toLowerCase()
            : String(value || "").toLowerCase();
        }
        function areaKeyForCorrectiveIndice(value) {
          var normalized = normalizeCorrectiveIndice(value);
          if (normalized.indexOf("estructurales") !== -1)
            return "area_afectada_2";
          if (normalized.indexOf("otros inconvenientes") !== -1)
            return "area_afectada_3";
          if (normalized.indexOf("servicios publicos") !== -1)
            return "area_afectada_4";
          return "area_afectada_1";
        }
        function syncCorrectiveAreaFields(item) {
          if (!item) return;
          var indice = item.querySelector("[data-corrective-indice]");
          var active = areaKeyForCorrectiveIndice(indice ? indice.value : "");
          item
            .querySelectorAll("[data-corrective-area-group]")
            .forEach(function (group) {
              var isActive =
                group.getAttribute("data-corrective-area-for") === active;
              group.hidden = !isActive;
              group
                .querySelectorAll("[data-corrective-area-field]")
                .forEach(function (field) {
                  field.disabled = !isActive;
                  field.required = isActive;
                });
            });
        }
        function appendCorrectiveItem(focusNewItem) {
          var list = form.querySelector("[data-corrective-review-items]");
          if (!list || !list.firstElementChild || list.children.length >= 30)
            return null;
          var item = list.firstElementChild.cloneNode(true);
          item.querySelector("legend").textContent =
            "Daño #" + (list.children.length + 1);
          var index = nextItemIndex();
          item
            .querySelectorAll("input, select, textarea")
            .forEach(function (field) {
              field.name = field.name
                .replace(/items\[\d+\]/, "items[" + index + "]")
                .replace(
                  /corrective_review_photos_\d+\[\]/,
                  "corrective_review_photos_" + index + "[]",
                );
              if (field.type === "file") {
                field.value = "";
                field._scmFiles = [];
              } else {
                field.value = "";
              }
            });
          item
            .querySelectorAll("[data-corrective-existing-photo]")
            .forEach(function (photo) {
              photo.remove();
            });
          item.querySelector("[data-corrective-photo-preview]").innerHTML = "";
          list.appendChild(item);
          syncCorrectiveAreaFields(item);
          if (focusNewItem) {
            var firstField = item.querySelector(
              "textarea, select, input:not([type='file'])",
            );
            if (firstField) firstField.focus();
          }
          return item;
        }
        function correctiveDraftKey() {
          var reviewField = form.querySelector("[name='review_id']");
          return [
            "scm",
            cfg.draftPrefix,
            window.ScmPanelDrafts.user(),
            caseBtn.dataset.ticketPk || "ticket",
            form.hasAttribute(cfg.editFormAttr)
              ? "edit"
              : "create",
            reviewField ? reviewField.value || "new" : "new",
          ].join(":");
        }
        function correctiveDraftFieldElements(item) {
          return Array.from(
            item.querySelectorAll("input[name], select[name], textarea[name]"),
          ).filter(function (field) {
            if (field.type === "file") return false;
            if (/\[existing_fotos\]\[\]$/.test(field.name)) return false;
            return true;
          });
        }
        function correctiveDraftFields(item) {
          return correctiveDraftFieldElements(item).map(function (field) {
            return {
              name: field.name,
              value:
                field.type === "checkbox" || field.type === "radio"
                  ? !!field.checked
                  : field.value || "",
              checked:
                field.type === "checkbox" || field.type === "radio"
                  ? !!field.checked
                  : undefined,
            };
          });
        }
        var originalCorrectivePhotos=new Map();
        form.querySelectorAll('[data-corrective-existing-photo]').forEach(function(photo){var field=photo.querySelector('input');if(field)originalCorrectivePhotos.set(field.value,photo.cloneNode(true));});
        var correctiveDraftState;
        function saveCorrectiveDraft() { return correctiveDraftState ? correctiveDraftState.save() : Promise.resolve(); }
        function clearCorrectiveDraft() { window.clearTimeout(correctiveDraftTimer); return correctiveDraftState.clear(); }
        function outsideDraftFieldElements() {
          return Array.from(
            form.querySelectorAll("input[name], select[name], textarea[name]"),
          ).filter(function (field) {
            return (
              field.type !== "file" &&
              field.type !== "hidden" &&
              !field.closest("[data-corrective-item]")
            );
          });
        }
        function correctiveDraftPayload() {
          return {extra:typeof form._scmDraftExtra==="function"?form._scmDraftExtra():null, outside:outsideDraftFieldElements().map(function(field){return {name:field.name,value:field.value||"",checked:field.type==="checkbox"||field.type==="radio"?!!field.checked:undefined};}), items:Array.from(form.querySelectorAll('[data-corrective-item]')).map(function(item){
            var input=item.querySelector('[data-corrective-photos]');
            return {fields:correctiveDraftFields(item), photos:window.ScmPanelDrafts.pack(filesOf(input)), kept:Array.from(item.querySelectorAll('[data-corrective-existing-photo] input')).map(function(field){return field.value;})};
          })};
        }
        function setCorrectiveDraftField(field, entry) {
          if (!field || !entry) return;
          if (field.type === "checkbox" || field.type === "radio") {
            field.checked = !!entry.checked;
          } else {
            field.value = entry.value == null ? "" : String(entry.value);
          }
        }
        function restoreCorrectiveDraft(payload) {
          if (payload.extra && typeof form._scmBeforeDraftRestore === "function") form._scmBeforeDraftRestore(payload.extra);
          var outsideEntries = Array.isArray(payload.outside) ? payload.outside : [];
          outsideDraftFieldElements().forEach(function (field, fieldIndex) {
            var entry = outsideEntries[fieldIndex];
            if (entry && entry.name === field.name) setCorrectiveDraftField(field, entry);
          });
          var list = form.querySelector("[data-corrective-review-items]");
          if (list) {
            while (
              list.children.length < payload.items.length &&
              list.children.length < 30
            )
              appendCorrectiveItem(false);
            while (
              list.children.length > payload.items.length &&
              list.children.length > 1
            )
              list.lastElementChild.remove();
          }
          Array.from(form.querySelectorAll("[data-corrective-item]")).forEach(
            function (item, itemIndex) {
              var saved = payload.items[itemIndex] || {};
              var entries = saved.fields || [];
              correctiveDraftFieldElements(item).forEach(
                function (field, fieldIndex) {
                  setCorrectiveDraftField(field, entries[fieldIndex]);
                },
              );
              item.querySelectorAll('[data-corrective-existing-photo]').forEach(function(photo){photo.remove();});
              (saved.kept||[]).forEach(function(ref){var original=originalCorrectivePhotos.get(ref);if(original){var photo=original.cloneNode(true);photo.querySelector('input').name='items['+itemIndex+'][existing_fotos][]';item.querySelector('[data-corrective-photo-preview]').appendChild(photo);}});
              var input=item.querySelector('[data-corrective-photos]');
              syncInput(input,window.ScmPanelDrafts.unpack(saved.photos));preview(input);
              syncCorrectiveAreaFields(item);
            },
          );
          message(
            payload._fromServer ? "Restauré el borrador de este caso guardado en otro equipo. Las fotos no viajan entre equipos: agrégalas de nuevo." : "Restauré el borrador de este caso, incluidas las fotos de la " + cfg.lower + ".",
            false,
          );
          if (typeof form._scmAfterDraftRestore === "function") form._scmAfterDraftRestore();
        }
        var correctiveDraftTimer = null;
        function scheduleCorrectiveDraftSave() {
          window.clearTimeout(correctiveDraftTimer);
          correctiveDraftTimer = window.setTimeout(saveCorrectiveDraft, 250);
        }
        form._scmCorrectiveSaveDraft = saveCorrectiveDraft;
        form._scmCorrectiveClearDraft = clearCorrectiveDraft;

        form.addEventListener("click", function (event) {
          var removePhoto = event.target.closest(
            "[data-corrective-remove-photo]",
          );
          if (removePhoto) {
            var item = removePhoto.closest("[data-corrective-item]");
            var input = item.querySelector("[data-corrective-photos]");
            var files = filesOf(input);
            files.splice(Number(removePhoto.dataset.correctiveRemovePhoto), 1);
            if (syncInput(input, files)) preview(input);
            scheduleCorrectiveDraftSave();
            return;
          }
          var removeExistingPhoto = event.target.closest(
            "[data-corrective-remove-existing-photo]",
          );
          if (removeExistingPhoto) {
            removeExistingPhoto
              .closest("[data-corrective-existing-photo]")
              .remove();
            scheduleCorrectiveDraftSave();
            return;
          }
          var removeItem = event.target.closest(
            "[data-corrective-remove-item]",
          );
          if (removeItem) {
            if (form.querySelectorAll("[data-corrective-item]").length <= 1) {
              message("Debes conservar al menos un daño.", true);
              return;
            }
            removeItem.closest("[data-corrective-item]").remove();
            scheduleCorrectiveDraftSave();
          }
        });
        var addItem = form.querySelector("[data-corrective-add-item]");
        if (addItem)
          addItem.addEventListener("click", function () {
            var list = form.querySelector("[data-corrective-review-items]");
            if (list.children.length >= 30) {
              message("La revisión admite máximo 30 daños.", true);
              return;
            }
            appendCorrectiveItem(true);
            scheduleCorrectiveDraftSave();
          });
        form.addEventListener("change", function (event) {
          if (event.target.matches("[data-corrective-indice]"))
            syncCorrectiveAreaFields(
              event.target.closest("[data-corrective-item]"),
            );
          if (event.target.matches("[data-corrective-photos]"))
            addFiles(event.target, Array.from(event.target.files || []));
          scheduleCorrectiveDraftSave();
        });
        form.addEventListener("input", function () {
          scheduleCorrectiveDraftSave();
        });
        form
          .querySelectorAll("[data-corrective-item]")
          .forEach(syncCorrectiveAreaFields);
        if (cfg.extras) cfg.extras(form, {
          message: message,
          scheduleSave: scheduleCorrectiveDraftSave,
          runtime: runtime,
        });
        if (cfg.wizard) bindPreventiveWizard(form, {
          message: message,
          syncAreas: syncCorrectiveAreaFields,
          scheduleSave: scheduleCorrectiveDraftSave,
        });
        correctiveDraftState=window.ScmPanelDrafts.bind(form,correctiveDraftKey(),{
          revision:form.getAttribute(cfg.versionAttr)||'',snapshot:correctiveDraftPayload,restore:restoreCorrectiveDraft
        });
        form.addEventListener("submit", function (event) {
          event.preventDefault();
          if (cfg.wizard && typeof form._scmPrevValidateAll === "function" && !form._scmPrevValidateAll()) {
            saveCorrectiveDraft();
            return;
          }
          saveCorrectiveDraft();
          message("Comprimiendo fotos antes de guardar…", false);
          var operation = form.hasAttribute(cfg.editFormAttr)
            ? "update"
            : "create";
          compressedFormData()
            .then(function (data) {
              request(operation, data);
            })
            .catch(function (error) {
              saveCorrectiveDraft();
              message(
                error.message || "No se pudieron preparar las fotos.",
                true,
              );
              scmNotify(
                "error",
                error.message || "No se pudieron preparar las fotos.",
                "Fotos",
              );
            });
        });
      });
    }

    // Quien firma el inventario o el acta de entrega (firma propia con enlace y código). Pide confirmación antes de enviar o reenviar.
    function bindSignatureForm(form) {
      if (form._scmSignBound) return;
      form._scmSignBound = true;
      // Al cambiar «Quien firma» se llenan los datos del arrendatario o del delegado (y se recupera lo que ya escribieron).
      var signerKeys = ["nombre", "documento", "correo", "celular"];
      var signerMemo = {};
      function signerData(attr) {
        try {
          return JSON.parse(form.getAttribute(attr) || "{}") || {};
        } catch (error) {
          return {};
        }
      }
      var currentRole = (form.querySelector("[name=firmante_rol]:checked") || {}).value || "";
      form.querySelectorAll("[name=firmante_rol]").forEach(function (radio) {
        radio.addEventListener("change", function () {
          if (!radio.checked || radio.value === currentRole) return;
          var saved = {};
          signerKeys.forEach(function (key) {
            var input = form.querySelector("[name=firmante_" + key + "]");
            saved[key] = input ? input.value : "";
          });
          signerMemo[currentRole] = saved;
          currentRole = radio.value;
          var next = signerMemo[currentRole] || signerData(/DELEGADO/.test(currentRole) ? "data-esign-delegate" : "data-esign-tenant");
          signerKeys.forEach(function (key) {
            var input = form.querySelector("[name=firmante_" + key + "]");
            if (input) input.value = next[key] || "";
          });
          var first = form.querySelector("[name=firmante_nombre]");
          if (first && !first.value) first.focus();
        });
      });
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        var name = form.querySelector("[name=firmante_nombre]");
        var mail = form.querySelector("[name=firmante_correo]");
        var phone = form.querySelector("[name=firmante_celular]");
        if (!name || !String(name.value || "").trim()) {
          message("Escribe el nombre de quien firma.", true);
          if (name) name.focus();
          return;
        }
        var docField = form.querySelector("[name=firmante_documento]");
        if (!docField || String(docField.value || "").replace(/\D/g, "").length < 4) {
          message("Escribe el número de documento de quien firma: lo necesita para firmar.", true);
          if (docField) docField.focus();
          return;
        }
        if (!String((mail && mail.value) || "").trim() && !String((phone && phone.value) || "").trim()) {
          message("Quien firma necesita correo o celular.", true);
          if (mail) mail.focus();
          return;
        }
        if (!form.querySelector("[name='canales[]']:checked")) {
          message("Elige cómo le llega el enlace (correo o WhatsApp).", true);
          return;
        }
        var operation = form.getAttribute("data-esign-operation") || "sign_send";
        var mode = form.getAttribute("data-esign-mode") || "send";
        function go() {
          request(operation, new FormData(form));
        }
        if (!window.Swal || typeof window.Swal.fire !== "function") {
          if (window.confirm("¿Enviar a firma a " + name.value.trim() + "?")) go();
          return;
        }
        window.Swal.fire({
          icon: "question",
          title: mode === "resend" ? "¿Reenviar a firma?" : "¿Enviar a firma?",
          text:
            "Le llega a " +
            name.value.trim() +
            (mail && mail.value.trim() ? " (" + mail.value.trim() + ")" : "") +
            " un enlace personal para revisar y firmar." +
            (mode === "resend" ? " El enlace anterior deja de servir." : ""),
          showCancelButton: true,
          confirmButtonText: mode === "resend" ? "Reenviar" : "Enviar",
          cancelButtonText: "Cancelar",
        }).then(function (result) {
          if (result && result.isConfirmed) go();
        });
      });
    }

    // Envío del informe al propietario y arrendatario (formulario "Enviar revisión preventiva").
    function bindPreventiveSendForm(form) {
      if (form._scmSendBound) return;
      form._scmSendBound = true;
      function syncQuestion(question) {
        var checked = question.querySelector("input:checked");
        var alert = question.getAttribute("data-prev-alert") || "";
        question.classList.toggle(
          "is-alert",
          !!checked && alert !== "" && checked.value === alert,
        );
        question.classList.toggle(
          "is-ok",
          !!checked && alert !== "" && checked.value !== alert,
        );
      }
      form
        .querySelectorAll(".scm-prev-question[data-prev-alert]")
        .forEach(syncQuestion);
      form.addEventListener("change", function (event) {
        var question = event.target.closest(
          ".scm-prev-question[data-prev-alert]",
        );
        if (question) syncQuestion(question);
      });
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        var close = form.querySelector('input[name="cerrar_ticket"]:checked');
        if (!close) {
          var first = form.querySelector('input[name="cerrar_ticket"]');
          if (first) {
            first.scrollIntoView({ block: "center", behavior: "smooth" });
            first.focus({ preventScroll: true });
          }
          message("Indica si se cierra el caso con el envío.", true);
          return;
        }
        var reviewId = form.getAttribute("data-review-id") || "";
        var notified = Array.from(
          form.querySelectorAll('input[name="notify[]"]:checked'),
        ).map(function (input) {
          return input.value;
        });
        var text =
          (notified.length
            ? "Se enviará el informe a: " + notified.join(" y ") + "."
            : "No se enviará correo al propietario ni al arrendatario.") +
          (close.value === "Si" ? " El caso quedará cerrado." : "");
        function send() {
          request("send", new FormData(form));
        }
        if (window.Swal && typeof window.Swal.fire === "function") {
          window.Swal.fire({
            icon: "question",
            title: "¿Enviar la revisión preventiva #" + reviewId + "?",
            text: text,
            showCancelButton: true,
            confirmButtonText: "Enviar",
            cancelButtonText: "Cancelar",
          }).then(function (result) {
            if (result && result.isConfirmed) send();
          });
          return;
        }
        if (
          window.confirm(
            "¿Enviar la revisión preventiva #" + reviewId + "? " + text,
          )
        )
          send();
      });
    }

    if (initial && initial.operation) {
      var initialData = new FormData();
      if (initial.reviewId) initialData.set("review_id", initial.reviewId);
      request(initial.operation, initialData);
    } else {
      request("read");
    }
  }

  function openTicketResponseEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    var isPublicPqr = (caseBtn.dataset.caseKind || "") === "public-pqr";
    var isPreventiva = !isPublicPqr && caseNeedsPreventivaNoAccessNotice(caseBtn);
    var noAccessCount = Math.max(
      0,
      parseInt(caseBtn.dataset.preventivaNoAccessCount || "0", 10) || 0,
    );
    var nextNoAccessCount = noAccessCount + 1;
    if (title)
      title.textContent = isPublicPqr
        ? "Responder solicitud"
        : "Responder caso";
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      sub.classList.add(
        "scm-case-submodal--workflow",
        "scm-case-submodal--reply",
      );
      var replyNotifyTargets = renderNotifyTargets(
        isPublicPqr ? ["arrendatario", "propietario"] : [],
      ).replace(
        'class="scm-notify-targets"',
        'class="scm-notify-targets scm-workflow-email-targets"',
      );
      body.innerHTML =
        '<form class="scm-ticket-response-form scm-transfer-form-modern scm-workflow-form-modern" method="post" enctype="multipart/form-data" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        renderCaseWorkflowMeta(caseBtn, modal) +
        '<label class="scm-seg-field scm-transfer-field"><span>Estado administrativo</span><select name="estado_administrativo">' +
        '<option value="__keep__">Sin cambio</option><option value="Nuevo">Nuevo</option><option value="En espera de respuesta">En espera de respuesta</option><option value="Por inspeccionar">Por inspeccionar</option><option value="Inspeccionado">Inspeccionado</option><option value="Cotizado">Cotizado</option><option value="En ejecucion">En ejecucion</option><option value="Finalizado">Finalizado</option><option value="Trasladado">Trasladado</option><option value="Entregado">Entregado</option><option value="Recibido">Recibido</option><option value="Desistido">Desistido</option>' +
        "</select></label>" +
        '<label class="scm-seg-field scm-transfer-field"><span>Respuesta <em>*</em></span><textarea name="respuesta" rows="7" required placeholder="Escribe la respuesta que se enviara al solicitante..."></textarea></label>' +
        (isPreventiva
          ? '<section class="scm-preventiva-no-access-box" data-scm-preventiva-no-access-box><div><strong>Comunicaci&oacute;n / Acta preventiva por no autorizaci&oacute;n</strong><span>Este caso lleva <b>' +
            escHtml(String(noAccessCount)) +
            "</b> comunicaci&oacute;n" +
            (noAccessCount === 1 ? "" : "es") +
            " registrada" +
            (noAccessCount === 1 ? "" : "s") +
            ". Si marcas esta opci&oacute;n se generar&aacute; la constancia oficial con membrete <b>#" +
            escHtml(String(nextNoAccessCount)) +
            '</b>, se anexar&aacute; al caso y se enviar&aacute; por correo al arrendatario.</span></div><label class="scm-seg-check scm-preventiva-no-access-check"><input type="checkbox" name="generar_acta_no_acceso_preventiva" value="1"> Crear y enviar comunicaci&oacute;n / acta de no autorizaci&oacute;n de revisi&oacute;n preventiva (#' +
            escHtml(String(nextNoAccessCount)) +
            ")</label></section>"
          : "") +
        renderCotizacionInlineFields(
          !isPublicPqr && caseHasCotizacion(caseBtn),
          caseBtn.dataset.cotizacionId || "",
        ) +
        '<label class="scm-seg-field scm-transfer-field"><span>Imagenes <em>Opcional</em></span><input type="file" name="imagen[]" accept="image/jpeg,image/png,image/gif,image/webp,image/bmp,image/heic,image/heif,image/tiff" multiple></label>' +
        renderPasteEvidenceBox("imagen[]") +
        renderTicketDocumentFields() +
        replyNotifyTargets +
        '<div class="scm-seg-actions"><span class="scm-seg-msg" aria-live="polite"></span><label class="scm-seg-check scm-workflow-close-check"><input type="checkbox" name="cerrar_ticket" value="1"> Cerrar al responder</label><button type="button" class="scm-btn-secondary" data-scm-case-submodal-cancel>Cancelar</button><button type="submit" class="scm-btn-primary"><span class="material-symbols-outlined">send</span> Publicar y enviar correo</button></div>' +
        "</form>";
      prependCaseLocationPanel(body, caseBtn, modal);
      initCotizacionResponseFields(body);
      initPreventivaNoAccessBox(body);
      var responseCancelBtn = body.querySelector(
        "[data-scm-case-submodal-cancel]",
      );
      if (responseCancelBtn) {
        responseCancelBtn.addEventListener("click", function () {
          closeCaseSubmodal(modal);
        });
      }
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openCotizacionResponseEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    if (title) title.textContent = "Responder cotizacion";
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      sub.classList.add(
        "scm-case-submodal--workflow",
        "scm-case-submodal--quote",
      );
      var quoteNotifyTargets = '<p class="scm-seg-intro">La respuesta se notificará por correo y WhatsApp al creador de la cotización y a los funcionarios configurados en Notificaciones internas → Respuesta de cotización.</p>';
      var cotizacionMeta = caseBtn.dataset.cotizacionId
        ? [
            '<span><span class="material-symbols-outlined">receipt_long</span><b>Cotizaci&oacute;n</b> #' +
              escHtml(caseBtn.dataset.cotizacionId || "") +
              "</span>",
          ]
        : [];
      body.innerHTML =
        '<form class="scm-cotizacion-response-form scm-transfer-form-modern scm-workflow-form-modern" method="post" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        '<input type="hidden" name="id_cotizacion" value="' +
        escHtml(caseBtn.dataset.cotizacionId || "") +
        '">' +
        renderCaseWorkflowMeta(caseBtn, modal, cotizacionMeta) +
        '<section class="scm-cotizacion-response-inline" data-scm-cotizacion-response-fields>' +
        '<label class="scm-seg-field scm-transfer-field"><span>Respuesta <em>*</em></span><select name="estado" required><option value="">Elige una respuesta</option><option value="Aprobada">Aprobada</option><option value="Desaprobada">Desaprobada</option></select></label>' +
        '<label class="scm-seg-field scm-transfer-field scm-cotizacion-motivo" style="display:none;"><span>Motivo</span><select name="motivo"><option value="">Elige un motivo</option><option value="Por costo">Por costo</option><option value="Ejecucción por cuenta propia">Ejecucción por cuenta propia</option></select></label>' +
        '<label class="scm-seg-field scm-transfer-field scm-cotizacion-financiacion" style="display:none;"><span>Financiacion</span><select name="financiacion"><option value="">No aplica / sin respuesta</option><option value="Si">Si</option><option value="No">No</option></select></label>' +
        '<label class="scm-seg-field scm-transfer-field"><span>Observaciones</span><textarea name="observacion" rows="6" placeholder="Ninguna">Ninguna</textarea></label>' +
        "</section>" +
        quoteNotifyTargets +
        '<div class="scm-seg-actions"><button type="button" class="scm-btn-secondary" data-scm-case-submodal-cancel>Cancelar</button><button type="submit" class="scm-btn-primary"><span class="material-symbols-outlined">receipt_long</span> Guardar respuesta</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
        "</form>";
      prependCaseLocationPanel(body, caseBtn, modal);
      initCotizacionResponseFields(body);
      var quoteCancelBtn = body.querySelector(
        "[data-scm-case-submodal-cancel]",
      );
      if (quoteCancelBtn) {
        quoteCancelBtn.addEventListener("click", function () {
          closeCaseSubmodal(modal);
        });
      }
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openRepairFollowupNoticeEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = String(
      caseBtn.dataset.ticketPk || caseBtn.dataset.ticket || "",
    ).trim();
    var cotizacionId = String(caseBtn.dataset.cotizacionId || "").trim();
    var elapsedDays = String(caseBtn.dataset.cotDiasCalendario || "").trim();
    if (title) title.textContent = "Seguimiento de reparaciones";
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML =
        '<form class="scm-repair-followup-form" method="post" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        '<input type="hidden" name="id_cotizacion" value="' +
        escHtml(cotizacionId) +
        '">' +
        '<section class="scm-preventiva-no-access-box"><div><strong>Generar acta/carta de seguimiento</strong><span>Se crear&aacute; la comunicaci&oacute;n con membrete para la cotizaci&oacute;n <b>#' +
        escHtml(cotizacionId || "-") +
        "</b>, se anexar&aacute; al caso y se enviar&aacute; por correo y WhatsApp al destinatario de la cotizaci&oacute;n. D&iacute;as calendario sin respuesta: <b>" +
        escHtml(elapsedDays || "-") +
        "</b>.</span></div></section>" +
        '<div class="scm-seg-actions"><button type="submit" class="scm-btn-primary">Generar, guardar y enviar</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
        "</form>";
      prependCaseLocationPanel(body, caseBtn, modal);
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  var scmCalendarCategoriesCache = null;

  function calendarApiBase(root) {
    var runtime = root ? parseRuntime(root) || {} : {};
    var config = runtime.config || {};
    // API propia del calendario (public/calendar-api.php): exige sesión y el nonce del panel.
    return String(
      config.calendar_api_url ||
        String(runtime.baseUrl || "").replace(/\/+$/, "") + "/calendar-api.php?action=",
    );
  }

  function calendarApiRequest(root, action, payload) {
    var options = {
      method: payload ? "POST" : "GET",
      credentials: "same-origin",
      headers: { "X-SCM-Nonce": ((root ? parseRuntime(root) : null) || {}).nonce || "" },
    };
    if (payload) {
      options.headers["Content-Type"] = "application/json";
      options.body = JSON.stringify(payload);
    }
    return fetch(
      calendarApiBase(root) + encodeURIComponent(action),
      options,
    ).then(function (response) {
      return response.json();
    });
  }

  function isCalendarOverdueBlock(json) {
    if (!json || json.success) return false;
    if (json.data && json.data.bloqueado_vencidos) return true;
    return /vencidos sin realizar/i.test(String(json.message || ""));
  }

  function confirmCalendarOverdueOverride(json) {
    var count = Number((json && json.data && json.data.cantidad) || 0);
    // El servidor nombra los eventos que bloquean (sin realizar y terminados hace más de 2 días).
    var serverMessage = String((json && json.message) || "").trim();
    var text =
      (serverMessage ||
        (count > 0
          ? "El funcionario tiene " + count + " evento(s) vencido(s) sin realizar."
          : "El funcionario tiene eventos vencidos sin realizar.")) +
      " ¿Deseas crear la cita de todas formas? Quedará registrado el bloqueo.";
    if (!window.Swal || typeof window.Swal.fire !== "function") {
      return Promise.resolve(window.confirm(text));
    }
    return window.Swal.fire({
      icon: "warning",
      title: "Eventos vencidos pendientes",
      text: text,
      showCancelButton: true,
      confirmButtonText: "Crear de todas formas",
      cancelButtonText: "Cancelar",
      confirmButtonColor: "#f59e0b",
      reverseButtons: true,
    }).then(function (result) {
      return !!(result && result.isConfirmed);
    });
  }

  function loadCalendarCategories(root) {
    if (scmCalendarCategoriesCache) {
      return Promise.resolve(scmCalendarCategoriesCache);
    }
    return calendarApiRequest(root, "listar_categorias").then(function (json) {
      if (!json || !json.success || !Array.isArray(json.data)) {
        throw new Error(
          (json && json.message) || "No se pudieron cargar categorias.",
        );
      }
      scmCalendarCategoriesCache = json.data;
      return scmCalendarCategoriesCache;
    });
  }

  function normalizeCalendarText(value) {
    return String(value || "")
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .toLowerCase();
  }

  function calendarCategoryLabel(row) {
    return String(
      (row &&
        (row.nombre ||
          row.categoria ||
          row.name ||
          row.id ||
          row._ID ||
          row.id_categoria)) ||
        "",
    ).trim();
  }

  function isAdministrativeCalendarCategory(row) {
    var name = normalizeCalendarText(calendarCategoryLabel(row));
    if (!name) return false;
    var commercialTerms = [
      "comercial",
      "captacion",
      "captado",
      "recaptado",
      "prospect",
      "mostrando",
      "contactado",
      "entregado",
      "por publicar",
      "publicar",
      "en cierre",
      "en busqueda",
      "venta",
      "banco",
      "aseguradora",
    ];
    if (
      commercialTerms.some(function (term) {
        return name.indexOf(term) !== -1;
      })
    )
      return false;
    var adminTerms = [
      "administr",
      "preventiva",
      "correctiva",
      "revision",
      "mantenimiento",
      "servicio",
      "cita",
      "inspeccion",
      "contrato",
      "inmueble",
      "pendiente",
      "visita",
      "recibo",
    ];
    return adminTerms.some(function (term) {
      return name.indexOf(term) !== -1;
    });
  }

  function administrativeCalendarCategories(rows, root) {
    rows = Array.isArray(rows) ? rows : [];
    // Categorías visibles en Configuración → Categorías del calendario; sin configurar se usa el filtro por nombre.
    var runtime = root ? parseRuntime(root) || {} : {};
    var allowed = Array.isArray(runtime.calendarCategoryIds) ? runtime.calendarCategoryIds.map(String) : [];
    if (allowed.length) {
      return rows.filter(function (row) {
        return allowed.indexOf(String(row.id || row._ID || row.id_categoria || "").trim()) !== -1;
      });
    }
    var filtered = rows.filter(isAdministrativeCalendarCategory);
    return filtered.length ? filtered : rows;
  }

  function selectedCalendarCategoryName(select) {
    if (!select || select.selectedIndex < 0) return "";
    var option = select.options[select.selectedIndex];
    return option ? String(option.textContent || "").trim() : "";
  }

  function cleanCalendarContractLabel(value) {
    return String(value || "")
      .replace(/^#+\s*/, "")
      .trim();
  }

  function buildCaseCalendarTitle(categoryName, contractLabel, ticketPk) {
    categoryName = String(categoryName || "Actividad").trim();
    var contract = cleanCalendarContractLabel(contractLabel);
    if (contract && contract !== "-")
      return "Contrato #" + contract + " - " + categoryName;
    return "Caso #" + String(ticketPk || "").trim() + " - " + categoryName;
  }

  function formatCalendarDateForMessage(value) {
    var parts = String(value || "").split("-");
    if (parts.length !== 3) return value || "";
    return parts[2] + "/" + parts[1] + "/" + parts[0];
  }

  function formatCalendarTimeForMessage(value) {
    var pieces = String(value || "").split(":");
    var hour = parseInt(pieces[0] || "0", 10);
    var minute = pieces[1] || "00";
    if (Number.isNaN(hour)) return value || "";
    var suffix = hour >= 12 ? "p. m." : "a. m.";
    var displayHour = hour % 12 || 12;
    return String(displayHour).padStart(2, "0") + ":" + minute + " " + suffix;
  }

  function buildCaseCalendarDescription(
    categoryName,
    dateValue,
    startValue,
    endValue,
    asunto,
  ) {
    if (!categoryName || !dateValue || !startValue || !endValue)
      return String(asunto || "").trim();
    return (
      "Por medio de la presente, le confirmo que he dispuesto de un espacio con el propósito de reunirnos, ya sea de forma presencial o por medios virtuales, a fin de atender cualquier inquietud o asunto pendiente.\n\nEn cumplimiento de " +
      categoryName +
      ", se ha programado una visita y/o reunión, la cual ha quedado agendada para el día " +
      formatCalendarDateForMessage(dateValue) +
      ", de " +
      formatCalendarTimeForMessage(startValue) +
      " a " +
      formatCalendarTimeForMessage(endValue) +
      ". En caso de no ser posible contar con su atención en la fecha indicada, le agradecemos nos lo comunique por este mismo medio con al menos 3 horas de antelación." +
      (asunto && asunto !== "-" ? "\n\nCaso: " + asunto : "")
    );
  }

  function buildCaseCalendarRescheduleDescription(
    title,
    dateValue,
    startValue,
    endValue,
    observation,
  ) {
    if (!title || !dateValue || !startValue || !endValue) return "";
    return (
      "Por medio de la presente, se informa que la cita " +
      title +
      " fue reprogramada para el día " +
      formatCalendarDateForMessage(dateValue) +
      ", de " +
      formatCalendarTimeForMessage(startValue) +
      " a " +
      formatCalendarTimeForMessage(endValue) +
      "." +
      (observation ? "\n\nMotivo: " + observation : "")
    );
  }

  function validateCalendarCaseEventTimes(dateValue, startValue, endValue) {
    if (!dateValue || !startValue || !endValue)
      return "Debes ingresar fecha, hora de inicio y hora de fin.";
    var start = new Date(dateValue + "T" + startValue);
    var end = new Date(dateValue + "T" + endValue);
    var now = new Date();
    if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime()))
      return "Debes ingresar fechas y horas válidas.";
    if (end < start)
      return "La hora de finalización no puede ser menor que la hora de inicio.";
    var startDay = new Date(
      start.getFullYear(),
      start.getMonth(),
      start.getDate(),
    );
    var today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    if (startDay < today) return "No puedes seleccionar una fecha pasada.";
    if (end < now)
      return "No puedes seleccionar una hora de finalización pasada.";
    var startHour = start.getHours() + start.getMinutes() / 60;
    var endHour = end.getHours() + end.getMinutes() / 60;
    if (startHour < 8 || startHour > 21)
      return "La hora de inicio debe estar entre las 8:00 a. m. y las 9:00 p. m.";
    if (endHour < 8 || endHour > 21)
      return "La hora de finalización debe estar entre las 8:00 a. m. y las 9:00 p. m.";
    return "";
  }

  function calendarAllowedEmployeeIds(root) {
    var runtime = root ? parseRuntime(root) || {} : {};
    var config = runtime.config || {};
    var ids = Array.isArray(config.calendar_allowed_employee_ids)
      ? config.calendar_allowed_employee_ids
      : [];
    return ids
      .map(function (id) {
        return String(id || "").trim();
      })
      .filter(Boolean);
  }

  function isCalendarEmployeeAllowed(root, employeeId) {
    var ids = calendarAllowedEmployeeIds(root);
    employeeId = String(employeeId || "").trim();
    return !ids.length || (employeeId !== "" && ids.indexOf(employeeId) !== -1);
  }

  function calendarDateKey(date) {
    return (
      date.getFullYear() +
      "-" +
      String(date.getMonth() + 1).padStart(2, "0") +
      "-" +
      String(date.getDate()).padStart(2, "0")
    );
  }

  function calendarCurrentMonthRange() {
    var now = new Date();
    var first = new Date(now.getFullYear(), now.getMonth(), 1);
    var last = new Date(now.getFullYear(), now.getMonth() + 1, 0);
    return { from: calendarDateKey(first), to: calendarDateKey(last) };
  }

  function formatCalendarDateTime(value) {
    var raw = String(value || "").replace("T", " ");
    if (!raw) return "-";
    return raw.replace(
      /^(\d{4})-(\d{2})-(\d{2})\s+(\d{2}:\d{2}).*$/,
      "$3/$2/$1 $4",
    );
  }

  function calendarDatePartFromDateTime(value) {
    return String(value || "")
      .replace("T", " ")
      .slice(0, 10);
  }

  function calendarTimePartFromDateTime(value) {
    var match = String(value || "")
      .replace("T", " ")
      .match(/\s(\d{2}:\d{2})/);
    return match ? match[1] : "";
  }

  function extractCalendarRows(payload) {
    if (Array.isArray(payload)) return payload;
    if (!payload) return [];
    if (Array.isArray(payload.data)) return payload.data;
    if (payload.data && Array.isArray(payload.data.data))
      return payload.data.data;
    if (payload.data && Array.isArray(payload.data.eventos))
      return payload.data.eventos;
    if (Array.isArray(payload.eventos)) return payload.eventos;
    if (Array.isArray(payload.rows)) return payload.rows;
    return [];
  }

  var scmCaseHolidayCache = {};

  function addCalendarDays(date, amount) {
    var next = new Date(date.getTime());
    next.setDate(next.getDate() + amount);
    return next;
  }

  function nextCalendarMonday(date) {
    var next = new Date(date.getFullYear(), date.getMonth(), date.getDate());
    var diff = (8 - next.getDay()) % 7;
    return addCalendarDays(next, diff);
  }

  function calendarEasterDate(year) {
    var a = year % 19;
    var b = Math.floor(year / 100);
    var c = year % 100;
    var d = Math.floor(b / 4);
    var e = b % 4;
    var f = Math.floor((b + 8) / 25);
    var g = Math.floor((b - f + 1) / 3);
    var h = (19 * a + b - d - g + 15) % 30;
    var i = Math.floor(c / 4);
    var k = c % 4;
    var l = (32 + 2 * e + 2 * i - h - k) % 7;
    var m = Math.floor((a + 11 * h + 22 * l) / 451);
    var month = Math.floor((h + l - 7 * m + 114) / 31);
    var day = ((h + l - 7 * m + 114) % 31) + 1;
    return new Date(year, month - 1, day);
  }

  function addCaseHoliday(map, date, label) {
    map[calendarDateKey(date)] = label;
  }

  function caseCalendarHolidays(year) {
    if (scmCaseHolidayCache[year]) return scmCaseHolidayCache[year];
    var map = {};
    addCaseHoliday(map, new Date(year, 0, 1), "Año Nuevo");
    addCaseHoliday(
      map,
      nextCalendarMonday(new Date(year, 0, 6)),
      "Reyes Magos",
    );
    addCaseHoliday(map, nextCalendarMonday(new Date(year, 2, 19)), "San José");
    addCaseHoliday(map, new Date(year, 4, 1), "Día del Trabajo");
    addCaseHoliday(map, new Date(year, 6, 20), "Independencia");
    addCaseHoliday(map, new Date(year, 7, 7), "Batalla de Boyacá");
    addCaseHoliday(map, nextCalendarMonday(new Date(year, 7, 15)), "Asunción");
    addCaseHoliday(
      map,
      nextCalendarMonday(new Date(year, 9, 12)),
      "Día de la Raza",
    );
    addCaseHoliday(
      map,
      nextCalendarMonday(new Date(year, 10, 1)),
      "Todos los Santos",
    );
    addCaseHoliday(
      map,
      nextCalendarMonday(new Date(year, 10, 11)),
      "Independencia de Cartagena",
    );
    addCaseHoliday(map, new Date(year, 11, 8), "Inmaculada Concepción");
    addCaseHoliday(map, new Date(year, 11, 25), "Navidad");

    var easter = calendarEasterDate(year);
    addCaseHoliday(map, addCalendarDays(easter, -3), "Jueves Santo");
    addCaseHoliday(map, addCalendarDays(easter, -2), "Viernes Santo");
    addCaseHoliday(
      map,
      nextCalendarMonday(addCalendarDays(easter, 43)),
      "Ascensión",
    );
    addCaseHoliday(
      map,
      nextCalendarMonday(addCalendarDays(easter, 64)),
      "Corpus Christi",
    );
    addCaseHoliday(
      map,
      nextCalendarMonday(addCalendarDays(easter, 71)),
      "Sagrado Corazón",
    );

    scmCaseHolidayCache[year] = map;
    return map;
  }

  function caseCalendarHolidayLabel(date) {
    var year = date.getFullYear();
    return caseCalendarHolidays(year)[calendarDateKey(date)] || "";
  }

  function caseCalendarMonthDate(value) {
    var raw = String(value || "").trim();
    if (raw) {
      var parsed = new Date(raw + "T00:00:00");
      if (!Number.isNaN(parsed.getTime())) {
        return new Date(parsed.getFullYear(), parsed.getMonth(), 1);
      }
    }
    var now = new Date();
    return new Date(now.getFullYear(), now.getMonth(), 1);
  }

  function caseCalendarMonthTitle(date) {
    try {
      return date.toLocaleDateString("es-CO", {
        month: "long",
        year: "numeric",
      });
    } catch (error) {
      return (
        String(date.getMonth() + 1).padStart(2, "0") + "/" + date.getFullYear()
      );
    }
  }

  function caseCalendarMonthRange(date) {
    var first = new Date(date.getFullYear(), date.getMonth(), 1);
    var last = new Date(date.getFullYear(), date.getMonth() + 1, 0);
    return { from: calendarDateKey(first), to: calendarDateKey(last) };
  }

  function caseCalendarEventDateKey(row) {
    return String(
      (row && (row.fecha_inicio || row.fecha || row.start)) || "",
    ).slice(0, 10);
  }

  function caseCalendarEventDetailValue(row, keys) {
    for (var i = 0; i < keys.length; i += 1) {
      var value = row && row[keys[i]];
      if (
        value !== undefined &&
        value !== null &&
        String(value).trim() !== ""
      ) {
        return String(value).trim();
      }
    }
    return "";
  }

  function caseCalendarEventId(row) {
    return String(
      (row && (row.id || row._ID || row.event_id || row.id_evento)) || "",
    ).trim();
  }

  function isCaseCalendarEventDone(row) {
    return normalizeCalendarText((row && row.estado) || "") === "si";
  }

  // Calendario del funcionario dentro del caso. Usa un modal propio montado en
  // <body> (no SweetAlert) para que el detalle y las listas floten sobre todo
  // sin quedar tapados por la barra de acciones del popup.
  var CASE_CALENDAR_MONTHS_SHORT = [
    "ene",
    "feb",
    "mar",
    "abr",
    "may",
    "jun",
    "jul",
    "ago",
    "sep",
    "oct",
    "nov",
    "dic",
  ];

  function caseCalendarParseDate(value) {
    var match = String(value || "")
      .replace("T", " ")
      .match(/^(\d{4})-(\d{2})-(\d{2})(?:\s+(\d{2}):(\d{2}))?/);
    if (!match) return null;
    return new Date(
      Number(match[1]),
      Number(match[2]) - 1,
      Number(match[3]),
      Number(match[4] || 0),
      Number(match[5] || 0),
    );
  }

  function caseCalendarStatus(row) {
    if (isCaseCalendarEventDone(row)) {
      return { key: "done", label: "Realizado" };
    }
    var end = caseCalendarParseDate(
      (row && (row.fecha_fin || row.end || row.fecha_inicio)) || "",
    );
    if (end && end.getTime() < Date.now()) {
      return { key: "overdue", label: "Vencido" };
    }
    return { key: "pending", label: "Pendiente" };
  }

  function caseCalendarTimeRange(row) {
    var start = calendarTimePartFromDateTime(
      row.fecha_inicio || row.fecha || row.start,
    );
    var end = calendarTimePartFromDateTime(row.fecha_fin || row.end);
    return start ? start + (end ? " – " + end : "") : "";
  }

  function caseCalendarDateLabel(value) {
    return formatCalendarDateTime(value).split(" ")[0];
  }

  function caseCalendarTicket(row) {
    var ticket = caseCalendarEventDetailValue(row, ["id_ticket", "ticket"]);
    return ticket && ticket !== "0" ? ticket : "";
  }

  function caseCalendarInitials(name) {
    var parts = String(name || "")
      .trim()
      .split(/\s+/)
      .filter(Boolean);
    if (!parts.length) return "?";
    return (
      parts[0].charAt(0) + (parts.length > 1 ? parts[1].charAt(0) : "")
    ).toUpperCase();
  }

  function caseCalendarIcon(name) {
    return (
      '<span class="material-symbols-outlined" aria-hidden="true">' +
      name +
      "</span>"
    );
  }

  function createCaseCalendarHost(standalone) {
    var host = document.createElement("div");
    host.className = "scm-cal-root";
    host.setAttribute("data-scm-case-calendar-host", "");
    host._scmCaseCalendarStandalone = !!standalone;
    document.body.appendChild(host);
    var onKey = function (event) {
      if (event.key !== "Escape") return;
      event.preventDefault();
      event.stopPropagation();
      var layers = host.querySelectorAll("[data-scm-case-calendar-layer]");
      if (layers.length) {
        dismissCaseCalendarLayer(host, layers[layers.length - 1]);
        return;
      }
      closeCaseCalendarHost(host);
    };
    document.addEventListener("keydown", onKey, true);
    host._scmCaseCalendarOnKey = onKey;
    return host;
  }

  function closeCaseCalendarHost(host) {
    if (!host || !host.isConnected) return;
    if (host._scmCaseCalendarOnKey) {
      document.removeEventListener("keydown", host._scmCaseCalendarOnKey, true);
    }
    host.remove();
    if (typeof host._scmCaseCalendarOnClose === "function") {
      host._scmCaseCalendarOnClose();
    }
  }

  // Cierre pedido por el usuario (X, fondo, Escape). Si el detalle vino de una
  // lista vuelve a ella; en modo solo-lista, cerrar la última capa cierra todo.
  function dismissCaseCalendarLayer(host, layer) {
    if (!host || !layer) return;
    var onBack = layer._scmOnBack;
    layer.remove();
    if (typeof onBack === "function") {
      onBack();
      return;
    }
    if (
      host._scmCaseCalendarStandalone &&
      !host.querySelector("[data-scm-case-calendar-layer]")
    ) {
      closeCaseCalendarHost(host);
    }
  }

  function closeCaseCalendarEventMini(shell) {
    var current = shell
      ? shell.querySelector("[data-scm-case-calendar-event-mini]")
      : null;
    if (current) current.remove();
  }

  function closeCaseCalendarPendingMini(shell) {
    var current = shell
      ? shell.querySelector("[data-scm-case-calendar-pending-mini]")
      : null;
    if (current) current.remove();
  }

  function refreshCaseCalendarHost(shell) {
    if (shell && typeof shell._scmCaseCalendarRender === "function") {
      shell._scmCaseCalendarRender();
    }
  }

  var caseCalendarCaseCache = {};

  // Carga el caso con la misma acción que usa el calendario general para
  // abrir casos (admin_due_case / calendar_ticket).
  function loadCaseCalendarTicketCase(root, ticket) {
    ticket = String(ticket || "").trim();
    if (!ticket) return Promise.reject(new Error("El evento no tiene caso."));
    if (caseCalendarCaseCache[ticket]) {
      return Promise.resolve(caseCalendarCaseCache[ticket]);
    }
    var runtime = parseRuntime(root) || {};
    var fd = new FormData();
    fd.set(
      "action",
      (runtime.actions && runtime.actions.admin_due_case) ||
        "scm_admin_due_case",
    );
    fd.set("nonce", runtime.nonce || "");
    fd.set("tipo_vencimiento", "calendar_ticket");
    fd.set("ticket_pk", ticket);
    fd.set("id_ticket", ticket);
    fd.set("ticket", ticket);
    return fetch(runtime.ajaxUrl || "api.php", {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (json) {
        var data = json && json.data ? json.data : {};
        var caseData = data.case || null;
        if (!json || !json.success || !caseData) {
          throw new Error(
            (data && data.message) || "No se pudo cargar el caso #" + ticket + ".",
          );
        }
        caseCalendarCaseCache[ticket] = caseData;
        return caseData;
      });
  }

  function caseCalendarCaseField(caseData, keys) {
    for (var i = 0; i < keys.length; i += 1) {
      var value = String((caseData && caseData[keys[i]]) || "").trim();
      if (value && value !== "-") return value;
    }
    return "";
  }

  // Lee el HTML fuente del caso (el mismo que usa el popup completo) y
  // devuelve descripción e historial del caso con sus adjuntos y botones.
  function caseCalendarCaseSourceSummary(sourceHtml, caseData) {
    var summary = { description: "", history: [] };
    if (!sourceHtml || typeof window.DOMParser !== "function") return summary;
    var doc = new window.DOMParser().parseFromString(
      "<div>" + sourceHtml + "</div>",
      "text/html",
    );
    // Contrato, inmueble y su historial viven en secciones ocultas: no son
    // historial del caso.
    doc
      .querySelectorAll(".scm-case-hidden-sections, .scm-seg-wrap")
      .forEach(function (node) {
        node.remove();
      });
    doc.querySelectorAll("br").forEach(function (br) {
      br.replaceWith("\n");
    });
    doc.querySelectorAll("p, li, div").forEach(function (node) {
      node.appendChild(doc.createTextNode("\n"));
    });
    var text = function (node) {
      return node
        ? String(node.textContent || "")
            .replace(/[ \t]+\n/g, "\n")
            .replace(/\n{3,}/g, "\n\n")
            .trim()
        : "";
    };
    summary.description = text(
      doc.querySelector(".scm-case-description-content"),
    );
    var quoteUrl = String((caseData && caseData.cotizacion_url) || "").trim();
    doc.querySelectorAll(".scm-case-history").forEach(function (section) {
      var heading = text(section.querySelector("h4"));
      var kind = /seguimiento/i.test(heading)
        ? "Seguimiento"
        : /nota/i.test(heading)
          ? "Nota"
          : "";
      section.querySelectorAll(".scm-case-history-item").forEach(function (item) {
        var meta = item.querySelector(".scm-case-history-meta");
        var images = [];
        item.querySelectorAll("img").forEach(function (img) {
          var src = String(img.getAttribute("src") || "").trim();
          if (src && images.indexOf(src) === -1) images.push(src);
        });
        var links = [];
        item
          .querySelectorAll(".scm-case-history-docs [data-iframe-url], .scm-case-actions [data-iframe-url], .scm-case-actions [data-scm-view-cotizacion-native]")
          .forEach(function (btn) {
            var url = String(btn.getAttribute("data-iframe-url") || "").trim();
            if (!url && btn.hasAttribute("data-scm-view-cotizacion-native")) {
              url = quoteUrl;
            }
            if (!url) return;
            links.push({
              url: url,
              label: text(btn) || btn.getAttribute("data-iframe-title") || "Ver",
              isDoc: !!(btn.closest && btn.closest(".scm-case-history-docs")),
            });
          });
        var detailNode = item.querySelector(".scm-case-history-detail");
        var author = text(
          (meta && meta.querySelector("strong")) ||
            item.querySelector(".scm-case-record-title strong"),
        );
        summary.history.push({
          kind: kind,
          author: !author || /^sin autor$/i.test(author) ? "Sistema" : author,
          date: text(
            (meta && meta.querySelector("span")) ||
              item.querySelector(".scm-case-record-date strong"),
          ),
          timestamp: Number(item.getAttribute("data-timestamp") || 0),
          detail: text(detailNode),
          images: images,
          links: links,
        });
      });
    });
    summary.history.sort(function (a, b) {
      return b.timestamp - a.timestamp;
    });
    return summary;
  }

  // Verifica si el caso ya tiene la revisión que corresponde al evento.
  // El tipo sale del caso (tema/asunto), no del título del evento: las citas
  // suelen crearse con el título por defecto "Revisión preventiva" aunque el
  // caso sea de reparaciones y lo que se monta es la correctiva.
  function caseCalendarRevisionCheck(caseData, row) {
    var prevId = String(caseData.id_revision_preventiva || "").trim();
    var corrId = String(caseData.id_revision_correctiva || "").trim();
    var caseText = [caseData.tema, caseData.asunto].join(" ");
    var eventText = row
      ? [row.categoria || row.nombre_categoria, row.titulo].join(" ")
      : "";
    var isMaintenance =
      String(caseData.tab_key || "").toLowerCase() === "mantenimiento" ||
      /repar|correctiv|mantenimiento|da[ñn]o/i.test(caseText);
    var kind = "";
    if (/preventiva/i.test(caseText)) kind = "preventiva";
    else if (isMaintenance || /correctiva/i.test(caseText)) kind = "correctiva";
    else if (corrId) kind = "correctiva";
    else if (prevId || /preventiva/i.test(eventText)) kind = "preventiva";
    if (!kind) return null;
    // Si la esperada no existe pero sí la otra, la cita igual se cumplió.
    if (kind === "preventiva" && !prevId && corrId) kind = "correctiva";
    else if (kind === "correctiva" && !corrId && prevId) kind = "preventiva";
    var id = kind === "preventiva" ? prevId : corrId;
    var url = "";
    if (id) {
      url =
        kind === "preventiva"
          ? previewPreventiveReviewUrl("") +
            encodeURIComponent(id)
          : "revision-correctiva.php?numero=" + encodeURIComponent(id);
    }
    var damages = String(caseData.prev_encontro_danos || "").trim();
    return {
      kind: kind,
      label: kind === "preventiva" ? "Revisión preventiva" : "Revisión correctiva",
      id: id,
      url: url,
      damages:
        kind === "preventiva" && id && damages
          ? scmIsYesLike(damages)
            ? "Se encontraron daños"
            : "Sin daños reportados"
          : "",
    };
  }

  function openCaseCalendarFullCase(root, shell, caseData, ticket) {
    if (typeof window.scmOpenCase !== "function" || !root) {
      scmNotify("error", "No se pudo abrir el caso completo.");
      return;
    }
    var old = root.querySelector("[data-scm-case-calendar-proxy-card]");
    if (old) old.remove();
    var card = document.createElement("article");
    card.className = "scm-ticket-card";
    card.hidden = true;
    card.setAttribute("data-scm-case-calendar-proxy-card", "");
    var button = document.createElement("button");
    button.type = "button";
    button.className = "scm-btn-case";
    Object.keys(caseData || {}).forEach(function (key) {
      if (key === "case_source_html") return;
      var value = caseData[key];
      if (value === null || typeof value === "object") return;
      button.setAttribute("data-" + key.replace(/_/g, "-"), String(value));
    });
    if (!button.getAttribute("data-ticket-pk"))
      button.setAttribute("data-ticket-pk", ticket);
    var source = document.createElement("div");
    source.className = "scm-case-source";
    source.innerHTML = String(caseData.case_source_html || "");
    card.appendChild(button);
    card.appendChild(source);
    root.appendChild(card);
    closeCaseCalendarHost(shell);
    window.scmOpenCase(button);
  }

  // Visor interno para imágenes, documentos y actas (sin abrir pestañas).
  function openCaseCalendarViewer(shell, kind, url, title) {
    if (!shell || !url) return;
    var current = shell.querySelector("[data-scm-case-calendar-viewer]");
    if (current) current.remove();
    var isImage = kind === "image";
    var html =
      '<div class="scm-cal-layer scm-cal-layer--viewer" data-scm-case-calendar-layer data-scm-case-calendar-viewer>' +
      '<div class="scm-cal-sheet ' +
      (isImage ? "scm-cal-sheet--image" : "scm-cal-sheet--frame") +
      '" role="dialog" aria-modal="true" aria-label="' +
      escHtml(title || "Vista previa") +
      '">' +
      '<header class="scm-cal-viewer-head"><strong>' +
      escHtml(title || (isImage ? "Imagen adjunta" : "Documento")) +
      "</strong>" +
      '<a class="scm-cal-btn scm-cal-btn--ghost scm-cal-btn--sm" href="' +
      escHtml(url) +
      '" target="_blank" rel="noopener noreferrer">' +
      caseCalendarIcon("open_in_new") +
      "<span>Pesta&ntilde;a</span></a>" +
      '<button type="button" class="scm-cal-icon-btn" data-scm-case-calendar-viewer-close aria-label="Cerrar vista previa">' +
      caseCalendarIcon("close") +
      "</button></header>" +
      (isImage
        ? '<div class="scm-cal-viewer-image"><img src="' +
          escHtml(url) +
          '" alt="' +
          escHtml(title || "Imagen adjunta") +
          '"></div>'
        : '<iframe class="scm-cal-viewer-frame" src="' +
          escHtml(url) +
          '" title="' +
          escHtml(title || "Documento") +
          '" loading="lazy"></iframe>') +
      "</div></div>";
    shell.insertAdjacentHTML("beforeend", html);
    var viewer = shell.querySelector("[data-scm-case-calendar-viewer]");
    if (!viewer) return;
    viewer.addEventListener("click", function (event) {
      var target = event.target;
      if (
        target === viewer ||
        (target.closest &&
          target.closest("[data-scm-case-calendar-viewer-close]"))
      ) {
        dismissCaseCalendarLayer(shell, viewer);
      }
    });
  }

  // options: { row, onEventDone }
  function openCaseCalendarCaseMini(root, shell, ticket, options) {
    ticket = String(ticket || "").trim();
    if (!shell || !ticket) return;
    options = options || {};
    var row = options.row || null;
    var current = shell.querySelector("[data-scm-case-calendar-case-mini]");
    if (current) current.remove();
    var html =
      '<div class="scm-cal-layer" data-scm-case-calendar-layer data-scm-case-calendar-case-mini>' +
      '<div class="scm-cal-sheet scm-cal-sheet--case" role="dialog" aria-modal="true" aria-label="Caso #' +
      escHtml(ticket) +
      '">' +
      '<header class="scm-cal-sheet-head"><div class="scm-cal-sheet-heading">' +
      '<p class="scm-cal-sheet-kicker"><span class="scm-cal-kicker-icon is-info">' +
      caseCalendarIcon("confirmation_number") +
      "</span>Caso #" +
      escHtml(ticket) +
      ' <span data-scm-case-calendar-case-status></span></p>' +
      '<h3 class="scm-cal-sheet-title" data-scm-case-calendar-case-title>Cargando caso...</h3></div>' +
      '<div class="scm-cal-head-actions">' +
      '<button type="button" class="scm-cal-icon-btn" data-scm-case-calendar-case-expand aria-label="Ampliar" title="Ampliar">' +
      caseCalendarIcon("open_in_full") +
      "</button>" +
      '<button type="button" class="scm-cal-icon-btn" data-scm-case-calendar-case-close aria-label="Cerrar caso">' +
      caseCalendarIcon("close") +
      "</button></div></header>" +
      '<div class="scm-cal-sheet-body" data-scm-case-calendar-case-body><div class="scm-cal-empty is-loading"><p>Cargando informaci&oacute;n del caso...</p></div></div>' +
      '<footer class="scm-cal-sheet-foot" data-scm-case-calendar-case-foot hidden>' +
      '<span class="scm-cal-foot-note">Todo se revisa aqu&iacute; sin salir del caso actual.</span>' +
      '<button type="button" class="scm-cal-btn scm-cal-btn--ghost" data-scm-case-calendar-case-full title="Reemplaza el caso abierto por este">' +
      caseCalendarIcon("swap_horiz") +
      "Ir a este caso</button></footer>" +
      "</div></div>";
    shell.insertAdjacentHTML("beforeend", html);
    var mini = shell.querySelector("[data-scm-case-calendar-case-mini]");
    if (!mini) return;
    var sheet = mini.querySelector(".scm-cal-sheet");
    var body = mini.querySelector("[data-scm-case-calendar-case-body]");
    var foot = mini.querySelector("[data-scm-case-calendar-case-foot]");
    var loaded = null;
    var summary = null;
    var historyShown = 10;

    var renderHistory = function () {
      var wrap = body.querySelector("[data-scm-case-calendar-case-history]");
      if (!wrap || !summary) return;
      var items = summary.history.slice(0, historyShown);
      wrap.innerHTML =
        (items.length
          ? items
              .map(function (entry, index) {
                return (
                  '<article class="scm-cal-history-item">' +
                  "<div><strong>" +
                  escHtml(entry.author) +
                  (entry.kind
                    ? ' <em class="scm-cal-status is-info">' +
                      escHtml(entry.kind) +
                      "</em>"
                    : "") +
                  "</strong><span>" +
                  escHtml(entry.date) +
                  "</span></div>" +
                  (entry.detail && entry.detail !== "Sin detalle"
                    ? "<p>" + escHtml(entry.detail) + "</p>"
                    : "") +
                  (entry.images.length
                    ? '<div class="scm-cal-history-images">' +
                      entry.images
                        .map(function (src, imageIndex) {
                          return (
                            '<button type="button" data-scm-case-calendar-history-image="' +
                            index +
                            ":" +
                            imageIndex +
                            '" aria-label="Ver imagen"><img src="' +
                            escHtml(src) +
                            '" alt="" loading="lazy"></button>'
                          );
                        })
                        .join("") +
                      "</div>"
                    : "") +
                  (entry.links.length
                    ? '<div class="scm-cal-history-links">' +
                      entry.links
                        .map(function (link, linkIndex) {
                          return (
                            '<button type="button" class="scm-cal-chip" data-scm-case-calendar-history-link="' +
                            index +
                            ":" +
                            linkIndex +
                            '">' +
                            caseCalendarIcon(link.isDoc ? "description" : "open_in_new") +
                            "<span>" +
                            escHtml(link.label) +
                            "</span></button>"
                          );
                        })
                        .join("") +
                      "</div>"
                    : "") +
                  "</article>"
                );
              })
              .join("")
          : '<p class="scm-cal-hint">Sin historial registrado.</p>') +
        (summary.history.length > historyShown
          ? '<button type="button" class="scm-cal-btn scm-cal-btn--ghost scm-cal-btn--block" data-scm-case-calendar-history-more>Ver ' +
            Math.min(10, summary.history.length - historyShown) +
            " m&aacute;s de " +
            (summary.history.length - historyShown) +
            "</button>"
          : "");
    };

    var revisionHtml = function (check) {
      if (!check) return "";
      var eventId = row ? caseCalendarEventId(row) : "";
      var eventDone = row ? isCaseCalendarEventDone(row) : false;
      return (
        '<div class="scm-cal-check ' +
        (check.id ? "is-ok" : "is-missing") +
        '" data-scm-case-calendar-check>' +
        '<span class="scm-cal-check-icon">' +
        caseCalendarIcon(check.id ? "verified" : "report") +
        "</span>" +
        '<div class="scm-cal-check-text"><strong>' +
        (check.id
          ? escHtml(check.label) + " registrada · Acta #" + escHtml(check.id)
          : "A&uacute;n no hay " + escHtml(check.label.toLowerCase()) + " registrada") +
        "</strong><span>" +
        (check.id
          ? escHtml(
              check.damages
                ? check.damages + "."
                : "El funcionario ya montó la revisión en el caso.",
            ) +
            (eventId && !eventDone ? " Puedes cerrar el evento del calendario." : "")
          : "El evento no debería marcarse como realizado hasta que se registre.") +
        "</span></div>" +
        '<div class="scm-cal-check-actions">' +
        (check.url
          ? '<button type="button" class="scm-cal-btn scm-cal-btn--ghost scm-cal-btn--sm" data-scm-case-calendar-open-revision>' +
            caseCalendarIcon("visibility") +
            "Ver revisi&oacute;n</button>"
          : "") +
        (check.id && eventId && !eventDone
          ? '<button type="button" class="scm-cal-btn scm-cal-btn--success scm-cal-btn--sm" data-scm-case-calendar-check-done>' +
            caseCalendarIcon("task_alt") +
            "Marcar evento realizado</button>"
          : "") +
        (eventDone
          ? '<span class="scm-cal-status is-done">Evento realizado</span>'
          : "") +
        "</div></div>"
      );
    };

    mini.addEventListener("click", function (event) {
      var target = event.target;
      var closest = function (selector) {
        return target && target.closest ? target.closest(selector) : null;
      };
      if (target === mini || closest("[data-scm-case-calendar-case-close]")) {
        dismissCaseCalendarLayer(shell, mini);
        return;
      }
      if (closest("[data-scm-case-calendar-case-expand]")) {
        var expanded = sheet.classList.toggle("is-expanded");
        var expandBtn = closest("[data-scm-case-calendar-case-expand]");
        expandBtn.innerHTML = caseCalendarIcon(
          expanded ? "close_fullscreen" : "open_in_full",
        );
        expandBtn.setAttribute("title", expanded ? "Reducir" : "Ampliar");
        return;
      }
      if (!loaded) return;
      if (closest("[data-scm-case-calendar-case-full]")) {
        openCaseCalendarFullCase(root, shell, loaded, ticket);
        return;
      }
      if (closest("[data-scm-case-calendar-history-more]")) {
        historyShown += 10;
        renderHistory();
        return;
      }
      var imageBtn = closest("[data-scm-case-calendar-history-image]");
      if (imageBtn) {
        var imageRef = imageBtn
          .getAttribute("data-scm-case-calendar-history-image")
          .split(":");
        var imageEntry = summary.history[Number(imageRef[0])];
        if (imageEntry) {
          openCaseCalendarViewer(
            shell,
            "image",
            imageEntry.images[Number(imageRef[1])],
            "Imagen adjunta",
          );
        }
        return;
      }
      var linkBtn = closest("[data-scm-case-calendar-history-link]");
      if (linkBtn) {
        var linkRef = linkBtn
          .getAttribute("data-scm-case-calendar-history-link")
          .split(":");
        var linkEntry = summary.history[Number(linkRef[0])];
        var link = linkEntry && linkEntry.links[Number(linkRef[1])];
        if (link) {
          openCaseCalendarViewer(
            shell,
            /\.(png|jpe?g|gif|webp)(\?|$)/i.test(link.url) ? "image" : "frame",
            link.url,
            link.label,
          );
        }
        return;
      }
      var check = caseCalendarRevisionCheck(loaded, row);
      if (closest("[data-scm-case-calendar-open-revision]") && check && check.url) {
        openCaseCalendarViewer(
          shell,
          "frame",
          check.url,
          check.label + " #" + check.id,
        );
        return;
      }
      var doneBtn = closest("[data-scm-case-calendar-check-done]");
      if (doneBtn && check && row) {
        doneBtn.disabled = true;
        calendarApiRequest(root, "cambiar_estado", {
          id_evento: caseCalendarEventId(row),
          observacion:
            "Realizado. " + check.label + " registrada en el caso (Acta #" + check.id + ").",
        })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.message) ||
                  "No se pudo marcar el evento como realizado.",
              );
            }
            row.estado = "Si";
            scmNotify(
              "success",
              json.message || "Evento marcado como realizado.",
              "Calendario",
            );
            var box = body.querySelector("[data-scm-case-calendar-check]");
            if (box) box.outerHTML = revisionHtml(check);
            refreshCaseCalendarHost(shell);
            if (typeof options.onEventDone === "function") {
              options.onEventDone(row);
            }
          })
          .catch(function (error) {
            doneBtn.disabled = false;
            scmNotify(
              "error",
              error.message || "No se pudo marcar el evento como realizado.",
            );
          });
      }
    });

    loadCaseCalendarTicketCase(root, ticket)
      .then(function (caseData) {
        if (!mini.isConnected) return;
        loaded = caseData;
        var field = function (keys) {
          return caseCalendarCaseField(caseData, keys);
        };
        var titleNode = mini.querySelector("[data-scm-case-calendar-case-title]");
        if (titleNode) {
          titleNode.textContent =
            field(["asunto", "titulo", "tema"]) || "Caso #" + ticket;
        }
        var estado = field(["estado"]);
        var statusNode = mini.querySelector(
          "[data-scm-case-calendar-case-status]",
        );
        if (statusNode && estado) {
          statusNode.className = "scm-cal-status is-info";
          statusNode.textContent = estado;
        }
        summary = caseCalendarCaseSourceSummary(
          caseData.case_source_html,
          caseData,
        );
        var item = function (icon, label, value, extra) {
          return value
            ? '<div class="' +
                (extra || "") +
                '">' +
                caseCalendarIcon(icon) +
                "<div><dt>" +
                label +
                "</dt><dd>" +
                escHtml(value) +
                "</dd></div></div>"
            : "";
        };
        var tenant = field(["arrendatario", "solicitante"]);
        var tenantPhone = field(["celular_arrendatario", "celular_solicitante"]);
        var address = [field(["direccion"]), field(["barrio"])]
          .filter(Boolean)
          .join(" · ");
        body.innerHTML =
          revisionHtml(caseCalendarRevisionCheck(caseData, row)) +
          '<div class="scm-cal-case-grid">' +
          '<div class="scm-cal-case-main">' +
          '<dl class="scm-cal-meta">' +
          item("pending_actions", "Estado administrativo", field(["admin"])) +
          item("flag", "Prioridad", field(["prioridad"])) +
          item("category", "Tema", field(["tema", "categoria", "departamento"])) +
          item("person", "Responsable", field(["empleado"])) +
          item("description", "Contrato", field(["contrato"])) +
          item("event", "Creado", field(["creado"])) +
          item(
            "home",
            "Inmueble",
            [field(["inmueble"]), address].filter(Boolean).join(" — "),
            "is-wide",
          ) +
          item(
            "badge",
            "Arrendatario / solicitante",
            [tenant, tenantPhone].filter(Boolean).join(" · "),
            "is-wide",
          ) +
          item(
            "real_estate_agent",
            "Propietario",
            field(["propietario"]),
            "is-wide",
          ) +
          "</dl>" +
          (summary.description
            ? '<div class="scm-cal-desc"><p class="scm-cal-desc-label">Descripci&oacute;n del caso</p><div class="scm-cal-desc-text">' +
              escHtml(summary.description) +
              "</div></div>"
            : "") +
          "</div>" +
          '<div class="scm-cal-case-side"><p class="scm-cal-section-title">Historial del caso' +
          (summary.history.length
            ? ' <b class="scm-cal-count">' + summary.history.length + "</b>"
            : "") +
          '</p><div class="scm-cal-history" data-scm-case-calendar-case-history></div></div>' +
          "</div>";
        renderHistory();
        if (foot) foot.hidden = typeof window.scmOpenCase !== "function";
      })
      .catch(function (error) {
        if (!mini.isConnected) return;
        var titleNode = mini.querySelector("[data-scm-case-calendar-case-title]");
        if (titleNode) titleNode.textContent = "Caso #" + ticket;
        body.innerHTML =
          '<div class="scm-cal-empty"><p>' +
          escHtml(error.message || "No se pudo cargar el caso.") +
          "</p></div>";
      });
  }

  function openCaseCalendarEventMini(root, shell, row, options) {
    if (!shell || !row) return;
    options = options || {};
    closeCaseCalendarEventMini(shell);
    closeCaseCalendarPendingMini(shell);
    var eventId = caseCalendarEventId(row);
    var status = caseCalendarStatus(row);
    var isDone = status.key === "done";
    var title =
      caseCalendarEventDetailValue(row, ["titulo", "title"]) || "Evento";
    var category = caseCalendarEventDetailValue(row, [
      "categoria",
      "nombre_categoria",
    ]);
    var employee = caseCalendarEventDetailValue(row, [
      "funcionario",
      "nombre_empleado",
      "empleado",
      "nombre",
    ]);
    var ticket = caseCalendarTicket(row);
    var location = caseCalendarEventDetailValue(row, [
      "ubicacion",
      "lugar",
      "direccion",
    ]);
    var description = caseCalendarEventDetailValue(row, [
      "descripcion",
      "observacion",
      "detalle",
    ]);
    var startValue = row.fecha_inicio || row.fecha || row.start;
    var metaItem = function (icon, label, value, extra) {
      return (
        '<div class="' +
        (extra || "") +
        '">' +
        caseCalendarIcon(icon) +
        "<div><dt>" +
        label +
        "</dt><dd" +
        value +
        "</dd></div></div>"
      );
    };
    var html =
      '<div class="scm-cal-layer" data-scm-case-calendar-layer data-scm-case-calendar-event-mini>' +
      '<div class="scm-cal-sheet scm-cal-sheet--detail" role="dialog" aria-modal="true" aria-label="Detalle del evento">' +
      '<header class="scm-cal-sheet-head"><div class="scm-cal-sheet-heading">' +
      (typeof options.onBack === "function"
        ? '<button type="button" class="scm-cal-back" data-scm-case-calendar-event-mini-back>' +
          caseCalendarIcon("arrow_back") +
          escHtml(options.backLabel || "Volver") +
          "</button>"
        : "") +
      '<p class="scm-cal-sheet-kicker"><span class="scm-cal-status is-' +
      status.key +
      '" data-scm-case-calendar-event-state>' +
      status.label +
      "</span>" +
      (category ? "<span>" + escHtml(category) + "</span>" : "") +
      "</p>" +
      '<h3 class="scm-cal-sheet-title">' +
      escHtml(title) +
      "</h3></div>" +
      '<button type="button" class="scm-cal-icon-btn" data-scm-case-calendar-event-mini-close aria-label="Cerrar detalle">' +
      caseCalendarIcon("close") +
      "</button></header>" +
      '<div class="scm-cal-sheet-body">' +
      '<dl class="scm-cal-meta">' +
      metaItem(
        "event",
        "Fecha",
        " data-scm-case-calendar-detail-date>" +
          escHtml(caseCalendarDateLabel(startValue)),
      ) +
      metaItem(
        "schedule",
        "Horario",
        " data-scm-case-calendar-detail-time>" +
          escHtml(caseCalendarTimeRange(row) || "-"),
      ) +
      (ticket
        ? metaItem("confirmation_number", "Caso", ">#" + escHtml(ticket))
        : "") +
      (employee
        ? metaItem("person", "Funcionario", ">" + escHtml(employee))
        : "") +
      (location
        ? metaItem(
            "location_on",
            "Ubicaci&oacute;n",
            ">" + escHtml(location),
            "is-wide",
          )
        : "") +
      "</dl>" +
      (description
        ? '<div class="scm-cal-desc"><p class="scm-cal-desc-label">Descripci&oacute;n</p><div class="scm-cal-desc-text">' +
          escHtml(description) +
          "</div></div>"
        : "") +
      (eventId
        ? '<form class="scm-cal-form" data-scm-case-calendar-transfer-panel hidden autocomplete="off">' +
          '<div><p class="scm-cal-form-title">Trasladar / reprogramar</p><p class="scm-cal-hint">Define la nueva franja. Si es una cita de caso tambi&eacute;n se enviar&aacute; el aviso de reprogramaci&oacute;n.</p></div>' +
          '<div class="scm-cal-form-grid">' +
          '<label class="scm-cal-field">Nueva fecha<input class="scm-cal-input" type="date" name="fecha" required value="' +
          escHtml(calendarDatePartFromDateTime(startValue)) +
          '"></label>' +
          '<label class="scm-cal-field">Hora inicio<input class="scm-cal-input" type="time" name="hora_inicio" required value="' +
          escHtml(calendarTimePartFromDateTime(startValue)) +
          '"></label>' +
          '<label class="scm-cal-field">Hora fin<input class="scm-cal-input" type="time" name="hora_fin" required value="' +
          escHtml(calendarTimePartFromDateTime(row.fecha_fin || row.end)) +
          '"></label>' +
          "</div>" +
          '<label class="scm-cal-field">Motivo del traslado<textarea class="scm-cal-input" name="observacion" rows="3" required placeholder="Explica por qu&eacute; se traslada este evento..."></textarea></label>' +
          '<div class="scm-cal-form-actions"><small class="scm-cal-form-msg" data-scm-case-calendar-transfer-msg aria-live="polite"></small>' +
          '<button type="button" class="scm-cal-btn scm-cal-btn--ghost" data-scm-case-calendar-transfer-cancel>Cancelar</button>' +
          '<button type="submit" class="scm-cal-btn scm-cal-btn--primary">Guardar traslado</button></div>' +
          "</form>"
        : "") +
      (eventId && !isDone
        ? '<form class="scm-cal-form is-success" data-scm-case-calendar-complete-panel hidden autocomplete="off">' +
          '<div><p class="scm-cal-form-title">Marcar como realizado</p><p class="scm-cal-hint">Se guarda &laquo;Realizado&raquo; por defecto; ampl&iacute;alo si tienes m&aacute;s informaci&oacute;n.</p></div>' +
          '<label class="scm-cal-field">Observaci&oacute;n<textarea class="scm-cal-input" name="observacion" rows="3" required>Realizado</textarea></label>' +
          '<div class="scm-cal-form-actions"><small class="scm-cal-form-msg" data-scm-case-calendar-complete-msg aria-live="polite"></small>' +
          '<button type="button" class="scm-cal-btn scm-cal-btn--ghost" data-scm-case-calendar-complete-cancel>Cancelar</button>' +
          '<button type="submit" class="scm-cal-btn scm-cal-btn--success">Guardar realizado</button></div>' +
          "</form>"
        : "") +
      "</div>" +
      (eventId || ticket
        ? '<footer class="scm-cal-sheet-foot" data-scm-case-calendar-mini-actions>' +
          (ticket
            ? '<button type="button" class="scm-cal-btn scm-cal-btn--ghost scm-cal-btn--lead" data-scm-case-calendar-view-case="' +
              escHtml(ticket) +
              '">' +
              caseCalendarIcon("visibility") +
              "Ver caso</button>"
            : "") +
          (eventId
            ? '<button type="button" class="scm-cal-btn scm-cal-btn--ghost" data-scm-case-calendar-transfer-open>' +
              caseCalendarIcon("event_repeat") +
              "Trasladar / reprogramar</button>"
            : "") +
          (eventId && !isDone
            ? '<button type="button" class="scm-cal-btn scm-cal-btn--success" data-scm-case-calendar-complete-open>' +
              caseCalendarIcon("task_alt") +
              "Marcar realizado</button>"
            : "") +
          "</footer>"
        : "") +
      "</div>" +
      "</div>";
    shell.insertAdjacentHTML("beforeend", html);
    var mini = shell.querySelector("[data-scm-case-calendar-event-mini]");
    if (!mini) return;
    if (typeof options.onBack === "function") mini._scmOnBack = options.onBack;
    var footer = mini.querySelector("[data-scm-case-calendar-mini-actions]");
    var transferForm = mini.querySelector(
      "[data-scm-case-calendar-transfer-panel]",
    );
    var form = mini.querySelector("[data-scm-case-calendar-complete-panel]");
    var showPanel = function (panel) {
      if (transferForm) transferForm.hidden = panel !== transferForm;
      if (form) form.hidden = panel !== form;
      if (footer) footer.hidden = !!panel;
      if (panel) {
        panel.scrollIntoView({ block: "nearest", behavior: "smooth" });
        var field = panel.querySelector("textarea, input");
        if (field) field.focus();
      }
    };
    mini.addEventListener("click", function (event) {
      var target = event.target;
      var closest = function (selector) {
        return target && target.closest ? target.closest(selector) : null;
      };
      if (
        target === mini ||
        closest("[data-scm-case-calendar-event-mini-close]") ||
        closest("[data-scm-case-calendar-event-mini-back]")
      ) {
        dismissCaseCalendarLayer(shell, mini);
        return;
      }
      var viewCaseBtn = closest("[data-scm-case-calendar-view-case]");
      if (viewCaseBtn) {
        openCaseCalendarCaseMini(
          root,
          shell,
          viewCaseBtn.getAttribute("data-scm-case-calendar-view-case"),
          {
            row: row,
            onEventDone: function () {
              var stateBadge = mini.querySelector(
                "[data-scm-case-calendar-event-state]",
              );
              if (stateBadge) {
                stateBadge.textContent = "Realizado";
                stateBadge.className = "scm-cal-status is-done";
              }
              var doneBtn = mini.querySelector(
                "[data-scm-case-calendar-complete-open]",
              );
              if (doneBtn) doneBtn.remove();
              if (form) form.hidden = true;
            },
          },
        );
        return;
      }
      if (closest("[data-scm-case-calendar-transfer-open]")) {
        showPanel(transferForm);
        return;
      }
      if (closest("[data-scm-case-calendar-complete-open]")) {
        showPanel(form);
        return;
      }
      if (
        closest("[data-scm-case-calendar-complete-cancel]") ||
        closest("[data-scm-case-calendar-transfer-cancel]")
      ) {
        showPanel(null);
      }
    });
    if (transferForm && eventId) {
      transferForm.addEventListener("submit", function (event) {
        event.preventDefault();
        var msg = transferForm.querySelector(
          "[data-scm-case-calendar-transfer-msg]",
        );
        var saveBtn = transferForm.querySelector("button[type='submit']");
        var fd = new FormData(transferForm);
        var dateValue = String(fd.get("fecha") || "");
        var startValue = String(fd.get("hora_inicio") || "");
        var endValue = String(fd.get("hora_fin") || "");
        var observation = String(fd.get("observacion") || "").trim();
        var timeError = validateCalendarCaseEventTimes(
          dateValue,
          startValue,
          endValue,
        );
        if (timeError || !observation) {
          if (msg) {
            msg.textContent = timeError || "Escribe el motivo del traslado.";
            msg.classList.add("is-error");
          }
          return;
        }
        if (saveBtn) saveBtn.disabled = true;
        if (msg) {
          msg.textContent = "Guardando traslado...";
          msg.classList.remove("is-error");
        }
        var payload = {
          id_evento: eventId,
          fecha_inicio: dateValue + " " + startValue + ":00",
          fecha_fin: dateValue + " " + endValue + ":00",
          observacion: observation,
          es_cita: ticket ? "si" : "no",
          descripcion: ticket
            ? buildCaseCalendarRescheduleDescription(
                title,
                dateValue,
                startValue,
                endValue,
                observation,
              )
            : "",
        };
        calendarApiRequest(root, "trasladar_evento", payload)
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.message) || "No se pudo trasladar el evento.",
              );
            }
            row.fecha_inicio = payload.fecha_inicio;
            row.fecha_fin = payload.fecha_fin;
            if (payload.descripcion) row.descripcion = payload.descripcion;
            scmNotify(
              "success",
              json.message || "Evento trasladado.",
              "Calendario",
            );
            refreshCaseCalendarHost(shell);
            var closeAll = !!shell._scmCaseCalendarCloseOnTransferred;
            mini._scmOnBack = closeAll ? null : options.onBack;
            dismissCaseCalendarLayer(shell, mini);
            dispatchCaseActionSaved(root, ticket, shell);
            if (typeof shell._scmCaseCalendarEventTransferred === "function") {
              shell._scmCaseCalendarEventTransferred({
                eventId: eventId,
                payload: payload,
                response: json,
                row: row,
              });
            }
            if (closeAll) {
              window.setTimeout(function () {
                closeCaseCalendarHost(shell);
              }, 250);
            }
            if (ticket) {
              notifyCalendarAppointment(root, [
                {
                  id_ticket: ticket,
                  id_empleado: caseCalendarEventDetailValue(row, [
                    "id_empleado",
                    "funcionario_id",
                    "empleado_id",
                  ]),
                  categoria: category || "cita",
                  titulo: title,
                  fecha_inicio: payload.fecha_inicio,
                  fecha_fin: payload.fecha_fin,
                  ubicacion: location,
                  es_cita: "si",
                },
              ]).then(function (result) {
                result = result || {};
                var queued = Number(result.queued || 0);
                var errors = Array.isArray(result.errors)
                  ? result.errors.filter(Boolean)
                  : [];
                var errorText = String(result.error || errors[0] || "").trim();
                if (queued > 0) {
                  scmNotify(
                    "success",
                    "WhatsApp de traslado encolado.",
                    "WhatsApp",
                  );
                } else if (errorText) {
                  scmNotify("error", errorText, "WhatsApp");
                }
              });
            }
          })
          .catch(function (error) {
            if (msg) {
              msg.textContent =
                error.message || "No se pudo trasladar el evento.";
              msg.classList.add("is-error");
            }
            scmNotify(
              "error",
              error.message || "No se pudo trasladar el evento.",
            );
          })
          .finally(function () {
            if (saveBtn) saveBtn.disabled = false;
          });
      });
    }
    if (form && eventId) {
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        var msg = form.querySelector("[data-scm-case-calendar-complete-msg]");
        var saveBtn = form.querySelector("button[type='submit']");
        var observation = String(
          new FormData(form).get("observacion") || "",
        ).trim();
        if (!observation) {
          if (msg) {
            msg.textContent = "La observación es obligatoria.";
            msg.classList.add("is-error");
          }
          return;
        }
        if (saveBtn) saveBtn.disabled = true;
        if (msg) {
          msg.textContent = "Guardando cambio...";
          msg.classList.remove("is-error");
        }
        calendarApiRequest(root, "cambiar_estado", {
          id_evento: eventId,
          observacion: observation,
        })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.message) ||
                  "No se pudo marcar el evento como realizado.",
              );
            }
            row.estado = "Si";
            var badge = mini.querySelector(
              "[data-scm-case-calendar-event-state]",
            );
            if (badge) {
              badge.textContent = "Realizado";
              badge.className = "scm-cal-status is-done";
            }
            var completeBtn = mini.querySelector(
              "[data-scm-case-calendar-complete-open]",
            );
            if (completeBtn) completeBtn.remove();
            showPanel(null);
            scmNotify(
              "success",
              json.message || "Evento marcado como realizado.",
              "Calendario",
            );
            refreshCaseCalendarHost(shell);
            if (typeof options.onBack === "function") {
              window.setTimeout(function () {
                if (mini.isConnected) dismissCaseCalendarLayer(shell, mini);
              }, 600);
            }
          })
          .catch(function (error) {
            if (msg) {
              msg.textContent =
                error.message || "No se pudo marcar el evento como realizado.";
              msg.classList.add("is-error");
            }
            scmNotify(
              "error",
              error.message || "No se pudo marcar el evento como realizado.",
            );
          })
          .finally(function () {
            if (saveBtn) saveBtn.disabled = false;
          });
      });
    }
  }

  function renderCaseCalendarMonth(root, shell, employeeId, monthDate) {
    var grid = shell
      ? shell.querySelector("[data-scm-case-calendar-grid]")
      : null;
    var title = shell
      ? shell.querySelector("[data-scm-case-calendar-title]")
      : null;
    if (title) title.textContent = caseCalendarMonthTitle(monthDate);
    if (!grid) return Promise.resolve();
    var emptyGrid = function (text) {
      grid.innerHTML = '<div class="scm-cal-grid-empty">' + text + "</div>";
    };
    if (!employeeId) {
      emptyGrid("Este caso no tiene funcionario asignado.");
      return Promise.resolve();
    }
    if (!isCalendarEmployeeAllowed(root, employeeId)) {
      emptyGrid(
        "El funcionario asignado no pertenece a los cargos visibles del calendario.",
      );
      return Promise.resolve();
    }
    grid.setAttribute("aria-busy", "true");
    if (!grid.querySelector(".scm-cal-day")) emptyGrid("Cargando calendario...");
    var range = caseCalendarMonthRange(monthDate);
    return calendarApiRequest(root, "filtrar_eventos_admin", {
      id_empleado: employeeId,
      fecha_inicio: range.from,
      fecha_fin: range.to,
      pagina: 1,
      limite: 250,
    })
      .then(function (json) {
        if (!json || !json.success) {
          throw new Error(
            (json && json.message) || "No se pudo cargar el calendario.",
          );
        }
        var rowsByDay = {};
        var doneCount = 0;
        var pendingCount = 0;
        extractCalendarRows(json.data || []).forEach(function (row) {
          if (isCaseCalendarEventDone(row)) {
            doneCount += 1;
          } else {
            pendingCount += 1;
          }
          var key = caseCalendarEventDateKey(row);
          if (!key) return;
          if (!rowsByDay[key]) rowsByDay[key] = [];
          rowsByDay[key].push(row);
        });
        var doneCountNode = shell.querySelector(
          "[data-scm-case-calendar-done-count]",
        );
        var pendingCountNode = shell.querySelector(
          "[data-scm-case-calendar-pending-count]",
        );
        if (doneCountNode) doneCountNode.textContent = String(doneCount);
        if (pendingCountNode) pendingCountNode.textContent = String(pendingCount);
        Object.keys(rowsByDay).forEach(function (key) {
          rowsByDay[key].sort(function (a, b) {
            return String(a.fecha_inicio || "").localeCompare(
              String(b.fecha_inicio || ""),
            );
          });
        });

        var first = new Date(monthDate.getFullYear(), monthDate.getMonth(), 1);
        var daysInMonth = new Date(
          monthDate.getFullYear(),
          monthDate.getMonth() + 1,
          0,
        ).getDate();
        var startOffset = (first.getDay() + 6) % 7;
        var totalCells = Math.ceil((startOffset + daysInMonth) / 7) * 7;
        var cursor = addCalendarDays(first, -startOffset);
        var todayKey = calendarDateKey(new Date());
        var cells = [];
        var eventDetails = [];
        for (var i = 0; i < totalCells; i += 1) {
          var current = addCalendarDays(cursor, i);
          var key = calendarDateKey(current);
          var rows = rowsByDay[key] || [];
          var holiday = caseCalendarHolidayLabel(current);
          var classes = ["scm-cal-day"];
          if (current.getMonth() !== monthDate.getMonth())
            classes.push("is-muted");
          if (key === todayKey) classes.push("is-today");
          if (holiday) classes.push("is-holiday");
          if (current.getDay() === 0 || current.getDay() === 6)
            classes.push("is-weekend");
          cells.push(
            '<div class="' +
              classes.join(" ") +
              '">' +
              '<div class="scm-cal-day-head"><span class="scm-cal-day-num">' +
              current.getDate() +
              "</span>" +
              (holiday
                ? '<span class="scm-cal-day-holiday" title="' +
                  escHtml(holiday) +
                  '">' +
                  escHtml(holiday) +
                  "</span>"
                : "") +
              "</div>" +
              rows
                .slice(0, 3)
                .map(function (row) {
                  var detailIndex = eventDetails.push(row) - 1;
                  var status = caseCalendarStatus(row);
                  var label = row.titulo || "Evento";
                  return (
                    '<button type="button" class="scm-cal-event is-' +
                    status.key +
                    '" data-scm-case-calendar-event-detail="' +
                    detailIndex +
                    '" title="' +
                    escHtml(
                      caseCalendarTimeRange(row) +
                        " · " +
                        label +
                        " (" +
                        status.label +
                        ")",
                    ) +
                    '"><span class="scm-cal-event-time">' +
                    escHtml(
                      calendarTimePartFromDateTime(row.fecha_inicio) || "",
                    ) +
                    '</span><span class="scm-cal-event-title">' +
                    escHtml(label) +
                    "</span></button>"
                  );
                })
                .join("") +
              (rows.length > 3
                ? '<button type="button" class="scm-cal-more" data-scm-case-calendar-day-list="' +
                  escHtml(key) +
                  '">+' +
                  (rows.length - 3) +
                  " m&aacute;s</button>"
                : "") +
              "</div>",
          );
        }
        grid.innerHTML = cells.join("");
        grid.removeAttribute("aria-busy");
        shell._scmCaseCalendarEventDetails = eventDetails;
        grid
          .querySelectorAll("[data-scm-case-calendar-day-list]")
          .forEach(function (btn) {
            btn.addEventListener("click", function (event) {
              event.preventDefault();
              var dayKey = btn.getAttribute("data-scm-case-calendar-day-list");
              openCaseCalendarRowsMini(root, shell, {
                label: "Eventos del día",
                icon: "calendar_today",
                tone: "info",
                title: caseCalendarDateLabel(dayKey + " 00:00"),
                emptyText: "No hay eventos en este día.",
                rows: rowsByDay[dayKey] || [],
              });
            });
          });
        grid
          .querySelectorAll("[data-scm-case-calendar-event-detail]")
          .forEach(function (btn) {
            btn.addEventListener("click", function (event) {
              event.preventDefault();
              var index = parseInt(
                btn.getAttribute("data-scm-case-calendar-event-detail") || "-1",
                10,
              );
              openCaseCalendarEventMini(
                root,
                shell,
                shell._scmCaseCalendarEventDetails[index],
              );
            });
          });
      })
      .catch(function (error) {
        grid.removeAttribute("aria-busy");
        emptyGrid("No se pudo cargar el calendario.");
        scmNotify("error", error.message || "No se pudo cargar el calendario.");
      });
  }

  function renderCaseCalendarPendingRows(rows, emptyText) {
    rows = Array.isArray(rows) ? rows : [];
    if (!rows.length) {
      return (
        '<div class="scm-cal-empty">' +
        caseCalendarIcon("task_alt") +
        "<p>" +
        escHtml(
          emptyText || "No hay eventos pendientes vencidos para este funcionario.",
        ) +
        "</p></div>"
      );
    }
    var now = Date.now();
    return rows
      .map(function (row, index) {
        var ticket = caseCalendarTicket(row);
        var category = caseCalendarEventDetailValue(row, [
          "categoria",
          "nombre_categoria",
        ]);
        var status = caseCalendarStatus(row);
        var start = caseCalendarParseDate(
          row.fecha_inicio || row.fecha || row.start,
        );
        var end = caseCalendarParseDate(row.fecha_fin || row.end) || start;
        var overdueDays =
          status.key === "overdue" && end
            ? Math.floor((now - end.getTime()) / 86400000)
            : 0;
        var meta = [caseCalendarTimeRange(row), category]
          .concat(ticket ? ["Caso #" + ticket] : [])
          .filter(Boolean);
        var search = [row.titulo, category, ticket, row.ubicacion]
          .join(" ")
          .toLowerCase();
        return (
          '<article class="scm-cal-row is-' +
          status.key +
          '" data-scm-case-calendar-row="' +
          index +
          '" data-search="' +
          escHtml(search) +
          '">' +
          '<button type="button" class="scm-cal-row-hit" data-scm-case-calendar-pending-detail="' +
          index +
          '">' +
          '<span class="scm-cal-row-date"><b>' +
          (start ? start.getDate() : "–") +
          "</b><small>" +
          (start
            ? CASE_CALENDAR_MONTHS_SHORT[start.getMonth()] +
              " " +
              String(start.getFullYear()).slice(2)
            : "") +
          "</small></span>" +
          '<span class="scm-cal-row-main"><strong>' +
          escHtml(row.titulo || "Evento") +
          '</strong><span class="scm-cal-row-meta">' +
          escHtml(meta.join(" · ")) +
          "</span></span>" +
          '<em class="scm-cal-status is-' +
          status.key +
          '">' +
          (overdueDays > 0
            ? "Hace " + overdueDays + (overdueDays === 1 ? " día" : " días")
            : status.label) +
          "</em></button>" +
          '<span class="scm-cal-row-actions">' +
          (ticket
            ? '<button type="button" class="scm-cal-btn scm-cal-btn--ghost scm-cal-btn--sm" data-scm-case-calendar-view-case="' +
              escHtml(ticket) +
              '" title="Ver caso #' +
              escHtml(ticket) +
              '">' +
              caseCalendarIcon("visibility") +
              "<span>Caso</span></button>"
            : "") +
          '<button type="button" class="scm-cal-btn scm-cal-btn--primary scm-cal-btn--sm" data-scm-case-calendar-pending-detail="' +
          index +
          '">Gestionar</button>' +
          "</span>" +
          "</article>"
        );
      })
      .join("");
  }

  // Lista flotante de eventos (pendientes vencidos o eventos de un día).
  // options: { label, title, icon, tone, emptyText, rows | load: () => Promise<rows> }
  function openCaseCalendarRowsMini(root, shell, options) {
    if (!shell) return;
    options = options || {};
    closeCaseCalendarEventMini(shell);
    closeCaseCalendarPendingMini(shell);
    var html =
      '<div class="scm-cal-layer" data-scm-case-calendar-layer data-scm-case-calendar-pending-mini>' +
      '<div class="scm-cal-sheet scm-cal-sheet--list" role="dialog" aria-modal="true" aria-label="' +
      escHtml(options.label || "Eventos") +
      '">' +
      '<header class="scm-cal-sheet-head"><div class="scm-cal-sheet-heading">' +
      '<p class="scm-cal-sheet-kicker"><span class="scm-cal-kicker-icon is-' +
      escHtml(options.tone || "danger") +
      '">' +
      caseCalendarIcon(options.icon || "pending_actions") +
      "</span>" +
      escHtml(options.label || "Eventos") +
      ' <b class="scm-cal-count" data-scm-case-calendar-pending-total></b></p>' +
      '<h3 class="scm-cal-sheet-title">' +
      escHtml(options.title || "Funcionario asignado") +
      "</h3></div>" +
      '<button type="button" class="scm-cal-icon-btn" data-scm-case-calendar-pending-close aria-label="Cerrar lista">' +
      caseCalendarIcon("close") +
      "</button></header>" +
      '<div class="scm-cal-search" data-scm-case-calendar-list-tools hidden>' +
      caseCalendarIcon("search") +
      '<input type="search" class="scm-cal-input" placeholder="Buscar por t&iacute;tulo, caso o categor&iacute;a" data-scm-case-calendar-list-search aria-label="Buscar eventos"></div>' +
      '<div class="scm-cal-sheet-body"><div class="scm-cal-list" data-scm-case-calendar-pending-list><div class="scm-cal-empty is-loading"><p>Cargando eventos...</p></div></div></div>' +
      (options.bulkComplete
        ? '<footer class="scm-cal-sheet-foot is-stacked" data-scm-case-calendar-bulk hidden>' +
          '<div class="scm-cal-bulk-row" data-scm-case-calendar-bulk-start><span class="scm-cal-foot-note">Cierra en bloque los eventos visibles de esta lista.</span>' +
          '<button type="button" class="scm-cal-btn scm-cal-btn--success" data-scm-case-calendar-bulk-open>' +
          caseCalendarIcon("done_all") +
          'Marcar todos realizados <b data-scm-case-calendar-bulk-count></b></button></div>' +
          '<form class="scm-cal-bulk-form" data-scm-case-calendar-bulk-form hidden autocomplete="off">' +
          '<label class="scm-cal-field">Observaci&oacute;n para todos<textarea class="scm-cal-input" name="observacion" rows="2" required>Realizado</textarea></label>' +
          '<div class="scm-cal-form-actions"><small class="scm-cal-form-msg" data-scm-case-calendar-bulk-msg aria-live="polite"></small>' +
          '<button type="button" class="scm-cal-btn scm-cal-btn--ghost" data-scm-case-calendar-bulk-cancel>Cancelar</button>' +
          '<button type="submit" class="scm-cal-btn scm-cal-btn--success" data-scm-case-calendar-bulk-confirm>Confirmar</button></div>' +
          "</form></footer>"
        : "") +
      "</div>" +
      "</div>";
    shell.insertAdjacentHTML("beforeend", html);
    var mini = shell.querySelector("[data-scm-case-calendar-pending-mini]");
    var list = mini
      ? mini.querySelector("[data-scm-case-calendar-pending-list]")
      : null;
    var total = mini
      ? mini.querySelector("[data-scm-case-calendar-pending-total]")
      : null;
    var tools = mini
      ? mini.querySelector("[data-scm-case-calendar-list-tools]")
      : null;
    var search = mini
      ? mini.querySelector("[data-scm-case-calendar-list-search]")
      : null;
    if (!mini || !list) return;
    var reopen = function () {
      openCaseCalendarRowsMini(root, shell, options);
    };
    mini.addEventListener("click", function (event) {
      var target = event.target;
      if (
        target === mini ||
        (target.closest &&
          target.closest("[data-scm-case-calendar-pending-close]"))
      ) {
        dismissCaseCalendarLayer(shell, mini);
        return;
      }
      var viewCaseBtn = target.closest
        ? target.closest("[data-scm-case-calendar-view-case]")
        : null;
      if (viewCaseBtn) {
        var rowNode = viewCaseBtn.closest("[data-scm-case-calendar-row]");
        var listRow = rowNode
          ? (shell._scmCaseCalendarPendingRows || [])[
              parseInt(rowNode.getAttribute("data-scm-case-calendar-row"), 10)
            ]
          : null;
        openCaseCalendarCaseMini(
          root,
          shell,
          viewCaseBtn.getAttribute("data-scm-case-calendar-view-case"),
          {
            row: listRow,
            onEventDone: function () {
              if (!rowNode) return;
              rowNode.className = "scm-cal-row is-done";
              var badge = rowNode.querySelector(".scm-cal-status");
              if (badge) {
                badge.className = "scm-cal-status is-done";
                badge.textContent = "Realizado";
              }
              updateBulkCount();
            },
          },
        );
        return;
      }
      if (target.closest && target.closest("[data-scm-case-calendar-bulk-open]")) {
        if (bulkStart) bulkStart.hidden = true;
        if (bulkForm) {
          bulkForm.hidden = false;
          updateBulkCount();
          var bulkText = bulkForm.querySelector("textarea");
          if (bulkText) bulkText.focus();
        }
        return;
      }
      if (target.closest && target.closest("[data-scm-case-calendar-bulk-cancel]")) {
        if (bulkForm) bulkForm.hidden = true;
        if (bulkStart) bulkStart.hidden = false;
        return;
      }
      var detailBtn = target.closest
        ? target.closest("[data-scm-case-calendar-pending-detail]")
        : null;
      if (detailBtn) {
        event.preventDefault();
        var index = parseInt(
          detailBtn.getAttribute("data-scm-case-calendar-pending-detail") ||
            "-1",
          10,
        );
        var row =
          shell._scmCaseCalendarPendingRows &&
          shell._scmCaseCalendarPendingRows[index];
        openCaseCalendarEventMini(root, shell, row, {
          backLabel: "Volver a la lista",
          onBack: reopen,
        });
      }
    });
    var bulk = mini.querySelector("[data-scm-case-calendar-bulk]");
    var bulkStart = mini.querySelector("[data-scm-case-calendar-bulk-start]");
    var bulkForm = mini.querySelector("[data-scm-case-calendar-bulk-form]");
    var bulkCount = mini.querySelector("[data-scm-case-calendar-bulk-count]");
    // Eventos visibles (respeta la búsqueda) que aún no están realizados.
    var bulkTargets = function () {
      var rows = shell._scmCaseCalendarPendingRows || [];
      var out = [];
      list
        .querySelectorAll("[data-scm-case-calendar-row]")
        .forEach(function (node) {
          if (node.hidden) return;
          var row =
            rows[parseInt(node.getAttribute("data-scm-case-calendar-row"), 10)];
          if (row && caseCalendarEventId(row) && !isCaseCalendarEventDone(row)) {
            out.push(row);
          }
        });
      return out;
    };
    var updateBulkCount = function () {
      var count = bulkTargets().length;
      if (bulkCount) bulkCount.textContent = count ? String(count) : "";
      if (bulk) bulk.hidden = !count;
      var confirmBtn = mini.querySelector(
        "[data-scm-case-calendar-bulk-confirm]",
      );
      if (confirmBtn) {
        confirmBtn.textContent =
          "Confirmar " + count + (count === 1 ? " evento" : " eventos");
      }
    };
    if (search) {
      search.addEventListener("input", function () {
        var term = search.value.trim().toLowerCase();
        list
          .querySelectorAll("[data-scm-case-calendar-row]")
          .forEach(function (item) {
            item.hidden =
              !!term &&
              String(item.getAttribute("data-search") || "").indexOf(term) ===
                -1;
          });
        updateBulkCount();
      });
    }
    if (bulkForm) {
      bulkForm.addEventListener("submit", function (event) {
        event.preventDefault();
        var targets = bulkTargets();
        var msg = bulkForm.querySelector("[data-scm-case-calendar-bulk-msg]");
        var observation = String(
          new FormData(bulkForm).get("observacion") || "",
        ).trim();
        if (!observation || !targets.length) {
          if (msg) {
            msg.textContent = observation
              ? "No hay eventos para marcar."
              : "La observación es obligatoria.";
            msg.classList.add("is-error");
          }
          return;
        }
        bulkForm.querySelectorAll("button, textarea").forEach(function (node) {
          node.disabled = true;
        });
        if (msg) msg.classList.remove("is-error");
        var done = 0;
        var failed = 0;
        var next = function (i) {
          if (i >= targets.length) return Promise.resolve();
          if (msg) {
            msg.textContent =
              "Marcando " + (i + 1) + " de " + targets.length + "...";
          }
          return calendarApiRequest(root, "cambiar_estado", {
            id_evento: caseCalendarEventId(targets[i]),
            observacion: observation,
          })
            .then(function (json) {
              if (!json || !json.success) {
                throw new Error((json && json.message) || "Error");
              }
              targets[i].estado = "Si";
              done += 1;
            })
            .catch(function () {
              failed += 1;
            })
            .then(function () {
              return next(i + 1);
            });
        };
        next(0).then(function () {
          if (done) {
            scmNotify(
              failed ? "warning" : "success",
              done +
                " evento(s) marcados como realizados" +
                (failed ? "; " + failed + " no se pudieron marcar." : "."),
              "Calendario",
            );
          } else {
            scmNotify("error", "No se pudo marcar ningún evento.", "Calendario");
          }
          refreshCaseCalendarHost(shell);
          if (mini.isConnected) reopen();
        });
      });
    }
    var show = function (rows) {
      rows = Array.isArray(rows) ? rows : [];
      shell._scmCaseCalendarPendingRows = rows;
      if (total) total.textContent = rows.length ? String(rows.length) : "";
      if (tools) tools.hidden = rows.length <= 5;
      list.innerHTML = renderCaseCalendarPendingRows(rows, options.emptyText);
      updateBulkCount();
    };
    if (typeof options.load !== "function") {
      show(options.rows);
      return;
    }
    options
      .load()
      .then(show)
      .catch(function (error) {
        list.innerHTML =
          '<div class="scm-cal-empty"><p>No se pudieron cargar los eventos.</p></div>';
        scmNotify("error", error.message || "No se pudieron cargar los eventos.");
      });
  }

  function loadCaseCalendarOverdueRows(root, employeeId) {
    if (!employeeId) {
      return Promise.reject(
        new Error("Este caso no tiene funcionario asignado."),
      );
    }
    return calendarApiRequest(root, "listar_pendientes_vencidos", {
      id_empleado: employeeId,
    }).then(function (json) {
      if (!json || !json.success) {
        throw new Error(
          (json && json.message) || "No se pudieron cargar pendientes.",
        );
      }
      return extractCalendarRows(json.data || []).sort(function (a, b) {
        return String(a.fecha_inicio || "").localeCompare(
          String(b.fecha_inicio || ""),
        );
      });
    });
  }

  function openCaseCalendarPendingMini(root, shell, employeeId, employeeName) {
    openCaseCalendarRowsMini(root, shell, {
      label: "Pendientes vencidos",
      bulkComplete: true,
      icon: "pending_actions",
      tone: "danger",
      title: employeeName || "Funcionario asignado",
      load: function () {
        return loadCaseCalendarOverdueRows(root, employeeId);
      },
    });
  }

  // Solo la lista de vencidos (sin abrir el calendario mensual).
  function openCaseCalendarOverduePopup(root, employeeId, employeeName, options) {
    options = options || {};
    var host = createCaseCalendarHost(true);
    host._scmCaseCalendarOnClose =
      typeof options.onClose === "function" ? options.onClose : null;
    openCaseCalendarPendingMini(root, host, employeeId, employeeName);
  }

  function openCalendarCaseMonthPopup(
    root,
    employeeId,
    employeeName,
    selectedDate,
    options,
  ) {
    options = options || {};
    var currentMonth = caseCalendarMonthDate(selectedDate);
    var name = employeeName || "Funcionario asignado";
    var shell = createCaseCalendarHost(false);
    shell.innerHTML =
      '<div class="scm-cal-overlay" data-scm-case-calendar-popup>' +
      '<section class="scm-cal-dialog" role="dialog" aria-modal="true" aria-label="Calendario del funcionario">' +
      '<header class="scm-cal-head">' +
      '<div class="scm-cal-who"><span class="scm-cal-avatar" aria-hidden="true">' +
      escHtml(caseCalendarInitials(name)) +
      '</span><div class="min-w-0"><p class="scm-cal-eyebrow">Agenda del funcionario</p><h2 class="scm-cal-name">' +
      escHtml(name) +
      "</h2></div></div>" +
      '<div class="scm-cal-head-actions">' +
      '<button type="button" class="scm-cal-chip-btn" data-scm-case-calendar-pending>' +
      caseCalendarIcon("pending_actions") +
      '<span>Vencidos</span><b data-scm-case-calendar-overdue-count></b></button>' +
      '<button type="button" class="scm-cal-icon-btn" data-scm-case-calendar-close aria-label="Cerrar calendario">' +
      caseCalendarIcon("close") +
      "</button></div></header>" +
      '<div class="scm-cal-toolbar">' +
      '<div class="scm-cal-nav">' +
      '<button type="button" class="scm-cal-icon-btn" data-scm-case-calendar-prev aria-label="Mes anterior">' +
      caseCalendarIcon("chevron_left") +
      "</button>" +
      '<h3 class="scm-cal-month" data-scm-case-calendar-title>' +
      escHtml(caseCalendarMonthTitle(currentMonth)) +
      "</h3>" +
      '<button type="button" class="scm-cal-icon-btn" data-scm-case-calendar-next aria-label="Mes siguiente">' +
      caseCalendarIcon("chevron_right") +
      "</button>" +
      '<button type="button" class="scm-cal-btn scm-cal-btn--ghost scm-cal-btn--sm" data-scm-case-calendar-today>Hoy</button>' +
      "</div>" +
      '<div class="scm-cal-stats">' +
      '<span class="scm-cal-stat"><i class="scm-cal-dot is-done"></i><b data-scm-case-calendar-done-count>0</b> realizados</span>' +
      '<span class="scm-cal-stat"><i class="scm-cal-dot is-pending"></i><b data-scm-case-calendar-pending-count>0</b> pendientes</span>' +
      "</div></div>" +
      '<div class="scm-cal-body">' +
      '<div class="scm-cal-weekdays"><span>Lun</span><span>Mar</span><span>Mi&eacute;</span><span>Jue</span><span>Vie</span><span>S&aacute;b</span><span>Dom</span></div>' +
      '<div class="scm-cal-grid" data-scm-case-calendar-grid><div class="scm-cal-grid-empty">Cargando calendario...</div></div>' +
      "</div>" +
      '<footer class="scm-cal-foot"><div class="scm-cal-legend">' +
      '<span><i class="scm-cal-dot is-pending"></i>Pendiente</span>' +
      '<span><i class="scm-cal-dot is-overdue"></i>Vencido</span>' +
      '<span><i class="scm-cal-dot is-done"></i>Realizado</span>' +
      '<span><i class="scm-cal-dot is-holiday"></i>Festivo</span>' +
      "</div><span>Revisi&oacute;n preventiva: 45 min por visita</span></footer>" +
      "</section></div>";
    var overdueCount = shell.querySelector(
      "[data-scm-case-calendar-overdue-count]",
    );
    var refreshOverdue = function () {
      if (!employeeId || !overdueCount) return;
      loadCaseCalendarOverdueRows(root, employeeId)
        .then(function (rows) {
          overdueCount.textContent = rows.length ? String(rows.length) : "";
        })
        .catch(function () {});
    };
    var render = function () {
      renderCaseCalendarMonth(root, shell, employeeId, currentMonth);
      refreshOverdue();
    };
    var goToMonth = function (date) {
      currentMonth = new Date(date.getFullYear(), date.getMonth(), 1);
      render();
    };
    shell._scmCaseCalendarRender = render;
    shell._scmCaseCalendarEventTransferred =
      typeof options.onEventTransferred === "function"
        ? options.onEventTransferred
        : null;
    shell._scmCaseCalendarCloseOnTransferred =
      options.closeOnEventTransferred === true;
    shell.addEventListener("click", function (event) {
      var target = event.target;
      if (!target || !target.closest) return;
      if (target.closest("[data-scm-case-calendar-layer]")) return;
      if (target.closest("[data-scm-case-calendar-close]")) {
        closeCaseCalendarHost(shell);
      } else if (target.closest("[data-scm-case-calendar-prev]")) {
        goToMonth(
          new Date(currentMonth.getFullYear(), currentMonth.getMonth() - 1, 1),
        );
      } else if (target.closest("[data-scm-case-calendar-next]")) {
        goToMonth(
          new Date(currentMonth.getFullYear(), currentMonth.getMonth() + 1, 1),
        );
      } else if (target.closest("[data-scm-case-calendar-today]")) {
        goToMonth(new Date());
      } else if (target.closest("[data-scm-case-calendar-pending]")) {
        openCaseCalendarPendingMini(root, shell, employeeId, employeeName);
      }
    });
    render();
    var closeBtn = shell.querySelector("[data-scm-case-calendar-close]");
    if (closeBtn) closeBtn.focus();
  }

  // Cruces de la cita con la agenda del funcionario ese día (sin abrir el calendario).
  var caseAvailabilityRequestId = 0;
  function checkCalendarCaseAvailability(root, target, employeeId, dateValue, startValue, endValue) {
    if (!target) return;
    target.classList.remove("is-busy", "is-free");
    if (!employeeId) {
      target.textContent = "Este caso no tiene funcionario asignado.";
      return;
    }
    if (!dateValue || !startValue || !endValue) {
      target.textContent = "Elige fecha y hora para revisar la agenda del funcionario.";
      return;
    }
    var requestId = ++caseAvailabilityRequestId;
    target.textContent = "Revisando la agenda del funcionario...";
    calendarApiRequest(root, "filtrar_eventos_admin", {
      id_empleado: employeeId,
      fecha_inicio: dateValue,
      fecha_fin: dateValue,
      pagina: 1,
      limite: 100,
    })
      .then(function (json) {
        if (requestId !== caseAvailabilityRequestId) return;
        if (!json || !json.success) throw new Error("agenda");
        var from = dateValue + " " + startValue;
        var to = dateValue + " " + endValue;
        var rows = extractCalendarRows(json.data || []);
        var conflicts = rows.filter(function (row) {
          var rowStart = String(row.fecha_inicio || "").replace("T", " ").slice(0, 16);
          var rowEnd = String(row.fecha_fin || row.fecha_inicio || "").replace("T", " ").slice(0, 16);
          return rowStart < to && rowEnd > from;
        });
        if (!conflicts.length) {
          target.classList.add("is-free");
          target.textContent = rows.length
            ? "Franja libre. El funcionario tiene " + rows.length + " evento(s) ese día en otros horarios."
            : "Franja libre. El funcionario no tiene eventos ese día.";
          return;
        }
        target.classList.add("is-busy");
        target.innerHTML = "<strong>Cruce de horario:</strong> " + conflicts.slice(0, 3).map(function (row) {
          return escHtml((row.titulo || "Evento") + " (" + String(row.fecha_inicio || "").slice(11, 16) + " - " + String(row.fecha_fin || "").slice(11, 16) + ")");
        }).join("; ") + (conflicts.length > 3 ? " y otros." : ".") + " Puedes agendar igual o elegir otra hora.";
      })
      .catch(function () {
        if (requestId !== caseAvailabilityRequestId) return;
        target.textContent = "No se pudo revisar la agenda. Usa «Ver agenda en paralelo».";
      });
  }

  function openCalendarCaseEventEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var root = findRootFromNode(caseBtn);
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = String(caseBtn.dataset.ticketPk || "").trim();
    var employeeId = String(caseBtn.dataset.empleadoId || "").trim();
    var caseRuntime = parseRuntime(root) || {};
    var creatorId = String((caseRuntime.config && caseRuntime.config.calendar_current_employee_id) || "").trim();
    var employeeName = String(
      caseBtn.dataset.empleado || caseBtn.dataset.asignado || "",
    ).trim();
    var contractLabel = String(caseBtn.dataset.contrato || "").trim();
    var asuntoLabel = String(caseBtn.dataset.asunto || "").trim();
    var addressLabel = String(caseBtn.dataset.direccion || "").trim();
    var propertyCode = getCasePropertyCode(caseBtn, modal) || "-";
    var logicalTicket = String(
      caseBtn.dataset.ticket || caseBtn.dataset.idTicket || ticketPk || "",
    )
      .replace(/^#+/, "")
      .trim();
    var tenantLabel = String(
      caseBtn.dataset.arrendatario || caseBtn.dataset.solicitante || "",
    ).trim();
    var mapsUrl = String(caseBtn.dataset.ubicacionGoogleMaps || "").trim();
    var employeeParts = employeeName.split(/\s+/).filter(Boolean);
    var employeeInitials = employeeParts.length
      ? (
          employeeParts[0].charAt(0) +
          (employeeParts.length > 1
            ? employeeParts[employeeParts.length - 1].charAt(0)
            : "")
        ).toUpperCase()
      : "FI";
    var today = new Date();
    var yyyy = today.getFullYear();
    var mm = String(today.getMonth() + 1).padStart(2, "0");
    var dd = String(today.getDate()).padStart(2, "0");
    var dateValue = yyyy + "-" + mm + "-" + dd;
    if (title) title.textContent = "Agendar cita del caso";
    setCaseSubmodalMeta(sub, caseBtn);
    sub.classList.add("scm-case-submodal--schedule");
    if (body) {
      body.innerHTML =
        '<form class="scm-calendar-case-form scm-calendar-case-form-modern" method="post" autocomplete="off">' +
        '<input type="hidden" name="id_ticket" value="' +
        escHtml(ticketPk) +
        '">' +
        '<input type="hidden" name="id_empleado" value="' +
        escHtml(employeeId) +
        '">' +
        '<input type="hidden" name="es_cita" value="si">' +
        '<div class="scm-calendar-case-kicker"><span>Caso #' +
        escHtml(logicalTicket || ticketPk || "-") +
        "</span><b>M&oacute;dulo de Asignaciones T&eacute;cnicas</b></div>" +
        '<div class="scm-calendar-case-alert"><span aria-hidden="true">!</span><p>Se crear&aacute; el evento en el calendario t&eacute;cnico y quedar&aacute; sincronizado con el caso #' +
        escHtml(logicalTicket || ticketPk || "-") +
        " y la agenda del funcionario asignado.</p></div>" +
        '<div class="scm-calendar-case-grid">' +
        '<label class="scm-seg-field"><span>T&iacute;tulo del evento</span><input class="input input-bordered input-sm scm-input" name="titulo" required value="' +
        escHtml(buildCaseCalendarTitle("", contractLabel, ticketPk)) +
        '" data-auto-calendar-title="1"></label>' +
        '<label class="scm-seg-field"><span>Categor&iacute;a</span><select class="select select-bordered select-sm scm-select" name="id_categoria" required data-scm-calendar-case-categories><option value="">Cargando...</option></select></label>' +
        '<label class="scm-seg-field"><span>Fecha</span><input class="input input-bordered input-sm scm-input" type="date" name="fecha" required value="' +
        escHtml(dateValue) +
        '"></label>' +
        '<label class="scm-seg-field"><span>Hora inicio</span><input class="input input-bordered input-sm scm-input" type="time" name="hora_inicio" required></label>' +
        '<label class="scm-seg-field"><span>Hora fin</span><input class="input input-bordered input-sm scm-input" type="time" name="hora_fin" required></label>' +
        '<label class="scm-seg-field scm-calendar-field-full"><span>Ubicaci&oacute;n del inmueble' +
        (mapsUrl
          ? ' <a href="' +
            escHtml(mapsUrl) +
            '" target="_blank" rel="noopener">Ver en Google Maps</a>'
          : "") +
        '</span><input class="input input-bordered input-sm scm-input" name="ubicacion" value="' +
        escHtml(addressLabel && addressLabel !== "-" ? addressLabel : "") +
        '" data-auto-calendar-location="1"></label>' +
        '<label class="scm-seg-field scm-calendar-field-full"><span>Descripci&oacute;n e instrucciones</span><textarea class="textarea textarea-bordered scm-input" name="descripcion" rows="4" required data-auto-calendar-text="1">' +
        escHtml(asuntoLabel && asuntoLabel !== "-" ? asuntoLabel : "") +
        "</textarea><small>Se autocompleta con el texto de cita y puedes editarlo si necesitas ajustar el mensaje.</small></label>" +
        "</div>" +
        '<div class="scm-calendar-case-tools"><div class="scm-calendar-case-assignee"><span class="scm-calendar-case-avatar">' +
        escHtml(employeeInitials) +
        "</span><div><strong>" +
        escHtml(employeeName || "Funcionario asignado") +
        '</strong><span>' +
        escHtml(
          [
            propertyCode && propertyCode !== "-" ? "Inmueble " + propertyCode : "",
            tenantLabel ? "Arrendatario: " + tenantLabel : "",
          ]
            .filter(Boolean)
            .join(" · ") || "Revisa la agenda sin cerrar este formulario.",
        ) +
        '</span></div></div><button type="button" class="scm-case-work-btn scm-calendar-case-open-btn" data-scm-calendar-case-open-month>Ver agenda en paralelo</button></div>' +
        '<p class="scm-calendar-case-availability" data-scm-case-availability aria-live="polite">Elige fecha y hora para revisar la agenda del funcionario.</p>' +
        '<div class="scm-seg-actions"><span class="scm-calendar-case-footnote">Notificaci&oacute;n por WhatsApp y correo activa</span><button type="button" class="scm-btn-secondary" data-scm-case-submodal-cancel>Cancelar</button><button type="submit" class="scm-btn-primary">Crear y Notificar Evento</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
        "</form>";
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");

    var form = body ? body.querySelector(".scm-calendar-case-form") : null;
    var categorySelect = body
      ? body.querySelector("[data-scm-calendar-case-categories]")
      : null;
    var titleInput = form ? form.querySelector('[name="titulo"]') : null;
    var locationInput = form ? form.querySelector('[name="ubicacion"]') : null;
    var descriptionInput = form
      ? form.querySelector('[name="descripcion"]')
      : null;
    var dateInput = form ? form.querySelector('[name="fecha"]') : null;
    var startInput = form ? form.querySelector('[name="hora_inicio"]') : null;
    var endInput = form ? form.querySelector('[name="hora_fin"]') : null;
    var calendarMonthBtn = form
      ? form.querySelector("[data-scm-calendar-case-open-month]")
      : null;
    var cancelBtn = form
      ? form.querySelector("[data-scm-case-submodal-cancel]")
      : null;
    var availabilityNote = form ? form.querySelector("[data-scm-case-availability]") : null;
    function refreshCaseAvailability() {
      checkCalendarCaseAvailability(
        root,
        availabilityNote,
        employeeId,
        dateInput ? dateInput.value : "",
        startInput ? startInput.value : "",
        endInput ? endInput.value : "",
      );
    }
    [dateInput, startInput, endInput].forEach(function (input) {
      if (input) input.addEventListener("change", refreshCaseAvailability);
    });
    refreshCaseAvailability();
    function maybeAutofillCaseCalendarFields(force) {
      var categoryName = selectedCalendarCategoryName(categorySelect);
      if (titleInput) {
        var nextTitle = buildCaseCalendarTitle(
          categoryName,
          contractLabel,
          ticketPk,
        );
        if (
          nextTitle &&
          (force ||
            !titleInput.value ||
            titleInput.getAttribute("data-auto-calendar-title") === "1")
        ) {
          titleInput.value = nextTitle;
          titleInput.setAttribute("data-auto-calendar-title", "1");
        }
      }
      if (
        locationInput &&
        addressLabel &&
        addressLabel !== "-" &&
        (force ||
          !locationInput.value ||
          locationInput.getAttribute("data-auto-calendar-location") === "1")
      ) {
        locationInput.value = addressLabel;
        locationInput.setAttribute("data-auto-calendar-location", "1");
      }
      if (!descriptionInput || !dateInput || !startInput || !endInput) return;
      if (
        !dateInput.value ||
        !startInput.value ||
        !endInput.value ||
        !categoryName
      )
        return;
      if (
        descriptionInput.value &&
        descriptionInput.getAttribute("data-auto-calendar-text") !== "1"
      )
        return;
      descriptionInput.value = buildCaseCalendarDescription(
        categoryName,
        dateInput.value,
        startInput.value,
        endInput.value,
        asuntoLabel,
      );
      descriptionInput.setAttribute("data-auto-calendar-text", "1");
    }
    loadCalendarCategories(root)
      .then(function (rows) {
        if (!categorySelect) return;
        categorySelect.innerHTML =
          '<option value="">Selecciona categoria</option>';
        administrativeCalendarCategories(rows, root).forEach(function (row) {
          var id = String(row.id || row._ID || row.id_categoria || "").trim();
          var name = calendarCategoryLabel(row) || id;
          if (!id) return;
          categorySelect.innerHTML +=
            '<option value="' +
            escHtml(id) +
            '">' +
            escHtml(name) +
            "</option>";
        });
        maybeAutofillCaseCalendarFields(false);
      })
      .catch(function (error) {
        if (categorySelect) {
          categorySelect.innerHTML =
            '<option value="">No se pudieron cargar categorias</option>';
        }
        scmNotify(
          "error",
          error.message || "No se pudieron cargar categorias.",
        );
      });

    if (form) {
      [categorySelect, dateInput, startInput, endInput].forEach(
        function (field) {
          if (!field) return;
          field.addEventListener("change", function () {
            maybeAutofillCaseCalendarFields(false);
          });
        },
      );
      if (titleInput) {
        titleInput.addEventListener("input", function () {
          titleInput.setAttribute("data-auto-calendar-title", "0");
        });
      }
      if (locationInput) {
        locationInput.addEventListener("input", function () {
          locationInput.setAttribute("data-auto-calendar-location", "0");
        });
      }
      if (descriptionInput) {
        descriptionInput.addEventListener("input", function () {
          descriptionInput.setAttribute("data-auto-calendar-text", "0");
        });
      }
      if (calendarMonthBtn) {
        calendarMonthBtn.addEventListener("click", function () {
          openCalendarCaseMonthPopup(
            root,
            employeeId,
            employeeName,
            dateInput ? dateInput.value : "",
            { closeOnEventTransferred: false },
          );
        });
      }
      if (cancelBtn) {
        cancelBtn.addEventListener("click", function () {
          closeCaseSubmodal(modal);
        });
      }
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        if (!employeeId) {
          scmNotify(
            "error",
            "Este caso no tiene id_empleado para agendar la cita.",
          );
          return;
        }
        if (!isCalendarEmployeeAllowed(root, employeeId)) {
          scmNotify(
            "error",
            "El funcionario asignado no pertenece a los cargos visibles del calendario.",
          );
          return;
        }
        var submitBtn = form.querySelector("button[type='submit']");
        var msg = form.querySelector(".scm-seg-msg");
        var fd = new FormData(form);
        var dateValue = String(fd.get("fecha") || "");
        var startValue = String(fd.get("hora_inicio") || "");
        var endValue = String(fd.get("hora_fin") || "");
        var timeError = validateCalendarCaseEventTimes(
          dateValue,
          startValue,
          endValue,
        );
        if (timeError) {
          if (msg) {
            msg.textContent = timeError;
            msg.classList.add("error");
          }
          scmNotify("error", timeError, "Calendario");
          return;
        }
        var payload = {
          titulo: fd.get("titulo") || "",
          descripcion: fd.get("descripcion") || "",
          ubicacion: fd.get("ubicacion") || "",
          fecha_inicio: dateValue + " " + startValue + ":00",
          fecha_fin: dateValue + " " + endValue + ":00",
          id_empleado: employeeId,
          creado_por: creatorId,
          id_categoria: fd.get("id_categoria") || "",
          id_ticket: ticketPk,
          es_cita: "si",
          estado_administrativo: "Por inspeccionar",
        };
        if (submitBtn) submitBtn.disabled = true;
        if (msg) {
          msg.textContent = "Creando evento...";
          msg.classList.remove("error");
        }
        calendarApiRequest(root, "crear_evento", payload)
          .then(function (json) {
            if (!isCalendarOverdueBlock(json)) return json;
            return confirmCalendarOverdueOverride(json).then(function (ok) {
              if (!ok) {
                throw new Error(
                  "Creación cancelada: el funcionario tiene eventos vencidos.",
                );
              }
              if (msg) msg.textContent = "Creando evento con vencidos...";
              payload.permitir_vencidos = "1";
              return calendarApiRequest(root, "crear_evento", payload);
            });
          })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.message) || "No se pudo crear el evento.",
              );
            }
            if (msg) msg.textContent = json.message || "Evento creado.";
            scmNotify(
              "success",
              json.message || "Evento creado.",
              "Calendario",
            );
            return notifyCalendarAppointment(root, [
              Object.assign({}, payload, {
                categoria: selectedCalendarCategoryName(categorySelect),
              }),
            ]).then(function (notifyResult) {
              showCalendarCitaNotificationResult(notifyResult, msg);
              return json;
            });
          })
          .then(function () {
            if (root && typeof window.CustomEvent === "function") {
              root.dispatchEvent(
                new CustomEvent("scm:case-action-saved", {
                  detail: { ticketPk: ticketPk, fromNode: form },
                }),
              );
            }
          })
          .catch(function (error) {
            if (msg) {
              msg.textContent = error.message || "No se pudo crear el evento.";
              msg.classList.add("error");
            }
            scmNotify("error", error.message || "No se pudo crear el evento.");
          })
          .finally(function () {
            if (submitBtn) submitBtn.disabled = false;
          });
      });
    }
  }

  function renderNotifyTargets(exclude, checkedValues) {
    exclude = Array.isArray(exclude) ? exclude : [];
    checkedValues = Array.isArray(checkedValues) ? checkedValues : null;
    var all = [
      { value: "solicitante", label: "Solicitante" },
      { value: "arrendatario", label: "Arrendatario" },
      { value: "propietario", label: "Propietario" },
      { value: "empleado", label: "Empleado" },
      { value: "admin", label: "Administrativos" },
    ];
    var html =
      '<input type="hidden" name="notify_recipients_present" value="1">' +
      '<fieldset class="scm-notify-targets"><legend>Notificar por correo</legend>';
    all.forEach(function (opt) {
      if (exclude.indexOf(opt.value) !== -1) return;
      var checked = checkedValues
        ? checkedValues.indexOf(opt.value) !== -1
        : true;
      html +=
        '<label class="scm-seg-check"><input type="checkbox" name="notify_recipients[]" value="' +
        opt.value +
        '"' +
        (checked ? " checked" : "") +
        "> " +
        opt.label +
        "</label>";
    });
    html +=
      '<label class="scm-seg-check scm-seg-check--none"><input type="checkbox" name="notify_recipients[]" value="none"> Ninguno</label>';
    html += "</fieldset>";
    return html;
  }

  function normalizeIndicativo(value) {
    value = String(value || "").replace(/[^0-9+]/g, "");
    if (!value) return "";
    return value.charAt(0) === "+" ? value : "+" + value.replace(/^\++/, "");
  }

  // Cierre manual con acta pendiente (p. ej. el arrendatario no quiere firmar): el acta sigue vigente.
  function confirmPendingActClose(message, actId) {
    var text = (message || "Este caso tiene un acta pendiente de firma.") +
      " Si lo cierras, el acta" + (actId ? " #" + actId : "") + " seguirá vigente: si el destinatario la firma después, el caso quedará cerrado con el acta. Quedará registrado en el historial.";
    if (window.Swal && typeof window.Swal.fire === "function") {
      return window.Swal.fire({
        icon: "warning",
        title: "¿Seguro que deseas cerrar el caso?",
        text: text,
        showCancelButton: true,
        confirmButtonText: "Sí, cerrar caso",
        cancelButtonText: "No, volver",
        confirmButtonColor: "#b42318",
        focusCancel: true,
      }).then(function (result) {
        return !!(result && result.isConfirmed);
      });
    }
    return Promise.resolve(window.confirm("¿Seguro que deseas cerrar el caso?\n\n" + text));
  }

  function indicativoFieldHtml(name, value, options) {
    value = normalizeIndicativo(value || "+57");
    options = Array.isArray(options) ? options : [];
    if (!options.length) {
      return (
        '<label class="scm-seg-field"><span>Indicativo</span><input class="input input-bordered input-sm scm-input" name="' +
        escHtml(name) +
        '" type="text" value="' +
        escHtml(value) +
        '" placeholder="+57"></label>'
      );
    }

    var found = false;
    var html =
      '<label class="scm-seg-field"><span>Indicativo</span><select class="select select-bordered select-sm scm-select" name="' +
      escHtml(name) +
      '">';
    options.forEach(function (opt) {
      var code = normalizeIndicativo(opt && opt.codigo);
      if (!code) return;
      var label = String((opt && opt.label) || code);
      if (code === value) found = true;
      html +=
        '<option value="' +
        escHtml(code) +
        '"' +
        (code === value ? " selected" : "") +
        ">" +
        escHtml(label) +
        "</option>";
    });
    if (value && !found) {
      html +=
        '<option value="' +
        escHtml(value) +
        '" selected>' +
        escHtml(value) +
        "</option>";
    }
    return html + "</select></label>";
  }

  function normalizeContactRole(role) {
    role = String(role || "")
      .trim()
      .toLowerCase();
    return role === "owner" || role === "tenant" ? role : "all";
  }

  function openContactEditor(modal, caseBtn, role) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    role = normalizeContactRole(role);
    var root = findRootFromNode(caseBtn);
    var runtime = root ? parseRuntime(root) || {} : {};
    var indicativos = runtime.indicativos || [];
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    var ownerFields =
      '<fieldset class="scm-contact-edit-group scm-contact-edit-group-owner"><legend><span class="material-symbols-outlined">person_pin</span> Propietario</legend>' +
      '<label class="scm-seg-field"><span>Nombre</span><input class="input input-bordered input-sm scm-input" name="propietario" type="text" value="' +
      escHtml(caseBtn.dataset.propietario || "") +
      '"></label>' +
      '<label class="scm-seg-field"><span>Correo</span><input class="input input-bordered input-sm scm-input" name="correo_propietario" type="email" value="' +
      escHtml(caseBtn.dataset.correoPropietario || "") +
      '"></label>' +
      indicativoFieldHtml(
        "indicativo_propietario",
        caseBtn.dataset.indicativoPropietario || "",
        indicativos,
      ) +
      '<label class="scm-seg-field"><span>Celular</span><input class="input input-bordered input-sm scm-input" name="celular_propietario" type="text" value="' +
      escHtml(caseBtn.dataset.celularPropietario || "") +
      '"></label>' +
      "</fieldset>";
    var tenantFields =
      '<fieldset class="scm-contact-edit-group scm-contact-edit-group-tenant"><legend><span class="material-symbols-outlined">group</span> Arrendatario</legend>' +
      '<label class="scm-seg-field"><span>Nombre</span><input class="input input-bordered input-sm scm-input" name="arrendatario" type="text" value="' +
      escHtml(caseBtn.dataset.arrendatario || "") +
      '"></label>' +
      '<label class="scm-seg-field"><span>Correo</span><input class="input input-bordered input-sm scm-input" name="correo_arrendatario" type="email" value="' +
      escHtml(caseBtn.dataset.correoArrendatario || "") +
      '"></label>' +
      indicativoFieldHtml(
        "indicativo_arrendatario",
        caseBtn.dataset.indicativoArrendatario || "",
        indicativos,
      ) +
      '<label class="scm-seg-field"><span>Celular</span><input class="input input-bordered input-sm scm-input" name="celular_arrendatario" type="text" value="' +
      escHtml(caseBtn.dataset.celularArrendatario || "") +
      '"></label>' +
      "</fieldset>";
    var ownerHidden =
      '<input type="hidden" name="propietario" value="' +
      escHtml(caseBtn.dataset.propietario || "") +
      '">' +
      '<input type="hidden" name="correo_propietario" value="' +
      escHtml(caseBtn.dataset.correoPropietario || "") +
      '">' +
      '<input type="hidden" name="indicativo_propietario" value="' +
      escHtml(caseBtn.dataset.indicativoPropietario || "") +
      '">' +
      '<input type="hidden" name="celular_propietario" value="' +
      escHtml(caseBtn.dataset.celularPropietario || "") +
      '">';
    var tenantHidden =
      '<input type="hidden" name="arrendatario" value="' +
      escHtml(caseBtn.dataset.arrendatario || "") +
      '">' +
      '<input type="hidden" name="correo_arrendatario" value="' +
      escHtml(caseBtn.dataset.correoArrendatario || "") +
      '">' +
      '<input type="hidden" name="indicativo_arrendatario" value="' +
      escHtml(caseBtn.dataset.indicativoArrendatario || "") +
      '">' +
      '<input type="hidden" name="celular_arrendatario" value="' +
      escHtml(caseBtn.dataset.celularArrendatario || "") +
      '">';
    var visibleFields = ownerFields + tenantFields;
    var hiddenFields = "";
    if (role === "owner") {
      visibleFields = ownerFields;
      hiddenFields = tenantHidden;
    } else if (role === "tenant") {
      visibleFields = tenantFields;
      hiddenFields = ownerHidden;
    }
    sub.classList.add("scm-case-submodal--contacts");
    if (title) {
      title.textContent =
        role === "owner"
          ? "Editar datos del propietario"
          : role === "tenant"
            ? "Editar datos del arrendatario"
            : "Editar datos de titulares";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML =
        '<form class="scm-contact-update-form scm-contact-editor-modern scm-contact-shell" method="post" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        hiddenFields +
        '<div class="scm-contact-editor-note"><span class="material-symbols-outlined">info</span><p>Los cambios actualizan las fichas vinculadas al caso y conservan el contexto del inmueble.</p></div>' +
        '<div class="scm-contact-edit-grid' +
        (role === "all" ? "" : " scm-contact-edit-single") +
        '">' +
        visibleFields +
        "</div>" +
        '<div class="scm-contact-audit-note"><span class="material-symbols-outlined">lock</span> Edición auditada bajo protocolo RGPD / Habeas Data</div>' +
        '<div class="scm-seg-actions scm-contact-footer-actions"><button type="button" class="scm-btn-secondary" data-scm-case-submodal-cancel>Cancelar</button><button type="submit" class="scm-btn-primary"><span class="material-symbols-outlined">check</span> Guardar cambios</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
        "</form>";
      var cancelBtn = body.querySelector("[data-scm-case-submodal-cancel]");
      if (cancelBtn) {
        cancelBtn.addEventListener("click", function () {
          closeCaseSubmodal(modal);
        });
      }
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function renderContactViewerHtml(caseBtn, role) {
    role = normalizeContactRole(role);
    function line(label, value) {
      value = String(value || "").trim();
      return value
        ? "<dt>" +
            escHtml(label) +
            "</dt><dd><strong>" +
            escHtml(value) +
            "</strong></dd>"
        : "";
    }

    var propietario =
      line("Nombre", caseBtn.dataset.propietario || "") +
      line("Correo", caseBtn.dataset.correoPropietario || "") +
      line(
        "Celular",
        [
          caseBtn.dataset.indicativoPropietario || "",
          caseBtn.dataset.celularPropietario || "",
        ]
          .join(" ")
          .trim(),
      );
    var arrendatario =
      line("Nombre", caseBtn.dataset.arrendatario || "") +
      line("Correo", caseBtn.dataset.correoArrendatario || "") +
      line(
        "Celular",
        [
          caseBtn.dataset.indicativoArrendatario || "",
          caseBtn.dataset.celularArrendatario || "",
        ]
          .join(" ")
          .trim(),
      );
    return (
      '<div class="scm-contact-shell">' +
      '<div class="scm-contact-editor-note"><span class="material-symbols-outlined">info</span><p>Los cambios realizados actualizarán de forma inmediata las fichas vinculadas al inmueble y las notificaciones automatizadas del sistema.</p></div>' +
      '<div class="scm-contact-view-actions"><button type="button" class="scm-contact-view-edit-btn" data-scm-edit-contacts-from-view data-scm-contact-role="' +
      escHtml(role) +
      '"><span class="material-symbols-outlined">edit</span> Editar datos</button></div>' +
      '<div class="scm-contact-view-grid scm-contact-view-modern' +
      (role === "all" ? "" : " scm-contact-view-single") +
      '">' +
      (role !== "tenant"
        ? '<section class="scm-contact-view-card scm-contact-view-card-owner"><div class="scm-contact-view-card-head"><h5>Propietario</h5><span>Titular registrado</span></div>' +
          (propietario
            ? '<dl class="scm-detail-list">' + propietario + "</dl>"
            : '<p class="scm-muted">Sin datos de propietario.</p>') +
          "</section>"
        : "") +
      (role !== "owner"
        ? '<section class="scm-contact-view-card scm-contact-view-card-tenant"><div class="scm-contact-view-card-head"><h5>Arrendatario</h5><span>Arrendatario activo</span></div>' +
          (arrendatario
            ? '<dl class="scm-detail-list">' + arrendatario + "</dl>"
            : '<p class="scm-muted">Sin datos de arrendatario.</p>') +
          "</section>"
        : "") +
      "</div>" +
      '<div class="scm-contact-view-footer"><span><span class="material-symbols-outlined">lock</span> Edición auditada bajo protocolo RGPD / Habeas Data</span></div>' +
      "</div>"
    );
  }

  function openContactViewer(modal, caseBtn, role) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    role = normalizeContactRole(role);
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    sub.classList.add("scm-case-submodal--contacts");
    if (title) {
      title.textContent =
        role === "owner"
          ? "Datos del propietario"
          : role === "tenant"
            ? "Datos del arrendatario"
            : "Contactos del caso y titulares";
    }
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML = renderContactViewerHtml(caseBtn, role);
      var editBtn = body.querySelector("[data-scm-edit-contacts-from-view]");
      if (editBtn) {
        editBtn.addEventListener("click", function () {
          openContactEditor(
            modal,
            caseBtn,
            editBtn.dataset.scmContactRole || role,
          );
        });
      }
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openPropertyMapViewer(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    if (title) title.textContent = "Mapa del inmueble";
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML = renderCaseLocationPanel(caseBtn, modal, false);
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function hasPerturbacionValue(rawValue) {
    var value = String(rawValue || "")
      .trim()
      .toLowerCase();
    if (
      !value ||
      value === "0" ||
      value === "no" ||
      value === "false" ||
      value === "null"
    ) {
      return false;
    }
    var num = Number(value);
    if (!isNaN(num)) {
      return num > 0;
    }
    return true;
  }

  function openLlavesDetail(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var detail = getLlavesDetailPayload(caseBtn);

    if (title) title.textContent = detail.title;
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML = detail.html;
      prependCaseLocationPanel(body, caseBtn, modal);
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openConsultorEntregaDetail(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var detail = getConsultorEntregaDetailPayload(caseBtn);

    if (title) title.textContent = detail.title;
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML = detail.html;
      prependCaseLocationPanel(body, caseBtn, modal);
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function getLlavesDetailPayload(caseBtn) {
    var ubicacion = String(caseBtn.dataset.ubicacionLlaves || "").trim();
    var persona = String(caseBtn.dataset.personaLlaves || "").trim();
    var contacto = String(caseBtn.dataset.contactoLlaves || "").trim();
    var html = "";

    if (!ubicacion && !persona && !contacto) {
      html =
        '<p class="scm-muted">No hay informaci\u00f3n de llaves registrada.</p>';
    } else {
      html = '<dl class="scm-detail-list">';
      if (ubicacion)
        html +=
          "<dt>Ubicaci\u00f3n</dt><dd><strong>" +
          escHtml(ubicacion) +
          "</strong></dd>";
      if (persona)
        html +=
          "<dt>Persona</dt><dd><strong>" + escHtml(persona) + "</strong></dd>";
      if (contacto)
        html +=
          "<dt>Contacto</dt><dd><strong>" +
          escHtml(contacto) +
          "</strong></dd>";
      html += "</dl>";
    }

    return {
      title: "Ubicaci\u00f3n de llaves",
      html: html,
    };
  }

  function getConsultorEntregaDetailPayload(caseBtn) {
    var nombre = String(caseBtn.dataset.consultorEntrega || "").trim();
    var celular = String(caseBtn.dataset.consultorEntregaCelular || "").trim();
    var correo = String(caseBtn.dataset.consultorEntregaCorreo || "").trim();
    var html = "";

    if (!nombre && !celular && !correo) {
      html =
        '<p class="scm-muted">No hay informaci\u00f3n del consultor/a de entrega registrada.</p>';
    } else {
      html = '<dl class="scm-detail-list">';
      if (nombre)
        html +=
          "<dt>Nombre</dt><dd><strong>" + escHtml(nombre) + "</strong></dd>";
      if (celular)
        html +=
          "<dt>Celular</dt><dd><strong>" + escHtml(celular) + "</strong></dd>";
      if (correo)
        html +=
          "<dt>Correo</dt><dd><strong>" + escHtml(correo) + "</strong></dd>";
      html += "</dl>";
    }

    return {
      title: "Consultor/a de entrega",
      html: html,
    };
  }

  function ensureStandaloneDetailModal(root) {
    if (!root) {
      return null;
    }
    var existing = root.querySelector(".scm-standalone-detail-modal");
    if (existing) {
      return existing;
    }

    var wrap = document.createElement("div");
    wrap.className = "scm-standalone-detail-modal";
    wrap.setAttribute("aria-hidden", "true");
    wrap.innerHTML =
      '<div class="scm-standalone-detail-dialog" role="dialog" aria-modal="true">' +
      '<button type="button" class="scm-standalone-detail-close" aria-label="Cerrar detalle">&times;</button>' +
      '<div class="scm-standalone-detail-head"><h4 class="scm-standalone-detail-title">Detalle</h4><p class="scm-standalone-detail-meta"></p></div>' +
      '<div class="scm-standalone-detail-body"></div>' +
      "</div>";
    root.appendChild(wrap);

    function closeStandaloneDetail() {
      wrap.classList.remove("open");
      wrap.setAttribute("aria-hidden", "true");
      document.body.classList.remove("scm-modal-open");
    }

    var closeBtn = wrap.querySelector(".scm-standalone-detail-close");
    if (closeBtn) {
      closeBtn.addEventListener("click", closeStandaloneDetail);
    }

    return wrap;
  }

  function openStandaloneDetail(root, detail) {
    var modal = ensureStandaloneDetailModal(root);
    if (!modal || !detail) {
      return;
    }
    var title = modal.querySelector(".scm-standalone-detail-title");
    var meta = modal.querySelector(".scm-standalone-detail-meta");
    var body = modal.querySelector(".scm-standalone-detail-body");
    if (title) {
      title.textContent = detail.title || "Detalle";
    }
    if (body) {
      body.innerHTML = detail.html || "";
      prependCaseLocationPanel(body, detail.caseBtn || null, modal);
    }
    if (detail.caseBtn && detail.caseBtn.dataset) {
      modal.dataset.ticketPk = detail.caseBtn.dataset.ticketPk || "";
      modal.dataset.idInmuebleWeb = detail.caseBtn.dataset.idInmuebleWeb || "";
      modal.dataset.idInmuebleData =
        detail.caseBtn.dataset.idInmuebleData || "";
      modal.dataset.ubicacionGoogleMaps =
        detail.caseBtn.dataset.ubicacionGoogleMaps || "";
      modal.dataset.direccion = detail.caseBtn.dataset.direccion || "";
    }
    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");
    document.body.classList.add("scm-modal-open");
  }

  function openPerturbacionDetail(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var perturbacion = String(caseBtn.dataset.perturbacion || "").trim();
    var justificacion = String(
      caseBtn.dataset.justificacionPerturbacion || "",
    ).trim();
    var resumenRaw = String(
      caseBtn.dataset.resumenCalculoPerturbacion || "",
    ).trim();

    if (title) title.textContent = "Resumen t\u00e9cnico de perturbaci\u00f3n";

    if (
      !hasPerturbacionValue(perturbacion) &&
      resumenRaw === "" &&
      justificacion === ""
    ) {
      if (body)
        body.innerHTML =
          '<p class="scm-muted">Este caso no tiene perturbaci\u00f3n registrada.</p>';
      setCaseSubmodalMeta(sub, caseBtn);
      prependCaseLocationPanel(body, caseBtn, modal);
      sub.classList.add("open");
      sub.setAttribute("aria-hidden", "false");
      return;
    }

    var data = null;
    if (resumenRaw !== "") {
      try {
        data = JSON.parse(resumenRaw);
      } catch (e) {
        data = null;
      }
    }

    function moneyFmt(val) {
      var num = parseFloat(String(val).replace(/[^0-9.-]/g, ""));
      if (isNaN(num) || num === 0) return "$0";
      return "$" + Math.round(num).toLocaleString("es-CO");
    }

    var tipo = data && data.tipo_valoracion ? data.tipo_valoracion : "";
    var actividad =
      data && data.actividad_comercial ? data.actividad_comercial : "";
    var criterios = data && Array.isArray(data.criterios) ? data.criterios : [];
    var porcentaje =
      data && data.perturbacion
        ? data.perturbacion.porcentaje != null
          ? data.perturbacion.porcentaje
          : perturbacion
        : perturbacion;
    var nivel = data && data.perturbacion ? data.perturbacion.nivel || "" : "";
    var descripcion =
      data && data.perturbacion ? data.perturbacion.descripcion || "" : "";
    var bonificacion =
      data && data.bonificacion_sugerida != null
        ? data.bonificacion_sugerida
        : caseBtn.dataset.valorBonificacion || 0;
    var codigo = data && data.inmueble ? data.inmueble.codigo || "" : "";
    var areaTotal =
      data && data.inmueble ? data.inmueble.area_construida || 0 : 0;
    var areaAfect =
      data && data.inmueble
        ? data.inmueble.area_afectada || 0
        : caseBtn.dataset.areaAfectada || 0;
    var canonTotal = data && data.inmueble ? data.inmueble.canon_total || 0 : 0;
    var idTicket = data && data.ticket ? data.ticket.id_ticket || "" : "";
    var fechaTicket = data && data.ticket ? data.ticket.fecha_ticket || "" : "";
    var fechaCot =
      data && data.ticket ? data.ticket.fecha_cotizacion || "" : "";
    var diasTicket =
      data && data.ticket ? data.ticket.dias_desde_ticket || 0 : 0;
    var duracion = data && data.ticket ? data.ticket.duracion_trabajo || 0 : 0;
    var diasCalc =
      data && data.ticket ? data.ticket.dias_afectacion_calculados || 0 : 0;

    var styles =
      '<style id="skc-rp-styles">' +
      ".skc-rp{background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:20px;font-family:inherit;box-shadow:0 8px 24px rgba(15,23,42,.08);}" +
      ".skc-rp-hdr{display:flex;flex-wrap:wrap;justify-content:space-between;gap:10px;align-items:center;margin-bottom:14px;}" +
      ".skc-rp-title{font-size:17px;font-weight:900;color:#111827;margin:0 0 3px;}" +
      ".skc-rp-subtitle{font-size:12px;color:#6b7280;}" +
      ".skc-rp-badge{display:inline-flex;align-items:center;border-radius:999px;padding:5px 10px;font-size:12px;font-weight:800;background:#eff6ff;color:#1d4ed8;margin:2px;}" +
      ".skc-rp-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:12px 0;}" +
      ".skc-rp-card{border:1px solid #e5e7eb;background:#f9fafb;border-radius:12px;padding:12px;}" +
      ".skc-rp-card.rp-primary{background:linear-gradient(135deg,#404041,#63605B);color:#fff;border-color:transparent;}" +
      ".skc-rp-card.rp-success{background:#f0fdf4;border-color:#bbf7d0;}" +
      ".skc-rp-lbl{font-size:11px;color:#6b7280;font-weight:700;margin-bottom:4px;}" +
      ".skc-rp-card.rp-primary .skc-rp-lbl{color:rgba(255,255,255,.75);}" +
      ".skc-rp-val{font-size:19px;font-weight:900;color:#111827;line-height:1.1;}" +
      ".skc-rp-card.rp-primary .skc-rp-val{color:#fff;}" +
      ".skc-rp-money{color:#15803d;}" +
      ".skc-rp-sec{font-size:13px;font-weight:900;color:#111827;margin:14px 0 6px;}" +
      ".skc-rp-txt{font-size:12px;color:#374151;line-height:1.55;}" +
      ".skc-rp-formula{background:#fff7ed;color:#7c2d12;border:1px solid #fed7aa;border-radius:12px;padding:10px;font-size:12px;line-height:1.7;}" +
      ".skc-rp-crits{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin-top:8px;}" +
      ".skc-rp-crit{background:#f9fafb;border:1px solid #e5e7eb;border-radius:10px;padding:8px;font-size:11px;color:#374151;}" +
      "@media(max-width:560px){.skc-rp-grid{grid-template-columns:repeat(2,minmax(0,1fr));}.skc-rp-crits{grid-template-columns:1fr;}}" +
      "</style>";

    var headerBadges = "";
    if (tipo)
      headerBadges += '<span class="skc-rp-badge">' + escHtml(tipo) + "</span>";
    if (tipo.toLowerCase() === "comercial" && actividad)
      headerBadges +=
        '<span class="skc-rp-badge">' + escHtml(actividad) + "</span>";

    var grid1 =
      '<div class="skc-rp-grid">' +
      '<div class="skc-rp-card rp-primary"><div class="skc-rp-lbl">Perturbaci\u00f3n sugerida</div><div class="skc-rp-val">' +
      escHtml(String(porcentaje)) +
      "%</div></div>" +
      '<div class="skc-rp-card"><div class="skc-rp-lbl">Nivel</div><div class="skc-rp-val">' +
      escHtml(nivel) +
      "</div></div>" +
      '<div class="skc-rp-card rp-success"><div class="skc-rp-lbl">Bonificaci\u00f3n sugerida</div><div class="skc-rp-val skc-rp-money">' +
      escHtml(moneyFmt(bonificacion)) +
      "</div></div>" +
      '<div class="skc-rp-card"><div class="skc-rp-lbl">D\u00edas calculados</div><div class="skc-rp-val">' +
      escHtml(String(diasCalc)) +
      "</div></div>" +
      "</div>";

    var grid2 =
      '<div class="skc-rp-grid">' +
      '<div class="skc-rp-card"><div class="skc-rp-lbl">Canon total</div><div class="skc-rp-val">' +
      escHtml(moneyFmt(canonTotal)) +
      "</div></div>" +
      '<div class="skc-rp-card"><div class="skc-rp-lbl">\u00c1rea total</div><div class="skc-rp-val">' +
      escHtml(String(areaTotal)) +
      " m2</div></div>" +
      '<div class="skc-rp-card"><div class="skc-rp-lbl">\u00c1rea afectada</div><div class="skc-rp-val">' +
      escHtml(String(areaAfect)) +
      " m2</div></div>" +
      '<div class="skc-rp-card"><div class="skc-rp-lbl">Caso / Inmueble</div><div class="skc-rp-val">#' +
      escHtml(String(idTicket)) +
      "</div>" +
      (codigo
        ? '<div class="skc-rp-txt">C\u00f3d: ' + escHtml(codigo) + "</div>"
        : "") +
      "</div>" +
      "</div>";

    var descHtml = descripcion
      ? '<div class="skc-rp-sec">Descripci\u00f3n t\u00e9cnica</div><div class="skc-rp-txt">' +
        escHtml(descripcion) +
        "</div>"
      : "";

    var diasHtml =
      '<div class="skc-rp-sec">C\u00e1lculo de d\u00edas</div>' +
      '<div class="skc-rp-formula">' +
      "<strong>Fecha caso:</strong> " +
      escHtml(String(fechaTicket)) +
      "<br>" +
      "<strong>Fecha cotizaci\u00f3n:</strong> " +
      escHtml(String(fechaCot)) +
      "<br>" +
      "<strong>D\u00edas desde caso:</strong> " +
      escHtml(String(diasTicket)) +
      "<br>" +
      "<strong>Duraci\u00f3n del trabajo:</strong> " +
      escHtml(String(duracion)) +
      "</div>";

    var critsHtml = "";
    if (criterios.length > 0) {
      critsHtml =
        '<div class="skc-rp-sec">Criterios seleccionados</div><div class="skc-rp-crits">';
      criterios.forEach(function (c) {
        critsHtml +=
          '<div class="skc-rp-crit">' + escHtml(String(c)) + "</div>";
      });
      critsHtml += "</div>";
    }

    var justHtml =
      '<div class="skc-rp-sec">Justificaci\u00f3n</div>' +
      '<div class="skc-rp-txt">' +
      (justificacion
        ? escHtml(justificacion)
        : '<em style="color:#9ca3af;">A\u00fan no est\u00e1 definida.</em>') +
      "</div>";

    if (body) {
      body.innerHTML =
        styles +
        '<div class="skc-rp">' +
        '<div class="skc-rp-hdr">' +
        '<div><div class="skc-rp-title">Resumen t\u00e9cnico de perturbaci\u00f3n</div>' +
        '<div class="skc-rp-subtitle">Informaci\u00f3n calculada autom\u00e1ticamente para apoyar la revisi\u00f3n de la cotizaci\u00f3n.</div></div>' +
        (headerBadges ? "<div>" + headerBadges + "</div>" : "") +
        "</div>" +
        grid1 +
        grid2 +
        descHtml +
        diasHtml +
        critsHtml +
        justHtml +
        "</div>";
      prependCaseLocationPanel(body, caseBtn, modal);
    }
    setCaseSubmodalMeta(sub, caseBtn);
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openCloseTicketEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    var isPublicPqr = (caseBtn.dataset.caseKind || "") === "public-pqr";
    if (title)
      title.textContent = isPublicPqr ? "Cerrar solicitud" : "Cerrar caso";
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML =
        '<form class="scm-close-ticket-form" method="post" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        '<p class="scm-muted">Esta acci&oacute;n cerrar&aacute; ' +
        (isPublicPqr ? "la solicitud" : "el caso") +
        " y marcar&aacute; el estado administrativo como Finalizado.</p>" +
        '<label class="scm-seg-field"><span>Mensaje de cierre</span><textarea name="observacion" rows="6" required placeholder="' +
        (isPublicPqr
          ? "Escribe el mensaje o motivo para cerrar la solicitud..."
          : "Escribe el mensaje o motivo para cerrar el caso...") +
        '"></textarea></label>' +
        '<div class="scm-seg-actions"><button type="submit" class="scm-btn-primary">Confirmar cierre</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
        "</form>";
      prependCaseLocationPanel(body, caseBtn, modal);
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");
  }

  function openChangeAdminStateEditor(modal, caseBtn) {
    var sub = ensureCaseSubmodal(modal);
    if (!sub || !caseBtn) return;
    var title = sub.querySelector(".scm-case-submodal-title");
    var body = sub.querySelector(".scm-case-submodal-body");
    var ticketPk = caseBtn.dataset.ticketPk || "";
    var currentAdmin = (caseBtn.dataset.admin || "").trim();
    if (title) title.textContent = "Cambiar estado administrativo";
    setCaseSubmodalMeta(sub, caseBtn);
    if (body) {
      body.innerHTML =
        '<form class="scm-change-admin-state-form" method="post" autocomplete="off">' +
        '<input type="hidden" name="ticket_pk" value="' +
        escHtml(ticketPk) +
        '">' +
        '<input type="hidden" name="estado_ticket" value="__keep__">' +
        '<input type="hidden" name="estado_cotizacion" value="__keep__">' +
        '<input type="hidden" name="notify_recipients_present" value="1">' +
        '<p class="scm-muted">Selecciona el nuevo estado administrativo del caso #' +
        escHtml(ticketPk) +
        " (estado actual: <strong>" +
        escHtml(currentAdmin || "Sin asignar") +
        "</strong>).</p>" +
        '<label class="scm-seg-field"><span>Nuevo estado administrativo</span>' +
        '<select name="estado_administrativo" class="scm-select" required>' +
        '<option value="">Selecciona un estado</option>' +
        '<option value="Nuevo">Nuevo</option>' +
        '<option value="En espera de respuesta">En espera de respuesta</option>' +
        '<option value="Por inspeccionar">Por inspeccionar</option>' +
        '<option value="Inspeccionado">Inspeccionado</option>' +
        '<option value="Cotizado">Cotizado</option>' +
        '<option value="En ejecucion">En ejecucion</option>' +
        '<option value="Finalizado">Finalizado</option>' +
        '<option value="Trasladado">Trasladado</option>' +
        '<option value="Entregado">Entregado</option>' +
        '<option value="Recibido">Recibido</option>' +
        '<option value="Desistido">Desistido</option>' +
        "</select></label>" +
        '<label class="scm-seg-field"><span>Motivo / Observación del cambio</span>' +
        '<textarea name="observacion" rows="4" required placeholder="Escribe el motivo del cambio de estado...">Cambio de estado administrativo a </textarea></label>' +
        renderNotifyTargets([]) +
        '<div class="scm-seg-actions"><button type="submit" class="scm-btn-primary">Guardar cambio de estado</button><span class="scm-seg-msg" aria-live="polite"></span></div>' +
        "</form>";
      prependCaseLocationPanel(body, caseBtn, modal);
    }
    sub.classList.add("open");
    sub.setAttribute("aria-hidden", "false");

    var form = body ? body.querySelector(".scm-change-admin-state-form") : null;
    if (form) {
      var stateSelect = form.querySelector(
        'select[name="estado_administrativo"]',
      );
      var obsTextarea = form.querySelector('textarea[name="observacion"]');
      if (stateSelect && obsTextarea) {
        stateSelect.addEventListener("change", function () {
          if (stateSelect.value) {
            obsTextarea.value =
              "Cambio de estado administrativo a: " + stateSelect.value;
          }
        });
      }
      form.addEventListener("submit", function (ev) {
        ev.preventDefault();
        var root =
          findRootFromNode(modal) ||
          modal.closest("#scm-app") ||
          document.querySelector("#scm-app");
        var runtime = parseRuntime(root) || {};
        var action =
          (runtime.actions && runtime.actions.seg) || "scm_guardar_seguimiento";
        var submitBtn = form.querySelector('button[type="submit"]');
        var msg = form.querySelector(".scm-seg-msg");
        var fd = new FormData(form);
        fd.set("action", action);
        fd.set("nonce", runtime.nonce || "");
        if (submitBtn) submitBtn.disabled = true;
        if (msg) {
          msg.textContent = "Guardando cambio de estado...";
          msg.classList.remove("error");
        }
        fetch(runtime.ajaxUrl || "api.php", {
          method: "POST",
          body: fd,
          credentials: "same-origin",
          headers: { Accept: "application/json" },
        })
          .then(function (res) {
            return res.json();
          })
          .then(function (json) {
            if (!json || !json.success) {
              throw new Error(
                (json && json.data && json.data.message) ||
                  "No se pudo actualizar el estado.",
              );
            }
            if (msg) msg.textContent = "Estado actualizado correctamente.";
            scmNotify(
              "success",
              "Estado administrativo actualizado correctamente.",
              "Estado del caso",
            );
            closeCaseSubmodal(modal);
            dispatchCaseActionSaved(root, ticketPk, form);
          })
          .catch(function (err) {
            if (msg) {
              msg.textContent = err.message || "Error al actualizar.";
              msg.classList.add("error");
            }
            scmNotify(
              "error",
              err.message || "Error al actualizar estado administrativo.",
            );
          })
          .finally(function () {
            if (submitBtn) submitBtn.disabled = false;
          });
      });
    }
  }

  function initCaseComposer(modal, caseBtn) {
    var composer = modal.querySelector("[data-scm-composer]");
    if (!composer || !caseBtn) return;

    var root =
      findRootFromNode(modal) ||
      modal.closest("#scm-app") ||
      document.querySelector("#scm-app");
    var runtime = parseRuntime(root) || {};
    var ajaxUrl = runtime.ajaxUrl || "";
    var nonce = runtime.nonce || "";
    var actions = runtime.actions || {};

    var tabs = composer.querySelectorAll("[data-composer-tab]");
    var visBadge = composer.querySelector("[data-scm-composer-visibility]");
    var input = composer.querySelector("[data-scm-composer-input]");
    var fileInput = composer.querySelector("[data-scm-composer-files]");
    var preview = composer.querySelector("[data-scm-composer-preview]");
    var discardBtn = composer.querySelector("[data-scm-composer-discard]");
    var submitBtn = composer.querySelector("[data-scm-composer-submit]");
    var submitLabel = composer.querySelector(
      "[data-scm-composer-submit-label]",
    );
    var cannedBtn = composer.querySelector("[data-scm-composer-canned]");
    var templateBtn = composer.querySelector("[data-scm-composer-template]");
    var pasteBtn = composer.querySelector("[data-scm-composer-paste]");
    var notifyRow = composer.querySelector("[data-scm-composer-notify-row]");
    var additionalEmailBox = composer.querySelector("[data-scm-composer-additional-email-box]");
    var additionalEmailInput = composer.querySelector("[data-scm-composer-additional-emails]");

    function syncAdditionalEmailState() {
      var none = composer.querySelector('input[name="composer_notify[]"][value="none"]');
      if (additionalEmailBox) additionalEmailBox.hidden = mode === "note";
      if (additionalEmailInput) additionalEmailInput.disabled = mode === "note" || !!(none && none.checked);
      renderSavedEmails();
    }

    // Correos adicionales ya usados en el caso: se eligen con un clic en vez de escribirlos otra vez.
    var savedEmailsWrap = composer.querySelector("[data-scm-composer-saved-emails]");
    function savedCaseEmails() {
      return String(caseBtn.dataset.correosAdicionales || "")
        .split(/[\s,;]+/)
        .map(function (email) { return email.trim().toLowerCase(); })
        .filter(Boolean);
    }
    function typedAdditionalEmails() {
      return additionalEmailInput
        ? additionalEmailInput.value.split(/[\s,;]+/).map(function (email) { return email.trim().toLowerCase(); }).filter(Boolean)
        : [];
    }
    function setTypedAdditionalEmails(list) {
      if (!additionalEmailInput) return;
      additionalEmailInput.value = list.join("; ");
      additionalEmailInput.dispatchEvent(new Event("input", { bubbles: true }));
    }
    function renderSavedEmails() {
      if (!savedEmailsWrap) return;
      var saved = savedCaseEmails();
      var typed = typedAdditionalEmails();
      savedEmailsWrap.hidden = !saved.length;
      savedEmailsWrap.classList.toggle("is-disabled", !!(additionalEmailInput && additionalEmailInput.disabled));
      if (!saved.length) { savedEmailsWrap.innerHTML = ""; return; }
      var pending = saved.filter(function (email) { return typed.indexOf(email) === -1; });
      savedEmailsWrap.innerHTML =
        '<div class="scm-composer-saved-emails-head"><span>Correos guardados en el caso</span>' +
        (saved.length > 1 && pending.length ? '<button type="button" class="scm-composer-saved-emails-all" data-scm-saved-email-all>Usar todos</button>' : "") +
        "</div>" +
        '<div class="scm-composer-saved-emails-list">' +
        saved.map(function (email) {
          var active = typed.indexOf(email) !== -1;
          return '<span class="scm-composer-saved-email' + (active ? " is-active" : "") + '">' +
            '<button type="button" class="scm-composer-saved-email-pick" data-scm-saved-email-pick="' + escHtml(email) + '" aria-pressed="' + (active ? "true" : "false") + '" title="' + (active ? "Quitar de este envío" : "Agregar a este envío") + '">' +
            '<span class="material-symbols-outlined text-[14px]">' + (active ? "check" : "add") + "</span>" + escHtml(email) + "</button>" +
            '<button type="button" class="scm-composer-saved-email-forget" data-scm-saved-email-forget="' + escHtml(email) + '" title="Quitar del caso" aria-label="Quitar ' + escHtml(email) + ' del caso">' +
            '<span class="material-symbols-outlined text-[14px]">close</span></button></span>';
        }).join("") +
        "</div>";
    }
    if (savedEmailsWrap) {
      savedEmailsWrap.addEventListener("click", function (ev) {
        if (additionalEmailInput && additionalEmailInput.disabled) return;
        var allBtn = ev.target.closest("[data-scm-saved-email-all]");
        var pickBtn = ev.target.closest("[data-scm-saved-email-pick]");
        var forgetBtn = ev.target.closest("[data-scm-saved-email-forget]");
        if (allBtn) {
          var merged = typedAdditionalEmails();
          savedCaseEmails().forEach(function (email) { if (merged.indexOf(email) === -1) merged.push(email); });
          setTypedAdditionalEmails(merged.slice(0, 20));
        } else if (pickBtn) {
          var email = pickBtn.getAttribute("data-scm-saved-email-pick");
          var typed = typedAdditionalEmails();
          var at = typed.indexOf(email);
          if (at === -1) typed.push(email); else typed.splice(at, 1);
          setTypedAdditionalEmails(typed);
        } else if (forgetBtn) {
          var target = forgetBtn.getAttribute("data-scm-saved-email-forget");
          var ask = "Se quitará " + target + " de los correos guardados de este caso. Los envíos anteriores no cambian.";
          var confirmed = window.Swal && typeof window.Swal.fire === "function"
            ? window.Swal.fire({ icon: "warning", title: "¿Quitar correo del caso?", text: ask, showCancelButton: true, confirmButtonText: "Sí, quitar", cancelButtonText: "Cancelar", confirmButtonColor: "#b42318", focusCancel: true })
                .then(function (result) { return !!(result && result.isConfirmed); })
            : Promise.resolve(window.confirm("¿Quitar correo del caso?\n\n" + ask));
          confirmed.then(function (ok) {
            if (!ok) return;
            var body = new FormData();
            body.append("nonce", nonce);
            body.append("action", "scm_case_additional_email_forget");
            body.append("ticket_pk", ticketPk);
            body.append("email", target);
            return fetch(ajaxUrl, { method: "POST", body: body, credentials: "same-origin" })
              .then(function (r) { return r.json(); })
              .then(function (json) {
                if (!json || !json.success) throw new Error((json && json.data && (json.data.message || json.data)) || "No se pudo quitar el correo.");
                caseBtn.dataset.correosAdicionales = (json.data.correos_adicionales || []).join("; ");
                setTypedAdditionalEmails(typedAdditionalEmails().filter(function (email) { return email !== target; }));
                if (typeof scmNotify === "function") scmNotify("success", json.data.message || "Correo quitado del caso.");
              });
          }).catch(function (error) {
            if (typeof scmNotify === "function") scmNotify("error", error.message || "No se pudo quitar el correo.");
          });
        }
      });
    }
    if (additionalEmailInput) additionalEmailInput.addEventListener("input", renderSavedEmails);
    renderSavedEmails();
    var notifyOptions = composer.querySelector(
      "[data-scm-composer-notify-options]",
    );
    var privateNotice = composer.querySelector(
      "[data-scm-composer-private-notice]",
    );
    var toolsWrap = composer.querySelector(".scm-composer-tools");
    var docsContainer = composer.querySelector("[data-scm-composer-docs]");
    var addDocBtn = composer.querySelector("[data-scm-composer-add-doc]");
    var responseOptions = composer.querySelector(
      "[data-scm-composer-response-options]",
    );
    var adminStateSelect = composer.querySelector(
      "[data-scm-composer-admin-state]",
    );
    var executorSelect = composer.querySelector("[data-scm-composer-executor]");
    var closeTicketCheck = composer.querySelector(
      "[data-scm-composer-close-ticket]",
    );

    var isPublicPqr = (caseBtn.dataset.caseKind || "") === "public-pqr";
    var ticketPk = String(
      caseBtn.dataset.ticketPk ||
        modal.dataset.ticketPk ||
        caseBtn.dataset.ticket ||
        "",
    ).trim();
    var recipient =
      (isPublicPqr
        ? caseBtn.dataset.solicitante
        : caseBtn.dataset.arrendatario) ||
      (isPublicPqr ? "Solicitante" : "Arrendatario");
    var mode = "reply";
    var composerFiles = [];

    function clearDocs() {
      if (docsContainer) {
        docsContainer.innerHTML = "";
        docsContainer.style.display = "none";
      }
    }

    function addDocumentRow(presetFile, presetTitle) {
      if (mode === "note") return null;
      if (!docsContainer) return null;
      docsContainer.style.display = "flex";

      var row = document.createElement("div");
      row.className = "scm-composer-doc-row";
      row.setAttribute("data-scm-doc-row", "1");

      row.innerHTML =
        '<div class="scm-composer-doc-icon">' +
        '<span class="material-symbols-outlined text-[18px]">description</span>' +
        "</div>" +
        '<div class="scm-composer-doc-fields">' +
        '<input type="text" class="scm-composer-doc-name-input" name="documento_nombre[]" placeholder="Nombre o título del documento (ej. Cotización, Cuenta de cobro, Acta...)" />' +
        '<label class="scm-composer-doc-file-btn">' +
        '<input type="file" class="scm-composer-doc-file-input" style="display:none;" accept=".pdf,.doc,.docx,.xls,.xlsx,.zip,.rar,.txt,.csv,image/*">' +
        '<span class="material-symbols-outlined text-[16px]">upload_file</span>' +
        '<span class="scm-composer-doc-file-text" data-doc-file-text>Seleccionar archivo...</span>' +
        "</label>" +
        "</div>" +
        '<button type="button" class="scm-composer-doc-remove" title="Quitar este documento">&times;</button>';

      docsContainer.appendChild(row);

      var fileInput = row.querySelector(".scm-composer-doc-file-input");
      var fileText = row.querySelector("[data-doc-file-text]");
      var titleInput = row.querySelector(".scm-composer-doc-name-input");
      var removeBtn = row.querySelector(".scm-composer-doc-remove");

      function setFile(file) {
        if (!file) return;
        row._attachedFile = file;
        row.classList.add("has-file");
        row.classList.remove("is-error");
        var sizeKb = Math.max(1, Math.round(file.size / 1024));
        if (fileText) {
          fileText.textContent = file.name + " (" + sizeKb + " KB)";
          fileText.title = file.name;
        }
        if (titleInput && !titleInput.value.trim()) {
          var cleanTitle = file.name
            .replace(/\.[a-z0-9]+$/i, "")
            .replace(/[-_]+/g, " ");
          titleInput.value = cleanTitle;
        }
      }

      if (presetFile) {
        setFile(presetFile);
      }
      if (presetTitle && titleInput) {
        titleInput.value = presetTitle;
      }

      if (fileInput) {
        fileInput.addEventListener("change", function () {
          if (fileInput.files && fileInput.files[0]) {
            setFile(fileInput.files[0]);
          }
        });
      }

      if (removeBtn) {
        removeBtn.addEventListener("click", function () {
          row.remove();
          if (!docsContainer.querySelector("[data-scm-doc-row]")) {
            docsContainer.style.display = "none";
          }
        });
      }

      return { row: row, fileInput: fileInput, titleInput: titleInput };
    }

    if (addDocBtn) {
      addDocBtn.addEventListener("click", function () {
        var created = addDocumentRow();
        if (created && created.fileInput) {
          created.fileInput.click();
        }
      });
    }

    function renderFilePreviews() {
      if (!preview) return;
      preview.innerHTML = "";
      if (!composerFiles.length) {
        preview.style.display = "none";
        return;
      }
      preview.style.display = "flex";
      composerFiles.forEach(function (file, idx) {
        var chip = document.createElement("div");
        chip.className = "scm-composer-file-chip";
        var isImg = file.type && file.type.indexOf("image/") === 0;
        var sizeKb = Math.max(1, Math.round(file.size / 1024));
        var thumbHtml = "";
        if (isImg) {
          try {
            var url = URL.createObjectURL(file);
            thumbHtml =
              '<img src="' +
              url +
              '" class="scm-composer-chip-thumb" alt="Preview">';
          } catch (e) {
            thumbHtml =
              '<span class="material-symbols-outlined text-[16px] text-blue-600">image</span>';
          }
        } else {
          thumbHtml =
            '<span class="material-symbols-outlined text-[16px] text-blue-600">description</span>';
        }
        chip.innerHTML =
          thumbHtml +
          '<div class="scm-composer-chip-info">' +
          '<span class="scm-composer-chip-name">' +
          escHtml(file.name) +
          "</span>" +
          '<span class="scm-composer-chip-size">' +
          sizeKb +
          " KB</span>" +
          "</div>" +
          '<button type="button" class="scm-composer-chip-remove" data-remove-file-idx="' +
          idx +
          '" title="Quitar archivo">&times;</button>';
        preview.appendChild(chip);
      });
    }

    if (preview) {
      preview.addEventListener("click", function (e) {
        var removeBtn = e.target.closest("[data-remove-file-idx]");
        if (removeBtn) {
          e.preventDefault();
          var idx = parseInt(
            removeBtn.getAttribute("data-remove-file-idx"),
            10,
          );
          if (!isNaN(idx) && idx >= 0 && idx < composerFiles.length) {
            composerFiles.splice(idx, 1);
            renderFilePreviews();
          }
        }
      });
    }

    function addFiles(files) {
      if (mode === "note") return;
      if (!files || !files.length) return;
      Array.prototype.forEach.call(files, function (f) {
        composerFiles.push(f);
      });
      renderFilePreviews();
    }

    if (fileInput) {
      fileInput.addEventListener("change", function () {
        if (fileInput.files && fileInput.files.length) {
          addFiles(fileInput.files);
          fileInput.value = "";
        }
      });
    }

    // Clipboard image paste (Ctrl+V) handler on modal & composer
    function handleClipboardImagePaste(e) {
      if (mode === "note") return;
      var clipboard = e.clipboardData || window.clipboardData;
      if (!clipboard || !clipboard.items) return;
      var pastedFiles = [];
      for (var i = 0; i < clipboard.items.length; i++) {
        var item = clipboard.items[i];
        if (item && item.type && item.type.indexOf("image/") === 0) {
          var blob = item.getAsFile();
          if (blob) {
            var ext =
              (blob.type || "image/png")
                .split("/")
                .pop()
                .replace(/[^a-z0-9]/gi, "") || "png";
            var fileName =
              "imagen-" +
              Date.now() +
              "-" +
              (composerFiles.length + pastedFiles.length + 1) +
              "." +
              ext;
            pastedFiles.push(
              new File([blob], fileName, { type: blob.type || "image/png" }),
            );
          }
        }
      }
      if (pastedFiles.length > 0) {
        e.preventDefault();
        addFiles(pastedFiles);
        if (typeof scmNotify === "function") {
          scmNotify(
            "info",
            pastedFiles.length === 1
              ? "Imagen pegada adjuntada."
              : pastedFiles.length + " imágenes pegadas.",
          );
        }
      }
    }

    // The composer is inside the modal: one listener handles either paste target.
    // Remove the previous handler when reopening this reused modal.
    if (modal._scmComposerPasteHandler) {
      modal.removeEventListener("paste", modal._scmComposerPasteHandler);
    }
    modal._scmComposerPasteHandler = handleClipboardImagePaste;
    modal.addEventListener("paste", handleClipboardImagePaste);

    // Drag and drop images and documents onto composer
    composer.addEventListener("dragover", function (e) {
      if (mode === "note") return;
      e.preventDefault();
      composer.classList.add("is-dragover");
    });
    composer.addEventListener("dragleave", function () {
      composer.classList.remove("is-dragover");
    });
    composer.addEventListener("drop", function (e) {
      if (mode === "note") return;
      e.preventDefault();
      composer.classList.remove("is-dragover");
      if (
        e.dataTransfer &&
        e.dataTransfer.files &&
        e.dataTransfer.files.length
      ) {
        var dropped = Array.prototype.slice.call(e.dataTransfer.files);
        var images = [];
        var docs = [];
        dropped.forEach(function (f) {
          if (f.type && f.type.indexOf("image/") === 0) {
            images.push(f);
          } else {
            docs.push(f);
          }
        });
        if (images.length) {
          addFiles(images);
        }
        if (docs.length) {
          docs.forEach(function (df) {
            addDocumentRow(df);
          });
        }
      }
    });

    if (pasteBtn) {
      pasteBtn.addEventListener("click", function () {
        if (mode === "note") return;
        if (navigator.clipboard && navigator.clipboard.read) {
          navigator.clipboard
            .read()
            .then(function (items) {
              var found = false;
              for (var i = 0; i < items.length; i++) {
                for (var j = 0; j < items[i].types.length; j++) {
                  var type = items[i].types[j];
                  if (type.indexOf("image/") === 0) {
                    found = true;
                    items[i].getType(type).then(function (blob) {
                      var ext =
                        (blob.type || "image/png")
                          .split("/")
                          .pop()
                          .replace(/[^a-z0-9]/gi, "") || "png";
                      var fileName = "imagen-" + Date.now() + "." + ext;
                      addFiles([
                        new File([blob], fileName, {
                          type: blob.type || "image/png",
                        }),
                      ]);
                      if (typeof scmNotify === "function") {
                        scmNotify(
                          "info",
                          "Imagen pegada desde el portapapeles.",
                        );
                      }
                    });
                  }
                }
              }
              if (!found) {
                if (input) input.focus();
                if (typeof scmNotify === "function") {
                  scmNotify(
                    "info",
                    "Copia una imagen o captura al portapapeles y presiona Ctrl+V.",
                  );
                }
              }
            })
            .catch(function () {
              if (input) input.focus();
              if (typeof scmNotify === "function") {
                scmNotify("info", "Presiona Ctrl+V para pegar la imagen aquí.");
              }
            });
        } else {
          if (input) input.focus();
          if (typeof scmNotify === "function") {
            scmNotify("info", "Presiona Ctrl+V para pegar la imagen aquí.");
          }
        }
      });
    }

    // Mutual exclusion on recipient checkboxes
    if (notifyOptions) {
      notifyOptions.addEventListener("change", function (e) {
        var target = e.target;
        if (!target || target.name !== "composer_notify[]") return;
        var allCbs = notifyOptions.querySelectorAll(
          'input[name="composer_notify[]"]',
        );
        if (target.value === "none" && target.checked) {
          allCbs.forEach(function (cb) {
            if (cb !== target) cb.checked = false;
          });
        } else if (target.value !== "none" && target.checked) {
          var noneCb = notifyOptions.querySelector(
            'input[name="composer_notify[]"][value="none"]',
          );
          if (noneCb) noneCb.checked = false;
        }
        syncAdditionalEmailState();
      });
    }

    function setTabMode(newMode) {
      mode = newMode;
      var isNoteMode = mode === "note";
      composer.classList.toggle("is-note-mode", isNoteMode);
      tabs.forEach(function (t) {
        if (t.getAttribute("data-composer-tab") === mode) {
          t.classList.add("active");
        } else {
          t.classList.remove("active");
        }
      });

      var clientCbs = notifyOptions
        ? notifyOptions.querySelectorAll(
            'input[name="composer_notify[]"]:not([value="admin"]):not([value="none"])',
          )
        : [];
      var adminCb = notifyOptions
        ? notifyOptions.querySelector(
            'input[name="composer_notify[]"][value="admin"]',
          )
        : null;
      var noneCb = notifyOptions
        ? notifyOptions.querySelector(
            'input[name="composer_notify[]"][value="none"]',
          )
        : null;

      if (mode === "reply") {
        if (visBadge) visBadge.style.display = "none";
        if (input)
          input.placeholder =
            "Escriba una respuesta o actualización sobre el caso...";
        if (submitLabel)
          submitLabel.textContent = isPublicPqr
            ? "Responder solicitud"
            : "Responder caso";
        if (privateNotice) {
          privateNotice.classList.remove("is-active");
          privateNotice.style.display = "none";
        }
        if (notifyOptions) notifyOptions.style.display = "";
        clientCbs.forEach(function (cb) {
          cb.disabled = false;
          if (cb.value === "solicitante" || cb.value === "arrendatario")
            cb.checked = true;
          else cb.checked = false;
        });
        if (adminCb) {
          adminCb.disabled = false;
          adminCb.checked = true;
        }
        if (noneCb) {
          noneCb.disabled = false;
          noneCb.checked = false;
        }
      } else if (mode === "followup") {
        if (visBadge) visBadge.style.display = "none";
        if (input)
          input.placeholder =
            "Escriba el avance o seguimiento técnico del caso...";
        if (submitLabel) submitLabel.textContent = "Registrar Seguimiento";
        if (privateNotice) {
          privateNotice.classList.remove("is-active");
          privateNotice.style.display = "none";
        }
        if (notifyOptions) notifyOptions.style.display = "";
        clientCbs.forEach(function (cb) {
          cb.disabled = false;
          cb.checked = true;
        });
        if (adminCb) {
          adminCb.disabled = false;
          adminCb.checked = true;
        }
        if (noneCb) {
          noneCb.disabled = false;
          noneCb.checked = false;
        }
      } else {
        // mode === "note"
        if (visBadge) visBadge.style.display = "none";
        if (input)
          input.placeholder =
            "Escriba una nota interna o diagnóstico para el equipo técnico...";
        if (submitLabel) submitLabel.textContent = "Guardar Nota Interna";
        if (privateNotice) {
          privateNotice.classList.remove("is-active");
          privateNotice.style.display = "none";
        }
        composerFiles = [];
        renderFilePreviews();
        clearDocs();
        clientCbs.forEach(function (cb) {
          cb.checked = false;
          cb.disabled = true;
        });
        if (adminCb) {
          adminCb.disabled = true;
          adminCb.checked = false;
        }
        if (noneCb) {
          noneCb.disabled = true;
          noneCb.checked = true;
        }
        if (adminStateSelect) adminStateSelect.value = "__keep__";
        if (closeTicketCheck) closeTicketCheck.checked = false;
      }
      var prevBox = composer.querySelector(
        "[data-scm-composer-preventiva-box]",
      );
      var cotBox = composer.querySelector("[data-scm-composer-cotizacion-box]");
      if (notifyRow) notifyRow.style.display = mode === "note" ? "none" : "";
      if (toolsWrap) toolsWrap.style.display = mode === "note" ? "none" : "";
      if (responseOptions)
        responseOptions.style.display = mode === "reply" ? "" : "none";
      if (prevBox) prevBox.style.display = mode === "reply" ? "" : "none";
      if (cotBox) cotBox.style.display = mode === "reply" ? "" : "none";
      syncAdditionalEmailState();
    }

    var noAccessCheck = composer.querySelector("[data-scm-composer-no-access]");
    if (noAccessCheck && adminStateSelect) {
      noAccessCheck.addEventListener("change", function () {
        if (noAccessCheck.checked) {
          adminStateSelect.value = "En espera de respuesta";
        }
      });
      adminStateSelect.addEventListener("change", function () {
        if (
          noAccessCheck.checked &&
          adminStateSelect.value !== "En espera de respuesta"
        ) {
          noAccessCheck.checked = false;
        }
      });
    }

    var cotStateSelect = composer.querySelector(
      "[data-scm-composer-cot-estado]",
    );
    var cotDetails = composer.querySelector("[data-scm-composer-cot-details]");
    var cotMotivo = composer.querySelector("[data-scm-composer-cot-motivo]");
    var cotFin = composer.querySelector("[data-scm-composer-cot-financiacion]");
    var cotFinInput = composer.querySelector("[data-scm-composer-cot-fin-input]");
    var cotPlazo = composer.querySelector("[data-scm-composer-cot-plazo]");
    // Financiación "Sí": a cuántos meses, hasta el máximo del propietario.
    var syncComposerPlazo = function () {
      if (!cotPlazo) return;
      var financed = !!cotStateSelect && cotStateSelect.value === "Aprobada" && !!cotFinInput && cotFinInput.value === "Si";
      var plazoInput = cotPlazo.querySelector("[data-scm-composer-cot-plazo-input]");
      cotPlazo.style.display = financed ? "block" : "none";
      if (cotPlazo._scmPreview) cotPlazo._scmPreview.setVisible(financed);
      if (!financed) {
        plazoInput.value = "";
        return;
      }
      if (cotPlazo.dataset.scmTermLoaded) return;
      cotPlazo.dataset.scmTermLoaded = "1";
      var hint = cotPlazo.querySelector("[data-scm-composer-cot-plazo-hint]");
      hint.textContent = "Calculando el plazo máximo…";
      loadCotizacionFinancingTermLimit(composer, {
        id_cotizacion: (caseBtn && caseBtn.dataset.cotizacionId) || "",
        ticket_pk: (caseBtn && (caseBtn.dataset.ticketPk || caseBtn.getAttribute("data-ticket-pk"))) || "",
      }).then(function (limit) {
        var max = limit.max;
        cotPlazo.dataset.scmTermMax = String(max);
        if (max > 0) plazoInput.max = String(max);
        hint.textContent = max > 0 ? "Puede pedir hasta " + max + " meses; el plazo de su contrato se verifica al estudiar el crédito." : "";
        cotPlazo._scmPreview = attachCotizacionFinancingPreview(cotPlazo, plazoInput, limit.preview);
        if (cotPlazo._scmPreview) cotPlazo._scmPreview.setVisible(cotPlazo.style.display !== "none");
      });
    };
    if (cotFinInput) cotFinInput.addEventListener("change", syncComposerPlazo);
    if (cotStateSelect) {
      cotStateSelect.addEventListener("change", syncComposerPlazo);
      cotStateSelect.addEventListener("change", function () {
        var val = cotStateSelect.value;
        if (cotDetails) {
          cotDetails.style.display =
            val === "Aprobada" || val === "Desaprobada" ? "flex" : "none";
        }
        if (cotMotivo) {
          cotMotivo.style.display = val === "Desaprobada" ? "block" : "none";
        }
        if (cotFin) {
          cotFin.style.display = val === "Aprobada" ? "block" : "none";
        }
      });
    }

    tabs.forEach(function (tab) {
      tab.addEventListener("click", function () {
        setTabMode(tab.getAttribute("data-composer-tab") || "reply");
      });
    });

    if (discardBtn) {
      discardBtn.addEventListener("click", function () {
        if (input) input.value = "";
        if (additionalEmailInput) additionalEmailInput.value = "";
        composerFiles = [];
        renderFilePreviews();
        clearDocs();
        var prevBox = composer.querySelector(
          "[data-scm-composer-preventiva-box]",
        );
        if (prevBox) {
          var noAcc = prevBox.querySelector("[data-scm-composer-no-access]");
          if (noAcc) noAcc.checked = false;
        }
        if (adminStateSelect) adminStateSelect.value = "__keep__";
        if (closeTicketCheck) closeTicketCheck.checked = false;
        var cotBox = composer.querySelector(
          "[data-scm-composer-cotizacion-box]",
        );
        if (cotBox) {
          var cotSel = cotBox.querySelector("[data-scm-composer-cot-estado]");
          if (cotSel) {
            cotSel.value = "__keep__";
            cotSel.dispatchEvent(new Event("change"));
          }
        }
      });
    }

    if (templateBtn) {
      templateBtn.addEventListener("click", function () {
        var checklist =
          "📋 DIAGNÓSTICO TÉCNICO:\n• Problema identificado:\n• Causa raíz:\n• Solución técnica propuesta:\n• Materiales requeridos:";
        if (input) {
          if (input.value.trim()) {
            input.value += "\n\n" + checklist;
          } else {
            input.value = checklist;
          }
          input.focus();
        }
      });
    }

    if (cannedBtn) {
      cannedBtn.addEventListener("click", function () {
        var canned =
          "Estimado/a " +
          recipient +
          ", le informamos que su caso se encuentra en trámite activo con nuestro equipo técnico. Nos comunicaremos nuevamente con el avance correspondiente.";
        if (input) {
          if (input.value.trim()) {
            input.value += "\n\n" + canned;
          } else {
            input.value = canned;
          }
          input.focus();
        }
      });
    }

    if (submitBtn) {
      var composerSubmitting = false;
      submitBtn.addEventListener("click", function () {
        if (composerSubmitting) return;
        var text = (input ? input.value : "").trim();
        if (!text) {
          if (input) input.focus();
          if (typeof scmNotify === "function") {
            scmNotify(
              "warning",
              "Por favor escriba una observación o respuesta antes de guardar.",
            );
          }
          return;
        }

        var selectedRecipients = [];
        if (notifyOptions) {
          var checkedCbs = notifyOptions.querySelectorAll(
            'input[name="composer_notify[]"]:checked',
          );
          checkedCbs.forEach(function (cb) {
            selectedRecipients.push(cb.value);
          });
        }
        var additionalEmails = additionalEmailInput && !additionalEmailInput.disabled
          ? additionalEmailInput.value.trim() : "";
        if (additionalEmails) {
          var extraAddresses = additionalEmails.split(/[\s,;]+/).filter(Boolean);
          var uniqueExtraAddresses = Array.from(new Set(extraAddresses.map(function(email) { return email.toLowerCase(); })));
          if (uniqueExtraAddresses.length > 20 || extraAddresses.some(function(email) { return !/^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/.test(email); })) {
            additionalEmailInput.focus();
            if (typeof scmNotify === "function") scmNotify("warning", "Revisa los correos adicionales. Ingresa direcciones válidas, máximo 20.");
            return;
          }
        }
        if (!selectedRecipients.length) {
          selectedRecipients = additionalEmails ? ["additional"] : ["none"];
        }
        if (mode === "note") {
          selectedRecipients = ["none"];
        }

        var docRows =
          mode === "note"
            ? []
            : docsContainer
              ? docsContainer.querySelectorAll("[data-scm-doc-row]")
              : [];
        var hasMissingDocFile = false;
        var validDocs = [];

        docRows.forEach(function (row) {
          var rowFileInput = row.querySelector(".scm-composer-doc-file-input");
          var rowTitleInput = row.querySelector(".scm-composer-doc-name-input");
          var rowFile =
            (rowFileInput && rowFileInput.files && rowFileInput.files[0]) ||
            row._attachedFile ||
            null;
          var rowTitle = rowTitleInput ? rowTitleInput.value.trim() : "";

          if (rowFile) {
            validDocs.push({ file: rowFile, title: rowTitle || rowFile.name });
          } else if (rowTitle) {
            hasMissingDocFile = true;
            row.classList.add("is-error");
          }
        });

        if (hasMissingDocFile) {
          if (typeof scmNotify === "function") {
            scmNotify(
              "warning",
              "Por favor selecciona el archivo correspondiente a cada documento con título o elimina la fila.",
            );
          }
          return;
        }

        var origBtnHtml = submitBtn.innerHTML;
        composerSubmitting = true;
        submitBtn.disabled = true;
        submitBtn.innerHTML =
          '<span class="material-symbols-outlined text-[16px] animate-spin">refresh</span> Guardando...';

        var fd = new FormData();
        fd.append("nonce", nonce);
        fd.append("ticket_pk", ticketPk);
        if (mode !== "note") {
          fd.append("notify_recipients_present", "1");
          selectedRecipients.forEach(function (rec) {
            fd.append("notify_recipients[]", rec);
          });
          fd.append("additional_emails", additionalEmails);
        }

        // Fotos elegidas, pegadas o arrastradas se comprimen al enviar (scm-photo-compress.js).
        var composerUploads = mode !== "note" ? composerFiles.slice() : [];
        var composerUploadsReady = window.ScmPhotoCompress
          ? window.ScmPhotoCompress.prepareAll(composerUploads)
          : Promise.resolve(composerUploads);

        if (mode !== "note") {
          validDocs.forEach(function (doc) {
            fd.append("documento[]", doc.file);
            fd.append("documento_nombre[]", doc.title);
          });
        }

        if (mode === "reply") {
          fd.append(
            "action",
            actions.ticket_response || "scm_ajax_ticket_response",
          );
          fd.append("respuesta", text);
          var adminState = adminStateSelect
            ? adminStateSelect.value || "__keep__"
            : "__keep__";
          var noAccessCb = composer.querySelector(
            "[data-scm-composer-no-access]",
          );
          if (noAccessCb && noAccessCb.checked) {
            fd.append("generar_acta_no_acceso_preventiva", "1");
            adminState = "En espera de respuesta";
          }
          fd.append("estado_administrativo", adminState);
          if (executorSelect) fd.append("ejecutado", executorSelect.value);
          fd.append(
            "cerrar_ticket",
            closeTicketCheck && closeTicketCheck.checked ? "1" : "0",
          );

          var cotSelect = composer.querySelector(
            "[data-scm-composer-cot-estado]",
          );
          var cotState = cotSelect ? cotSelect.value || "__keep__" : "__keep__";
          if (cotState && cotState !== "__keep__") {
            fd.append("estado_cotizacion", cotState);
            fd.append("id_cotizacion", caseBtn.dataset.cotizacionId || "");
            var motivoInput = composer.querySelector(
              "[data-scm-composer-cot-motivo-input]",
            );
            var finInput = composer.querySelector(
              "[data-scm-composer-cot-fin-input]",
            );
            var obsInput = composer.querySelector(
              "[data-scm-composer-cot-obs]",
            );
            if (motivoInput && motivoInput.value) {
              fd.append("motivo_cotizacion", motivoInput.value);
            }
            if (finInput && finInput.value) {
              fd.append("financiacion_cotizacion", finInput.value);
            }
            var plazoInput = composer.querySelector(
              "[data-scm-composer-cot-plazo-input]",
            );
            if (cotState === "Aprobada" && finInput && finInput.value === "Si" && plazoInput) {
              fd.append("plazo_financiacion", plazoInput.value);
            }
            if (obsInput && obsInput.value) {
              fd.append("observacion_cotizacion", obsInput.value);
            }
          }
        } else if (mode === "followup") {
          fd.append("action", actions.seg || "scm_ajax_ticket_seguimiento");
          fd.append("observacion", text);
          fd.append("estado_ticket", "__keep__");
          fd.append("estado_administrativo", "__keep__");
          if (executorSelect) fd.append("ejecutado", executorSelect.value);
          fd.append("estado_cotizacion", "__keep__");
        } else {
          fd.append("action", actions.nota || "scm_ajax_case_note");
          fd.append("observacion", text);
        }

        composerUploadsReady
          .then(function (uploads) {
            uploads.forEach(function (file) {
              fd.append(mode === "reply" ? "imagen[]" : "evidencia[]", file);
            });
            return fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" });
          })
          .then(function (r) {
            return r.json();
          })
          .then(function (json) {
            // Acta pendiente: confirmar el cierre manual y reenviar la misma respuesta.
            if (json && !json.success && json.data && json.data.code === "pending_act_close") {
              return confirmPendingActClose(json.data.message, json.data.act_id).then(function (confirmed) {
                if (!confirmed) throw new Error("__pending_act_close_cancelled__");
                fd.set("confirm_close_pending_act", "1");
                return fetch(ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" }).then(function (r) { return r.json(); });
              });
            }
            return json;
          })
          .then(function (json) {
            if (!json || !json.success) {
              var errText =
                (json && json.data ? json.data.message || json.data : null) ||
                "Error al guardar.";
              throw new Error(errText);
            }
            var successMsg =
              json.data && json.data.message
                ? json.data.message
                : mode === "reply"
                  ? "Respuesta publicada con éxito."
                  : mode === "followup"
                    ? "Seguimiento registrado con éxito."
                    : "Nota interna guardada con éxito.";
            if (typeof scmNotify === "function") {
              scmNotify("success", successMsg);
            } else if (typeof showToast === "function") {
              showToast("success", successMsg);
            }

            if (json.data && typeof json.data.ejecutado === "string") {
              caseBtn.dataset.ejecutado = json.data.ejecutado;
              refreshCaseExecutorSide(modal, caseBtn);
              var executorCurrent = composer.querySelector("[data-scm-composer-executor-wrap] em");
              if (executorCurrent) executorCurrent.textContent = "Actual: " + caseExecutorLabel(json.data.ejecutado);
            }
            if (json.data && Array.isArray(json.data.correos_adicionales)) {
              caseBtn.dataset.correosAdicionales = json.data.correos_adicionales.join("; ");
            }
            if (executorSelect) executorSelect.value = "__keep__";
            if (input) input.value = "";
            if (additionalEmailInput) additionalEmailInput.value = "";
            renderSavedEmails();
            composerFiles = [];
            renderFilePreviews();
            clearDocs();

            // Refresh modal and timeline in place!
            if (root) {
              root.dispatchEvent(
                new CustomEvent("scm:case-action-saved", {
                  detail: { ticketPk: ticketPk, fromNode: modal },
                }),
              );
            }
          })
          .catch(function (err) {
            if (err && err.message === "__pending_act_close_cancelled__") return;
            var msg = err && err.message ? err.message : "Error al guardar.";
            if (typeof scmNotify === "function") {
              scmNotify("error", msg);
            } else if (typeof showToast === "function") {
              showToast("error", msg);
            }
          })
          .finally(function () {
            composerSubmitting = false;
            submitBtn.disabled = false;
            submitBtn.innerHTML = origBtnHtml;
          });
      });
    }

    // Timeline filtering
    function applyTimelineFilter(filterVal) {
      var feed = modal.querySelector("[data-scm-timeline-feed]");
      var emptyNotice = modal.querySelector("[data-scm-unified-empty]");
      var items = modal.querySelectorAll(
        "[data-scm-timeline-feed] .scm-case-history-item",
      );
      var matchedCount = 0;

      items.forEach(function (item) {
        var itemType = item.getAttribute("data-history-type") || "reply";
        var itemText = (item.textContent || "").toLowerCase();
        var match = false;

        if (filterVal === "all") {
          match = true;
        } else if (filterVal === "reply" || filterVal === "public") {
          match =
            itemType === "reply" ||
            itemType === "public" ||
            (itemType !== "followup" &&
              itemType !== "note" &&
              itemType !== "internal");
        } else if (filterVal === "followup") {
          match =
            itemType === "followup" || itemText.indexOf("seguimiento") !== -1;
        } else if (filterVal === "note" || filterVal === "internal") {
          match =
            itemType === "note" ||
            itemType === "internal" ||
            itemText.indexOf("nota interna") !== -1 ||
            itemText.indexOf("privada") !== -1;
        }

        if (match) {
          item.style.display = "";
          matchedCount++;
        } else {
          item.style.display = "none";
        }
      });

      if (emptyNotice) {
        if (matchedCount === 0) {
          emptyNotice.classList.add("is-visible");
          emptyNotice.style.display = "flex";
          var emptyText = emptyNotice.querySelector("p");
          if (emptyText) {
            emptyText.textContent =
              items.length === 0
                ? "No hay historial registrado en este caso."
                : "No se encontraron registros para el filtro seleccionado.";
          }
        } else {
          emptyNotice.classList.remove("is-visible");
          emptyNotice.style.display = "none";
        }
      }
    }

    var filterSelect = modal.querySelector("[data-scm-timeline-filter]");
    if (filterSelect) {
      filterSelect.addEventListener("change", function () {
        applyTimelineFilter(filterSelect.value);
      });
      applyTimelineFilter(filterSelect.value || "all");
    }
  }

  window.scmCloseCase = function (trigger) {
    var modal = null;
    if (trigger && trigger.closest) {
      modal = trigger.closest(".scm-case-modal");
    }
    if (!modal) {
      modal = document.querySelector("#scm-app #scm-case-modal.open");
    }
    closeCaseModal(modal);
  };

  // "Copiar vínculo": copia un enlace firmado para compartirlo (inventario, revisión antes de la ocupación…).
  function scmCopyText(text) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
    return new Promise(function (resolve, reject) {
      var area = document.createElement("textarea");
      area.value = text;
      area.setAttribute("readonly", "");
      area.style.position = "fixed";
      area.style.opacity = "0";
      document.body.appendChild(area);
      area.select();
      var ok = false;
      try { ok = document.execCommand("copy"); } catch (e) { ok = false; }
      area.remove();
      if (ok) resolve(); else reject(new Error("copy"));
    });
  }
  document.addEventListener("click", function (event) {
    var button = event.target.closest ? event.target.closest("[data-scm-copy-link]") : null;
    if (!button) return;
    event.preventDefault();
    var url = button.getAttribute("data-scm-copy-link") || "";
    if (!url) return;
    scmCopyText(url).then(function () {
      if (!button.dataset.copyLabel) button.dataset.copyLabel = button.innerHTML;
      button.textContent = "¡Vínculo copiado!";
      window.clearTimeout(button._scmCopyTimer);
      button._scmCopyTimer = window.setTimeout(function () { button.innerHTML = button.dataset.copyLabel; }, 2200);
      scmNotify("success", "Pégalo donde lo necesites. Abre sin iniciar sesión.", "Vínculo copiado");
    }).catch(function () {
      window.prompt("Copia el vínculo:", url);
    });
  });

  // Editar un inventario o una revisión antes de la ocupación desde los listados de Proceso de entrega,
  // sin abrir el caso completo.
  window.scmOpenInventoryEditor = function (root, ticketPk, inventoryId, kind) {
    kind = ["entrega", "acta", "recibo_revision", "acta_recibo"].indexOf(kind) >= 0 ? kind : "inventario";
    var host = root.querySelector("[data-scm-inventory-host]");
    if (!host) {
      host = document.createElement("div");
      host.className = "scm-inv-editor-host";
      host.setAttribute("data-scm-inventory-host", "");
      host.innerHTML = '<div class="scm-case-dialog"></div><button type="button" hidden></button>';
      root.appendChild(host);
    }
    var proxy = host.querySelector("button[hidden]");
    proxy.dataset.ticketPk = String(ticketPk);
    proxy.dataset.ticket = String(ticketPk);
    // El acta abre su panel (ver, editar si no está firmada y enviar a firma); los demás, su editor.
    // El recibo también abre su panel: la revisión con su acta, o el acta de recibo.
    openDamageReviewEditor(host, proxy, kind, ["acta", "recibo_revision", "acta_recibo"].indexOf(kind) >= 0 ? { operation: "read" } : { operation: "edit", reviewId: inventoryId });
  };

  window.scmOpenCase = function (btn) {
    if (!btn) {
      return;
    }
    var root = findRootFromNode(btn);
    if (!root) {
      return;
    }

    var modal = getCaseModal(root);
    if (!modal) {
      return;
    }
    modal._scmCurrentCaseButton = btn;
    var staleSub = modal.querySelector(".scm-case-submodal");
    if (staleSub && !staleSub.classList.contains("open")) {
      var staleSubBody = staleSub.querySelector(".scm-case-submodal-body");
      if (staleSubBody) staleSubBody.innerHTML = "";
    }

    try {
      var sourceHtml = "";
      var card = btn.closest(".scm-ticket-card, .scm-cotizacion-card");
      var isPublicPqr = (btn.dataset.caseKind || "") === "public-pqr";
      if (card) {
        var cardSource = card.querySelector(".scm-case-source");
        if (cardSource) {
          sourceHtml = cardSource.innerHTML || "";
        }
      }

      if (!sourceHtml) {
        var tr = btn.closest("tr");
        if (tr) {
          var sourceRow = tr.nextElementSibling;
          if (sourceRow && sourceRow.classList.contains("scm-tl-row")) {
            var sourceCell = sourceRow.querySelector("td");
            if (sourceCell) {
              sourceHtml = sourceCell.innerHTML || "";
            }
          }
        }
      }

      if (!sourceHtml) {
        return;
      }

      var title = modal.querySelector("#scm-case-title");
      var subtitle = modal.querySelector("#scm-case-subtitle");
      var meta = modal.querySelector("#scm-case-meta");
      var headActions = modal.querySelector("#scm-case-head-actions");
      var body = modal.querySelector("#scm-case-body");
      var summaryItems = [];

      function escHtml(value) {
        return String(value || "")
          .replace(/&/g, "&amp;")
          .replace(/</g, "&lt;")
          .replace(/>/g, "&gt;")
          .replace(/\"/g, "&quot;")
          .replace(/'/g, "&#39;");
      }

      function collectSummary(label, value) {
        if (!value) {
          return;
        }
        summaryItems.push({ label: label, value: value });
      }

      var ticketNumStr = btn.dataset.ticket || btn.dataset.ticketPk || "-";
      var breadcrumbNum = modal.querySelector("#scm-case-breadcrumb-num");
      var breadcrumbDept = modal.querySelector("#scm-case-breadcrumb-dept");
      if (breadcrumbNum) {
        breadcrumbNum.textContent = "#" + ticketNumStr;
      }
      if (breadcrumbDept) {
        breadcrumbDept.textContent =
          btn.dataset.departamento ||
          (isPublicPqr ? "Solicitud Web" : "Mantenimiento");
      }

      if (title) {
        var asuntoText =
          btn.dataset.asunto ||
          (isPublicPqr
            ? "Solicitud creada desde un portal web"
            : "Caso de servicios inmobiliarios");
        title.innerHTML =
          '<span class="scm-case-title-num">' +
          (isPublicPqr ? "Solicitud #" : "Caso #") +
          escHtml(ticketNumStr) +
          "</span>: " +
          escHtml(asuntoText);
      }
      if (subtitle) {
        var creadoDate = btn.dataset.creado || "";
        var dirText = (btn.dataset.direccion || "").trim();
        var barrioText = (btn.dataset.barrio || "").trim();
        if (dirText === "-") dirText = "";
        if (barrioText === "-") barrioText = "";
        var contratoText = (btn.dataset.contrato || "")
          .trim()
          .replace(/^#+/, "");
        var inmuebleVal = (btn.dataset.inmueble || "")
          .trim()
          .replace(/^#+/, "");
        var ejecucionText = (btn.dataset.ejecucion || "").trim();
        var sinActualizarText = (btn.dataset.sinActualizar || "").trim();
        var subParts = [];
        if (creadoDate) {
          subParts.push(
            '<span class="scm-meta-bit"><span class="material-symbols-outlined">calendar_today</span> ' +
              escHtml(creadoDate) +
              "</span>",
          );
        }
        if (dirText || barrioText) {
          subParts.push(
            '<span class="scm-meta-bit"><span class="material-symbols-outlined">domain</span> ' +
              escHtml(
                (barrioText ? barrioText + " • " : "") + (dirText || ""),
              ) +
              "</span>",
          );
        }
        if (contratoText && contratoText !== "-") {
          subParts.push(
            '<span class="scm-meta-bit"><span class="material-symbols-outlined">description</span> Contrato #' +
              escHtml(contratoText) +
              "</span>",
          );
        }
        if (inmuebleVal && inmuebleVal !== "-") {
          var cleanInmueble = inmuebleVal.replace(/^#+/, "");
          subParts.push(
            '<span class="scm-meta-bit"><span class="material-symbols-outlined">domain</span> Inmueble simi: #' +
              escHtml(cleanInmueble) +
              "</span>",
          );
        }
        if (ejecucionText && ejecucionText !== "-") {
          subParts.push(
            '<span class="scm-meta-bit scm-meta-bit-ejecucion"><span class="material-symbols-outlined text-[15px]">hourglass_top</span> En ejecución: ' +
              escHtml(ejecucionText) +
              "</span>",
          );
        }
        if (sinActualizarText && sinActualizarText !== "-") {
          subParts.push(
            '<span class="scm-meta-bit scm-meta-bit-sin-act"><span class="material-symbols-outlined text-[15px]">history</span> Sin actualizar: ' +
              escHtml(sinActualizarText) +
              "</span>",
          );
        }
        subtitle.innerHTML = subParts.join("");
      }
      modal.dataset.ticketPk = btn.dataset.ticketPk || "";
      modal.dataset.caseKind = isPublicPqr ? "public-pqr" : "";
      modal.dataset.idInmuebleWeb = btn.dataset.idInmuebleWeb || "";
      modal.dataset.idInmuebleData = btn.dataset.idInmuebleData || "";
      modal.dataset.ubicacionGoogleMaps = btn.dataset.ubicacionGoogleMaps || "";
      modal.dataset.direccion = btn.dataset.direccion || "";
      if (meta) {
        meta.innerHTML = "";
        var estadoVal = btn.dataset.estado || "";
        var adminVal = btn.dataset.admin || "";
        var prioridadVal = btn.dataset.prioridad || "";
        var totalVal = btn.dataset.total || "";
        var metaChips = [];
        if (ticketNumStr && ticketNumStr !== "-") {
          metaChips.push(
            '<span class="scm-chip scm-chip-primary">' +
              (isPublicPqr ? "Solicitud #" : "Caso #") +
              escHtml(ticketNumStr) +
              "</span>",
          );
        }
        if (estadoVal && estadoVal !== "-") {
          metaChips.push(
            '<span class="scm-chip scm-chip-info"><span class="scm-chip-dot"></span>' +
              escHtml(estadoVal) +
              "</span>",
          );
        }
        if (prioridadVal && prioridadVal !== "-") {
          var cleanPrioridad = prioridadVal.replace(/^prioridad\s+/i, "");
          metaChips.push(
            '<span class="scm-chip scm-chip-warning"><span class="material-symbols-outlined text-[14px]">bolt</span> ' +
              (cleanPrioridad
                ? "Prioridad " + escHtml(cleanPrioridad)
                : escHtml(prioridadVal)) +
              "</span>",
          );
        }
        if (adminVal && adminVal !== "-") {
          // Se rotula para no confundirlo con el estado operativo cuando ambos coinciden (p. ej. "Nuevo").
          metaChips.push(
            '<span class="scm-chip scm-chip-secondary" title="Estado administrativo">Administrativo: ' +
              escHtml(adminVal) +
              "</span>",
          );
        }
        if (totalVal && totalVal !== "-") {
          metaChips.push(
            '<span class="scm-chip scm-chip-muted"><span class="material-symbols-outlined text-[14px]">schedule</span> Tiempo: ' +
              escHtml(totalVal) +
              "</span>",
          );
        }
        meta.innerHTML = metaChips.join("");

        collectSummary("Estado", btn.dataset.estado || "");
        collectSummary("Estado administrativo", btn.dataset.admin || "");
        if (isPublicPqr) {
          collectSummary("Categoría", btn.dataset.categoria || "");
          collectSummary("Departamento", btn.dataset.departamento || "");
          collectSummary("Creado por", btn.dataset.creadoPor || "");
          collectSummary("Canal", btn.dataset.medio || "");
          collectSummary("Solicitante", btn.dataset.solicitante || "");
          collectSummary("Celular", btn.dataset.celularSolicitante || "");
          collectSummary("Correo", btn.dataset.correoSolicitante || "");
          collectSummary("Fecha", btn.dataset.creado || "");
          collectSummary("Asignado a", btn.dataset.empleado || "");
          collectSummary("Contrato", btn.dataset.contrato || "");
          collectSummary("Inmueble", btn.dataset.inmueble || "");
          collectSummary("Barrio", btn.dataset.barrio || "");
          collectSummary("Dirección", btn.dataset.direccion || "");
        } else {
          collectSummary("Contrato", btn.dataset.contrato || "");
          collectSummary("Inmueble", btn.dataset.inmueble || "");
          collectSummary(
            "Codigo inmueble web",
            btn.dataset.idInmuebleWeb || "",
          );
          collectSummary("Barrio", btn.dataset.barrio || "");
          collectSummary("Dirección", btn.dataset.direccion || "");
          collectSummary("Departamento", btn.dataset.departamento || "");
          collectSummary("Creado", btn.dataset.creado || "");
          collectSummary("Asignado a", btn.dataset.empleado || "");
          collectSummary("Propietario", btn.dataset.propietario || "");
          collectSummary("Arrendatario", btn.dataset.arrendatario || "");
          collectSummary("Tiempo total", btn.dataset.total || "");
          collectSummary("Etapa actual", btn.dataset.etapa || "");
          collectSummary("Tiempo en etapa", btn.dataset.etapaTiempo || "");
          collectSummary("En ejecución", btn.dataset.ejecucion || "");
          collectSummary("Sin actualizar", btn.dataset.sinActualizar || "");
        }
      }
      if (body) {
        var runtime = parseRuntime(root) || {};
        var runtimeConfig = runtime.config || {};
        var srcWrap = document.createElement("div");
        srcWrap.innerHTML = sourceHtml;

        // Move docs section to hidden sections so it doesn't take space in the main flow
        var docSection = srcWrap.querySelector(
          "#scm-sec-documentos, .scm-case-documents-section",
        );
        if (docSection) {
          docSection.style.display = "none";
          var hiddenWrap = srcWrap.querySelector(".scm-case-hidden-sections");
          if (!hiddenWrap) {
            hiddenWrap = document.createElement("div");
            hiddenWrap.className = "scm-case-hidden-sections";
            hiddenWrap.style.display = "none";
            srcWrap.appendChild(hiddenWrap);
          }
          if (!hiddenWrap.contains(docSection)) {
            hiddenWrap.appendChild(docSection);
          }
        }

        var floatingActionWrap = srcWrap.querySelector(
          ".scm-case-action-buttons",
        );
        var seguimientoWrap = srcWrap.querySelector(".scm-seg-wrap");
        var topActionButtons = [];
        if (floatingActionWrap) {
          topActionButtons = Array.prototype.slice.call(
            floatingActionWrap.querySelectorAll("[data-scm-open-section]"),
          );
          floatingActionWrap.remove();
        }
        if (docSection) {
          var hasDocBtn = topActionButtons.some(function (b) {
            return (
              b.getAttribute("data-scm-open-section") === "scm-sec-documentos"
            );
          });
          if (!hasDocBtn) {
            var fakeDocBtn = document.createElement("button");
            fakeDocBtn.setAttribute(
              "data-scm-open-section",
              "scm-sec-documentos",
            );
            fakeDocBtn.textContent = "Adjuntos del caso";
            topActionButtons.unshift(fakeDocBtn);
          }
        }
        var timelineWrap = srcWrap.querySelector(".scm-modal-timeline-only");
        if (timelineWrap) {
          timelineWrap.remove();
        }
        var ticketUrl = (btn.dataset.ticketUrl || "").trim();
        if (!ticketUrl) {
          var baseTicketUrl = String(runtimeConfig.ticket_url || "").trim();
          // El panel abre los casos por su _ID (?scm_case=).
          var ticketRef = String(
            btn.dataset.ticketPk || btn.dataset.ticket || "",
          ).trim();
          if (baseTicketUrl && ticketRef) {
            ticketUrl = baseTicketUrl + encodeURIComponent(ticketRef);
          }
        }
        var cotizacionUrl = (btn.dataset.cotizacionUrl || "").trim();
        var cotizacionId = (btn.dataset.cotizacionId || "").trim();
        var statusBucket = (btn.dataset.statusBucket || "").trim();
        var calendarTicketPk = String(btn.dataset.ticketPk || "").trim();
        var noAccessCount = Math.max(
          0,
          parseInt(btn.dataset.preventivaNoAccessCount || "0", 10) || 0,
        );
        var nextNoAccessCount = noAccessCount + 1;
        if (seguimientoWrap) {
          seguimientoWrap.setAttribute("id", "scm-sec-seguimiento");
          seguimientoWrap.style.display = "none";
        }
        var isMaintenanceForActions = !isPublicPqr && isMaintenanceCase(btn);
        var hasCorrectiveReview =
          String(btn.dataset.idRevisionCorrectiva || "").trim() !== "";
        var mainActionButtons = [];
        var complementaryActionButtons = [];
        var quoteActionButtons = [];
        var hiddenCaseActionButtons = [];
        var actionPermissions = runtime.actionPermissions || {};
        var actionPermissionMap = actionPermissions.actions || null;
        function canUseDashboardAction(action) {
          if (!action) return true;
          if (!actionPermissionMap) return true;
          return actionPermissionMap[action] === true;
        }

        function renderActionGroup(label, buttons, extraClass) {
          if (!buttons.length) return "";
          return (
            '<div class="scm-case-work-group ' +
            escHtml(extraClass || "") +
            '"><h5>' +
            escHtml(label) +
            '</h5><div class="scm-case-work-action-list">' +
            buttons.join("") +
            "</div></div>"
          );
        }

        function normalizeCaseActionState(value) {
          value = String(value || "").trim();
          return value.normalize
            ? value
                .normalize("NFD")
                .replace(/[\u0300-\u036f]/g, "")
                .toLowerCase()
            : value.toLowerCase();
        }

        var cotEstadoKey = normalizeCaseActionState(btn.dataset.cotEstado || "");
        var hasApprovedCaseQuote = !!cotizacionId && cotEstadoKey === "aprobada";
        // Algunas vistas no envían el bucket, así que el estado del caso también cuenta como cerrado.
        var isClosedCase =
          statusBucket === "cerrados" ||
          ["cerrado", "cerrada", "finalizado", "finalizada", "resuelto", "resuelta"].indexOf(
            normalizeCaseActionState(btn.dataset.estado || ""),
          ) !== -1;
        // Estos temas no tienen una solución en sitio que firmar.
        var tabWithoutCompletionAct =
          ["entrega", "recibo", "contractual", "servicios_publicos", "contable", "certificaciones"].indexOf(
            normalizeCaseActionState(btn.dataset.tabKey || ""),
          ) !== -1;

        if (!isPublicPqr) {
          if (
            canUseDashboardAction("case_completion_act") &&
            !hasApprovedCaseQuote &&
            !isClosedCase &&
            !tabWithoutCompletionAct
          ) {
            complementaryActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-open-ticket-acta>Acta de solución y firma</button>',
            );
          }
          if (statusBucket !== "cerrados" && isMaintenanceForActions) {
            if (canUseDashboardAction("corrective_review_manage")) {
              complementaryActionButtons.push(
                '<button type="button" class="scm-case-work-btn" data-scm-open-corrective-review><span class="material-symbols-outlined scm-btn-icon">fact_check</span><div class="scm-btn-text"><span class="scm-btn-label">' +
                  (hasCorrectiveReview
                    ? "Gestionar revisi&oacute;n correctiva"
                    : "Crear revisi&oacute;n correctiva") +
                  '</span><span class="scm-btn-sub">Diagnóstico detallado</span></div></button>',
              );
            }
          }
          if (isPreventivaCase(btn)) {
            var prevIdVal = (btn.dataset.idRevisionPreventiva || "").trim();
            if (statusBucket !== "cerrados" && canUseDashboardAction("preventive_review_manage")) {
              complementaryActionButtons.push(
                '<button type="button" class="scm-case-work-btn" data-scm-open-preventive-review><span class="material-symbols-outlined scm-btn-icon">verified_user</span><div class="scm-btn-text"><span class="scm-btn-label">' +
                  (prevIdVal
                    ? "Gestionar revisi&oacute;n preventiva"
                    : "Crear revisi&oacute;n preventiva") +
                  '</span><span class="scm-btn-sub">' +
                  (prevIdVal ? "Revisi&oacute;n #" + escHtml(prevIdVal) : "Checklist, da&ntilde;os y cobro") +
                  "</span></div></button>",
              );
            } else if (prevIdVal) {
              complementaryActionButtons.push(
                '<button type="button" class="scm-case-work-btn" data-scm-open-iframe data-iframe-title="Revisi&oacute;n preventiva #' +
                  escHtml(prevIdVal) +
                  '" data-iframe-url="' +
                  escHtml(previewPreventiveReviewUrl(prevIdVal)) +
                  '"><span class="material-symbols-outlined scm-btn-icon">verified_user</span><div class="scm-btn-text"><span class="scm-btn-label">Revisi&oacute;n preventiva</span><span class="scm-btn-sub">Informe #' +
                  escHtml(prevIdVal) +
                  "</span></div></button>",
              );
            }
            if (
              prevIdVal &&
              statusBucket !== "cerrados" &&
              !scmIsYesLike(btn.dataset.prevSeEnvio) &&
              canUseDashboardAction("preventive_review_send")
            ) {
              complementaryActionButtons.push(
                '<button type="button" class="scm-case-work-btn" data-scm-send-preventive-review><span class="material-symbols-outlined scm-btn-icon">forward_to_inbox</span><div class="scm-btn-text"><span class="scm-btn-label">Enviar revisi&oacute;n preventiva</span><span class="scm-btn-sub">Informe al propietario y arrendatario</span></div></button>',
              );
            }
          }
        }
        if (!isPublicPqr && isEntregaCase(btn)) {
          var deliveryIdVal = (btn.dataset.idRevisionEntrega || "").trim();
          if (statusBucket !== "cerrados" && canUseDashboardAction("delivery_review_manage")) {
            complementaryActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-open-delivery-review><span class="material-symbols-outlined scm-btn-icon">key</span><div class="scm-btn-text"><span class="scm-btn-label">' +
                (deliveryIdVal
                  ? "Gestionar revisi&oacute;n antes de la ocupaci&oacute;n"
                  : "Crear revisi&oacute;n antes de la ocupaci&oacute;n") +
                '</span><span class="scm-btn-sub">' +
                (deliveryIdVal ? "Revisi&oacute;n #" + escHtml(deliveryIdVal) + " · ver o editar" : "Linderos, espacios y servicios") +
                "</span></div></button>",
            );
          } else if (deliveryIdVal) {
            complementaryActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-open-iframe data-iframe-title="Revisi&oacute;n antes de la ocupaci&oacute;n #' +
                escHtml(deliveryIdVal) +
                '" data-iframe-url="' +
                escHtml(previewDeliveryReviewUrl(deliveryIdVal)) +
                '"><span class="material-symbols-outlined scm-btn-icon">visibility</span><div class="scm-btn-text"><span class="scm-btn-label">Ver revisi&oacute;n antes de la ocupaci&oacute;n</span><span class="scm-btn-sub">Revisi&oacute;n #' +
                escHtml(deliveryIdVal) +
                " · solo consulta</span></div></button>",
            );
          }
        }
        // Con acta de entrega el caso queda cerrado: el inventario y el acta siguen disponibles para firmarlos.
        var deliveryActId = String(btn.dataset.idActaEntrega || "").trim();
        if (!isPublicPqr && isEntregaCase(btn) && (statusBucket !== "cerrados" || deliveryActId) && canUseDashboardAction("inventory_manage")) {
          // El texto dice si ya hay inventario y en qué va su firma.
          var caseInventoryId = String(btn.dataset.idInventarioCaso || "").trim();
          var signLabel = { firmado: "firmado", enviado: "enviado a firma", sin_enviar: "falta enviarlo a firma" };
          var inventorySign = String(btn.dataset.inventarioFirma || "");
          complementaryActionButtons.push(
            '<button type="button" class="scm-case-work-btn" data-scm-open-inventory><span class="material-symbols-outlined scm-btn-icon">inventory_2</span><div class="scm-btn-text"><span class="scm-btn-label">' +
              (caseInventoryId ? "Gestionar inventario" : "Crear inventario") +
              '</span><span class="scm-btn-sub">' +
              (caseInventoryId
                ? "Inventario #" + escHtml(caseInventoryId) + " · " + (signLabel[inventorySign] || "ver o enviar a firma")
                : "Inventario inicial · envíalo a firma para habilitar el acta") +
              "</span></div></button>",
          );
          // El acta solo sale cuando el inventario ya se envió a firma (pendiente o firmado), o si ya existe.
          if (deliveryActId || String(btn.dataset.inventarioEnviadoFirma || "") === "1") {
            complementaryActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-open-delivery-act><span class="material-symbols-outlined scm-btn-icon">assignment_turned_in</span><div class="scm-btn-text"><span class="scm-btn-label">' +
                (deliveryActId ? "Gestionar acta de entrega" : "Crear acta de entrega") +
                '</span><span class="scm-btn-sub">' +
                (deliveryActId
                  ? "Acta #" + escHtml(deliveryActId) + " · " + (String(btn.dataset.actaEntregaFirma || "") === "firmado" ? "firmada" : String(btn.dataset.actaEntregaFirma || "") === "enviado" ? "enviada a firma" : "editar o enviar a firma")
                  : "Entrega del inmueble · cierra el caso") +
                "</span></div></button>",
            );
          }
        } else if (!isPublicPqr && isReciboCase(btn) && statusBucket !== "cerrados" && canUseDashboardAction("inventory_manage")) {
          // Solo si el contrato no tiene inventario, o para seguir gestionando el creado desde este caso.
          var receiptCaseInventory = String(btn.dataset.idInventarioCaso || "").trim();
          if (!String(btn.dataset.contratoInventario || "").trim() || receiptCaseInventory) {
            complementaryActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-open-inventory><span class="material-symbols-outlined scm-btn-icon">inventory_2</span><div class="scm-btn-text"><span class="scm-btn-label">' +
                (receiptCaseInventory ? "Gestionar inventario anterior" : "Crear inventario anterior") +
                '</span><span class="scm-btn-sub">' +
                (receiptCaseInventory ? "Inventario #" + escHtml(receiptCaseInventory) : "El contrato no tiene inventario · sin cobro ni env&iacute;o") +
                "</span></div></button>",
            );
          }
        }
        // Recibo: con inventario en el contrato, la revisión antes de la desocupación; con la revisión, el acta de recibo.
        // Con el caso cerrado siguen disponibles para enviarlas a firma.
        if (!isPublicPqr && isReciboCase(btn)) {
          var receiptReviewId = String(btn.dataset.idRevisionRecibo || "").trim();
          var receiptActId = String(btn.dataset.idActaRecibo || "").trim();
          var receiptHasInventory = String(btn.dataset.contratoInventario || "").trim() || String(btn.dataset.idInventarioCaso || "").trim();
          var receiptOpen = statusBucket !== "cerrados" || receiptReviewId || receiptActId;
          if (receiptOpen && (receiptHasInventory || receiptReviewId) && canUseDashboardAction("delivery_review_manage")) {
            complementaryActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-open-receipt-review><span class="material-symbols-outlined scm-btn-icon">fact_check</span><div class="scm-btn-text"><span class="scm-btn-label">' +
                (receiptReviewId ? "Gestionar revisión antes de la desocupación" : "Revisión antes de la desocupación") +
                '</span><span class="scm-btn-sub">' +
                (receiptReviewId ? "Revisión #" + escHtml(receiptReviewId) + " · ver, editar o enviar su acta a firma" : "Compara el inmueble con el inventario") +
                "</span></div></button>",
            );
          }
          if (receiptOpen && receiptReviewId && canUseDashboardAction("inventory_manage")) {
            var receiptActSign = String(btn.dataset.actaReciboFirma || "");
            complementaryActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-open-receipt-act><span class="material-symbols-outlined scm-btn-icon">assignment_turned_in</span><div class="scm-btn-text"><span class="scm-btn-label">' +
                (receiptActId ? "Gestionar acta de recibo" : "Crear acta de recibo") +
                '</span><span class="scm-btn-sub">' +
                (receiptActId
                  ? "Acta #" + escHtml(receiptActId) + " · " + (receiptActSign === "firmado" ? "firmada" : receiptActSign === "enviado" ? "enviada a firma" : "editar o enviar a firma")
                  : "Recibo del inmueble · cierra el caso") +
                "</span></div></button>",
            );
          }
          // Recibo con la aseguradora: acta manual firmada en físico (sin la revisión); cierra el caso como Recibido.
          if (statusBucket !== "cerrados" && !receiptActId && canUseDashboardAction("inventory_manage")) {
            complementaryActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-open-receipt-insurer><span class="material-symbols-outlined scm-btn-icon">verified_user</span><div class="scm-btn-text"><span class="scm-btn-label">Recibo con la aseguradora</span>' +
                '<span class="scm-btn-sub">Acta manual (fotos o PDF) · cierra el caso</span></div></button>',
            );
          }
        }
        // Entrega y recibo: cobro manual de servicio y/o transporte (máximo 2 reportes por caso), solo con el caso abierto.
        if (!isPublicPqr && statusBucket !== "cerrados" && (isEntregaCase(btn) || isReciboCase(btn)) && canUseDashboardAction("admin_report_manage")) {
          complementaryActionButtons.push(
            '<button type="button" class="scm-case-work-btn" data-scm-open-manual-charge><span class="material-symbols-outlined scm-btn-icon">request_quote</span><div class="scm-btn-text"><span class="scm-btn-label">Cobro manual</span>' +
              '<span class="scm-btn-sub">' + (isEntregaCase(btn) ? "Transporte" : "Servicio y/o transporte") + ' · reporte administrativo</span></div></button>',
          );
        }
        if (!isPublicPqr && (cotizacionUrl || cotizacionId)) {          if (canUseDashboardAction("quote_manage")) {
            quoteActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-view-case-cotizaciones data-ticket-pk="' +
                escHtml(calendarTicketPk || "") +
                '" data-ticket="' +
                escHtml(btn.dataset.ticket || "") +
                '" data-cotizacion-id="' +
                escHtml(cotizacionId) +
                '"><span class="material-symbols-outlined scm-btn-icon">receipt_long</span><div class="scm-btn-text"><span class="scm-btn-label">Gestionar cotizaciones</span><span class="scm-btn-sub">Responder o crear acta por cotización</span></div></button>',
            );
          }
          if (
            canUseDashboardAction("quote_acta_create") &&
            cotizacionId &&
            cotEstadoKey === "aprobada"
          ) {
            hiddenCaseActionButtons.push(
              '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-open-ticket-acta data-scm-cotizacion-acta-button hidden" hidden aria-hidden="true" tabindex="-1">Crear acta de cotizaci&oacute;n</button>',
            );
          }
          if (
            canUseDashboardAction("quote_repair_followup") &&
            caseCanGenerateRepairFollowup(btn)
          ) {
            quoteActionButtons.push(
              '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-repair-followup-notice><span class="material-symbols-outlined scm-btn-icon">engineering</span><div class="scm-btn-text"><span class="scm-btn-label">Seguimiento reparaciones</span><span class="scm-btn-sub">Control de ejecución</span></div></button>',
            );
          }
          // Recordatorio cada N días hábiles mientras la cotización enviada siga sin respuesta (admin-followup-reminders.js).
          if (
            canUseDashboardAction("followup_reminder_manage") &&
            cotizacionId &&
            caseHasCotizacion(btn) &&
            String(btn.dataset.cotFechaEnvio || "").trim() !== "" &&
            String(btn.dataset.cotFechaEnvio || "").trim() !== "0" &&
            ["", "esperando respuesta"].indexOf(String(btn.dataset.cotEstado || "").trim().toLowerCase()) >= 0
          ) {
            quoteActionButtons.push(
              '<button type="button" class="scm-case-work-btn" data-scm-followup-reminder data-source="cotizacion" data-key="cotizacion:' + escHtml(cotizacionId) + '" data-ticket-pk="' + escHtml(calendarTicketPk || "") + '" data-title="Recordatorio · Cotizaci&oacute;n #' + escHtml(cotizacionId) + '"><span class="material-symbols-outlined scm-btn-icon">notifications_active</span><div class="scm-btn-text"><span class="scm-btn-label">Recordatorio si no responde</span><span class="scm-btn-sub">Cada N d&iacute;as h&aacute;biles a quien aprueba</span></div></button>',
            );
          }
        }
        if (
          !isPublicPqr &&
          canUseDashboardAction("quote_create") &&
          caseCanCreateMaintenanceQuote(btn)
        ) {
          quoteActionButtons.push(
            '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-create-cotizacion data-cotizacion-mode="create"' +
              (cotizacionUrl || cotizacionId
                ? ' data-scm-clear-cotizacion-create-draft="1"'
                : "") +
              ' data-ticket-pk="' +
              escHtml(calendarTicketPk || "") +
              '" data-ticket="' +
              escHtml(btn.dataset.ticket || "") +
              '">' +
              (cotizacionUrl || cotizacionId
                ? "A&ntilde;adir nueva cotizaci&oacute;n"
                : "A&ntilde;adir cotizaci&oacute;n") +
              "</button>",
          );
        }
        if (isPublicPqr && ticketUrl) {
          complementaryActionButtons.push(
            '<button type="button" class="scm-case-work-btn" data-scm-open-iframe' +
              (isPublicPqr ? " data-scm-compact-iframe" : "") +
              ' data-iframe-url="' +
              escHtml(ticketUrl) +
              '" data-iframe-title="Solicitud"><span class="material-symbols-outlined scm-btn-icon">open_in_new</span><div class="scm-btn-text"><span class="scm-btn-label">Solicitud original</span><span class="scm-btn-sub">Abrir expediente</span></div></button>',
          );
        }
        var estadoVal = btn.dataset.estado || "En gestión";
        var adminVal = btn.dataset.admin || "Normal";
        var totalVal = btn.dataset.total || "En curso";
        var etapaVal = btn.dataset.etapa || "Diagnóstico";
        var etapaTiempoVal = btn.dataset.etapaTiempo || "";
        var empleadoVal = btn.dataset.empleado || "Sin asignar";
        var empleadoIdVal = (btn.dataset.empleadoId || "").trim();
        var solicitanteVal = isPublicPqr
          ? btn.dataset.solicitante || ""
          : btn.dataset.arrendatario || "";
        var celularVal = (btn.dataset.celularSolicitante || "").trim();
        var correoVal = (btn.dataset.correoSolicitante || "").trim();
        var propietarioVal = (btn.dataset.propietario || "").trim();
        var inmuebleIdVal = (btn.dataset.inmueble || "-")
          .trim()
          .replace(/^#+/, "");
        var webIdVal = btn.dataset.idInmuebleWeb || "-";
        var barrioVal = btn.dataset.barrio || "-";
        var direccionVal = btn.dataset.direccion || "-";
        var contratoIdVal = (btn.dataset.contrato || "-")
          .trim()
          .replace(/^#+/, "");

        var caseActionsContent =
          renderActionGroup(
            isPublicPqr ? "Gestión de la solicitud" : "Gestión del caso",
            mainActionButtons,
            "is-main",
          ) +
          renderActionGroup(
            "Complementarias",
            complementaryActionButtons,
            "is-secondary",
          ) +
          renderActionGroup("Cotización", quoteActionButtons, "is-quote");

        var hiddenCaseActionsHtml = hiddenCaseActionButtons.length
          ? '<div class="scm-case-hidden-actions" hidden>' +
            hiddenCaseActionButtons.join("") +
            "</div>"
          : "";
        var caseActionsHtml = caseActionsContent
          ? '<section class="scm-case-work-actions"><h4><span class="material-symbols-outlined text-[20px]">tune</span> ' +
            (isPublicPqr ? "Acciones de la solicitud" : "Acciones del caso") +
            "</h4>" +
            caseActionsContent +
            hiddenCaseActionsHtml +
            "</section>"
          : hiddenCaseActionsHtml;

        var recipientName =
          solicitanteVal ||
          (isPublicPqr ? "Solicitante" : "Arrendatario / Solicitante");
        var composerHtml =
          '<section class="scm-case-composer-card" data-scm-composer>' +
          '<div class="scm-case-composer-header">' +
          '<div class="scm-case-composer-tabs" role="tablist">' +
          '<button type="button" class="scm-composer-tab active" data-composer-tab="reply">' +
          '<span class="material-symbols-outlined text-[16px]">reply</span>' +
          '<span>Responder<span class="scm-composer-tab-extra">' +
          (isPublicPqr ? " solicitud" : " caso") +
          "</span></span>" +
          "</button>" +
          '<button type="button" class="scm-composer-tab" data-composer-tab="followup">' +
          '<span class="material-symbols-outlined text-[16px]">add_comment</span>' +
          "<span>Seguimiento</span>" +
          "</button>" +
          '<button type="button" class="scm-composer-tab" data-composer-tab="note">' +
          '<span class="material-symbols-outlined text-[16px]">lock</span>' +
          '<span>Nota Interna<span class="scm-composer-tab-extra"> (Privada)</span></span>' +
          "</button>" +
          "</div>" +
          "</div>" +
          '<div class="scm-case-composer-body">' +
          renderComposerResponseOptions(btn, isPublicPqr, statusBucket) +
          renderComposerExecutorField(btn, isPublicPqr) +
          '<textarea class="scm-composer-textarea" rows="3" placeholder="Escriba una respuesta o actualización sobre el caso..." data-scm-composer-input></textarea>' +
          '<div class="scm-composer-file-preview" data-scm-composer-preview style="display:none;"></div>' +
          '<div class="scm-composer-docs-list" data-scm-composer-docs style="display:none;"></div>' +
          (!isPublicPqr &&
          isPreventivaCase(btn) &&
          !String(btn.dataset.idRevisionPreventiva || "").trim()
            ? '<div class="scm-composer-extra-box scm-composer-preventiva-box" data-scm-composer-preventiva-box style="padding:10px 14px;margin-top:8px;background:#fffbeb;border:1px solid #fef08a;border-radius:8px;font-size:13px;">' +
              '<label class="scm-composer-check" style="font-weight:600;display:flex;align-items:flex-start;gap:8px;cursor:pointer;">' +
              '<input type="checkbox" name="composer_generar_acta_no_acceso_preventiva" value="1" style="margin-top:2px;" data-scm-composer-no-access>' +
              "<div><span>Crear y enviar comunicación / acta preventiva por no autorización de acceso (Constancia #" +
              escHtml(String(nextNoAccessCount)) +
              ")</span>" +
              '<small style="display:block;color:#78350f;font-weight:normal;margin-top:2px;">Genera la constancia oficial en PDF #' +
              escHtml(String(nextNoAccessCount)) +
              ", la anexa a los documentos del caso y notifica al arrendatario.</small></div>" +
              "</label>" +
              "</div>"
            : "") +
          (!isPublicPqr && caseHasCotizacion(btn)
            ? '<div class="scm-composer-extra-box scm-composer-cotizacion-box" data-scm-composer-cotizacion-box style="padding:10px 14px;margin-top:8px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;">' +
              '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">' +
              '<strong style="display:flex;align-items:center;gap:6px;"><span class="material-symbols-outlined text-[16px] text-amber-600">receipt_long</span> Responder cotización #' +
              escHtml(cotizacionId || "-") +
              "</strong>" +
              '<select name="composer_estado_cotizacion" data-scm-composer-cot-estado class="scm-select scm-select-sm" style="font-size:12px;padding:3px 8px;border-radius:6px;border:1px solid #cbd5e1;">' +
              '<option value="__keep__">Sin cambio en cotización</option>' +
              '<option value="Aprobada">Aprobada</option>' +
              '<option value="Desaprobada">Desaprobada</option>' +
              "</select>" +
              "</div>" +
              '<div class="scm-composer-cot-details" data-scm-composer-cot-details style="display:none;margin-top:8px;flex-direction:column;gap:8px;">' +
              '<div class="scm-composer-cot-motivo" data-scm-composer-cot-motivo style="display:none;">' +
              '<label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;"><span>Motivo de desaprobación</span>' +
              '<select name="composer_motivo_cotizacion" data-scm-composer-cot-motivo-input class="scm-select scm-select-sm" style="font-size:12px;padding:3px 8px;border-radius:6px;border:1px solid #cbd5e1;">' +
              '<option value="">Elige un motivo</option>' +
              '<option value="Por costo">Por costo</option>' +
              '<option value="Ejecucción por cuenta propia">Ejecución por cuenta propia</option>' +
              "</select>" +
              "</label>" +
              "</div>" +
              '<div class="scm-composer-cot-financiacion" data-scm-composer-cot-financiacion style="display:none;">' +
              '<label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;"><span>Financiación</span>' +
              '<select name="composer_financiacion_cotizacion" data-scm-composer-cot-fin-input class="scm-select scm-select-sm" style="font-size:12px;padding:3px 8px;border-radius:6px;border:1px solid #cbd5e1;">' +
              '<option value="">No aplica / sin respuesta</option>' +
              '<option value="Si">Si</option>' +
              '<option value="No">No</option>' +
              "</select>" +
              "</label>" +
              "</div>" +
              '<div class="scm-composer-cot-plazo" data-scm-composer-cot-plazo style="display:none;">' +
              '<label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;"><span>¿A cuántos meses? <em>*</em></span>' +
              '<input type="number" min="1" step="1" inputmode="numeric" placeholder="Escribe los meses" data-scm-composer-cot-plazo-input class="scm-input" style="font-size:12px;padding:3px 8px;border-radius:6px;border:1px solid #cbd5e1;">' +
              '<small data-scm-composer-cot-plazo-hint style="font-weight:400;"></small>' +
              "</label>" +
              "</div>" +
              '<label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;"><span>Observación cotización</span>' +
              '<textarea name="composer_observacion_cotizacion" data-scm-composer-cot-obs rows="2" class="scm-textarea" style="font-size:12px;padding:6px 8px;border-radius:6px;border:1px solid #cbd5e1;width:100%;" placeholder="Observación sobre la cotización..."></textarea>' +
              "</label>" +
              "</div>" +
              "</div>"
            : "") +
          "</div>" +
          '<div class="scm-composer-notify-row" data-scm-composer-notify-row>' +
          '<span class="scm-composer-notify-label"><span class="material-symbols-outlined text-[15px]">mail</span><span>Notificar:</span></span>' +
          '<div class="scm-composer-notify-options" data-scm-composer-notify-options>' +
          (isPublicPqr
            ? '<label class="scm-composer-check"><input type="checkbox" name="composer_notify[]" value="solicitante" checked> Solicitante</label>'
            : '<label class="scm-composer-check"><input type="checkbox" name="composer_notify[]" value="arrendatario" checked> Arrendatario</label>' +
              '<label class="scm-composer-check"><input type="checkbox" name="composer_notify[]" value="propietario"> Propietario</label>') +
          '<label class="scm-composer-check"><input type="checkbox" name="composer_notify[]" value="admin" checked> Administrativos</label>' +
          '<label class="scm-composer-check scm-composer-check-none"><input type="checkbox" name="composer_notify[]" value="none"> Ninguno</label>' +
          "</div>" +
          '<div class="scm-composer-private-notice" data-scm-composer-private-notice style="display:none;">' +
          '<span class="material-symbols-outlined text-[14px]">lock</span>' +
          "<span>Uso interno: Solo visible para funcionarios y administradores.</span>" +
          "</div>" +
          "</div>" +
          '<div class="scm-composer-extra-box scm-composer-additional-email-box" data-scm-composer-additional-email-box>' +
          '<label><span>Correos adicionales (CC)</span>' +
          '<textarea class="scm-composer-textarea" name="additional_emails" rows="2" maxlength="6000" spellcheck="false" autocomplete="off" placeholder="correo@ejemplo.com; otro@ejemplo.com" data-scm-composer-additional-emails></textarea>' +
          '<small>Separa con coma, punto y coma o salto de línea. Máximo 20 correos. Quedan guardados en el caso para próximos envíos.</small>' +
          '</label>' +
          '<div class="scm-composer-saved-emails" data-scm-composer-saved-emails hidden></div>' +
          '</div>' +
          '<div class="scm-case-composer-footer">' +
          '<div class="scm-composer-tools">' +
          '<label class="scm-composer-tool-btn scm-composer-attach-btn" title="Adjuntar imagen">' +
          '<input type="file" multiple accept="image/*" class="scm-composer-file-input" style="display:none;" data-scm-composer-files>' +
          '<span class="material-symbols-outlined text-[17px]">add_photo_alternate</span>' +
          "<span>Adjuntar imagen</span>" +
          "</label>" +
          '<button type="button" class="scm-composer-tool-btn" data-scm-composer-paste title="Pegar imagen o captura del portapapeles (Ctrl+V)">' +
          '<span class="material-symbols-outlined text-[17px]">content_paste</span>' +
          "<span>Pegar (Ctrl+V)</span>" +
          "</button>" +
          '<button type="button" class="scm-composer-tool-btn scm-composer-attach-doc-btn" data-scm-composer-add-doc title="Adjuntar documento con título (PDF, Word, Excel...)">' +
          '<span class="material-symbols-outlined text-[17px]">attach_file</span>' +
          "<span>Adjuntar documento</span>" +
          "</button>" +
          '<button type="button" class="scm-composer-tool-btn" title="Plantillas y respuestas rápidas" data-scm-composer-canned>' +
          '<span class="material-symbols-outlined text-[18px]">chat</span>' +
          "</button>" +
          '<button type="button" class="scm-composer-tool-btn" title="Insertar checklist diagnóstico" data-scm-composer-template>' +
          '<span class="material-symbols-outlined text-[18px]">checklist</span>' +
          "</button>" +
          "</div>" +
          '<div class="scm-composer-actions">' +
          '<button type="button" class="scm-composer-btn-discard" data-scm-composer-discard>Descartar</button>' +
          '<button type="button" class="scm-composer-btn-submit" data-scm-composer-submit>' +
          '<span class="material-symbols-outlined text-[16px]">send</span>' +
          "<span data-scm-composer-submit-label>" +
          (isPublicPqr ? "Responder solicitud" : "Responder caso") +
          "</span>" +
          "</button>" +
          "</div>" +
          "</div>" +
          "</section>";

        var timelineHeaderHtml =
          '<div class="scm-case-timeline-head">' +
          '<div class="scm-case-timeline-title">' +
          '<span class="material-symbols-outlined text-[20px] text-blue-600">trending_up</span>' +
          "<h4>Historial de Actividad &amp; Seguimiento</h4>" +
          "</div>" +
          '<div class="scm-case-timeline-filter">' +
          '<label class="scm-timeline-filter-label">' +
          "<span>Filtrar por:</span>" +
          '<select class="scm-timeline-filter-select" data-scm-timeline-filter>' +
          '<option value="all">Todo el historial</option>' +
          '<option value="reply">Solo respuestas</option>' +
          '<option value="followup">Solo seguimientos</option>' +
          '<option value="note">Solo notas internas</option>' +
          "</select>" +
          "</label>" +
          "</div>" +
          "</div>";

        // Unify all history sections into one single timeline feed (exclude hidden modal sections like contract/inmueble)
        var historySections = Array.prototype.slice.call(
          srcWrap.querySelectorAll(
            ".scm-case-history:not(.scm-case-documents-section):not(.scm-case-hidden-sections .scm-case-history)",
          ),
        );
        var allHistoryArticles = [];
        var historyEntries = new Set();
        var followupEntries = new Set();

        function timelineEntryKey(item) {
          var detail = item.querySelector(".scm-case-history-detail");
          var author = item.querySelector(".scm-case-history-meta strong, .scm-case-record-title strong");
          if (!detail || !author) return "";
          return [
            item.getAttribute("data-timestamp") || "",
            author.textContent.trim(),
            detail.textContent.trim(),
          ].join("\u0000");
        }

        // A follow-up is stored in both the follow-up table and case history.
        // The unified feed should show that single action only once.
        historySections.forEach(function (sec) {
          var heading = sec.querySelector("h4");
          if (!heading) return;
          var title = heading.textContent.toLowerCase();
          var entries = title.indexOf("historial del caso") !== -1
            ? historyEntries
            : title.indexOf("seguimiento") !== -1
              ? followupEntries
              : null;
          if (!entries) return;
          sec.querySelectorAll(".scm-case-history-item").forEach(function (item) {
            var key = timelineEntryKey(item);
            if (key) entries.add(key);
          });
        });

        historySections.forEach(function (sec) {
          var h4 = sec.querySelector("h4");
          var secTitle = (h4 ? h4.textContent : "").toLowerCase();
          var isNotesSection =
            secTitle.indexOf("nota") !== -1 || sec.id === "scm-sec-notas";
          var isSeguimientoSection =
            secTitle.indexOf("seguimiento") !== -1 ||
            sec.id === "scm-sec-seguimiento";

          var items = sec.querySelectorAll(".scm-case-history-item");
          items.forEach(function (item) {
            var entryKey = timelineEntryKey(item);
            if (isSeguimientoSection && entryKey && historyEntries.has(entryKey)) return;
            var rawType = item.getAttribute("data-history-type") || "";
            var itemText = (item.textContent || "").toLowerCase();
            var classifiedType = "reply";

            if (
              rawType === "note" ||
              isNotesSection ||
              itemText.indexOf("nota interna") !== -1 ||
              itemText.indexOf("nota privada") !== -1
            ) {
              classifiedType = "note";
            } else if (
              rawType === "followup" ||
              isSeguimientoSection ||
              (entryKey && followupEntries.has(entryKey)) ||
              itemText.indexOf("seguimiento") !== -1
            ) {
              classifiedType = "followup";
            } else {
              classifiedType = "reply";
            }

            item.setAttribute("data-history-type", classifiedType);
            item.removeAttribute("data-page");
            item.style.display = "";

            if (!item.querySelector(".scm-timeline-type-pill")) {
              var pillIcon = "reply";
              var pillLabel = "Respuesta";
              if (classifiedType === "followup") {
                pillIcon = "engineering";
                pillLabel = "Seguimiento";
              } else if (classifiedType === "note") {
                pillIcon = "lock";
                pillLabel = "Nota Interna";
              }
              var pillHtml =
                '<span class="scm-timeline-type-pill scm-type-' +
                classifiedType +
                '"><span class="material-symbols-outlined text-[13px]">' +
                pillIcon +
                "</span> " +
                pillLabel +
                "</span>";

              var metaEl = item.querySelector(".scm-case-history-meta");
              var recordHead = item.querySelector(".scm-case-record-head");
              if (metaEl) {
                metaEl.insertAdjacentHTML("afterbegin", pillHtml);
              } else if (recordHead) {
                recordHead.insertAdjacentHTML("beforeend", pillHtml);
              } else {
                item.insertAdjacentHTML(
                  "afterbegin",
                  '<div class="scm-case-history-meta">' + pillHtml + "</div>",
                );
              }
            }

            allHistoryArticles.push(item);
          });

          sec.remove();
        });

        allHistoryArticles.sort(function (a, b) {
          var tsA = parseInt(a.getAttribute("data-timestamp") || "0", 10) || 0;
          var tsB = parseInt(b.getAttribute("data-timestamp") || "0", 10) || 0;
          if (tsA && tsB && tsA !== tsB) {
            return tsB - tsA;
          }
          return 0;
        });

        var unifiedTimelineHtml =
          '<section class="scm-case-unified-section" data-scm-unified-section>' +
          timelineHeaderHtml +
          '<div class="scm-case-history-list scm-case-timeline-feed" data-scm-timeline-feed>';

        allHistoryArticles.forEach(function (art) {
          unifiedTimelineHtml += art.outerHTML;
        });

        unifiedTimelineHtml +=
          "</div>" +
          '<div class="scm-timeline-filtered-empty' +
          (allHistoryArticles.length === 0 ? " is-visible" : "") +
          '" data-scm-unified-empty style="' +
          (allHistoryArticles.length === 0
            ? "display:flex;"
            : "display:none;") +
          '">' +
          '<span class="material-symbols-outlined text-[32px] text-slate-400">' +
          (allHistoryArticles.length === 0
            ? "history_toggle_off"
            : "filter_list_off") +
          "</span>" +
          "<p>" +
          (allHistoryArticles.length === 0
            ? "No hay historial registrado en este caso."
            : "No se encontraron registros para el filtro seleccionado.") +
          "</p>" +
          "</div>" +
          "</section>";

        srcWrap.insertAdjacentHTML(
          "beforeend",
          (caseActionsHtml || "") + composerHtml + unifiedTimelineHtml,
        );
        sourceHtml = srcWrap.innerHTML;

        var sidebarHtml = '<aside class="scm-case-sidebar">';

        // Card 1: Estado & Cumplimiento
        sidebarHtml += '<div class="scm-sidebar-card">';
        sidebarHtml +=
          '<div class="scm-sidebar-card-head"><span class="scm-sidebar-card-title">Estado &amp; Cumplimiento</span><button type="button" class="scm-case-refresh-btn" data-scm-case-refresh title="Actualizar caso" aria-label="Actualizar caso"><span class="material-symbols-outlined text-[20px]">refresh</span></button></div>';
        sidebarHtml +=
          '<div class="scm-status-box"><div class="scm-status-info"><span class="scm-status-sub">Estado Operativo</span><strong class="scm-status-main">' +
          escHtml(estadoVal) +
          '</strong></div><span class="scm-chip scm-chip-primary">' +
          escHtml(adminVal) +
          "</span></div>";
        sidebarHtml +=
          '<div class="scm-sla-widget"><div class="scm-sla-info"><span>Tiempo de Gestión</span><strong>' +
          escHtml(totalVal) +
          "</strong></div>";
        sidebarHtml +=
          '<div class="scm-sla-bar"><div class="scm-sla-bar-fill" style="width: 65%;"></div></div>';
        if (etapaVal && etapaVal !== "-") {
          sidebarHtml +=
            '<div class="scm-sla-detail"><span>Etapa: <strong>' +
            escHtml(etapaVal) +
            "</strong>" +
            (etapaTiempoVal ? " (" + escHtml(etapaTiempoVal) + ")" : "") +
            "</span></div>";
        }
        sidebarHtml += "</div>";

        if (!isPublicPqr) {
          var sideMagnitude = normalizeMagnitudeKey(
            btn.dataset.magnitudCaso || "",
          );
          sidebarHtml +=
            '<div class="flex items-center justify-between pt-1 border-t border-slate-100"><span class="scm-spec-label text-xs">Magnitud:</span><span data-scm-case-magnitude-badge>' +
            renderMagnitudeBadge(sideMagnitude) +
            "</span></div>";
          if (caseExecutorApplies(btn)) {
            sidebarHtml +=
              '<div class="flex items-center justify-between pt-1"><span class="scm-spec-label text-xs">Ejecuta:</span><strong class="text-xs" data-scm-case-executor-value>' +
              escHtml(caseExecutorLabel(btn.dataset.ejecutado)) +
              "</strong></div>";
          }
          if (isPreventivaCase(btn)) {
            var noAccessSideCount = Math.max(
              0,
              parseInt(btn.dataset.preventivaNoAccessCount || "0", 10) || 0,
            );
            sidebarHtml +=
              '<div class="scm-case-side-item scm-case-side-no-access"><span class="scm-case-side-label">Constancias preventivas</span><span class="scm-case-side-value">' +
              escHtml(String(noAccessSideCount)) +
              (noAccessSideCount === 1 ? " comunicación" : " comunicaciones") +
              "</span><small>Próxima #" +
              escHtml(String(noAccessSideCount + 1)) +
              "</small></div>";
          }
        }

        // Acciones de estado en el lateral con estilo de Acciones del caso
        var sidebarStateButtons = [];
        if (!isPublicPqr && canUseDashboardAction("case_edit_magnitude")) {
          sidebarStateButtons.push(
            '<button type="button" class="scm-case-work-btn w-full" data-scm-edit-case-magnitude data-ticket-pk="' +
              escHtml(btn.dataset.ticketPk || "") +
              '">' +
              '<span class="material-symbols-outlined scm-btn-icon">tune</span>' +
              '<div class="scm-btn-text"><span class="scm-btn-label">Editar magnitud</span><span class="scm-btn-sub">Modificar severidad</span></div>' +
              "</button>",
          );
        }
        if (
          !isPublicPqr &&
          caseExecutorApplies(btn) &&
          canUseDashboardAction("case_edit_executor")
        ) {
          sidebarStateButtons.push(
            '<button type="button" class="scm-case-work-btn w-full" data-scm-edit-case-executor>' +
              '<span class="material-symbols-outlined scm-btn-icon">engineering</span>' +
              '<div class="scm-btn-text"><span class="scm-btn-label">Editar ejecutado</span><span class="scm-btn-sub" data-scm-case-executor-sub>Actual: ' +
              escHtml(caseExecutorLabel(btn.dataset.ejecutado)) +
              "</span></div>" +
              "</button>",
          );
        }
        if (!isPublicPqr && canUseDashboardAction("case_edit_data")) {
          sidebarStateButtons.push(
            '<button type="button" class="scm-case-work-btn w-full" data-scm-edit-case-data>' +
              '<span class="material-symbols-outlined scm-btn-icon">edit_note</span>' +
              '<div class="scm-btn-text"><span class="scm-btn-label">Editar datos del caso</span><span class="scm-btn-sub">Asunto, tema, prioridad y departamento</span></div>' +
              "</button>",
          );
        }
        var canPostpone = isPublicPqr
          ? statusBucket !== "cerrados" && statusBucket !== "postergados"
          : statusBucket !== "cerrados" &&
            statusBucket !== "postergados" &&
            canUseDashboardAction("case_postpone");
        if (canPostpone) {
          sidebarStateButtons.push(
            '<button type="button" class="scm-case-work-btn w-full" data-scm-open-postpone-ticket>' +
              '<span class="material-symbols-outlined scm-btn-icon">schedule_send</span>' +
              '<div class="scm-btn-text"><span class="scm-btn-label">' +
              (isPublicPqr ? "Postergar solicitud" : "Postergar caso") +
              '</span><span class="scm-btn-sub">En espera de repuesto</span></div>' +
              "</button>",
          );
        }
        var canActivate =
          (statusBucket === "postergados" || statusBucket === "cerrados") &&
          (isPublicPqr || canUseDashboardAction("case_activate"));
        if (canActivate) {
          sidebarStateButtons.push(
            '<button type="button" class="scm-case-work-btn w-full" data-scm-activate-ticket>' +
              '<span class="material-symbols-outlined scm-btn-icon">play_arrow</span>' +
              '<div class="scm-btn-text"><span class="scm-btn-label">' +
              (isPublicPqr ? "Activar solicitud" : "Activar caso") +
              '</span><span class="scm-btn-sub">Reanudar gestión activa</span></div>' +
              "</button>",
          );
        }
        if (sidebarStateButtons.length > 0) {
          sidebarHtml +=
            '<div class="scm-sidebar-state-actions">' +
            sidebarStateButtons.join("") +
            "</div>";
        }
        sidebarHtml += "</div>";

        // Card 2: Partes Interesadas
        sidebarHtml += '<div class="scm-sidebar-card">';
        sidebarHtml +=
          '<div class="scm-sidebar-card-head"><span class="scm-sidebar-card-title">Partes Interesadas</span><span class="material-symbols-outlined text-[20px]">group</span></div>';

        // Responsable
        sidebarHtml += '<div class="scm-stakeholder-item">';
        sidebarHtml +=
          '<div class="scm-stakeholder-head"><span class="scm-stakeholder-role">Responsable Asignado</span><span class="material-symbols-outlined text-[#0e996b] text-[16px]">verified_user</span></div>';
        sidebarHtml +=
          '<div class="scm-stakeholder-body"><div class="scm-avatar-circle"><span class="material-symbols-outlined text-[18px]">person</span></div><div class="scm-stakeholder-details"><strong class="scm-stakeholder-name">' +
          escHtml(empleadoVal) +
          '</strong><span class="scm-stakeholder-sub">' +
          escHtml(btn.dataset.departamento || "Funcionario Asignado") +
          "</span></div></div>";
        sidebarHtml +=
          '<div class="scm-stakeholder-actions scm-stakeholder-actions-assigned">';
        if (empleadoIdVal) {
          sidebarHtml +=
            '<button type="button" class="scm-stakeholder-btn" data-scm-calendar-view-employee><span class="material-symbols-outlined text-[14px]">calendar_month</span> Ver agenda</button>';
          sidebarHtml +=
            '<button type="button" class="scm-stakeholder-btn scm-stakeholder-btn-pending" data-scm-calendar-view-pending><span class="material-symbols-outlined text-[14px]">pending_actions</span> Ver pendientes <b class="scm-stakeholder-btn-count" data-scm-calendar-pending-badge hidden></b></button>';
        }
        if (
          !isPublicPqr &&
          calendarTicketPk &&
          canUseDashboardAction("case_schedule")
        ) {
          sidebarHtml +=
            '<button type="button" class="scm-stakeholder-btn scm-stakeholder-btn-schedule" data-scm-calendar-create-case><span class="material-symbols-outlined text-[14px]">event_available</span> Agendar cita</button>';
        }
        if (isPublicPqr) {
          if (card && card.querySelector("[data-scm-open-pqr-transfer]")) {
            sidebarHtml +=
              '<button type="button" class="scm-stakeholder-btn scm-stakeholder-btn-transfer" data-scm-open-pqr-transfer-from-case data-ticket-pk="' +
              escHtml(btn.dataset.ticketPk || "") +
              '"><span class="material-symbols-outlined text-[14px]">swap_horiz</span> Trasladar caso</button>';
          }
        } else {
          if (canUseDashboardAction("case_transfer")) {
            sidebarHtml +=
              '<button type="button" class="scm-stakeholder-btn scm-stakeholder-btn-transfer" data-scm-open-trasladar><span class="material-symbols-outlined text-[14px]">swap_horiz</span> Trasladar caso</button>';
          }
        }
        sidebarHtml += "</div>";
        sidebarHtml += "</div>";

        // Arrendatario / Solicitante
        if (solicitanteVal) {
          sidebarHtml += '<div class="scm-stakeholder-item">';
          sidebarHtml +=
            '<div class="scm-stakeholder-head"><span class="scm-stakeholder-role">' +
            (isPublicPqr ? "Solicitante" : "Arrendatario") +
            '</span><span class="scm-chip scm-chip-secondary text-[10px]">Arrendatario</span></div>';
          sidebarHtml +=
            '<div class="scm-stakeholder-body"><div class="scm-stakeholder-details"><strong class="scm-stakeholder-name">' +
            escHtml(solicitanteVal) +
            "</strong>" +
            (celularVal
              ? '<span class="scm-stakeholder-sub">' +
                escHtml(celularVal) +
                "</span>"
              : "") +
            (correoVal
              ? '<span class="scm-stakeholder-sub">' +
                escHtml(correoVal) +
                "</span>"
              : "") +
            "</div></div>";
          sidebarHtml +=
            '<div class="scm-stakeholder-actions scm-stakeholder-actions-data">';
          sidebarHtml +=
            '<button type="button" class="scm-stakeholder-btn" data-scm-view-contacts data-scm-contact-role="tenant"><span class="material-symbols-outlined text-[14px]">visibility</span> Ver datos</button>';
          if (!isPublicPqr) {
            sidebarHtml +=
              '<button type="button" class="scm-stakeholder-btn scm-stakeholder-btn-edit" data-scm-open-contacts data-scm-contact-role="tenant"><span class="material-symbols-outlined text-[14px]">edit</span> Editar datos</button>';
          }
          if (celularVal) {
            var rawDigits = celularVal.replace(/\D/g, "");
            sidebarHtml +=
              '<a class="scm-stakeholder-btn" href="tel:' +
              escHtml(rawDigits) +
              '"><span class="material-symbols-outlined text-[14px]">call</span> Llamar</a><a class="scm-stakeholder-btn scm-stakeholder-btn-whatsapp" href="https://wa.me/57' +
              escHtml(rawDigits) +
              '" target="_blank" rel="noopener"><span class="material-symbols-outlined text-[14px]">chat</span> WhatsApp</a>';
          }
          sidebarHtml += "</div>";
          sidebarHtml += "</div>";
        }

        // Propietario
        if (propietarioVal) {
          sidebarHtml += '<div class="scm-stakeholder-item">';
          sidebarHtml +=
            '<div class="scm-stakeholder-head"><span class="scm-stakeholder-role">Propietario del Inmueble</span><span class="scm-chip scm-chip-warning text-[10px]">Propietario</span></div>';
          sidebarHtml +=
            '<div class="scm-stakeholder-body"><div class="scm-stakeholder-details"><strong class="scm-stakeholder-name">' +
            escHtml(propietarioVal) +
            "</strong></div></div>";
          sidebarHtml +=
            '<div class="scm-stakeholder-actions scm-stakeholder-actions-data"><button type="button" class="scm-stakeholder-btn" data-scm-view-contacts data-scm-contact-role="owner"><span class="material-symbols-outlined text-[14px]">visibility</span> Ver datos</button>' +
            (!isPublicPqr
              ? '<button type="button" class="scm-stakeholder-btn scm-stakeholder-btn-edit" data-scm-open-contacts data-scm-contact-role="owner"><span class="material-symbols-outlined text-[14px]">edit</span> Editar datos</button>'
              : "") +
            "</div>";
          sidebarHtml += "</div>";
        }
        // Caso sin contrato (reparaciones antes del contrato): vincular después el inmueble registrado o el contrato.
        var linkContractText = String(btn.dataset.contrato || "")
          .replace(/^#+/, "")
          .trim();
        if (
          !isPublicPqr &&
          btn.dataset.ticketPk &&
          (!linkContractText || linkContractText === "-") &&
          canUseDashboardAction("case_link_property")
        ) {
          sidebarHtml +=
            '<div class="scm-stakeholder-item"><div class="scm-stakeholder-head"><span class="scm-stakeholder-role">Inmueble y contrato</span><span class="scm-chip scm-chip-muted text-[10px]">Sin contrato</span></div>' +
            '<div class="scm-stakeholder-body"><div class="scm-stakeholder-details"><span class="scm-stakeholder-sub">Cuando el inmueble se registre o llegue el contrato, vincúlalo para completar el caso.</span></div></div>' +
            '<div class="scm-stakeholder-actions"><button type="button" class="scm-stakeholder-btn" data-scm-open-case-link data-ticket-pk="' +
            escHtml(btn.dataset.ticketPk) +
            '"><span class="material-symbols-outlined text-[14px]">link</span> Vincular inmueble o contrato</button></div></div>';
        }
        sidebarHtml += "</div>";

        // Entrega specifics
        var tabKeySide = (btn.dataset.tabKey || "").trim();
        var consultorEntrega = (btn.dataset.consultorEntrega || "").trim();
        var consultorCelular = (
          btn.dataset.consultorEntregaCelular || ""
        ).trim();
        var consultorCorreo = (btn.dataset.consultorEntregaCorreo || "").trim();
        if (
          tabKeySide === "entrega" &&
          (consultorEntrega || consultorCelular || consultorCorreo)
        ) {
          sidebarHtml +=
            '<div class="scm-sidebar-card"><div class="scm-sidebar-card-head"><span class="scm-sidebar-card-title">Consultor/a de Entrega</span><span class="material-symbols-outlined text-[20px]">assignment_ind</span></div><div class="scm-property-specs">';
          if (consultorEntrega)
            sidebarHtml +=
              '<div class="scm-spec-row"><span class="scm-spec-label">Nombre:</span><strong class="scm-spec-value">' +
              escHtml(consultorEntrega) +
              "</strong></div>";
          if (consultorCelular)
            sidebarHtml +=
              '<div class="scm-spec-row"><span class="scm-spec-label">Celular:</span><strong class="scm-spec-value">' +
              escHtml(consultorCelular) +
              "</strong></div>";
          if (consultorCorreo)
            sidebarHtml +=
              '<div class="scm-spec-row"><span class="scm-spec-label">Correo:</span><strong class="scm-spec-value">' +
              escHtml(consultorCorreo) +
              "</strong></div>";
          sidebarHtml += "</div></div>";
        }

        var ubicLlaves = (btn.dataset.ubicacionLlaves || "").trim();
        var personaLlaves = (btn.dataset.personaLlaves || "").trim();
        var contactoLlaves = (btn.dataset.contactoLlaves || "").trim();
        if (
          tabKeySide === "entrega" &&
          (ubicLlaves || personaLlaves || contactoLlaves)
        ) {
          sidebarHtml +=
            '<div class="scm-sidebar-card"><div class="scm-sidebar-card-head"><span class="scm-sidebar-card-title">Llaves del Inmueble</span><span class="material-symbols-outlined text-[20px]">key</span></div>';
          sidebarHtml +=
            '<button type="button" class="btn btn-outline btn-sm w-full" data-scm-open-llaves>Ver llaves registradas</button></div>';
        }

        sidebarHtml += "</aside>";

        if (headActions) {
          headActions.innerHTML = "";
          if (hasPerturbacionValue((btn.dataset.perturbacion || "").trim())) {
            headActions.innerHTML +=
              '<button type="button" class="scm-case-side-link" data-scm-open-perturbacion><span class="material-symbols-outlined text-[16px]">warning</span> Ver perturbación</button>';
          }
          if ((btn.dataset.idRevisionCorrectiva || "").trim()) {
            headActions.innerHTML +=
              '<button type="button" class="scm-case-side-link" data-scm-open-damage="correctiva"><span class="material-symbols-outlined text-[16px]">home_repair_service</span> Magnitud correctiva</button>';
          }
          if ((btn.dataset.idRevisionPreventiva || "").trim()) {
            headActions.innerHTML +=
              '<button type="button" class="scm-case-side-link" data-scm-open-iframe data-iframe-title="Revisión preventiva" data-iframe-url="' + escHtml(previewPreventiveReviewUrl("")) +
              encodeURIComponent(
                (btn.dataset.idRevisionPreventiva || "").trim(),
              ) +
              '"><span class="material-symbols-outlined text-[16px]">verified_user</span> Ver revisión preventiva</button>';
            headActions.innerHTML +=
              '<button type="button" class="scm-case-side-link" data-scm-open-damage="preventiva"><span class="material-symbols-outlined text-[16px]">shield</span> Magnitud preventiva</button>';
          }
          // La revisión antes de la ocupación se abre solo desde Acciones del caso › Complementarias.
          topActionButtons.forEach(function (rawBtn) {
            var sectionId = rawBtn.getAttribute("data-scm-open-section") || "";
            var label = (rawBtn.textContent || "").trim() || "Ver detalle";
            if (!sectionId) {
              return;
            }
            if (sectionId === "scm-sec-inmueble") {
              headActions.innerHTML +=
                '<button type="button" class="scm-case-side-link" data-scm-open-property-technical><span class="material-symbols-outlined text-[16px]">home_work</span> Ficha técnica del inmueble</button>';
              return;
            }
            var iconName = "description";
            if (sectionId === "scm-sec-hist-inmueble") iconName = "history";
            else if (sectionId === "scm-sec-contrato") iconName = "description";
            else if (sectionId === "scm-sec-documentos")
              iconName = "attach_file";
            headActions.innerHTML +=
              '<button type="button" class="scm-case-side-link" data-scm-open-section="' +
              escHtml(sectionId) +
              '"><span class="material-symbols-outlined text-[16px]">' +
              iconName +
              "</span> " +
              escHtml(label) +
              "</button>";
          });
          var tabKeyHead = (btn.dataset.tabKey || "").trim();
          var anexosHead = (btn.dataset.anexosEntrega || "").trim();
          var ubicLlavesHead = (btn.dataset.ubicacionLlaves || "").trim();
          var personaLlavesHead = (btn.dataset.personaLlaves || "").trim();
          var contactoLlavesHead = (btn.dataset.contactoLlaves || "").trim();
          // Un solo botón «Documentos para entrega»: los estudios del panel comercial guardan en anexos_entrega su página
          // de documentos (estudio.php?d=), que ya trae el asegurable y los demás documentos; se abre con el asegurable a la
          // vista. Los anteriores siguen en sus anexos o, sin anexos, en la vista nueva del estudio del panel comercial
          // (data-estudio-url, firmado en el servidor con CommercialStudyLink).
          var documentosEstudioHead = /\/estudio\.php\?d=/.test(anexosHead);
          var documentosEntregaUrlHead = documentosEstudioHead
            ? anexosHead + "&ver=asegurable"
            : anexosHead || (btn.dataset.estudioUrl || "").trim();
          if (tabKeyHead === "entrega" && documentosEntregaUrlHead) {
            headActions.innerHTML +=
              '<button type="button" class="scm-case-side-link" data-scm-open-iframe data-iframe-title="Documentos para entrega" data-iframe-url="' +
              escHtml(documentosEntregaUrlHead) +
              '"><span class="material-symbols-outlined text-[16px]">folder</span> Documentos para entrega</button>';
          }
          if (
            tabKeyHead === "entrega" &&
            (ubicLlavesHead || personaLlavesHead || contactoLlavesHead)
          ) {
            headActions.innerHTML +=
              '<button type="button" class="scm-case-side-link" data-scm-open-llaves><span class="material-symbols-outlined text-[16px]">key</span> Ver llaves</button>';
          }
        }

        body.innerHTML =
          '<div class="scm-case-layout">' +
          '<section class="scm-case-main">' +
          sourceHtml +
          "</section>" +
          sidebarHtml +
          "</div>";
        initCotizacionResponseFields(body);
        initCaseComposer(modal, btn);
      }

      modal.classList.add("open");
      modal.setAttribute("aria-hidden", "false");
      document.body.classList.add("scm-modal-open");

      var closeBtn = modal.querySelector(".scm-case-close");
      if (closeBtn) {
        closeBtn.focus();
      }

      modal
        .querySelectorAll("[data-scm-open-section]")
        .forEach(function (scrollBtn) {
          scrollBtn.addEventListener("click", function () {
            var targetId =
              scrollBtn.getAttribute("data-scm-open-section") || "";
            if (!targetId) {
              return;
            }
            openCaseSubmodal(modal, scrollBtn, targetId);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-property-technical]")
        .forEach(function (propertyBtn) {
          propertyBtn.addEventListener("click", function () {
            openPropertyTechnicalSubmodal(modal, btn, {
              inmuebleId: inmuebleIdVal,
              webId: webIdVal,
              barrio: barrioVal,
              direccion: direccionVal,
              contratoId: contratoIdVal,
            });
          });
        });

      modal
        .querySelectorAll("[data-scm-open-damage]")
        .forEach(function (damageBtn) {
          damageBtn.addEventListener("click", function () {
            openCaseDamageSubmodal(
              modal,
              damageBtn,
              root,
              btn,
              damageBtn.getAttribute("data-scm-open-damage") || "correctiva",
            );
          });
        });

      modal
        .querySelectorAll("[data-scm-scroll-target]")
        .forEach(function (scrollBtn) {
          scrollBtn.addEventListener("click", function () {
            var targetId =
              scrollBtn.getAttribute("data-scm-scroll-target") || "";
            if (!targetId) {
              return;
            }
            var target = modal.querySelector("#" + targetId);
            if (!target || !target.scrollIntoView) {
              return;
            }
            target.scrollIntoView({ behavior: "smooth", block: "start" });
          });
        });

      modal
        .querySelectorAll("[data-scm-case-refresh]")
        .forEach(function (refreshBtn) {
          refreshBtn.addEventListener("click", function () {
            refreshBtn.disabled = true;
            refreshBtn.classList.add("is-loading");
            dispatchCaseActionSaved(root, btn.dataset.ticketPk || "", refreshBtn);
          });
        });

      modal
        .querySelectorAll("[data-scm-edit-case-magnitude]")
        .forEach(function (editBtn) {
          editBtn.addEventListener("click", function () {
            openCaseMagnitudeEditor(modal, root, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-edit-case-executor]")
        .forEach(function (editBtn) {
          editBtn.addEventListener("click", function () {
            openCaseExecutorEditor(modal, root, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-edit-case-data]")
        .forEach(function (editBtn) {
          editBtn.addEventListener("click", function () {
            openCaseDataEditor(modal, root, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-note]")
        .forEach(function (noteBtn) {
          noteBtn.addEventListener("click", function () {
            openCaseNoteEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-postpone-ticket]")
        .forEach(function (postponeBtn) {
          postponeBtn.addEventListener("click", function () {
            openPostponeTicketEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-activate-ticket]")
        .forEach(function (activateBtn) {
          activateBtn.addEventListener("click", function (event) {
            event.preventDefault();
          });
        });

      modal
        .querySelectorAll("[data-scm-open-trasladar]")
        .forEach(function (trasladarBtn) {
          trasladarBtn.addEventListener("click", function () {
            var root = findRootFromNode(trasladarBtn);
            var rt = root ? parseRuntime(root) || {} : {};
            openTrasladarCasoEditor(modal, btn, rt);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-contacts]")
        .forEach(function (contactsBtn) {
          contactsBtn.addEventListener("click", function () {
            openContactEditor(
              modal,
              btn,
              contactsBtn.dataset.scmContactRole || "all",
            );
          });
        });

      modal
        .querySelectorAll("[data-scm-view-contacts]")
        .forEach(function (contactsBtn) {
          contactsBtn.addEventListener("click", function () {
            openContactViewer(
              modal,
              btn,
              contactsBtn.dataset.scmContactRole || "all",
            );
          });
        });

      modal
        .querySelectorAll("[data-scm-view-property-map]")
        .forEach(function (mapBtn) {
          mapBtn.addEventListener("click", function () {
            openPropertyMapViewer(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-calendar-create-case]")
        .forEach(function (calendarBtn) {
          calendarBtn.addEventListener("click", function () {
            openCalendarCaseEventEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-calendar-view-pending]")
        .forEach(function (pendingBtn) {
          var pendingEmployeeId = String(btn.dataset.empleadoId || "").trim();
          var pendingRoot = findRootFromNode(btn);
          var badge = pendingBtn.querySelector(
            "[data-scm-calendar-pending-badge]",
          );
          var refreshBadge = function () {
            if (!pendingEmployeeId || !badge) return;
            loadCaseCalendarOverdueRows(pendingRoot, pendingEmployeeId)
              .then(function (rows) {
                badge.textContent = rows.length ? String(rows.length) : "";
                badge.hidden = !rows.length;
              })
              .catch(function () {});
          };
          refreshBadge();
          pendingBtn.addEventListener("click", function () {
            if (!pendingEmployeeId) {
              scmNotify(
                "error",
                "Este caso no tiene funcionario asignado para ver pendientes.",
              );
              return;
            }
            openCaseCalendarOverduePopup(
              pendingRoot,
              pendingEmployeeId,
              btn.dataset.empleado || btn.dataset.asignado || "",
              { onClose: refreshBadge },
            );
          });
        });

      modal
        .querySelectorAll("[data-scm-calendar-view-employee]")
        .forEach(function (calendarBtn) {
          calendarBtn.addEventListener("click", function () {
            var employeeId = String(btn.dataset.empleadoId || "").trim();
            if (!employeeId) {
              scmNotify(
                "error",
                "Este caso no tiene funcionario asignado para ver calendario.",
              );
              return;
            }
            openCalendarCaseMonthPopup(
              findRootFromNode(btn),
              employeeId,
              btn.dataset.empleado || btn.dataset.asignado || "",
              "",
            );
          });
        });

      modal
        .querySelectorAll("[data-scm-open-ticket-acta]")
        .forEach(function (actaBtn) {
          actaBtn.addEventListener("click", function () {
            openTicketCompletionEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-preventive-review]")
        .forEach(function (reviewBtn) {
          reviewBtn.addEventListener("click", function () {
            openPreventiveReviewEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-inventory]")
        .forEach(function (inventoryBtn) {
          inventoryBtn.addEventListener("click", function () {
            openDamageReviewEditor(modal, btn, "inventario");
          });
        });

      modal
        .querySelectorAll("[data-scm-open-delivery-act]")
        .forEach(function (actBtn) {
          actBtn.addEventListener("click", function () {
            openDamageReviewEditor(modal, btn, "acta");
          });
        });

      modal
        .querySelectorAll("[data-scm-open-receipt-review]")
        .forEach(function (reviewBtn) {
          reviewBtn.addEventListener("click", function () {
            openDamageReviewEditor(modal, btn, "recibo_revision");
          });
        });

      modal
        .querySelectorAll("[data-scm-open-receipt-act]")
        .forEach(function (actBtn) {
          actBtn.addEventListener("click", function () {
            openDamageReviewEditor(modal, btn, "acta_recibo");
          });
        });

      modal
        .querySelectorAll("[data-scm-open-receipt-insurer]")
        .forEach(function (insurerBtn) {
          insurerBtn.addEventListener("click", function () {
            openDamageReviewEditor(modal, btn, "recibo_aseguradora");
          });
        });

      modal
        .querySelectorAll("[data-scm-open-manual-charge]")
        .forEach(function (chargeBtn) {
          chargeBtn.addEventListener("click", function () {
            openDamageReviewEditor(modal, btn, "cobro_manual");
          });
        });

      modal
        .querySelectorAll("[data-scm-open-delivery-review]")
        .forEach(function (reviewBtn) {
          reviewBtn.addEventListener("click", function () {
            openDamageReviewEditor(modal, btn, "entrega");
          });
        });

      modal
        .querySelectorAll("[data-scm-send-preventive-review]")
        .forEach(function (sendBtn) {
          sendBtn.addEventListener("click", function () {
            openPreventiveReviewSender(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-corrective-review]")
        .forEach(function (reviewBtn) {
          reviewBtn.addEventListener("click", function () {
            openCorrectiveReviewEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-ticket-response]")
        .forEach(function (responseBtn) {
          responseBtn.addEventListener("click", function () {
            openTicketResponseEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-cotizacion-response]")
        .forEach(function (responseBtn) {
          responseBtn.addEventListener("click", function () {
            openCotizacionResponseEditor(modal, btn);
          });
        });
      modal
        .querySelectorAll("[data-scm-repair-followup-notice]")
        .forEach(function (noticeBtn) {
          noticeBtn.addEventListener("click", function (event) {
            event.preventDefault();
            event.stopPropagation();
            openRepairFollowupNoticeEditor(modal, btn);
          });
        });
      modal
        .querySelectorAll("[data-scm-open-perturbacion]")
        .forEach(function (pb) {
          pb.addEventListener("click", function () {
            openPerturbacionDetail(modal, btn);
          });
        });

      modal.querySelectorAll("[data-scm-open-llaves]").forEach(function (lb) {
        lb.addEventListener("click", function () {
          openLlavesDetail(modal, btn);
        });
      });

      modal
        .querySelectorAll("[data-scm-close-ticket]")
        .forEach(function (closeBtn) {
          closeBtn.addEventListener("click", function () {
            openCloseTicketEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-change-admin-state]")
        .forEach(function (adminStateBtn) {
          adminStateBtn.addEventListener("click", function () {
            openChangeAdminStateEditor(modal, btn);
          });
        });

      modal
        .querySelectorAll("[data-scm-open-iframe]")
        .forEach(function (iframeBtn) {
          iframeBtn.addEventListener("click", function (event) {
            event.preventDefault();
            event.stopPropagation();
            openIframeModal(
              iframeBtn.dataset.iframeUrl || "",
              iframeBtn.dataset.iframeTitle || "",
              iframeBtn.hasAttribute("data-scm-compact-iframe"),
            );
          });
        });
    } catch (err) {
      console.error("SCM open case error:", err);
      closeCaseModal(modal);
    }
  };

  function openActaFromDeepLink() {
    var params;
    try {
      params = new URL(window.location.href).searchParams;
    } catch (_error) {
      return;
    }
    var ticketPk = String(params.get("scm_acta_ticket_pk") || "").trim();
    if (!/^[1-9][0-9]*$/.test(ticketPk)) return;
    var attempts = 0;
    var timer = window.setInterval(function () {
      attempts++;
      var caseBtn = Array.from(
        document.querySelectorAll(".scm-btn-case[data-ticket-pk]"),
      ).find(function (button) {
        return String(button.dataset.ticketPk || "") === ticketPk;
      });
      if (!caseBtn && attempts < 40) return;
      window.clearInterval(timer);
      params.delete("scm_acta_ticket_pk");
      try {
        window.history.replaceState(
          {},
          "",
          window.location.pathname +
            (params.toString() ? "?" + params.toString() : "") +
            window.location.hash,
        );
      } catch (_error) {}
      if (!caseBtn) {
        if (typeof window.scmNotify === "function")
          window.scmNotify(
            "error",
            "No se encontró el caso autorizado para abrir su acta.",
          );
        return;
      }
      window.scmOpenCase(caseBtn);
      window.setTimeout(function () {
        var button = document.querySelector(
          "#scm-app #scm-case-modal.open [data-scm-open-ticket-acta]",
        );
        if (button) button.click();
      }, 50);
    }, 250);
  }

  if (document.readyState === "loading")
    document.addEventListener("DOMContentLoaded", openActaFromDeepLink, {
      once: true,
    });
  else openActaFromDeepLink();

  document.addEventListener("paste", function (event) {
    var zone =
      event.target && event.target.closest
        ? event.target.closest("[data-scm-paste-evidence]")
        : null;
    if (!zone) {
      return;
    }
    var clipboard = event.clipboardData || window.clipboardData;
    var items = clipboard && clipboard.items ? clipboard.items : [];
    var files = [];
    for (var i = 0; i < items.length; i++) {
      if (items[i] && /^image\//i.test(items[i].type || "")) {
        var file = items[i].getAsFile();
        if (file) {
          var ext = (file.type || "image/png").split("/").pop() || "png";
          files.push(
            new File(
              [file],
              "captura-pegada-" + Date.now() + "-" + i + "." + ext,
              {
                type: file.type || "image/png",
              },
            ),
          );
        }
      }
    }
    if (!files.length) {
      zone.classList.add("is-error");
      var noImageList = zone.querySelector("[data-scm-paste-list]");
      if (noImageList) {
        noImageList.innerHTML =
          "<li>No se encontro una imagen en el portapapeles.</li>";
      }
      return;
    }
    var form = zone.closest("form");
    var inputName = zone.getAttribute("data-file-input-name") || "evidencia[]";
    var input = form
      ? form.querySelector('input[type="file"][name="' + inputName + '"]')
      : null;
    if (!input || typeof DataTransfer === "undefined") {
      zone.classList.add("is-error");
      var unsupportedList = zone.querySelector("[data-scm-paste-list]");
      if (unsupportedList) {
        unsupportedList.innerHTML =
          "<li>Tu navegador no permitio adjuntar la captura pegada.</li>";
      }
      return;
    }
    var transfer = new DataTransfer();
    Array.prototype.forEach.call(input.files || [], function (file) {
      transfer.items.add(file);
    });
    files.forEach(function (file) {
      transfer.items.add(file);
    });
    input.files = transfer.files;
    zone.classList.remove("is-error");
    zone.classList.add("has-files");
    var list = zone.querySelector("[data-scm-paste-list]");
    if (list) {
      list.innerHTML = "";
      Array.prototype.forEach.call(input.files || [], function (file) {
        var item = document.createElement("li");
        item.textContent = file.name;
        list.appendChild(item);
      });
    }
    event.preventDefault();
  });

  document.addEventListener("change", function (event) {
    var target = event.target;
    if (
      !target ||
      !target.matches ||
      !target.matches('select[name="estado_cotizacion"], select[name="estado"]')
    ) {
      return;
    }
    var box = target.closest("[data-scm-cotizacion-response-fields]");
    if (box) {
      syncCotizacionResponseBox(box);
    }
  });

  document.addEventListener("submit", function (event) {
    var form =
      event.target && event.target.closest
        ? event.target.closest(".scm-repair-followup-form")
        : null;
    if (!form) {
      return;
    }
    event.preventDefault();
    var root = form.closest("#scm-app") || document.querySelector("#scm-app");
    var runtime = parseRuntime(root) || {};
    var action =
      (runtime.actions && runtime.actions.repair_followup_notice) ||
      "scm_seguimiento_reparaciones_cotizacion";
    var msg = form.querySelector(".scm-seg-msg");
    var submit = form.querySelector('button[type="submit"]');
    var fd = new FormData(form);
    fd.set("action", action);
    fd.set("nonce", runtime.nonce || "");
    if (submit) submit.disabled = true;
    if (msg) {
      msg.textContent = "Generando comunicacion y encolando notificaciones...";
      msg.classList.remove("error");
    }
    fetch(runtime.ajaxUrl || "api.php", {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (json) {
        if (!json || !json.success) {
          throw new Error(
            (json && json.data && json.data.message) ||
              "No se pudo generar el seguimiento de reparaciones.",
          );
        }
        var data = json.data || {};
        var text = data.message || "Seguimiento de reparaciones generado.";
        var ticketPk = String(fd.get("ticket_pk") || "").trim();
        if (msg) msg.textContent = text;
        scmNotify("success", text, "Seguimiento de reparaciones");
        closeCaseSubmodal(form.closest(".scm-case-modal"));
        dispatchCaseActionSaved(root, ticketPk, form);
      })
      .catch(function (error) {
        var text =
          error.message || "No se pudo generar el seguimiento de reparaciones.";
        if (msg) {
          msg.textContent = text;
          msg.classList.add("error");
        }
        scmNotify("error", text, "Seguimiento de reparaciones");
      })
      .finally(function () {
        if (submit) submit.disabled = false;
      });
  });

  function notifyCalendarAppointment(root, appointments) {
    var runtime = parseRuntime(root) || {};
    var action =
      (runtime.actions && runtime.actions.calendar_cita_notify) ||
      "scm_calendar_cita_notificar";
    if (!Array.isArray(appointments) || !appointments.length) {
      return Promise.resolve({ queued: 0, skipped: 0 });
    }
    var fd = new FormData();
    fd.set("action", action);
    fd.set("nonce", runtime.nonce || "");
    fd.set("appointments", JSON.stringify(appointments));

    return fetch(runtime.ajaxUrl || "api.php", {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (json) {
        if (!json || !json.success) {
          throw new Error(
            (json && json.data && json.data.message) ||
              "No se pudieron encolar las notificaciones de la cita.",
          );
        }
        return json.data || {};
      })
      .catch(function (error) {
        console.warn("SCM calendar cita notify:", error);
        return {
          queued: 0,
          skipped: appointments.length,
          error: error.message || "",
        };
      });
  }

  function showCalendarCitaNotificationResult(result, msg) {
    result = result || {};
    var queued = Number(result.queued || 0);
    var skipped = Number(result.skipped || 0);
    var error = String(result.error || "").trim();
    var errors = Array.isArray(result.errors)
      ? result.errors.filter(Boolean)
      : [];
    if (queued > 0) {
      var okText =
        queued +
        " notificación" +
        (queued === 1 ? "" : "es") +
        " WhatsApp encolada" +
        (queued === 1 ? "" : "s") +
        ".";
      if (msg) msg.textContent = "Evento creado. " + okText;
      scmNotify("success", okText, "WhatsApp");
      return;
    }
    if (error || errors.length) {
      var errorText =
        error ||
        errors[0] ||
        "No se pudieron encolar las notificaciones WhatsApp.";
      if (msg) {
        msg.textContent =
          "Evento creado, pero WhatsApp no se encoló: " + errorText;
        msg.classList.add("error");
      }
      scmNotify("error", errorText, "WhatsApp");
      return;
    }
    if (skipped > 0) {
      var skippedText =
        "Evento creado, pero no se encoló WhatsApp. Revisa celular del caso o funcionario.";
      if (msg) msg.textContent = skippedText;
      scmNotify("warning", skippedText, "WhatsApp");
    }
  }

  bindGlobalImageLightbox();

  window.SCMAdminCore = {
    parseRuntime: parseRuntime,
    persistRuntime: persistRuntime,
    escHtml: escHtml,
    scmNotify: scmNotify,
    scmNotifyDone: scmNotifyDone,
    openImageLightbox: openImageLightbox,
    bindGlobalImageLightbox: bindGlobalImageLightbox,
    bindTabs: bindTabs,
    findRootFromNode: findRootFromNode,
    getCaseModal: getCaseModal,
    openIframeModal: openIframeModal,
    closeCaseModal: closeCaseModal,
    openPropertyLocationEditor: openPropertyLocationEditor,
    openPropertyLocationStandaloneEditor: openPropertyLocationStandaloneEditor,
    renderTicketDocumentRow: renderTicketDocumentRow,
    renderTicketDocumentFields: renderTicketDocumentFields,
    renderPasteEvidenceBox: renderPasteEvidenceBox,
    renderNotifyTargets: renderNotifyTargets,
    notifyCalendarAppointment: notifyCalendarAppointment,
    showCalendarCitaNotificationResult: showCalendarCitaNotificationResult,
    getLlavesDetailPayload: getLlavesDetailPayload,
    getConsultorEntregaDetailPayload: getConsultorEntregaDetailPayload,
    openStandaloneDetail: openStandaloneDetail,
    // Vista propia revision.php: abre el editor de revisión preventiva o correctiva sin el panel.
    openDamageReviewEditor: openDamageReviewEditor,
  };
})();
