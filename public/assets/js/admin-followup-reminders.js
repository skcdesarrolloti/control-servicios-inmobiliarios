(function () {
  "use strict";

  // Recordatorios por falta de respuesta: popup común para comunicaciones de casos jurídicos, cotizaciones y constancias
  // preventivas. Cualquier botón con data-scm-followup-reminder (data-source, data-key, data-ticket-pk) lo abre.
  var MONTHS = ["ene", "feb", "mar", "abr", "may", "jun", "jul", "ago", "sep", "oct", "nov", "dic"];
  var ACTION_LABELS = { programado: "Programado", reprogramado: "Reprogramado", enviado: "Enviado", respondido: "Respondido", detenido: "Detenido", agotado: "Sin respuesta", cerrado: "Cerrado" };
  var stack = [];

  function esc(value) {
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (ch) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[ch];
    });
  }

  function formatDate(iso) {
    var parts = String(iso || "").split("-");
    return parts.length === 3 ? Number(parts[2]) + " " + MONTHS[Number(parts[1]) - 1] + " " + parts[0] : "";
  }

  function formatDateTime(timestamp) {
    if (!timestamp) return "";
    var date = new Date(timestamp * 1000);
    return date.getDate() + " " + MONTHS[date.getMonth()] + " " + date.getFullYear() + " · " + String(date.getHours()).padStart(2, "0") + ":" + String(date.getMinutes()).padStart(2, "0");
  }

  function appRoot() {
    return document.getElementById("scm-app");
  }

  function runtime() {
    var core = window.SCMAdminCore;
    var root = appRoot();
    return (core && root && core.parseRuntime(root)) || {};
  }

  function request(action, fields) {
    var config = runtime();
    var body = new FormData();
    body.append("action", action);
    body.append("nonce", config.nonce || "");
    Object.keys(fields || {}).forEach(function (key) { body.append(key, fields[key]); });
    return fetch(config.ajaxUrl || "", { method: "POST", body: body, credentials: "same-origin" })
      .then(function (response) { return response.json().catch(function () { throw new Error("El servidor devolvió una respuesta no válida."); }); })
      .then(function (json) {
        if (!json || !json.success) throw new Error((json && json.data && json.data.message) || "No se pudo completar la acción.");
        return json.data || {};
      });
  }

  // --- Popups apilados encima de cualquier otro popup del panel.
  function layer() {
    var holder = document.querySelector("[data-scm-fr-layer]");
    if (holder) return holder;
    holder = document.createElement("div");
    holder.className = "scm-lc scm-fr-layer";
    holder.setAttribute("data-scm-fr-layer", "");
    (appRoot() || document.body).appendChild(holder);
    return holder;
  }

  function openModal(title, html) {
    var holder = document.createElement("div");
    holder.className = "scm-lc-modal";
    holder.innerHTML = '<div class="scm-lc-modal-backdrop" data-scm-fr-close></div>'
      + '<div class="scm-lc-modal-card" role="dialog" aria-modal="true" aria-label="' + esc(title) + '">'
      + '<header><h2>' + esc(title) + '</h2><button type="button" class="scm-lc-icon-btn" data-scm-fr-close aria-label="Cerrar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></header>'
      + '<div class="scm-lc-modal-body">' + html + "</div></div>";
    layer().appendChild(holder);
    var modal = {
      body: holder.querySelector(".scm-lc-modal-body"),
      lastFocus: document.activeElement,
      close: function () {
        stack = stack.filter(function (item) { return item !== modal; });
        holder.remove();
        if (modal.lastFocus && modal.lastFocus.focus && document.contains(modal.lastFocus)) modal.lastFocus.focus();
      },
    };
    holder.addEventListener("click", function (event) {
      if (event.target.closest("[data-scm-fr-close]")) modal.close();
    });
    stack.push(modal);
    var focusable = modal.body.querySelector("input, select, textarea, button");
    if (focusable) focusable.focus();
    return modal;
  }

  function formError(container, message) {
    var holder = container.querySelector(".scm-lc-form-error");
    if (!holder) {
      holder = document.createElement("p");
      holder.className = "scm-lc-form-error";
      holder.setAttribute("role", "alert");
      var actions = container.querySelector(".scm-lc-form-actions");
      if (actions) actions.parentNode.insertBefore(holder, actions); else container.appendChild(holder);
    }
    holder.textContent = message;
  }

  // --- Selector de funcionarios en copia (también lo usa el formulario de Nueva comunicación).
  function ccPickerHtml(staff, selected) {
    var chosen = (selected || []).map(String);
    return '<div class="scm-fr-cc" data-scm-fr-cc>'
      + '<input type="search" class="scm-fr-cc-search" placeholder="Buscar funcionario" aria-label="Buscar funcionario" data-scm-fr-cc-search>'
      + '<div class="scm-fr-cc-list" role="group" aria-label="Funcionarios en copia">' + (staff || []).map(function (person) {
        return '<label data-scm-fr-cc-item data-search="' + esc((person.name + " " + person.cargo + " " + person.email).toLowerCase()) + '"><input type="checkbox" value="' + esc(person.id) + '"' + (chosen.indexOf(String(person.id)) >= 0 ? " checked" : "") + "> <span>" + esc(person.name) + "<small>" + esc(person.cargo || person.email) + "</small></span></label>";
      }).join("") + "</div>"
      + '<p class="scm-lc-hint" data-scm-fr-cc-count></p></div>';
  }

  function bindCcPicker(container) {
    var picker = container.querySelector("[data-scm-fr-cc]");
    if (!picker) return;
    var count = picker.querySelector("[data-scm-fr-cc-count]");
    function update() {
      var total = picker.querySelectorAll('input[type="checkbox"]:checked').length;
      count.textContent = total ? total + (total === 1 ? " funcionario en copia." : " funcionarios en copia.") : "Sin copias: solo le llega a quien debe responder.";
    }
    picker.querySelector("[data-scm-fr-cc-search]").addEventListener("input", function (event) {
      var term = event.target.value.trim().toLowerCase();
      picker.querySelectorAll("[data-scm-fr-cc-item]").forEach(function (item) { item.hidden = term !== "" && item.getAttribute("data-search").indexOf(term) < 0; });
    });
    picker.addEventListener("change", update);
    update();
  }

  function readCc(container) {
    return Array.prototype.map.call(container.querySelectorAll('[data-scm-fr-cc] input[type="checkbox"]:checked'), function (box) { return box.value; });
  }

  // --- Popup de un pendiente
  function statusBadge(reminder) {
    return '<span class="scm-lc-badge scm-fr-badge is-' + esc(reminder.status) + '">' + esc(reminder.status_label) + "</span>";
  }

  function reminderSummary(reminder) {
    var cc = (reminder.cc || []).map(function (person) { return person.name || person.email; });
    var parts = ["Cada " + reminder.interval_days + (reminder.interval_days === 1 ? " día hábil" : " días hábiles"), "enviados " + reminder.sent_count + " de " + reminder.max_count];
    if (reminder.next_date) parts.push("próximo: " + formatDate(reminder.next_date));
    return '<div class="scm-fr-summary">' + statusBadge(reminder) + "<span>" + esc(parts.join(" · ")) + "</span></div>"
      + '<p class="scm-lc-hint">Por ' + esc((reminder.channels || []).map(function (channel) { return channel === "whatsapp" ? "WhatsApp" : "correo"; }).join(" y ")) + (cc.length ? " · Copia: " + esc(cc.join(", ")) : " · Sin copias") + " · Programado por " + esc(reminder.created_by_name) + "</p>"
      + (reminder.stop_reason ? '<p class="scm-lc-hint">' + esc(reminder.stop_reason) + (reminder.stopped_by ? " (" + esc(reminder.stopped_by) + ")" : "") + "</p>" : "");
  }

  function reminderLog(reminder) {
    if (!reminder.log || !reminder.log.length) return "";
    return '<details class="scm-fr-log"><summary>Historial</summary><ol>' + reminder.log.map(function (entry) {
      return "<li><strong>" + esc(ACTION_LABELS[entry.action] || entry.action) + "</strong> · " + esc(formatDateTime(entry.at)) + (entry.actor ? " · " + esc(entry.actor) : "") + (entry.details ? "<br><span>" + esc(entry.details) + "</span>" : "") + "</li>";
    }).join("") + "</ol></details>";
  }

  function targetCard(target, index, data) {
    var active = (target.reminders || []).filter(function (reminder) { return reminder.status === "activo"; })[0];
    var previous = (target.reminders || []).filter(function (reminder) { return reminder !== active; });
    var html = '<section class="scm-lc-section scm-fr-target"><div class="scm-lc-section-head"><h3>' + esc(target.name || "Destinatario") + "</h3>"
      + (active ? statusBadge(active) : "") + "</div>"
      + '<p class="scm-lc-hint">' + esc([target.email, target.phone].filter(Boolean).join(" · ") || "Sin correo ni celular") + "</p>"
      + '<p class="scm-lc-hint">Pendiente: ' + esc(target.subject) + (target.reference ? " (" + esc(target.reference) + ")" : "") + " · enviado el " + esc(formatDate(target.base_date)) + "</p>";
    if (active) {
      html += reminderSummary(active) + reminderLog(active);
      if (data.can_manage) {
        html += '<div class="scm-lc-actions"><button type="button" class="scm-lc-btn scm-lc-btn-sm" data-scm-fr-stop="' + active.id + '" data-responded="1">Ya respondió</button>'
          + '<button type="button" class="scm-lc-btn scm-lc-btn-sm scm-lc-btn-danger" data-scm-fr-stop="' + active.id + '">Detener recordatorio</button>'
          + '<button type="button" class="scm-lc-btn scm-lc-btn-sm" data-scm-fr-schedule="' + index + '">Cambiar frecuencia o copias</button></div>';
      }
    } else if (!target.eligible) {
      html += '<p class="scm-lc-hint scm-fr-reason">' + esc(target.reason) + "</p>";
    } else if (data.can_manage) {
      html += '<p class="scm-lc-hint">Sin recordatorio activo.</p><div class="scm-lc-actions"><button type="button" class="scm-lc-btn scm-lc-btn-sm scm-lc-btn-primary" data-scm-fr-schedule="' + index + '">Programar recordatorio</button></div>';
    } else {
      html += '<p class="scm-lc-hint">Sin recordatorio activo. Tu cargo no tiene permiso para programarlo.</p>';
    }
    if (previous.length) {
      html += '<details class="scm-fr-log"><summary>Recordatorios anteriores (' + previous.length + ")</summary>" + previous.map(function (reminder) {
        return '<div class="scm-fr-previous">' + reminderSummary(reminder) + reminderLog(reminder) + "</div>";
      }).join("") + "</details>";
    }
    return html + "</section>";
  }

  function scheduleForm(target, data, active) {
    var defaults = data.defaults;
    var channels = active ? active.channels : target.channels;
    var html = '<form class="scm-lc-form" autocomplete="off">'
      + '<p>Si <strong>' + esc(target.name) + "</strong> no responde, se le reenviará un aviso cada cierto número de días hábiles, con copia a los funcionarios que elijas. Se detiene solo cuando responde, cuando se cierra el caso o al llegar al máximo.</p>"
      + '<div class="scm-lc-grid">'
      + '<label class="scm-lc-field"><span>Cada cuántos días hábiles</span><input type="number" name="interval_days" min="1" max="' + defaults.max_interval + '" value="' + (active ? active.interval_days : defaults.interval_days) + '" required></label>'
      + '<label class="scm-lc-field"><span>Máximo de recordatorios</span><input type="number" name="max_count" min="1" max="' + defaults.max_max + '" value="' + (active ? active.max_count : defaults.max_count) + '" required></label>'
      + '<fieldset class="scm-lc-channels"><legend>Canales</legend>'
      + '<label><input type="checkbox" data-scm-fr-channel="email"' + (target.email ? "" : " disabled") + (target.email && channels.indexOf("email") >= 0 ? " checked" : "") + "> Correo</label>"
      + '<label><input type="checkbox" data-scm-fr-channel="whatsapp"' + (target.phone ? "" : " disabled") + (target.phone && channels.indexOf("whatsapp") >= 0 ? " checked" : "") + "> WhatsApp</label></fieldset></div>"
      + '<div class="scm-lc-field"><span>Copia a funcionarios</span>' + ccPickerHtml(data.staff, active ? (active.cc || []).map(function (person) { return person.id; }) : data.default_cc) + "</div>"
      + '<p class="scm-lc-hint">Las copias propuestas salen de Notificaciones internas › Gestión del caso › Recordatorios por falta de respuesta. El WhatsApp usa la plantilla scm_recordatorio_respuesta_v1.</p>'
      + '<div class="scm-lc-form-actions"><button type="button" class="scm-lc-btn" data-scm-fr-close>Cancelar</button><button type="submit" class="scm-lc-btn scm-lc-btn-primary">' + (active ? "Guardar cambios" : "Programar") + "</button></div></form>";
    return html;
  }

  function open(options) {
    var title = options.title || "Recordatorio si no responde";
    var modal = openModal(title, '<p class="scm-lc-hint">Cargando…</p>');
    var state = { data: null };

    function load() {
      return request("scm_followup_reminders", { source: options.source, key: options.key, ticket_pk: options.ticketPk || 0 }).then(function (data) {
        state.data = data;
        modal.body.innerHTML = '<p class="scm-lc-hint">' + esc(data.source_label) + ". El recordatorio se envía en días hábiles desde las 9:00 a. m. y se detiene solo cuando la persona responde.</p>"
          + data.targets.map(function (target, index) { return targetCard(target, index, data); }).join("");
      }).catch(function (error) {
        modal.body.innerHTML = '<p class="scm-lc-form-error">' + esc(error.message) + "</p>";
      });
    }

    function changed() {
      if (typeof options.onChange === "function") options.onChange();
      document.dispatchEvent(new CustomEvent("scm:followup-reminder-changed", { detail: { source: options.source, key: options.key } }));
      return load();
    }

    function openSchedule(target) {
      var active = (target.reminders || []).filter(function (reminder) { return reminder.status === "activo"; })[0];
      var form = openModal("Recordatorio · " + target.name, scheduleForm(target, state.data, active));
      var element = form.body.querySelector("form");
      bindCcPicker(element);
      element.addEventListener("submit", function (event) {
        event.preventDefault();
        var channels = Array.prototype.filter.call(element.querySelectorAll("[data-scm-fr-channel]"), function (box) { return box.checked; }).map(function (box) { return box.getAttribute("data-scm-fr-channel"); });
        if (!channels.length) return formError(element, "Elige al menos un canal.");
        var button = element.querySelector('[type="submit"]');
        button.disabled = true;
        request("scm_followup_reminder_schedule", {
          source: options.source, key: target.key, ticket_pk: options.ticketPk || 0, interval_days: element.elements.interval_days.value, max_count: element.elements.max_count.value,
          channels: JSON.stringify(channels), cc_ids: JSON.stringify(readCc(element)),
        }).then(function () {
          form.close();
          return changed();
        }).catch(function (error) {
          button.disabled = false;
          formError(element, error.message);
        });
        return undefined;
      });
    }

    function openStop(id, responded) {
      var form = openModal(responded ? "Marcar como respondido" : "Detener recordatorio", '<form class="scm-lc-form">'
        + "<p>" + (responded ? "Se cierra el recordatorio porque la persona ya respondió por otro medio." : "No se enviarán más recordatorios a esta persona.") + " Queda registrado en el historial.</p>"
        + '<label class="scm-lc-field"><span>' + (responded ? "¿Cómo respondió?" : "Motivo") + '</span><textarea name="reason" maxlength="255" required placeholder="' + (responded ? "Ej.: respondió por teléfono el 17 de diciembre" : "Ej.: se gestionará por otra vía") + '"></textarea></label>'
        + '<div class="scm-lc-form-actions"><button type="button" class="scm-lc-btn" data-scm-fr-close>Cancelar</button><button type="submit" class="scm-lc-btn scm-lc-btn-primary">' + (responded ? "Marcar como respondido" : "Detener") + "</button></div></form>");
      var element = form.body.querySelector("form");
      element.addEventListener("submit", function (event) {
        event.preventDefault();
        var button = element.querySelector('[type="submit"]');
        button.disabled = true;
        request("scm_followup_reminder_stop", { id: id, reason: element.elements.reason.value, responded: responded ? "1" : "0" }).then(function () {
          form.close();
          return changed();
        }).catch(function (error) {
          button.disabled = false;
          formError(element, error.message);
        });
      });
    }

    modal.body.addEventListener("click", function (event) {
      var schedule = event.target.closest("[data-scm-fr-schedule]");
      if (schedule && state.data) openSchedule(state.data.targets[Number(schedule.getAttribute("data-scm-fr-schedule"))]);
      var stop = event.target.closest("[data-scm-fr-stop]");
      if (stop) openStop(stop.getAttribute("data-scm-fr-stop"), stop.getAttribute("data-responded") === "1");
    });
    load();
    return modal;
  }

  document.addEventListener("click", function (event) {
    var trigger = event.target.closest("[data-scm-followup-reminder]");
    if (!trigger) return;
    event.preventDefault();
    event.stopPropagation();
    open({ source: trigger.getAttribute("data-source"), key: trigger.getAttribute("data-key"), ticketPk: trigger.getAttribute("data-ticket-pk") || 0, title: trigger.getAttribute("data-title") || "" });
  }, true);

  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && stack.length) {
      event.stopPropagation();
      stack[stack.length - 1].close();
    }
  }, true);

  window.SCMFollowupReminders = { open: open, ccPickerHtml: ccPickerHtml, bindCcPicker: bindCcPicker, readCc: readCc };
})();
