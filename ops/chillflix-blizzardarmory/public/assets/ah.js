/**
 * In-game style Auction House — per-client skins, faction houses, coin money.
 */
(function () {
  var root = document.getElementById("ba-ah");
  if (!root) return;

  var form = document.getElementById("ba-ah-form");
  var gameEl = document.getElementById("ba-ah-game");
  var regionEl = document.getElementById("ba-ah-region");
  var realmEl = document.getElementById("ba-ah-realm");
  var realmWrap = document.getElementById("ba-ah-realm-wrap");
  var houseWrap = document.getElementById("ba-ah-house-wrap");
  var houseEl = document.getElementById("ba-ah-house");
  var factionEl = document.getElementById("ba-ah-faction");
  var qEl = document.getElementById("ba-ah-q");
  var qualityEl = document.getElementById("ba-ah-quality");
  var itemClassEl = document.getElementById("ba-ah-item-class");
  var itemSubclassEl = document.getElementById("ba-ah-item-subclass");
  var catsEl = document.getElementById("ba-ah-cats");
  var modeWrap = document.getElementById("ba-ah-mode-wrap");
  var modeInput = document.getElementById("ba-ah-mode");
  var statusEl = document.getElementById("ba-ah-status");
  var metaEl = document.getElementById("ba-ah-meta");
  var listEl = document.getElementById("ba-ah-list");
  var emptyEl = document.getElementById("ba-ah-empty");
  var emptyTitle = document.getElementById("ba-ah-empty-title");
  var emptyBody = document.getElementById("ba-ah-empty-body");
  var submitBtn = document.getElementById("ba-ah-submit");
  var resetBtn = document.getElementById("ba-ah-reset");
  var titleEl = document.getElementById("ba-ah-title");
  var subEl = document.getElementById("ba-ah-sub");
  var hintEl = document.getElementById("ba-ah-client-hint");
  var detail = document.getElementById("ba-ah-detail");
  var detailIcon = document.getElementById("ba-ah-detail-icon");
  var detailName = document.getElementById("ba-ah-detail-name");
  var detailSub = document.getElementById("ba-ah-detail-sub");
  var detailStats = document.getElementById("ba-ah-detail-stats");
  var detailSamples = document.getElementById("ba-ah-detail-samples");
  var commoditiesTab = document.getElementById("ba-ah-tab-commodities");
  var browseTab = document.getElementById("ba-ah-tab-browse");

  var apiRealms = root.getAttribute("data-api-realms") || "";
  var apiHouses = root.getAttribute("data-api-houses") || "";
  var apiSearch = root.getAttribute("data-api-search") || "";
  var clients = [];
  try {
    clients = JSON.parse(root.getAttribute("data-clients") || "[]") || [];
  } catch (e) {
    clients = [];
  }

  var realmAbort = null;
  var searchAbort = null;
  var searchTimer = null;
  var lastResults = [];
  var selectedId = null;
  var housesCache = [];

  function clientFor(game) {
    for (var i = 0; i < clients.length; i++) {
      if (clients[i] && clients[i].id === game) return clients[i];
    }
    return {
      id: game,
      skin: game === "retail" ? "retail" : game === "mop" ? "mop" : "classic",
      title: "Auction House",
      subtitle: "",
      has_commodities: game === "retail",
      has_faction_houses: game === "classic" || game === "anniversary",
    };
  }

  function setStatus(text) {
    if (statusEl) statusEl.textContent = text || "";
  }

  function currentMode() {
    return modeInput && modeInput.value === "commodities" ? "commodities" : "auctions";
  }

  function moneyHtml(parts) {
    if (!parts) return '<span class="AhMoney is-empty">—</span>';
    var html = '<span class="AhMoney">';
    if (parts.gold > 0) {
      html +=
        '<span class="AhCoin AhCoin--gold"><b>' +
        Number(parts.gold).toLocaleString() +
        '</b><i></i></span>';
    }
    if (parts.silver > 0 || parts.gold > 0) {
      html +=
        '<span class="AhCoin AhCoin--silver"><b>' +
        parts.silver +
        '</b><i></i></span>';
    }
    html +=
      '<span class="AhCoin AhCoin--copper"><b>' +
      parts.copper +
      '</b><i></i></span></span>';
    return html;
  }

  function currentItemClass() {
    return itemClassEl ? String(itemClassEl.value || "").trim() : "";
  }

  function currentItemSubclass() {
    return itemSubclassEl ? String(itemSubclassEl.value || "").trim() : "";
  }

  function syncCatUi() {
    if (!catsEl) return;
    var wantClass = currentItemClass();
    var wantSub = currentItemSubclass();
    catsEl.querySelectorAll(".AhCat").forEach(function (cat) {
      var plate = cat.querySelector(".AhCat-plate");
      var subs = cat.querySelector(".AhCat-subs");
      var catClass = plate ? plate.getAttribute("data-item-class") || "" : "";
      var isClass = wantClass !== "" && catClass === wantClass;
      var open = cat.classList.contains("is-open") || (isClass && wantSub !== "");
      if (isClass && wantSub === "") open = true;
      cat.classList.toggle("is-open", open);
      cat.classList.toggle("is-active", isClass && wantSub === "");
      if (plate) {
        plate.setAttribute("aria-expanded", open ? "true" : "false");
        plate.classList.toggle("is-on", isClass && wantSub === "");
      }
      if (subs) subs.hidden = !open;
      cat.querySelectorAll(".AhCat-sub").forEach(function (btn) {
        var sub = btn.getAttribute("data-item-subclass") || "";
        btn.classList.toggle("is-on", isClass && wantSub !== "" && sub === wantSub);
      });
    });
  }

  function setCategory(itemClass, itemSubclass, opts) {
    opts = opts || {};
    if (itemClassEl) itemClassEl.value = itemClass || "";
    if (itemSubclassEl) itemSubclassEl.value = itemSubclass || "";
    if (itemClass) {
      catsEl &&
        catsEl.querySelectorAll(".AhCat").forEach(function (cat) {
          var plate = cat.querySelector(".AhCat-plate");
          var catClass = plate ? plate.getAttribute("data-item-class") || "" : "";
          cat.classList.toggle("is-open", catClass === itemClass);
        });
    }
    syncCatUi();
    if (!opts.silent) runSearch();
  }

  function applyClientSkin() {
    var game = gameEl ? gameEl.value : "retail";
    var client = clientFor(game);
    root.className =
      "AhPage AhPage--" +
      (client.skin || "classic") +
      (currentMode() === "commodities" ? " is-commodities" : "");
    root.setAttribute("data-game", game);
    if (titleEl) titleEl.textContent = "Browse Auctions";
    if (subEl) subEl.textContent = client.subtitle || "";
    if (modeWrap) modeWrap.hidden = !client.has_commodities;
    if (!client.has_commodities && modeInput) modeInput.value = "auctions";
    if (commoditiesTab) {
      commoditiesTab.hidden = !client.has_commodities;
      commoditiesTab.textContent = "Commodities";
    }
    if (hintEl) {
      if (client.has_faction_houses) {
        hintEl.textContent =
          "Classic-style faction houses. Alliance, Horde, and Blackwater each have their own book.";
      } else if (client.has_commodities) {
        hintEl.textContent =
          "Retail splits gear auctions per connected realm from region-wide commodities.";
      } else {
        hintEl.textContent =
          "MoP Classic uses one shared auction house per connected realm.";
      }
    }
    document.body.setAttribute("data-active-game", game);
    document.querySelectorAll(".ha-nav-link[data-game], .ha-dock a[data-game]").forEach(function (x) {
      var on = x.getAttribute("data-game") === game;
      x.classList.toggle("is-on", on);
      if (x.hasAttribute("aria-selected")) x.setAttribute("aria-selected", on ? "true" : "false");
    });
    syncModeUi();
  }

  function syncModeUi() {
    var mode = currentMode();
    root.classList.toggle("is-commodities", mode === "commodities");
    root.querySelectorAll(".AhMode-btn").forEach(function (btn) {
      btn.classList.toggle("is-on", btn.getAttribute("data-mode") === mode);
    });
    if (realmEl) realmEl.disabled = mode === "commodities" || realmEl.options.length <= 1;
    if (realmWrap) realmWrap.classList.toggle("is-disabled", mode === "commodities");
    if (mode === "commodities") {
      if (houseWrap) houseWrap.hidden = true;
      if (factionEl) factionEl.hidden = true;
    }
    if (commoditiesTab) {
      commoditiesTab.classList.toggle("is-on", mode === "commodities");
      commoditiesTab.setAttribute("aria-selected", mode === "commodities" ? "true" : "false");
    }
    if (browseTab) {
      browseTab.classList.toggle("is-on", mode !== "commodities");
      browseTab.setAttribute("aria-selected", mode !== "commodities" ? "true" : "false");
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

  function houseFactionClass(name) {
    var n = (name || "").toLowerCase();
    if (n.indexOf("alliance") >= 0) return "is-alliance";
    if (n.indexOf("horde") >= 0) return "is-horde";
    return "is-neutral";
  }

  function renderFactionTabs(houses, multi) {
    if (!factionEl) return;
    factionEl.innerHTML = "";
    if (!multi || !houses || houses.length < 2) {
      factionEl.hidden = true;
      return;
    }
    factionEl.hidden = false;
    houses.forEach(function (h, idx) {
      var btn = document.createElement("button");
      btn.type = "button";
      btn.className = "AhFaction-btn " + houseFactionClass(h.name) + (idx === 0 ? " is-on" : "");
      btn.setAttribute("data-house", String(h.id));
      btn.textContent = h.name.replace(/ Auction House$/i, "");
      btn.addEventListener("click", function () {
        factionEl.querySelectorAll(".AhFaction-btn").forEach(function (b) {
          b.classList.toggle("is-on", b === btn);
        });
        if (houseEl) houseEl.value = String(h.id);
        runSearch();
      });
      factionEl.appendChild(btn);
    });
  }

  function loadRealms() {
    if (!apiRealms || !gameEl || !regionEl) return;
    if (realmAbort) realmAbort.abort();
    realmAbort = new AbortController();
    applyClientSkin();
    realmEl.disabled = true;
    realmEl.innerHTML = "";
    var loading = document.createElement("option");
    loading.value = "";
    loading.textContent = "Loading realms…";
    realmEl.appendChild(loading);
    if (houseWrap) houseWrap.hidden = true;
    if (factionEl) factionEl.hidden = true;
    setStatus("Consulting the realm ledger…");
    showEmpty("Opening auction house", "Loading connected realms for this client.");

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
        var realms = (data && data.realms) || [];
        fillRealms(realms);
        syncModeUi();
        emptyRealmSkips = 0;
        if (realms.length && realmEl && !realmEl.value) {
          realmEl.selectedIndex = 1;
          setStatus("Loading auctions for " + (realms[0].label || "realm") + "…");
          return loadHouses().then(function () {
            runSearch();
          });
        }
        if (!realms.length) {
          showEmpty("Realm list failed", "Blizzard did not return connected realms for this region.");
          setStatus("Could not load realms.");
          return;
        }
        setStatus("Select a realm, then browse or search the auction book.");
      })
      .catch(function (err) {
        if (err && err.name === "AbortError") return;
        fillRealms([]);
        setStatus("Could not load realms.");
        showEmpty("Realm list failed", "Blizzard did not return connected realms for this region.");
      });
  }

  function loadHouses() {
    if (!apiHouses || !realmEl || !realmEl.value) {
      if (houseWrap) houseWrap.hidden = true;
      if (factionEl) factionEl.hidden = true;
      return Promise.resolve();
    }
    var url =
      apiHouses +
      "?game=" +
      encodeURIComponent(gameEl.value) +
      "&region=" +
      encodeURIComponent(regionEl.value) +
      "&cr=" +
      encodeURIComponent(realmEl.value);
    return fetch(url, { headers: { Accept: "application/json" } })
      .then(function (r) {
        return r.json();
      })
      .then(function (data) {
        housesCache = (data && data.houses) || [];
        var multi = !!(data && data.multi);
        if (!houseEl || !houseWrap) return;
        houseEl.innerHTML = "";
        housesCache.forEach(function (h) {
          var opt = document.createElement("option");
          opt.value = String(h.id);
          opt.textContent = h.name;
          houseEl.appendChild(opt);
        });
        houseWrap.hidden = true; // faction strip replaces dropdown for classic
        renderFactionTabs(housesCache, multi);
        if (!multi) {
          houseWrap.hidden = true;
        }
      })
      .catch(function () {
        housesCache = [];
        if (houseWrap) houseWrap.hidden = true;
        if (factionEl) factionEl.hidden = true;
      });
  }

  function showEmpty(title, body) {
    if (emptyEl) emptyEl.hidden = false;
    if (listEl) listEl.innerHTML = "";
    if (emptyTitle) emptyTitle.textContent = title || "No auctions";
    if (emptyBody) emptyBody.textContent = body || "";
    if (detail) detail.hidden = true;
  }

  function renderRows(rows) {
    lastResults = rows || [];
    if (!listEl) return;
    listEl.innerHTML = "";
    if (!rows || !rows.length) {
      showEmpty(
        "No matching auctions",
        "Try another search, rarity, realm, or house."
      );
      return;
    }
    if (emptyEl) emptyEl.hidden = true;
    rows.forEach(function (row, idx) {
      var btn = document.createElement("button");
      btn.type = "button";
      btn.className = "AhRow" + (row.on_ah ? "" : " is-missing");
      btn.setAttribute("role", "option");
      btn.setAttribute("data-id", String(row.item_id));
      if (selectedId === row.item_id) btn.classList.add("is-selected");

      var item = document.createElement("span");
      item.className = "AhCol AhCol--item";
      if (row.icon_url) {
        var img = document.createElement("img");
        img.src = row.icon_url;
        img.alt = "";
        img.width = 40;
        img.height = 40;
        img.loading = "lazy";
        item.appendChild(img);
      } else {
        var ph = document.createElement("span");
        ph.className = "AhIconPh";
        item.appendChild(ph);
      }
      var meta = document.createElement("span");
      meta.className = "AhItemMeta";
      var name = document.createElement("span");
      name.className = "AhItemName " + (row.quality_class || "q1");
      name.textContent = row.name || "Item #" + row.item_id;
      meta.appendChild(name);
      var sub = document.createElement("span");
      sub.className = "AhItemSub";
      var bits = [];
      if (row.item_subclass) bits.push(row.item_subclass);
      else if (row.item_class) bits.push(row.item_class);
      bits.push("#" + row.item_id);
      if (!row.on_ah) bits.push("not listed");
      sub.textContent = bits.join(" · ");
      meta.appendChild(sub);
      item.appendChild(meta);
      btn.appendChild(item);

      var lvl = document.createElement("span");
      lvl.className = "AhCol AhCol--lvl";
      lvl.textContent = row.level ? String(row.level) : "—";
      btn.appendChild(lvl);

      var qty = document.createElement("span");
      qty.className = "AhCol AhCol--qty";
      qty.textContent = row.on_ah ? String(row.quantity || 0) : "—";
      btn.appendChild(qty);

      var time = document.createElement("span");
      time.className = "AhCol AhCol--time";
      time.textContent = row.time_left_label || "—";
      btn.appendChild(time);

      var unit = document.createElement("span");
      unit.className = "AhCol AhCol--unit";
      unit.innerHTML = moneyHtml(row.min_unit_parts);
      btn.appendChild(unit);

      var buy = document.createElement("span");
      buy.className = "AhCol AhCol--buy";
      buy.innerHTML = moneyHtml(row.min_buyout_parts);
      btn.appendChild(buy);

      btn.addEventListener("click", function () {
        selectRow(row.item_id);
      });
      listEl.appendChild(btn);
      if (idx === 0 && selectedId == null) {
        selectedId = row.item_id;
      }
    });
    if (selectedId != null) selectRow(selectedId);
  }

  function selectRow(itemId) {
    selectedId = itemId;
    if (!listEl) return;
    listEl.querySelectorAll(".AhRow").forEach(function (row) {
      row.classList.toggle("is-selected", row.getAttribute("data-id") === String(itemId));
    });
    var found = null;
    for (var i = 0; i < lastResults.length; i++) {
      if (lastResults[i].item_id === itemId) {
        found = lastResults[i];
        break;
      }
    }
    if (!found || !detail) {
      if (detail) detail.hidden = true;
      return;
    }
    detail.hidden = false;
    if (detailIcon) {
      if (found.icon_url) {
        detailIcon.hidden = false;
        detailIcon.src = found.icon_url;
      } else {
        detailIcon.hidden = true;
      }
    }
    if (detailName) {
      detailName.className = "AhDetail-name " + (found.quality_class || "q1");
      detailName.textContent = found.name || "Item #" + found.item_id;
    }
    if (detailSub) {
      var bits = [];
      if (found.quality) bits.push(found.quality.charAt(0) + found.quality.slice(1).toLowerCase());
      if (found.item_class) bits.push(found.item_class);
      if (found.item_subclass) bits.push(found.item_subclass);
      if (found.level) bits.push("Item Level " + found.level);
      if (found.required_level) bits.push("Requires " + found.required_level);
      detailSub.textContent = bits.join(" · ");
    }
    if (detailStats) {
      detailStats.innerHTML =
        '<div><span>Listings</span><strong>' +
        (found.auctions || 0) +
        '</strong></div><div><span>Total qty</span><strong>' +
        (found.quantity || 0) +
        '</strong></div><div><span>Soonest</span><strong>' +
        (found.time_left_label || "—") +
        '</strong></div><div><span>Min unit</span>' +
        moneyHtml(found.min_unit_parts) +
        "</div>";
    }
    if (detailSamples) {
      detailSamples.innerHTML = "";
      var samples = found.samples || [];
      if (!samples.length) {
        detailSamples.innerHTML = '<p class="AhDetail-none">No listing breakdown for this item.</p>';
      } else {
        samples.forEach(function (s) {
          var row = document.createElement("div");
          row.className = "AhSample";
          row.innerHTML =
            '<span class="AhSample-qty">×' +
            (s.quantity || 1) +
            '</span><span class="AhSample-time">' +
            (s.time_left_label || "—") +
            '</span><span class="AhSample-money">' +
            moneyHtml(s.buyout_parts || s.unit_parts) +
            "</span>";
          detailSamples.appendChild(row);
        });
      }
    }
  }

  var emptyRealmSkips = 0;
  var autoPickingRealm = false;

  function tryNextPopulatedRealm() {
    if (!realmEl || realmEl.options.length < 3) return false;
    var idx = realmEl.selectedIndex;
    if (idx < 1) idx = 1;
    if (idx + 1 >= realmEl.options.length) return false;
    if (emptyRealmSkips >= 8) return false;
    emptyRealmSkips += 1;
    autoPickingRealm = true;
    realmEl.selectedIndex = idx + 1;
    var label = realmEl.options[realmEl.selectedIndex]
      ? realmEl.options[realmEl.selectedIndex].textContent
      : "next realm";
    setStatus("Empty book — trying " + label + "…");
    return loadHouses().then(function () {
      autoPickingRealm = false;
      runSearch();
    });
  }

  function runSearch() {
    if (!apiSearch) return;
    if (searchAbort) searchAbort.abort();
    searchAbort = new AbortController();
    var mode = currentMode();
    if (mode === "auctions" && (!realmEl || !realmEl.value)) {
      setStatus("Select a connected realm first.");
      showEmpty("Choose a realm", "The auction book opens after you pick a connected realm.");
      return;
    }
    if (submitBtn) submitBtn.disabled = true;
    setStatus("Scanning auction snapshots…");

    var qVal = qEl ? qEl.value.trim() : "";
    var url =
      apiSearch +
      "?game=" +
      encodeURIComponent(gameEl.value) +
      "&region=" +
      encodeURIComponent(regionEl.value) +
      "&mode=" +
      encodeURIComponent(mode) +
      "&q=" +
      encodeURIComponent(qVal) +
      "&quality=" +
      encodeURIComponent(qualityEl ? qualityEl.value : "") +
      "&item_class=" +
      encodeURIComponent(currentItemClass()) +
      "&item_subclass=" +
      encodeURIComponent(currentItemSubclass());
    if (mode === "auctions") {
      url += "&cr=" + encodeURIComponent(realmEl.value);
      if (houseEl && houseEl.value) url += "&house=" + encodeURIComponent(houseEl.value);
    }

    fetch(url, { signal: searchAbort.signal, headers: { Accept: "application/json" } })
      .then(function (r) {
        return r.json();
      })
      .then(function (data) {
        var results = (data && data.results) || [];
        var total = data && data.total_auctions ? Number(data.total_auctions) : 0;
        var gameId = gameEl ? gameEl.value : "retail";
        // MoP/Retail often alphabetize empty realms first — skip empty books on first open.
        var canAutoSkip =
          !autoPickingRealm &&
          mode === "auctions" &&
          !qVal &&
          !currentItemClass() &&
          data &&
          data.available &&
          total === 0 &&
          !results.length &&
          (gameId === "mop" || gameId === "retail");
        if (canAutoSkip) {
          var next = tryNextPopulatedRealm();
          if (next) return next;
        }
        if (total > 0) emptyRealmSkips = 0;
        selectedId = null;
        renderRows(results);
        if (metaEl) {
          if (data && (data.total_auctions || data.unique_items)) {
            metaEl.hidden = false;
            metaEl.textContent =
              Number(data.total_auctions || 0).toLocaleString() +
              " auctions · " +
              Number(data.unique_items || 0).toLocaleString() +
              " items";
          } else {
            metaEl.hidden = true;
          }
        }
        if (data && data.notice) {
          setStatus(data.notice);
          if (!results.length) {
            showEmpty(data.available ? "Empty auction book" : "No snapshot", data.notice);
          }
        } else if (!results.length) {
          if (data && data.available && total === 0) {
            setStatus("This connected realm has an empty auction book — try another realm.");
            showEmpty(
              "Empty auction book",
              "Blizzard returned no auctions for this realm. Pick another connected realm."
            );
          } else {
            setStatus("No matching auctions.");
          }
        } else {
          var catBit = currentItemSubclass() || currentItemClass();
          setStatus(
            results.length +
              " result" +
              (results.length === 1 ? "" : "s") +
              (qVal
                ? " for “" + qVal + "”"
                : catBit
                  ? " in " + catBit
                  : " on browse")
          );
        }
      })
      .catch(function (err) {
        if (err && err.name === "AbortError") return;
        setStatus("Search failed.");
        showEmpty("Search failed", "The auction snapshot could not be loaded.");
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
  if (resetBtn) {
    resetBtn.addEventListener("click", function () {
      if (qEl) qEl.value = "";
      if (qualityEl) qualityEl.value = "";
      selectedId = null;
      setCategory("", "", { silent: true });
      if (catsEl) {
        catsEl.querySelectorAll(".AhCat").forEach(function (cat) {
          cat.classList.remove("is-open");
        });
        syncCatUi();
      }
      runSearch();
    });
  }

  if (catsEl) {
    catsEl.addEventListener("click", function (ev) {
      var plate = ev.target.closest(".AhCat-plate");
      var sub = ev.target.closest(".AhCat-sub");
      if (sub) {
        ev.preventDefault();
        setCategory(
          sub.getAttribute("data-item-class") || "",
          sub.getAttribute("data-item-subclass") || ""
        );
        return;
      }
      if (!plate) return;
      ev.preventDefault();
      var cat = plate.closest(".AhCat");
      var itemClass = plate.getAttribute("data-item-class") || "";
      var already =
        currentItemClass() === itemClass && currentItemSubclass() === "";
      var wasOpen = cat && cat.classList.contains("is-open");
      if (catsEl) {
        catsEl.querySelectorAll(".AhCat").forEach(function (other) {
          if (other !== cat) other.classList.remove("is-open");
        });
      }
      if (already && wasOpen) {
        if (cat) cat.classList.remove("is-open");
        setCategory("", "");
        return;
      }
      if (cat) cat.classList.add("is-open");
      setCategory(itemClass, "");
    });
  }
  if (gameEl) {
    gameEl.addEventListener("change", function () {
      if (modeInput) modeInput.value = "auctions";
      loadRealms();
    });
  }
  if (regionEl) regionEl.addEventListener("change", loadRealms);
  if (realmEl) {
    realmEl.addEventListener("change", function () {
      loadHouses().then(function () {
        if (realmEl.value) runSearch();
      });
    });
  }
  if (houseEl) houseEl.addEventListener("change", runSearch);
  if (qualityEl) qualityEl.addEventListener("change", runSearch);
  if (qEl) {
    qEl.addEventListener("input", function () {
      if (searchTimer) clearTimeout(searchTimer);
      searchTimer = setTimeout(function () {
        if (!realmEl.value && currentMode() !== "commodities") return;
        var v = qEl.value.trim();
        if (v.length === 0 || v.length >= 2 || /^\d+$/.test(v)) runSearch();
      }, 320);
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
  if (commoditiesTab) {
    commoditiesTab.addEventListener("click", function () {
      if (!modeInput || commoditiesTab.hidden || commoditiesTab.disabled) return;
      modeInput.value = "commodities";
      syncModeUi();
      runSearch();
    });
  }
  if (browseTab) {
    browseTab.addEventListener("click", function () {
      if (!modeInput) return;
      modeInput.value = "auctions";
      syncModeUi();
      if (realmEl && realmEl.value) runSearch();
    });
  }

  /* Client tabs live in the site header (same as Armory). Unsupported clients
     navigate to Armory; supported ones reload /ah?game=… so each client stays
     its own framed AH skin. In-page sync is only for soft updates. */
  document.querySelectorAll(".ha-nav-link[data-game], .ha-dock a[data-game]").forEach(function (a) {
    a.addEventListener("click", function (ev) {
      var g = a.getAttribute("data-game");
      if (!g || !gameEl) return;
      var supports = a.getAttribute("data-supports-ah") === "1";
      if (!supports) return; // let navigation open Armory for Forever etc.
      // Soft switch when already on AH and the URL already matches this game.
      try {
        var dest = new URL(a.href, window.location.href);
        var samePath = dest.pathname === window.location.pathname;
        var destGame = dest.searchParams.get("game") || "";
        if (samePath && destGame === g && gameEl.value === g) {
          ev.preventDefault();
          return;
        }
        if (samePath && destGame === g) {
          ev.preventDefault();
          gameEl.value = g;
          if (modeInput) modeInput.value = "auctions";
          history.replaceState(null, "", dest.pathname + dest.search);
          loadRealms();
          return;
        }
      } catch (e) {}
      // Otherwise follow the header link (full navigation / page loader).
    });
  });

  applyClientSkin();
  syncCatUi();
  loadRealms();
})();
