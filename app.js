(function () {
  "use strict";

  var STATUS_CLASS = {
    "Completed": "completed",
    "Announced": "announced",
    "Planned": "announced",
    "In Progress": "progress"
  };

  var MREIF = {
    name: "MREIF (Mortgage Refinance Initiative Fund)",
    rate: "9.75% p.a. fixed",
    term: "Up to 20 years",
    equity: "From 10% equity",
    signupUrl: "https://housing.mreif.com.ng/sign-up",
    prequalifyUrl: "https://housing.mreif.com.ng/pre-qualifier",
    infoUrl: "https://www.mreif.com.ng/",
    disclaimer: "Federal mortgage program managed by ARM for Ministry of Finance Incorporated. housedata.ng is not affiliated with MREIF and cannot confirm any specific estate is in MREIF's approved developer network — check eligibility directly."
  };

  var FMBN = {
    name: "FMBN National Housing Fund (NHF) Mortgage Loan",
    rate: "6% p.a.",
    term: "Up to 30 years",
    equity: "From 10% equity",
    signupUrl: "https://ibank.fmbn.gov.ng/",
    prequalifyUrl: "https://fmbn.gov.ng/products/nhf_mortgage_loan",
    infoUrl: "https://fmbn.gov.ng/",
    disclaimer: "Federal mortgage program run by the Federal Mortgage Bank of Nigeria, funded by National Housing Fund (NHF) contributions. Requires 6+ months of continuous NHF contributions and is applied for through an accredited Primary Mortgage Bank — housedata.ng is not affiliated with FMBN and cannot confirm any specific estate is NHF-eligible."
  };

  var PROGRAMS = {
    mreif: {
      key: "mreif",
      shortName: "MREIF",
      rate: 9.75,
      term: 20,
      equity: 10,
      applyUrl: MREIF.prequalifyUrl,
      applyLabel: "Apply / check real eligibility on MREIF &rarr;",
      disclaimer: "housedata.ng is not affiliated with MREIF. Figures are illustrative — MREIF's real rate, term, and eligibility depend on income, credit, and program rules current at time of application."
    },
    fmbn: {
      key: "fmbn",
      shortName: "FMBN",
      rate: 6,
      term: 30,
      equity: 10,
      applyUrl: FMBN.prequalifyUrl,
      applyLabel: "Apply / check real eligibility on FMBN &rarr;",
      disclaimer: "housedata.ng is not affiliated with FMBN. Figures are illustrative — FMBN's real rate, term, and eligibility depend on NHF contribution history and program rules current at time of application."
    }
  };

  var state = { status: "all", type: "all", stateFilter: "all", area: "all", query: "", bookmarkedOnly: false, selectedId: null };
  var markers = {};
  var ESTATES = [];
  var bookmarkedIds = new Set();
  var isLoggedIn = false;
  var currentCalcEstate = { id: null, name: null };
  var financiersLoaded = false;

  var map = L.map("map", { zoomControl: true, minZoom: 5 }).setView([7.5, 6.5], 6);

  L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
    maxZoom: 19,
    attribution: "&copy; OpenStreetMap contributors"
  }).addTo(map);

  var INFRA_COLOR = { Railway: "#6b4c9a", Road: "#55606b" };
  var INFRA_DASH = {
    Existing: null,
    "Under Construction": "9,7",
    Stalled: "1,7",
    Planned: "2,12"
  };
  var INFRA_WEIGHT = { Existing: 3.5, "Under Construction": 3.5, Stalled: 2.5, Planned: 2.5 };
  var INFRA_OPACITY = { Existing: 0.85, "Under Construction": 0.85, Stalled: 0.55, Planned: 0.55 };

  var infraLayers = { Railway: L.layerGroup(), Road: L.layerGroup() };

  function infraPopupHtml(item) {
    return (
      '<div class="popup">' +
      '<span class="popup-status infra-status-' + item.status.toLowerCase().replace(/\s+/g, "-") + '">' + esc(item.status) + "</span>" +
      '<span class="popup-type ' + (item.category === "Railway" ? "popup-type-rail" : "popup-type-road") + '">' + esc(item.category) + "</span>" +
      '<p class="popup-name">' + esc(item.name) + "</p>" +
      '<p class="popup-note" style="margin-top:6px;">' + esc(item.description) + "</p>" +
      '<p class="popup-note">' + esc(item.sourceNote) + "</p>" +
      "</div>"
    );
  }

  INFRASTRUCTURE.forEach(function (item) {
    var line = L.polyline(item.path, {
      color: INFRA_COLOR[item.category],
      weight: INFRA_WEIGHT[item.status] || 3,
      opacity: INFRA_OPACITY[item.status] != null ? INFRA_OPACITY[item.status] : 0.8,
      dashArray: INFRA_DASH[item.status] || null
    });
    line.bindPopup(infraPopupHtml(item));
    infraLayers[item.category].addLayer(line);
  });

  function updateInfraVisibility() {
    var showInfra = document.getElementById("infra-toggle").checked;
    var showRail = document.getElementById("infra-toggle-rail").checked;
    var showRoad = document.getElementById("infra-toggle-road").checked;

    if (showInfra && showRail) { if (!map.hasLayer(infraLayers.Railway)) infraLayers.Railway.addTo(map); }
    else if (map.hasLayer(infraLayers.Railway)) map.removeLayer(infraLayers.Railway);

    if (showInfra && showRoad) { if (!map.hasLayer(infraLayers.Road)) infraLayers.Road.addTo(map); }
    else if (map.hasLayer(infraLayers.Road)) map.removeLayer(infraLayers.Road);
  }

  function initInfraControls() {
    var master = document.getElementById("infra-toggle");
    var sub = document.getElementById("infra-sub");
    master.addEventListener("change", function () {
      sub.hidden = !master.checked;
      updateInfraVisibility();
    });
    document.getElementById("infra-toggle-rail").addEventListener("change", updateInfraVisibility);
    document.getElementById("infra-toggle-road").addEventListener("change", updateInfraVisibility);
  }

  function statusClass(status) {
    return STATUS_CLASS[status] || "completed";
  }

  function markerColor(status) {
    var cls = statusClass(status);
    if (cls === "announced") return "#b8862e";
    if (cls === "progress") return "#2f5d8a";
    return "#1e7a4c";
  }

  function makeIcon(estate, isSelected) {
    var color = markerColor(estate.status);
    var size = isSelected ? 20 : 14;
    var shapeStyle =
      estate.type === "Private"
        ? "border-radius:3px;transform:rotate(45deg);"
        : "border-radius:50%;";
    var html =
      '<span style="' +
      "display:block;width:" + size + "px;height:" + size + "px;" + shapeStyle +
      "background:" + color + ";border:2px solid #fff;" +
      "box-shadow:0 1px 4px rgba(15,25,18,0.45);" +
      '"></span>';
    return L.divIcon({
      className: "estate-marker",
      html: html,
      iconSize: [size, size],
      iconAnchor: [size / 2, size / 2],
      popupAnchor: [0, -size / 2]
    });
  }

  function contactLinks(contact) {
    var links = [];
    if (contact.phone) {
      links.push('<a href="tel:' + contact.phone.split(" / ")[0].replace(/\s/g, "") + '">' + esc(contact.phone) + "</a>");
    }
    if (contact.email) {
      links.push('<a href="mailto:' + esc(contact.email) + '">' + esc(contact.email) + "</a>");
    }
    if (contact.website) {
      links.push('<a href="' + esc(contact.website) + '" target="_blank" rel="noopener">' + esc(contact.website.replace(/^https?:\/\//, "")) + "</a>");
    }
    return links.join("") || '<span class="popup-no-contact">No public contact found — verify with agency.</span>';
  }

  function esc(str) {
    return String(str).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function formatVerifiedDate(isoString) {
    if (!isoString) return "";
    var date = new Date(isoString);
    if (isNaN(date.getTime())) return "";
    return date.toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric" });
  }

  function popupHtml(estate) {
    var cls = statusClass(estate.status);
    var unitsLine = estate.units
      ? '<div class="popup-row"><span class="k">Scale</span><span>' + esc(estate.units) + "</span></div>"
      : "";
    var priceLine = estate.priceRange
      ? '<div class="popup-row"><span class="k">Price</span><span>' + esc(estate.priceRange) + "</span></div>"
      : "";
    var isBookmarked = bookmarkedIds.has(estate.id);
    var sourceLine = estate.verified
      ? '<p class="popup-verified">&#10003; Verified &mdash; confirmed ' + esc(formatVerifiedDate(estate.verifiedAt)) + "</p>"
      : '<p class="popup-note">' + esc(estate.sourceNote) + "</p>";
    var photosHtml = estate.verified && estate.verifiedPhotos && estate.verifiedPhotos.length
      ? '<div class="popup-verified-photos">' + estate.verifiedPhotos.map(function (path) {
          return '<a href="' + esc(path) + '" target="_blank" rel="noopener"><img src="' + esc(path) + '" alt="Verified photo of ' + esc(estate.name) + '" loading="lazy"></a>';
        }).join("") + "</div>"
      : "";
    return (
      '<div class="popup">' +
      // R5: the green "Estate" record label, as on the /estate/<id> page.
      '<div class="popup-labels"><span class="record-label">Estate</span>' +
      '<span class="popup-status status-' + cls + '">' + esc(estate.status) + "</span>" +
      '<span class="popup-type popup-type-' + (estate.type === "Private" ? "priv" : "gov") + '">' + esc(estate.type) + "</span></div>" +
      '<p class="popup-name">' + esc(estate.name) + "</p>" +
      '<p class="popup-area">' + esc(estate.area) + " &middot; " + esc(estate.lga) + " &middot; " + esc(estate.state) + "</p>" +
      '<div class="popup-row"><span class="k">Unit types</span><span>' + esc(estate.unitTypes) + "</span></div>" +
      unitsLine +
      priceLine +
      '<div class="popup-links"><a href="/estate/' + encodeURIComponent(estate.id) + '">Full estate page &rarr;</a></div>' +
      '<div class="popup-enquire">' +
      '<div class="popup-enquire-label">Enquire</div>' +
      '<div class="popup-enquire-agency">' + esc(estate.enquiryContact.name) + "</div>" +
      '<div class="popup-links">' + contactLinks(estate.enquiryContact) + "</div>" +
      sourceLine +
      photosHtml +
      "</div>" +
      '<div class="popup-finance">' +
      '<div class="popup-enquire-label">Financing</div>' +
      '<button type="button" class="popup-finance-btn" data-open-modal="modal-calculator" data-estate-id="' + esc(estate.id) + '" data-estate-name="' + esc(estate.name) + '" data-estate-price="' + (extractPriceEstimate(estate.priceRange) || "") + '">Estimate a mortgage for this estate &rarr;</button>' +
      '<p class="popup-note">Compare MREIF (9.75% p.a. fixed) and FMBN\'s NHF loan (6% p.a., for NHF contributors) in the calculator. External federal programs, not run by housedata.ng and not confirmed to cover this specific estate &mdash; check eligibility directly.</p>' +
      "</div>" +
      '<button type="button" class="popup-bookmark-btn' + (isBookmarked ? " is-bookmarked" : "") + '" data-bookmark-id="' + esc(estate.id) + '" aria-label="' + (isBookmarked ? "Remove bookmark" : "Bookmark this estate") + '">' + (isBookmarked ? "★ Saved" : "☆ Save") + "</button>" +
      "</div>"
    );
  }

  function extractPriceEstimate(priceRange) {
    if (!priceRange) return null;
    var avgMatch = priceRange.match(/avg[^\d₦]*₦\s*([\d,.]+)\s*([MB])?/i);
    var match = avgMatch || priceRange.match(/₦\s*([\d,.]+)\s*([MB])?/i);
    if (!match) return null;
    var num = parseFloat(match[1].replace(/,/g, ""));
    if (isNaN(num)) return null;
    var suffix = (match[2] || "").toUpperCase();
    if (suffix === "M") num *= 1e6;
    else if (suffix === "B") num *= 1e9;
    return Math.round(num);
  }

  function refreshIcon(id) {
    var m = markers[id];
    if (!m) return;
    m.setIcon(makeIcon(m.estate, state.selectedId === id));
  }

  function populateStateSelect() {
    var select = document.getElementById("state-select");
    var states = Array.from(new Set(ESTATES.map(function (e) { return e.state; }))).sort();
    states.forEach(function (s) {
      var opt = document.createElement("option");
      opt.value = s;
      opt.textContent = s;
      select.appendChild(opt);
    });
    select.addEventListener("change", function () {
      state.stateFilter = select.value;
      state.area = "all";
      populateAreaSelect();
      render();
    });
  }

  function populateAreaSelect() {
    var select = document.getElementById("lga-select");
    select.innerHTML = '<option value="all">All areas</option>';
    var pool = state.stateFilter === "all" ? ESTATES : ESTATES.filter(function (e) { return e.state === state.stateFilter; });
    var areas = Array.from(new Set(pool.map(function (e) { return e.lga; }))).sort();
    areas.forEach(function (lga) {
      var opt = document.createElement("option");
      opt.value = lga;
      opt.textContent = lga;
      select.appendChild(opt);
    });
  }

  function initAreaSelect() {
    var select = document.getElementById("lga-select");
    select.addEventListener("change", function () {
      state.area = select.value;
      render();
    });
  }

  function matchesQuery(estate, query) {
    var q = query.trim().toLowerCase();
    if (!q) return true;
    return (
      estate.name.toLowerCase().indexOf(q) !== -1 ||
      estate.area.toLowerCase().indexOf(q) !== -1 ||
      estate.lga.toLowerCase().indexOf(q) !== -1 ||
      estate.state.toLowerCase().indexOf(q) !== -1 ||
      (!!estate.agency && estate.agency.toLowerCase().indexOf(q) !== -1)
    );
  }

  function matchesFilter(estate) {
    var statusOk = state.status === "all" || estate.status === state.status;
    var typeOk = state.type === "all" || estate.type === state.type;
    var stateOk = state.stateFilter === "all" || estate.state === state.stateFilter;
    var areaOk = state.area === "all" || estate.lga === state.area;
    var queryOk = matchesQuery(estate, state.query);
    var bookmarkOk = !state.bookmarkedOnly || bookmarkedIds.has(estate.id);
    return statusOk && typeOk && stateOk && areaOk && queryOk && bookmarkOk;
  }

  function selectEstate(id, flyTo) {
    var prevId = state.selectedId;
    state.selectedId = id;
    if (prevId) refreshIcon(prevId);
    refreshIcon(id);

    var marker = markers[id];
    var isListView = document.body.dataset.view === "list";

    if (isListView) {
      openEstateDetailModal(marker.estate);
    } else {
      if (flyTo) map.flyTo(marker.getLatLng(), Math.max(map.getZoom(), 12), { duration: 0.6 });
      marker.openPopup();
    }

    document.querySelectorAll(".estate-card").forEach(function (card) {
      card.classList.toggle("is-selected", card.dataset.id === id);
    });
  }

  function openEstateDetailModal(estate) {
    document.getElementById("estate-detail-content").innerHTML = popupHtml(estate);
    openModal("modal-estate-detail");
  }

  function renderList(visible) {
    var list = document.getElementById("estate-list");
    list.innerHTML = "";

    if (visible.length === 0) {
      var empty = document.createElement("li");
      empty.className = "estate-empty";
      empty.textContent = "No estates match this filter.";
      list.appendChild(empty);
      return;
    }

    visible.forEach(function (estate) {
      var li = document.createElement("li");
      li.className = "estate-list-item";
      var btn = document.createElement("button");
      btn.className = "estate-card" + (state.selectedId === estate.id ? " is-selected" : "");
      btn.dataset.id = estate.id;
      var cls = statusClass(estate.status);
      var shapeCls = estate.type === "Private" ? "shape-diamond" : "shape-circle";
      btn.innerHTML =
        '<div class="estate-card-top"><i class="shape ' + shapeCls + ' dot-' + cls + '"></i>' +
        '<span class="estate-card-name">' + esc(estate.name) + "</span></div>" +
        '<p class="estate-card-area">' + esc(estate.area) + " &middot; " + esc(estate.state) + "</p>" +
        '<span class="estate-card-status status-' + cls + '">' + esc(estate.status) + "</span>";
      btn.addEventListener("click", function () {
        selectEstate(estate.id, true);
      });
      li.appendChild(btn);

      // Sibling, not nested inside .estate-card (which is itself a
      // <button>) — nested buttons are invalid HTML and break click
      // handling unpredictably.
      var isBookmarked = bookmarkedIds.has(estate.id);
      var star = document.createElement("button");
      star.type = "button";
      star.className = "bookmark-star" + (isBookmarked ? " is-bookmarked" : "");
      star.dataset.bookmarkId = estate.id;
      star.setAttribute("aria-label", isBookmarked ? "Remove bookmark" : "Bookmark this estate");
      star.textContent = isBookmarked ? "★" : "☆";
      li.appendChild(star);

      list.appendChild(li);
    });
  }

  function updateMarkerVisibility(visible) {
    var visibleIds = new Set(visible.map(function (e) { return e.id; }));
    Object.keys(markers).forEach(function (id) {
      var marker = markers[id];
      if (visibleIds.has(id)) {
        if (!map.hasLayer(marker)) marker.addTo(map);
      } else if (map.hasLayer(marker)) {
        map.removeLayer(marker);
      }
    });
  }

  function render() {
    var visible = ESTATES.filter(matchesFilter);
    var countText = visible.length + " of " + ESTATES.length;
    document.getElementById("sidebar-count").textContent = countText;
    document.getElementById("compact-count").textContent = countText;
    renderList(visible);
    updateMarkerVisibility(visible);
    updateFilterBadge();
  }

  function updateFilterBadge() {
    var badge = document.getElementById("filter-badge");
    var count = 0;
    if (state.status !== "all") count++;
    if (state.type !== "all") count++;
    if (state.stateFilter !== "all") count++;
    if (state.area !== "all") count++;
    if (state.query.trim() !== "") count++;
    if (state.bookmarkedOnly) count++;
    badge.hidden = count === 0;
    badge.textContent = count;
  }

  function initSearchInput() {
    var input = document.getElementById("search-input");
    var timer = null;
    // "/estates?q=<words>" comes from the homepage search box: start with
    // those words in the search (render() runs after the init functions).
    var initialQuery = new URLSearchParams(window.location.search).get("q");
    if (initialQuery) {
      input.value = initialQuery.slice(0, 200);
      state.query = input.value;
    }
    input.addEventListener("input", function () {
      clearTimeout(timer);
      timer = setTimeout(function () {
        state.query = input.value;
        render();
      }, 150);
    });
  }

  function initChipGroup(selector, onSelect) {
    var chips = document.querySelectorAll(selector);
    chips.forEach(function (chip) {
      chip.addEventListener("click", function () {
        chips.forEach(function (c) { c.classList.remove("is-active"); });
        chip.classList.add("is-active");
        onSelect(chip);
        render();
      });
    });
  }

  function initViewToggle() {
    document.body.dataset.view = "map";
    var buttons = document.querySelectorAll(".view-btn");
    buttons.forEach(function (btn) {
      btn.addEventListener("click", function () {
        buttons.forEach(function (b) { b.classList.remove("is-active"); });
        btn.classList.add("is-active");
        document.body.dataset.view = btn.dataset.view;
        if (btn.dataset.view === "map") setTimeout(function () { map.invalidateSize(); }, 50);
      });
    });
  }

  var nairaFormat = new Intl.NumberFormat("en-NG", { style: "currency", currency: "NGN", maximumFractionDigits: 0 });

  function computeMortgage() {
    var price = parseFloat(document.getElementById("calc-price").value) || 0;
    var equityPct = parseFloat(document.getElementById("calc-equity").value) || 0;
    var ratePct = parseFloat(document.getElementById("calc-rate").value) || 0;
    var years = parseFloat(document.getElementById("calc-term").value) || 0;

    var loanAmount = Math.max(price - price * (equityPct / 100), 0);
    var months = Math.max(Math.round(years * 12), 1);
    var monthlyRate = ratePct / 100 / 12;

    var monthly;
    if (monthlyRate === 0) {
      monthly = loanAmount / months;
    } else {
      monthly = (loanAmount * monthlyRate) / (1 - Math.pow(1 + monthlyRate, -months));
    }
    if (!isFinite(monthly)) monthly = 0;

    var totalRepayment = monthly * months;
    var totalInterest = totalRepayment - loanAmount;

    document.getElementById("calc-loan-amount").textContent = nairaFormat.format(loanAmount);
    document.getElementById("calc-monthly").textContent = nairaFormat.format(monthly);
    document.getElementById("calc-interest").textContent = nairaFormat.format(Math.max(totalInterest, 0));
    document.getElementById("calc-total").textContent = nairaFormat.format(totalRepayment);
  }

  function applyProgram(key) {
    var program = PROGRAMS[key] || PROGRAMS.mreif;
    document.getElementById("calc-program").value = program.key;
    document.getElementById("calc-equity").value = program.equity;
    document.getElementById("calc-rate").value = program.rate;
    document.getElementById("calc-term").value = program.term;
    document.getElementById("calc-apply-link").href = program.applyUrl;
    document.getElementById("calc-apply-link").innerHTML = program.applyLabel;
    document.getElementById("calc-program-disclaimer").textContent = program.disclaimer;
    computeMortgage();
  }

  function initCalculator() {
    ["calc-price", "calc-equity", "calc-rate", "calc-term"].forEach(function (id) {
      document.getElementById(id).addEventListener("input", computeMortgage);
    });
    document.getElementById("calc-program").addEventListener("change", function (e) {
      applyProgram(e.target.value);
    });
    applyProgram("mreif");
  }

  function loadFinanciersOnce() {
    if (financiersLoaded) return;
    financiersLoaded = true;
    fetch("api/financiers.php")
      .then(function (r) { return r.json(); })
      .then(function (financiers) {
        var select = document.getElementById("lead-financier");
        select.innerHTML = financiers.map(function (f) {
          return '<option value="' + f.id + '">' + esc(f.name) + "</option>";
        }).join("");
      })
      .catch(function () {});
  }

  // Cloudflare Turnstile on the sign-in and lead forms. The site key comes
  // from the server (api/auth.php?action=form-config); when it's empty the
  // widget isn't shown at all and forms behave exactly as before.
  var turnstileState = { configPromise: null, scriptPromise: null, widgets: {} };

  function loadTurnstileSiteKey() {
    if (!turnstileState.configPromise) {
      turnstileState.configPromise = fetch("api/auth.php?action=form-config")
        .then(function (r) { return r.json(); })
        .then(function (data) { return (data && data.turnstileSiteKey) || ""; })
        .catch(function () { return ""; });
    }
    return turnstileState.configPromise;
  }

  function loadTurnstileScript() {
    if (!turnstileState.scriptPromise) {
      turnstileState.scriptPromise = new Promise(function (resolve, reject) {
        var script = document.createElement("script");
        script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
        script.async = true;
        script.onload = function () { resolve(window.turnstile); };
        script.onerror = reject;
        document.head.appendChild(script);
      });
    }
    return turnstileState.scriptPromise;
  }

  function ensureTurnstile(slotId) {
    if (slotId in turnstileState.widgets) return;
    turnstileState.widgets[slotId] = null;
    loadTurnstileSiteKey()
      .then(function (siteKey) {
        if (!siteKey) return;
        return loadTurnstileScript().then(function (ts) {
          var slot = document.getElementById(slotId);
          slot.hidden = false;
          turnstileState.widgets[slotId] = ts.render(slot, { sitekey: siteKey });
        });
      })
      .catch(function () {});
  }

  function turnstileWidget(slotId) {
    var id = turnstileState.widgets[slotId];
    return (id === null || id === undefined || !window.turnstile) ? null : id;
  }

  function turnstileToken(slotId) {
    var id = turnstileWidget(slotId);
    return id === null ? "" : (window.turnstile.getResponse(id) || "");
  }

  // True when the widget is showing but the visitor hasn't passed it yet.
  function turnstilePending(slotId) {
    return turnstileWidget(slotId) !== null && !turnstileToken(slotId);
  }

  function resetTurnstile(slotId) {
    var id = turnstileWidget(slotId);
    if (id !== null) window.turnstile.reset(id);
  }

  function initLeadForm() {
    loadFinanciersOnce();

    document.getElementById("calc-lead-btn").addEventListener("click", function () {
      var estateLabel = currentCalcEstate.name || "General financing inquiry";
      document.getElementById("lead-context").textContent = "Regarding: " + estateLabel;
      document.getElementById("lead-form").hidden = false;
      document.getElementById("lead-form").reset();
      document.getElementById("lead-success").hidden = true;
      document.getElementById("lead-error").hidden = true;
      document.getElementById("lead-submit").disabled = false;

      closeModal(document.getElementById("modal-calculator"));
      openModal("modal-lead");
    });

    document.getElementById("lead-form").addEventListener("submit", function (e) {
      e.preventDefault();
      var errorEl = document.getElementById("lead-error");
      var submitBtn = document.getElementById("lead-submit");
      errorEl.hidden = true;
      if (turnstilePending("lead-turnstile")) {
        errorEl.textContent = "Please complete the check above.";
        errorEl.hidden = false;
        return;
      }
      submitBtn.disabled = true;

      var loanContext = {
        homePrice: document.getElementById("calc-price").value,
        equityPct: document.getElementById("calc-equity").value,
        ratePct: document.getElementById("calc-rate").value,
        termYears: document.getElementById("calc-term").value,
        estimatedMonthlyPayment: document.getElementById("calc-monthly").textContent
      };

      var payload = {
        estateId: currentCalcEstate.id,
        estateName: currentCalcEstate.name,
        financierId: document.getElementById("lead-financier").value,
        applicantName: document.getElementById("lead-name").value.trim(),
        applicantEmail: document.getElementById("lead-email").value.trim(),
        applicantPhone: document.getElementById("lead-phone").value.trim(),
        loanContext: loanContext,
        company: document.getElementById("lead-company").value,
        turnstileToken: turnstileToken("lead-turnstile")
      };

      fetch("api/leads.php", {
        method: "POST",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": getCsrfCookie() },
        body: JSON.stringify(payload)
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (result) {
          resetTurnstile("lead-turnstile");
          if (!result.ok) {
            errorEl.textContent = result.data.error || "Something went wrong — try again.";
            errorEl.hidden = false;
            submitBtn.disabled = false;
            return;
          }
          document.getElementById("lead-form").hidden = true;
          document.getElementById("lead-success").hidden = false;
        })
        .catch(function () {
          resetTurnstile("lead-turnstile");
          errorEl.textContent = "Something went wrong — try again.";
          errorEl.hidden = false;
          submitBtn.disabled = false;
        });
    });
  }

  function openModal(id, trigger) {
    var overlay = document.getElementById(id);
    if (!overlay) return;
    overlay.hidden = false;
    document.body.classList.add("modal-open");

    if (id === "modal-login") ensureTurnstile("login-turnstile");
    if (id === "modal-lead") ensureTurnstile("lead-turnstile");

    if (id === "modal-calculator") {
      var context = document.getElementById("calc-context");
      var estateName = trigger && trigger.dataset.estateName;
      var estatePrice = trigger && trigger.dataset.estatePrice;
      currentCalcEstate = { id: (trigger && trigger.dataset.estateId) || null, name: estateName || null };
      if (estateName) {
        context.hidden = false;
        context.textContent = "Estimating for: " + estateName;
      } else {
        context.hidden = true;
      }
      if (estatePrice) {
        document.getElementById("calc-price").value = estatePrice;
      }
      computeMortgage();
    }
  }

  function closeModal(overlay) {
    overlay.hidden = true;
    document.body.classList.remove("modal-open");
  }

  function initModals() {
    document.addEventListener("click", function (e) {
      var opener = e.target.closest("[data-open-modal]");
      if (opener) {
        openModal(opener.dataset.openModal, opener);
        return;
      }
      var closer = e.target.closest("[data-close-modal]");
      if (closer) {
        closeModal(closer.closest(".modal-overlay"));
        return;
      }
      if (e.target.classList.contains("modal-overlay")) {
        closeModal(e.target);
      }
    });

    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape") {
        document.querySelectorAll(".modal-overlay").forEach(function (overlay) {
          if (!overlay.hidden) closeModal(overlay);
        });
      }
    });
  }

  function openSheet(id) {
    closeSheet();
    var panel = document.getElementById(id);
    if (!panel) return;
    panel.classList.add("sheet-open");
    document.getElementById("sheet-backdrop").hidden = false;
    document.body.classList.add("sheet-locked");
  }

  function closeSheet() {
    document.querySelectorAll(".sheet-open").forEach(function (el) {
      el.classList.remove("sheet-open");
    });
    document.getElementById("sheet-backdrop").hidden = true;
    document.body.classList.remove("sheet-locked");
  }

  function initSheets() {
    document.addEventListener("click", function (e) {
      var opener = e.target.closest("[data-open-sheet]");
      if (opener) {
        openSheet(opener.dataset.openSheet);
        return;
      }
      if (e.target.closest("[data-close-sheet]")) {
        closeSheet();
        return;
      }
      if (e.target.id === "sheet-backdrop") {
        closeSheet();
      }
    });

    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape") closeSheet();
    });
  }

  function showStaleDataBanner() {
    var banner = document.getElementById("stale-data-banner");
    if (banner) banner.hidden = false;
  }

  function getCsrfCookie() {
    var match = document.cookie.match(/(?:^|;\s*)hd_csrf=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : "";
  }

  function updateAccountUI(sessionData) {
    var signinBtn = document.getElementById("account-signin-btn");
    var signedIn = document.getElementById("account-signed-in");
    var emailEl = document.getElementById("account-email");
    isLoggedIn = !!(sessionData && sessionData.loggedIn);
    if (isLoggedIn) {
      signinBtn.hidden = true;
      signedIn.hidden = false;
      emailEl.textContent = sessionData.email;
    } else {
      signinBtn.hidden = false;
      signedIn.hidden = true;
      state.bookmarkedOnly = false;
      document.getElementById("bookmarked-filter-btn").classList.remove("is-active");
    }
    fetchBookmarks();
  }

  function fetchBookmarks() {
    if (!isLoggedIn) {
      bookmarkedIds = new Set();
      updateSavedCount();
      render();
      return;
    }
    fetch("api/bookmarks.php")
      .then(function (r) { return r.json(); })
      .then(function (data) {
        bookmarkedIds = new Set(data.estateIds || []);
        updateSavedCount();
        render();
      })
      .catch(function () {});
  }

  function updateSavedCount() {
    var badge = document.getElementById("saved-count");
    if (!badge) return;
    badge.hidden = bookmarkedIds.size === 0;
    badge.textContent = bookmarkedIds.size;
  }

  function updateBookmarkButtonEl(button, bookmarked) {
    if (!button) return;
    button.classList.toggle("is-bookmarked", bookmarked);
    if (button.classList.contains("popup-bookmark-btn")) {
      button.textContent = bookmarked ? "★ Saved" : "☆ Save";
    } else {
      button.textContent = bookmarked ? "★" : "☆";
    }
    button.setAttribute("aria-label", bookmarked ? "Remove bookmark" : "Bookmark this estate");
  }

  function toggleBookmark(estateId, button) {
    var wasBookmarked = bookmarkedIds.has(estateId);
    var willBeBookmarked = !wasBookmarked;

    if (willBeBookmarked) bookmarkedIds.add(estateId); else bookmarkedIds.delete(estateId);
    updateBookmarkButtonEl(button, willBeBookmarked);
    updateSavedCount();
    if (state.bookmarkedOnly) render();

    var opts = { headers: { "X-CSRF-Token": getCsrfCookie() } };
    var url;
    if (willBeBookmarked) {
      opts.method = "POST";
      opts.headers["Content-Type"] = "application/json";
      opts.body = JSON.stringify({ estateId: estateId });
      url = "api/bookmarks.php";
    } else {
      opts.method = "DELETE";
      url = "api/bookmarks.php?estateId=" + encodeURIComponent(estateId);
    }

    fetch(url, opts).then(function (r) {
      if (!r.ok) throw new Error("bookmark request failed");
    }).catch(function () {
      if (willBeBookmarked) bookmarkedIds.delete(estateId); else bookmarkedIds.add(estateId);
      updateBookmarkButtonEl(button, wasBookmarked);
      updateSavedCount();
      if (state.bookmarkedOnly) render();
    });
  }

  function initBookmarks() {
    document.addEventListener("click", function (e) {
      var btn = e.target.closest("[data-bookmark-id]");
      if (!btn) return;
      e.preventDefault();
      e.stopPropagation();
      if (!isLoggedIn) {
        openModal("modal-login");
        return;
      }
      toggleBookmark(btn.dataset.bookmarkId, btn);
    });

    document.getElementById("bookmarked-filter-btn").addEventListener("click", function () {
      state.bookmarkedOnly = !state.bookmarkedOnly;
      this.classList.toggle("is-active", state.bookmarkedOnly);
      render();
    });

    // Popups are bound to markers once at load time — refresh content on
    // every open so the bookmark star reflects the current state rather
    // than whatever it was when the marker was first created.
    map.on("popupopen", function (e) {
      var marker = e.popup._source;
      if (marker && marker.estate) {
        e.popup.setContent(popupHtml(marker.estate));
      }
    });
  }

  function initSession() {
    fetch("api/session.php")
      .then(function (r) { return r.json(); })
      .then(updateAccountUI)
      .catch(function () {});
  }

  function initLoginForm() {
    var form = document.getElementById("login-form");
    form.addEventListener("submit", function (e) {
      e.preventDefault();
      var email = document.getElementById("login-email").value.trim();
      var status = document.getElementById("login-status");
      var submitBtn = document.getElementById("login-submit");

      if (turnstilePending("login-turnstile")) {
        status.hidden = false;
        status.textContent = "Please complete the check above.";
        return;
      }

      submitBtn.disabled = true;
      fetch("api/auth.php?action=request", {
        method: "POST",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": getCsrfCookie() },
        body: JSON.stringify({
          email: email,
          redirectTo: window.location.pathname,
          turnstileToken: turnstileToken("login-turnstile")
        })
      })
        .then(function () {
          status.hidden = false;
          status.textContent = "If " + email + " can receive email, a sign-in link is on its way. It expires in 15 minutes. We send at most one link per address each day.";
        })
        .catch(function () {
          status.hidden = false;
          status.textContent = "Something went wrong — try again.";
        })
        .then(function () {
          resetTurnstile("login-turnstile");
          submitBtn.disabled = false;
        });
    });
  }

  function initLogout() {
    document.getElementById("account-signout-btn").addEventListener("click", function () {
      // Refresh the CSRF cookie first, same as the magic-link confirm page
      // does before its own CSRF-protected POST — otherwise a stale/missing
      // hd_csrf cookie makes this 403 silently, and the optimistic UI
      // update below used to fire regardless, making it look like logout
      // worked when the session was never actually revoked server-side.
      fetch("api/session.php")
        .then(function () {
          return fetch("api/auth.php?action=logout", {
            method: "POST",
            headers: { "X-CSRF-Token": getCsrfCookie() }
          });
        })
        .then(function (r) {
          if (!r.ok) throw new Error("logout failed");
          updateAccountUI({ loggedIn: false });
        })
        .catch(function () {
          initSession();
        });
    });
  }

  function initApp(estates) {
    ESTATES = estates;

    ESTATES.forEach(function (estate) {
      var marker = L.marker([estate.lat, estate.lng], { icon: makeIcon(estate, false) });
      marker.estate = estate;
      marker.bindPopup(popupHtml(estate));
      marker.on("click", function () {
        selectEstate(estate.id, false);
      });
      markers[estate.id] = marker;
    });

    Object.keys(markers).forEach(function (id) { markers[id].addTo(map); });
    var bounds = L.latLngBounds(ESTATES.map(function (e) { return [e.lat, e.lng]; }));
    map.fitBounds(bounds, { padding: [30, 30] });

    document.getElementById("count-all").textContent = ESTATES.length;

    populateStateSelect();
    populateAreaSelect();
    initAreaSelect();
    initSearchInput();
    initChipGroup("[data-filter-status]", function (chip) { state.status = chip.dataset.filterStatus; });
    initChipGroup("[data-filter-type]", function (chip) { state.type = chip.dataset.filterType; });
    initViewToggle();
    initCalculator();
    initModals();
    initInfraControls();
    initSheets();
    initSession();
    initLoginForm();
    initLogout();
    initBookmarks();
    initLeadForm();
    render();

    // "/estates#estate=<id>" comes from the estate page's "See this estate on the
    // map" link (old "/?estate=<id>" links now 301 to /estate/<id> on the
    // server, but are still honoured here if they ever reach the page).
    var hashMatch = window.location.hash.match(/^#estate=([^&]+)/);
    var deepLinkId = new URLSearchParams(window.location.search).get("estate");
    if (hashMatch) {
      try { deepLinkId = decodeURIComponent(hashMatch[1]); } catch (e) {}
    }
    if (deepLinkId && markers[deepLinkId]) {
      selectEstate(deepLinkId, true);
    }
  }

  // Estates now live in Postgres (see db/migrations/0001_init.sql) instead
  // of the old static data.js — fetched once per page load rather than
  // bundled at deploy time, so approved developer submissions or admin
  // edits go live without a git commit/deploy. Falls back to the last
  // successful response (cached in localStorage) if the API is ever
  // unreachable, rather than a blank map.
  fetch("api/estates.php")
    .then(function (r) {
      if (!r.ok) throw new Error("HTTP " + r.status);
      return r.json();
    })
    .then(function (data) {
      try { localStorage.setItem("hd_estates_cache", JSON.stringify(data)); } catch (e) {}
      initApp(data);
    })
    .catch(function (err) {
      console.error("Failed to load estates from API:", err);
      var cached = null;
      try { cached = localStorage.getItem("hd_estates_cache"); } catch (e) {}
      if (cached) {
        showStaleDataBanner();
        initApp(JSON.parse(cached));
      } else {
        document.getElementById("sidebar-count").textContent = "Unable to load data";
      }
    });
})();
