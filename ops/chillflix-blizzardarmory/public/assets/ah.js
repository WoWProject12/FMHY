/**
 * Auction House page — realms, houses, item search.
 */
(function () {
  var root = document.getElementById("ba-ah");
  if (!root) return;

  var form = document.getElementById("ba-ah-form");
  var gameEl = document.getElementById("ba-ah-game");
  var regionEl = document.getElementById("ba-ah-region");
  var realmEl = document.getElementById("ba-ah-realm");
  var houseWrap = document.getElementById("ba-ah-house-wrap");
  var houseEl = document.getElementById("ba-ah-house");
  var qEl = document.getElementById("ba-ah-q");
  var modeWrap = document.getElementById("ba-ah-mode-wrap");
  var modeInput = document.getElementById("ba-ah-mode");
  var statusEl = document.getElementById("ba-ah-status");
  var table = document.getElementById("ba-ah-table");
  var body = document.getElementById("ba-ah-body");
  var submitBtn = document.getElementById("ba-ah-submit");

  var apiRealms = root.getAttribute("data-api-realms") || "";
  var apiHouses = root.getAttribute("data-api-houses") || "";
  var apiSearch = root.getAttribute("data-api-search") || "";
  var realmAbort = null;
  var searchAbort = null;
  var searchTimer = null;

  function setStatus(text) {
    if (statusEl) statusEl.textContent = text || "";
  }

  function currentMode() {
    return modeInput && modeInput.value === "commodities" ? "commodities" : "auctions";
  }

  function syncModeUi() {
    var game = gameEl ? gameEl.value : "retail";
    var retail = game === "retail";
    if (modeWrap) modeWrap.hidden = !retail;
    if (!retail && modeInput) modeInput.value = "auctions";
    var mode = currentMode();
    root.querySelectorAll(".AhMode-btn").forEach(function (btn) {
      btn.classList.toggle("is-on", btn.getAttribute("data-mode") === mode);
    });
    if (realmEl) {
      realmEl.disabled = mode === "commodities";
    }
    if (houseWrap && mode === "commodities") {
      houseWrap.hidden = true;
    }
  }

  function fillRealms(rows) {
    if (!realmEl) return;
    realmEl.innerHTML = "";
    if (!rows || !rows.length) {
      var empty = document.createElement("option");
      empty.value = "";
      empty.textContent = "No connected realms";
      realmEl.appendChild(empty);
      realmEl.disabled = true;
      return;
    }
    var ph = document.createElement("option");
    ph.value = "";
    ph.textContent = "Select realm…";
    realmEl.appendChild(ph);
    rows.forEach(function (row) {
      var opt = document.createElement("option");
      opt.value = String(row.id);
      opt.textContent = row.label;
      realmEl.appendChild(opt);
    });
    realmEl.disabled = currentMode() === "commodities";
  }

  function loadRealms() {
    if (!apiRealms || !gameEl || !regionEl) return;
    if (realmAbort) realmAbort.abort();
    realmAbort = new AbortController();
    realmEl.disabled = true;
    realmEl.innerHTML = "";
    var loading = document.createElement("option");
    loading.value = "";
    loading.textContent = "Loading realms…";
    realmEl.appendChild(loading);
    if (houseWrap) houseWrap.hidden = true;
    setStatus("Loading connected realms…");

    var url =
      apiRealms +
      "?game=" +
      encodeURIComponent(gameEl.value) +
      "&region=" +
      encodeURIComponent(regionEl.value);
    fetch(url, { signal: realmAbort.signal, headers: { Accept: "application/json" } })
      .then(function (r) {
        return r.json();
      })
      .then(function (data) {
        fillRealms((data && data.realms) || []);
        setStatus("Pick a realm, then search an item (or leave blank to browse).");
        syncModeUi();
      })
      .catch(function (err) {
        if (err && err.name === "AbortError") return;
        fillRealms([]);
        setStatus("Could not load realms.");
      });
  }

  function loadHouses() {
    if (!apiHouses || !realmEl || !realmEl.value) {
      if (houseWrap) houseWrap.hidden = true;
      return;
    }
    var url =
      apiHouses +
      "?game=" +
      encodeURIComponent(gameEl.value) +
      "&region=" +
      encodeURIComponent(regionEl.value) +
      "&cr=" +
      encodeURIComponent(realmEl.value);
    fetch(url, { headers: { Accept: "application/json" } })
      .then(function (r) {
        return r.json();
      })
      .then(function (data) {
        var houses = (data && data.houses) || [];
        var multi = !!(data && data.multi);
        if (!houseEl || !houseWrap) return;
        houseEl.innerHTML = "";
        if (!multi || houses.length <= 1) {
          houseWrap.hidden = true;
          if (houses[0]) {
            var opt = document.createElement("option");
            opt.value = String(houses[0].id || "");
            opt.textContent = houses[0].name || "Auction House";
            houseEl.appendChild(opt);
          }
          return;
        }
        houses.forEach(function (h) {
          var opt = document.createElement("option");
          opt.value = String(h.id);
          opt.textContent = h.name;
          houseEl.appendChild(opt);
        });
        houseWrap.hidden = false;
      })
      .catch(function () {
        if (houseWrap) houseWrap.hidden = true;
      });
  }

  function renderRows(rows) {
    if (!body || !table) return;
    body.innerHTML = "";
    if (!rows || !rows.length) {
      table.hidden = true;
      return;
    }
    table.hidden = false;
    rows.forEach(function (row) {
      var tr = document.createElement("tr");
      if (!row.on_ah) tr.className = "is-missing";

      var itemTd = document.createElement("td");
      itemTd.className = "AhItem";
      if (row.icon_url) {
        var img = document.createElement("img");
        img.src = row.icon_url;
        img.alt = "";
        img.width = 36;
        img.height = 36;
        img.loading = "lazy";
        itemTd.appendChild(img);
      }
      var meta = document.createElement("div");
      var name = document.createElement("div");
      name.className = "AhItem-name " + (row.quality_class || "q1");
      name.textContent = row.name || "Item #" + row.item_id;
      meta.appendChild(name);
      var idLine = document.createElement("div");
      idLine.className = "AhItem-id";
      idLine.textContent = "#" + row.item_id + (row.on_ah ? "" : " · not on AH");
      meta.appendChild(idLine);
      itemTd.appendChild(meta);
      tr.appendChild(itemTd);

      ["quantity", "auctions"].forEach(function (key) {
        var td = document.createElement("td");
        td.textContent = row.on_ah ? String(row[key] || 0) : "—";
        tr.appendChild(td);
      });

      var buy = document.createElement("td");
      buy.className = "AhMoney";
      buy.textContent = row.min_buyout_text || "—";
      tr.appendChild(buy);

      var unit = document.createElement("td");
      unit.className = "AhMoney";
      unit.textContent = row.min_unit_text || "—";
      tr.appendChild(unit);

      body.appendChild(tr);
    });
  }

  function runSearch() {
    if (!apiSearch) return;
    if (searchAbort) searchAbort.abort();
    searchAbort = new AbortController();
    var mode = currentMode();
    if (mode === "auctions" && (!realmEl || !realmEl.value)) {
      setStatus("Pick a connected realm first.");
      renderRows([]);
      return;
    }
    if (submitBtn) submitBtn.disabled = true;
    setStatus("Loading auction data…");

    var url =
      apiSearch +
      "?game=" +
      encodeURIComponent(gameEl.value) +
      "&region=" +
      encodeURIComponent(regionEl.value) +
      "&mode=" +
      encodeURIComponent(mode) +
      "&q=" +
      encodeURIComponent(qEl ? qEl.value.trim() : "");
    if (mode === "auctions") {
      url += "&cr=" + encodeURIComponent(realmEl.value);
      if (houseEl && houseEl.value) {
        url += "&house=" + encodeURIComponent(houseEl.value);
      }
    }

    fetch(url, { signal: searchAbort.signal, headers: { Accept: "application/json" } })
      .then(function (r) {
        return r.json();
      })
      .then(function (data) {
        var results = (data && data.results) || [];
        renderRows(results);
        if (data && data.notice) {
          setStatus(data.notice);
        } else if (!results.length) {
          setStatus("No matching auctions.");
        } else {
          var bits = [];
          if (data.total_auctions) bits.push(data.total_auctions.toLocaleString() + " auctions");
          if (data.unique_items) bits.push(data.unique_items.toLocaleString() + " items");
          bits.push(results.length + " shown");
          setStatus(bits.join(" · "));
        }
      })
      .catch(function (err) {
        if (err && err.name === "AbortError") return;
        setStatus("Search failed.");
        renderRows([]);
      })
      .finally(function () {
        if (submitBtn) submitBtn.disabled = false;
      });
  }

  if (form) {
    form.addEventListener("submit", function (ev) {
      ev.preventDefault();
      runSearch();
    });
  }
  if (gameEl) {
    gameEl.addEventListener("change", function () {
      syncModeUi();
      loadRealms();
    });
  }
  if (regionEl) {
    regionEl.addEventListener("change", loadRealms);
  }
  if (realmEl) {
    realmEl.addEventListener("change", function () {
      loadHouses();
      if (realmEl.value) runSearch();
    });
  }
  if (houseEl) {
    houseEl.addEventListener("change", runSearch);
  }
  if (qEl) {
    qEl.addEventListener("input", function () {
      if (searchTimer) clearTimeout(searchTimer);
      searchTimer = setTimeout(function () {
        if (!realmEl.value && currentMode() !== "commodities") return;
        if (qEl.value.trim().length === 0 || qEl.value.trim().length >= 2 || /^\d+$/.test(qEl.value.trim())) {
          runSearch();
        }
      }, 350);
    });
  }
  root.querySelectorAll(".AhMode-btn").forEach(function (btn) {
    btn.addEventListener("click", function () {
      if (!modeInput) return;
      modeInput.value = btn.getAttribute("data-mode") || "auctions";
      syncModeUi();
      runSearch();
    });
  });

  // Home game tabs on AH page → change game select
  document.querySelectorAll(".ha-nav-link[data-game], .ha-dock a[data-game]").forEach(function (a) {
    a.addEventListener("click", function (ev) {
      var g = a.getAttribute("data-game");
      if (!g || !gameEl) return;
      var opt = Array.prototype.find.call(gameEl.options, function (o) {
        return o.value === g;
      });
      if (!opt) return; // Forever etc.
      ev.preventDefault();
      gameEl.value = g;
      document.querySelectorAll(".ha-nav-link, .ha-dock a[data-game]").forEach(function (x) {
        var on = x.getAttribute("data-game") === g;
        x.classList.toggle("is-on", on);
        if (x.hasAttribute("aria-selected")) x.setAttribute("aria-selected", on ? "true" : "false");
      });
      document.body.setAttribute("data-active-game", g);
      syncModeUi();
      loadRealms();
    });
  });

  syncModeUi();
  loadRealms();
})();
