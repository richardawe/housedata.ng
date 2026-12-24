(function () {
  "use strict";

  var API = "../api/admin/auctions.php";
  var STATES = ["Abia", "Adamawa", "Akwa Ibom", "Anambra", "Bauchi", "Bayelsa", "Benue", "Borno", "Cross River", "Delta",
    "Ebonyi", "Edo", "Ekiti", "Enugu", "FCT", "Gombe", "Imo", "Jigawa", "Kaduna", "Kano", "Katsina", "Kebbi",
    "Kogi", "Kwara", "Lagos", "Nasarawa", "Niger", "Ogun", "Ondo", "Osun", "Oyo", "Plateau", "Rivers",
    "Sokoto", "Taraba", "Yobe", "Zamfara"];
  var TYPES = [["", "Not stated"], ["land", "Land"], ["detached_house", "Detached house"], ["semi_detached_house", "Semi-detached house"],
    ["terraced_house", "Terraced house"], ["duplex", "Duplex"], ["bungalow", "Bungalow"], ["flat", "Flat"],
    ["commercial", "Commercial"], ["mixed_use", "Mixed use"], ["other", "Other"]];
  var STATUSES = [["upcoming", "Upcoming (closes by itself at the deadline)"], ["closed", "Closed"], ["sold", "Sold"],
    ["unsold", "Unsold"], ["withdrawn", "Withdrawn"], ["result_not_published", "Result not published"]];

  var events = [];

  function esc(str) {
    return String(str == null ? "" : str).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function getCsrfCookie() {
    var match = document.cookie.match(/(?:^|;\s*)hd_csrf=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : "";
  }

  function post(payload) {
    return fetch(API, {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": getCsrfCookie() },
      body: JSON.stringify(payload)
    }).then(function (r) {
      return r.json().then(function (data) { return { ok: r.ok, data: data }; });
    });
  }

  function options(list, selected) {
    return list.map(function (o) {
      var v = Array.isArray(o) ? o[0] : o, label = Array.isArray(o) ? o[1] : o;
      return '<option value="' + esc(v) + '"' + (v === (selected || "") ? " selected" : "") + ">" + esc(label) + "</option>";
    }).join("");
  }

  /** One lot's inputs. withResult adds status / sold price / result link (editing an existing lot). */
  function lotFieldset(lot, title, withResult) {
    lot = lot || {};
    return '<fieldset class="a-lot"><legend>' + esc(title) + '</legend><div class="a-grid">' +
      '<label>Lot number *<input name="lotNumber" required maxlength="20" value="' + esc(lot.lot_number) + '"></label>' +
      '<label>Property type<select name="propertyType">' + options(TYPES, lot.property_type) + "</select></label>" +
      '<label>State *<select name="state" required><option value="">Choose…</option>' + options(STATES, lot.state) + "</select></label>" +
      '<label>LGA<input name="lga" maxlength="120" value="' + esc(lot.lga) + '"></label>' +
      '<label>Area<input name="area" maxlength="200" value="' + esc(lot.area) + '"></label>' +
      '<label>Guide price (₦) — only if the notice gives one<input name="guidePriceNaira" inputmode="decimal" value="' + esc(lot.guide_price_naira) + '"></label>' +
      '<label class="a-wide">Address<input name="address" maxlength="1000" value="' + esc(lot.address_text) + '"></label>' +
      '<label class="a-wide">Description (public)<textarea name="description" maxlength="5000">' + esc(lot.description) + "</textarea></label>" +
      (withResult
        ? '<label>Status<select name="status">' + options(STATUSES, lot.status) + "</select></label>" +
          '<label>Sold price (₦) — published results only<input name="soldPriceNaira" inputmode="decimal" value="' + esc(lot.sold_price_naira) + '"></label>' +
          '<label class="a-wide">Where the result was published<input name="resultSourceUrl" type="url" value="' + esc(lot.result_source_url) + '"></label>'
        : "") +
      "</div>" +
      (withResult ? "" : '<p><button type="button" class="v-btn v-btn-reject" data-remove-row>Remove this lot</button></p>') +
      "</fieldset>";
  }

  function readFields(root) {
    var out = {};
    root.querySelectorAll("input[name], select[name], textarea[name]").forEach(function (el) { out[el.name] = el.value; });
    return out;
  }

  var form = document.getElementById("a-form");
  var lotBox = document.getElementById("a-lot-fields");
  var errorEl = document.getElementById("a-form-error");

  function showError(msg) {
    errorEl.textContent = msg || "";
    errorEl.hidden = !msg;
  }

  function renumberLotRows() {
    lotBox.querySelectorAll(".a-lot legend").forEach(function (lg, i) { lg.textContent = "Lot " + (i + 1); });
  }

  function addLotRow() {
    lotBox.insertAdjacentHTML("beforeend", lotFieldset({}, "Lot", false));
    renumberLotRows();
  }

  function resetForm() {
    form.reset();
    form.elements.eventId.value = "";
    lotBox.innerHTML = "";
    lotBox.hidden = false;
    document.getElementById("a-add-lot-row").hidden = false;
    document.getElementById("a-cancel").hidden = true;
    document.getElementById("a-form-title").textContent = "New auction event";
    addLotRow();
    showError("");
  }

  function eventFromForm() {
    var f = form.elements;
    return {
      title: f.title.value, sellerBody: f.sellerBody.value, sellerBodyKind: f.sellerBodyKind.value, auctioneer: f.auctioneer.value,
      bidDeadline: f.bidDeadline.value, depositPercent: f.depositPercent.value, depositAmountNaira: f.depositAmountNaira.value,
      bidMethod: f.bidMethod.value, howToBid: f.howToBid.value, sourceUrl: f.sourceUrl.value, originalStatus: f.originalStatus.value,
      contactsText: f.contactsText.value, privateTerms: f.privateTerms.value, adminNotes: f.adminNotes.value
    };
  }

  function startEdit(ev) {
    var f = form.elements;
    f.eventId.value = ev.id;
    f.title.value = ev.title || ""; f.sellerBody.value = ev.seller_body || ""; f.sellerBodyKind.value = ev.seller_body_kind || "";
    f.auctioneer.value = ev.auctioneer || ""; f.bidDeadline.value = ev.bid_deadline_lagos || "";
    f.depositPercent.value = ev.deposit_percent || ""; f.depositAmountNaira.value = ev.deposit_amount_naira || "";
    f.bidMethod.value = ev.bid_method || ""; f.howToBid.value = ev.how_to_bid || ""; f.sourceUrl.value = ev.source_url || "";
    f.originalStatus.value = ev.original_status || "not_checked"; f.contactsText.value = ev.contacts_text || "";
    f.privateTerms.value = (ev.private_terms || []).join("\n"); f.adminNotes.value = ev.admin_notes || "";
    lotBox.innerHTML = ""; lotBox.hidden = true;
    document.getElementById("a-add-lot-row").hidden = true;
    document.getElementById("a-cancel").hidden = false;
    document.getElementById("a-form-title").textContent = "Edit event #" + ev.id + " (lots are edited in the list below)";
    showError("");
    form.scrollIntoView();
  }

  form.addEventListener("click", function (e) {
    if (e.target.matches("[data-remove-row]")) { e.target.closest(".a-lot").remove(); renumberLotRows(); }
  });
  document.getElementById("a-add-lot-row").addEventListener("click", addLotRow);
  document.getElementById("a-cancel").addEventListener("click", resetForm);

  form.addEventListener("submit", function (e) {
    e.preventDefault();
    showError("");
    var eventId = form.elements.eventId.value;
    var payload = eventId
      ? { action: "update_event", eventId: parseInt(eventId, 10), event: eventFromForm() }
      : { action: "create_event", event: eventFromForm(), lots: Array.prototype.map.call(lotBox.querySelectorAll(".a-lot"), readFields) };
    payload.company = form.elements.company.value;
    if (!payload.event.sourceUrl.trim()) { showError("A source link is required: nothing is published without its source notice."); return; }
    var btn = document.getElementById("a-save");
    btn.disabled = true;
    post(payload).then(function (res) {
      btn.disabled = false;
      if (!res.ok) { showError(res.data.error || "Could not save."); return; }
      resetForm();
      load();
    }, function () { btn.disabled = false; showError("Could not reach the server."); });
  });

  function renderEvents() {
    var el = document.getElementById("a-events");
    if (!events.length) { el.innerHTML = '<p class="dash-empty">No auction events yet.</p>'; return; }
    el.innerHTML = events.map(function (ev) {
      var flags = (ev.review_flags || []).map(function (f) {
        return '<div class="a-flag"><strong>' + esc(f.code === "contact_conflict" ? "Contact conflict" : f.code) + ":</strong> " + esc(f.detail) + "</div>";
      }).join("");
      var contacts = (ev.contacts || []).map(function (c) {
        return "<li>" + esc(c.section) + ": " + esc(c.name) + " — " + esc((c.phones || []).join(", ")) + (c.emails && c.emails.length ? " · " + esc(c.emails.join(", ")) : "") + "</li>";
      }).join("");
      var lots = ev.lots.map(function (l) {
        return '<tr data-lot-id="' + l.id + '"><td>' + esc(l.lot_number) + "</td><td>" + esc(l.state) + (l.area ? " · " + esc(l.area) : "") +
          "</td><td>" + esc(l.address_text || "") + "</td><td>" + esc(l.effective_status) + (l.effective_status !== l.status ? " (stored: " + esc(l.status) + ")" : "") +
          "</td><td>" + (l.guide_price_naira ? "₦" + esc(l.guide_price_naira) : "Not stated") +
          '</td><td><a href="/auction/' + encodeURIComponent(l.slug) + '" target="_blank" rel="noopener">page</a> ' +
          '<button type="button" class="v-btn" data-edit-lot>Edit</button> <button type="button" class="v-btn v-btn-reject" data-remove-lot>Remove</button></td></tr>' +
          '<tr class="a-lot-edit" hidden><td colspan="6"></td></tr>';
      }).join("");
      return '<div class="v-card" data-event-id="' + ev.id + '">' +
        '<div class="v-card-name">' + esc(ev.title) + "</div>" +
        '<div class="v-card-row"><span class="k">Seller:</span> ' + esc(ev.seller_body) + ' · <span class="k">Deadline:</span> ' + esc(ev.bid_deadline_text || "Not stated") + "</div>" +
        '<div class="v-card-row"><span class="k">Source:</span> <a href="' + esc(ev.source_url || "") + '" target="_blank" rel="noopener">' + esc(ev.source_url || "source document #" + ev.source_document_id) + "</a> · " + esc(ev.original_status) + "</div>" +
        flags +
        (contacts ? '<div class="v-card-row"><span class="k">Contacts in the notice (admin only):</span><ul>' + contacts + "</ul></div>" : "") +
        (ev.admin_notes ? '<div class="v-card-row"><span class="k">Notes:</span> ' + esc(ev.admin_notes) + "</div>" : "") +
        '<table class="a-lots"><thead><tr><th>Lot</th><th>Place</th><th>Address</th><th>Status now</th><th>Guide price</th><th></th></tr></thead><tbody>' + lots + "</tbody></table>" +
        '<p><button type="button" class="v-btn" data-edit-event>Edit event</button> <button type="button" class="v-btn" data-add-lot>+ Add a lot</button></p>' +
        '<div class="a-add-lot-box" hidden></div>' +
        "</div>";
    }).join("");
  }

  function findEvent(card) {
    var id = parseInt(card.dataset.eventId, 10);
    return events.filter(function (e) { return e.id === id; })[0];
  }

  document.getElementById("a-events").addEventListener("click", function (e) {
    var card = e.target.closest("[data-event-id]");
    if (!card) return;
    var ev = findEvent(card);
    if (e.target.matches("[data-edit-event]")) { startEdit(ev); return; }

    if (e.target.matches("[data-add-lot]")) {
      var box = card.querySelector(".a-add-lot-box");
      box.hidden = false;
      box.innerHTML = '<form class="a-form">' + lotFieldset({}, "New lot", true) + '<p class="a-error" hidden></p><button class="v-btn v-btn-approve">Add lot</button></form>';
      box.querySelector("form").addEventListener("submit", function (se) {
        se.preventDefault();
        submitLot({ action: "add_lot", eventId: ev.id, lot: readFields(se.target) }, se.target);
      });
      return;
    }

    var row = e.target.closest("[data-lot-id]");
    if (!row) return;
    var lotId = parseInt(row.dataset.lotId, 10);
    var lot = ev.lots.filter(function (l) { return l.id === lotId; })[0];

    if (e.target.matches("[data-remove-lot]")) {
      if (!confirm("Remove lot " + lot.lot_number + "? Use this only for a lot entered by mistake. A lot withdrawn from the sale should be kept with status Withdrawn.")) return;
      post({ action: "remove_lot", lotId: lotId }).then(function (res) {
        if (!res.ok) { alert(res.data.error || "Could not remove."); return; }
        load();
      });
      return;
    }

    if (e.target.matches("[data-edit-lot]")) {
      var editRow = row.nextElementSibling;
      editRow.hidden = false;
      editRow.firstChild.innerHTML = '<form class="a-form">' + lotFieldset(lot, "Edit lot " + lot.lot_number, true) + '<p class="a-error" hidden></p><button class="v-btn v-btn-approve">Save lot</button></form>';
      editRow.querySelector("form").addEventListener("submit", function (se) {
        se.preventDefault();
        submitLot({ action: "update_lot", lotId: lotId, lot: readFields(se.target) }, se.target);
      });
    }
  });

  function submitLot(payload, lotForm) {
    var err = lotForm.querySelector(".a-error");
    post(payload).then(function (res) {
      if (!res.ok) { err.textContent = res.data.error || "Could not save."; err.hidden = false; return; }
      load();
    });
  }

  function load() {
    fetch(API).then(function (r) { return r.json(); }).then(function (data) {
      events = data.events || [];
      renderEvents();
    }).catch(function () {
      document.getElementById("a-events").innerHTML = '<p class="dash-empty">Could not load auction events.</p>';
    });
  }

  // Make sure the hd_csrf cookie exists (session.php issues it), then load.
  fetch("../api/session.php").then(function () { resetForm(); load(); }, function () { resetForm(); load(); });
})();
