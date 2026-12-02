/**
 * Realm population browser — Alliance / Horde first, clean empty states.
 */
(function () {
  var root = document.getElementById("ba-pop");
  if (!root) return;
  var api = root.getAttribute("data-api") || "";
  var crestA = root.getAttribute("data-crest-a") || "";
  var crestH = root.getAttribute("data-crest-h") || "";
  var gameEl = document.getElementById("ba-pop-game");
  var regionEl = document.getElementById("ba-pop-region");
  var statusEl = document.getElementById("ba-pop-status");
  var noteEl = document.getElementById("ba-pop-note");
  var listEl = document.getElementById("ba-pop-list");
  var summaryEl = document.getElementById("ba-pop-summary");
  var emptyEl = document.getElementById("ba-pop-empty");
  var emptyTitle = document.getElementById("ba-pop-empty-title");
  var emptyCopy = document.getElementById("ba-pop-empty-copy");
  var totalEl = document.getElementById("ba-pop-total");
  var allianceEl = document.getElementById("ba-pop-alliance");
  var hordeEl = document.getElementById("ba-pop-horde");
  var weekEl = document.getElementById("ba-pop-week");
  var pctA = document.getElementById("ba-pop-pct-a");
  var pctH = document.getElementById("ba-pop-pct-h");
  var barA = document.getElementById("ba-pop-bar-a");
  var barH = document.getElementById("ba-pop-bar-h");
  var gameNameEl = document.getElementById("ba-pop-game-name");
  var abort = null;
  var reqId = 0;
  var cache = Object.create(null);

  function fmt(n) {
    return Number(n || 0).toLocaleString();
  }

  function cacheKey() {
    return (gameEl.value || "") + "|" + (regionEl.value || "");
  }

  function selectedGameLabel() {
    if (!gameEl) return "";
    var opt = gameEl.options[gameEl.selectedIndex];
    return (opt && (opt.getAttribute("data-label") || opt.textContent)) || gameEl.value;
  }

  function syncGameName() {
    if (gameNameEl) gameNameEl.textContent = selectedGameLabel();
  }

  function escapeHtml(s) {
    return String(s)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function activeServers(g) {
    if (!g) return [];
    var raw =
      Array.isArray(g.servers) && g.servers.length
        ? g.servers
        : Array.isArray(g.realms)
          ? g.realms
          : [];
    return raw.filter(function (r) {
      return Number(r && r.total ? r.total : 0) > 0;
    });
  }

  function groupTotals(g) {
    var servers = activeServers(g);
    var totals = g && g.totals ? g.totals : null;
    var alliance =
      totals && totals.alliance != null
        ? Number(totals.alliance)
        : Number(g.alliance || 0);
    var horde =
      totals && totals.horde != null ? Number(totals.horde) : Number(g.horde || 0);
    var total =
      totals && totals.total != null
        ? Number(totals.total)
        : Number(g.total || alliance + horde);
    if (!servers.length) {
      return { alliance: 0, horde: 0, total: 0 };
    }
    // Prefer sum of active realms so empty stubs never inflate / flatten the UI.
    var sumA = 0;
    var sumH = 0;
    var sumT = 0;
    servers.forEach(function (r) {
      sumA += Number(r.alliance || 0);
      sumH += Number(r.horde || 0);
      sumT += Number(r.total || 0);
    });
    if (sumT > 0) {
      return { alliance: sumA, horde: sumH, total: sumT };
    }
    return { alliance: alliance, horde: horde, total: total };
  }

  function factionBar(a, h, t) {
    var ap = t > 0 ? (100 * a) / t : 50;
    var hp = t > 0 ? (100 * h) / t : 50;
    return (
      '<div class="PopFaction" title="Alliance ' +
      ap.toFixed(1) +
      "% / Horde " +
      hp.toFixed(1) +
      '%">' +
      '<span class="PopFaction-a" style="width:' +
      ap +
      '%"></span>' +
      '<span class="PopFaction-h" style="width:' +
      hp +
      '%"></span>' +
      "</div>"
    );
  }

  function relativeTime(iso) {
    if (!iso) return null;
    var ts = Date.parse(iso);
    if (!ts) return null;
    var sec = Math.max(0, Math.round((Date.now() - ts) / 1000));
    if (sec < 60) return "Updated just now";
    if (sec < 3600) return "Updated " + Math.floor(sec / 60) + "m ago";
    if (sec < 86400) return "Updated " + Math.floor(sec / 3600) + "h ago";
    return "Updated " + Math.floor(sec / 86400) + "d ago";
  }

  function publicNote(data) {
    if (!data) return null;
    var n = (data.notice || "").toString();
    if (!n) return null;
    if (
      /could not|returning errors|not configured|try again|no realms|http 500|unavailable|temporarily/i.test(
        n
      )
    ) {
      if (/forever/i.test(n)) return "Forever has no public population ladders to collect from.";
      if (/classic era|era’s|era'/i.test(n))
        return "Classic Era population is temporarily unavailable.";
      if (/could not reach|try again/i.test(n))
        return "Population is temporarily unavailable. Try again shortly.";
      if (/not configured/i.test(n)) return "Population is temporarily unavailable.";
      return "No population data for this filter right now.";
    }
    return n;
  }

  function showEmpty(title, copy) {
    if (summaryEl) summaryEl.hidden = true;
    if (listEl) listEl.innerHTML = "";
    if (emptyEl) emptyEl.hidden = false;
    if (emptyTitle) emptyTitle.textContent = title || "No population data";
    if (emptyCopy) emptyCopy.textContent = copy || "Try another client or region.";
  }

  function hideEmpty() {
    if (emptyEl) emptyEl.hidden = true;
  }

  function renderRealmRow(r, rank) {
    var a = Number(r.alliance || 0);
    var h = Number(r.horde || 0);
    var t = Number(r.total || 0);
    var row = document.createElement("div");
    row.className = "PopRealm";
    row.style.setProperty("--pop-i", String(rank));
    row.innerHTML =
      '<span class="PopRealm-rank">' +
      (rank + 1) +
      "</span>" +
      '<span class="PopRealm-name">' +
      escapeHtml(r.name || "") +
      "</span>" +
      '<span class="PopRealm-total">' +
      fmt(t) +
      "</span>" +
      factionBar(a, h, t) +
      '<span class="PopRealm-split">' +
      '<span class="PopRealm-pill is-a" title="Alliance">' +
      (crestA
        ? '<img class="PopRealm-mini" src="' +
          escapeHtml(crestA) +
          '" alt="" width="14" height="18" loading="lazy">'
        : "") +
      "<b>" +
      fmt(a) +
      "</b></span>" +
      '<span class="PopRealm-pill is-h" title="Horde">' +
      (crestH
        ? '<img class="PopRealm-mini" src="' +
          escapeHtml(crestH) +
          '" alt="" width="14" height="18" loading="lazy">'
        : "") +
      "<b>" +
      fmt(h) +
      "</b></span></span>";
    return row;
  }

  function renderGroup(g, index) {
    var section = document.createElement("section");
    section.className = "PopGroup";
    section.style.setProperty("--pop-i", String(index));
    var t = groupTotals(g);
    var servers = activeServers(g);
    var ap = t.total > 0 ? Math.round((100 * t.alliance) / t.total) : 0;
    var hp = t.total > 0 ? Math.round((100 * t.horde) / t.total) : 0;
    var head = document.createElement("header");
    head.className = "PopGroup-head";
    head.innerHTML =
      '<div class="PopGroup-title">' +
      "<strong>" +
      escapeHtml(g.name || "Realms") +
      "</strong>" +
      '<span class="PopGroup-meta">' +
      escapeHtml(servers.length + (servers.length === 1 ? " realm" : " realms")) +
      " · " +
      '<span class="is-a">A ' +
      ap +
      "%</span> / " +
      '<span class="is-h">H ' +
      hp +
      "%</span></span></div>" +
      '<div class="PopGroup-side">' +
      '<div class="PopGroup-count">' +
      fmt(t.total) +
      "</div>" +
      '<div class="PopGroup-factions">' +
      '<span class="PopGroup-pill is-a">' +
      (crestA
        ? '<img src="' + escapeHtml(crestA) + '" alt="" width="16" height="20" loading="lazy">'
        : "") +
      "<b>" +
      fmt(t.alliance) +
      "</b></span>" +
      '<span class="PopGroup-pill is-h">' +
      (crestH
        ? '<img src="' + escapeHtml(crestH) + '" alt="" width="16" height="20" loading="lazy">'
        : "") +
      "<b>" +
      fmt(t.horde) +
      "</b></span></div></div>" +
      factionBar(t.alliance, t.horde, t.total);
    section.appendChild(head);

    var table = document.createElement("div");
    table.className = "PopRealms";
    servers.forEach(function (r, i) {
      table.appendChild(renderRealmRow(r, i));
    });
    section.appendChild(table);
    return section;
  }

  function buildDisplayGroups(data) {
    var groups = (data && data.groups) || [];
    var usable = groups
      .map(function (g) {
        return {
          name: g.name,
          region: g.region,
          servers: activeServers(g),
        };
      })
      .filter(function (g) {
        return g.servers.length > 0;
      })
      .sort(function (a, b) {
        return groupTotals(b).total - groupTotals(a).total;
      });
    if (usable.length) return usable;

    var realms = ((data && data.realms) || []).filter(function (r) {
      return Number(r && r.total ? r.total : 0) > 0;
    });
    if (!realms.length) return [];

    var byRegion = {};
    realms.forEach(function (r) {
      var key = String((r && r.region) || "ALL").toUpperCase();
      if (!byRegion[key]) {
        byRegion[key] = {
          name: key,
          region: key,
          servers: [],
        };
      }
      byRegion[key].servers.push(r);
    });
    return Object.keys(byRegion)
      .sort()
      .map(function (k) {
        return byRegion[k];
      });
  }

  function syncSeg(kind, value) {
    var wrap = root.querySelector('[data-pop-seg="' + kind + '"]');
    if (!wrap) return;
    wrap.querySelectorAll(".PopSeg-btn").forEach(function (btn) {
      var on = btn.getAttribute("data-value") === value;
      btn.classList.toggle("is-on", on);
      btn.setAttribute("aria-checked", on ? "true" : "false");
    });
  }

  function setSelectValue(el, value) {
    if (!el) return false;
    if (el.value === value) return false;
    el.value = value;
    return true;
  }

  function syncHeaderGame(game) {
    document.querySelectorAll(".ha-nav-link[data-game]").forEach(function (x) {
      var on = x.getAttribute("data-game") === game;
      x.classList.toggle("is-on", on);
      if (x.hasAttribute("aria-selected")) {
        x.setAttribute("aria-selected", on ? "true" : "false");
      }
    });
    try {
      document.body.setAttribute("data-active-game", game);
      var u = new URL(window.location.href);
      u.searchParams.set("game", game);
      history.replaceState({}, "", u.pathname + u.search);
    } catch (e) {}
  }

  function setLoading(on, soft) {
    root.classList.toggle("is-loading", !!on);
    root.classList.toggle("is-softload", !!(on && soft));
  }

  function animateValue(el, next) {
    if (!el) return;
    el.classList.remove("is-pop");
    void el.offsetWidth;
    el.textContent = next;
    el.classList.add("is-pop");
  }

  function render(data) {
    if (!listEl) return;
    syncGameName();

    var note = publicNote(data);
    if (noteEl) {
      if (note) {
        noteEl.hidden = false;
        noteEl.textContent = note;
      } else {
        noteEl.hidden = true;
        noteEl.textContent = "";
      }
    }

    var totals = (data && data.totals) || {};
    var total = Number(totals.total || 0);
    var alliance = Number(totals.alliance || 0);
    var horde = Number(totals.horde || 0);
    var displayGroups = buildDisplayGroups(data);
    var hasData = !!(data && data.supported && total > 0 && displayGroups.length);

    if (!hasData) {
      animateValue(totalEl, "—");
      animateValue(allianceEl, "—");
      animateValue(hordeEl, "—");
      if (pctA) pctA.textContent = "—";
      if (pctH) pctH.textContent = "—";
      if (barA) barA.style.width = "50%";
      if (barH) barH.style.width = "50%";
      if (weekEl) weekEl.textContent = "";
      if (statusEl) statusEl.textContent = "";
      showEmpty(
        note || "No population data",
        gameEl && gameEl.value === "forever"
          ? "Forever isn’t on Blizzard/WCL ladders — try Era, MoP, Anniversary, or Midnight."
          : "Try another client or region."
      );
      return;
    }

    hideEmpty();
    if (summaryEl) summaryEl.hidden = false;

    animateValue(totalEl, fmt(total));
    animateValue(allianceEl, fmt(alliance));
    animateValue(hordeEl, fmt(horde));

    if (weekEl) {
      var when =
        relativeTime(data && data.as_of) ||
        (data && data.week != null ? "Season " + data.week : "");
      weekEl.textContent = when ? when + " · refreshes hourly" : "Refreshes hourly";
    }

    var splitBase = alliance + horde;
    var factionKnown = splitBase > 0;
    // Prefer A/H among known factions so unresolved WCL rows don't crush the bar to 0%.
    var ap = factionKnown ? (100 * alliance) / splitBase : 50;
    var hp = factionKnown ? (100 * horde) / splitBase : 50;
    if (pctA) pctA.textContent = factionKnown ? ap.toFixed(0) + "%" : "n/a";
    if (pctH) pctH.textContent = factionKnown ? hp.toFixed(0) + "%" : "n/a";
    if (summaryEl) summaryEl.classList.toggle("is-factionless", !factionKnown);
    if (barA && barH) {
      barA.style.width = factionKnown ? ap + "%" : "50%";
      barH.style.width = factionKnown ? hp + "%" : "50%";
    }

    listEl.innerHTML = "";
    var realmCount = 0;
    displayGroups.forEach(function (g) {
      realmCount += activeServers(g).length;
    });
    if (statusEl) {
      statusEl.textContent =
        fmt(realmCount) +
        (realmCount === 1 ? " active realm" : " active realms") +
        " · " +
        fmt(alliance) +
        " Alliance · " +
        fmt(horde) +
        " Horde";
    }

    displayGroups.forEach(function (g, i) {
      listEl.appendChild(renderGroup(g, i));
    });
  }

  function load(opts) {
    opts = opts || {};
    if (!api || !gameEl || !regionEl) return;
    var key = cacheKey();
    var cached = cache[key];
    var myReq = ++reqId;

    syncSeg("region", regionEl.value);
    syncGameName();

    if (cached) {
      render(cached);
      setLoading(true, true);
      if (statusEl) statusEl.textContent = "Refreshing…";
    } else {
      setLoading(true, false);
      if (statusEl) statusEl.textContent = "Loading…";
      if (listEl && !opts.keepList) listEl.innerHTML = "";
      if (summaryEl) summaryEl.hidden = true;
      hideEmpty();
      if (noteEl) {
        noteEl.hidden = true;
        noteEl.textContent = "";
      }
    }

    if (abort) abort.abort();
    abort = new AbortController();
    var url =
      api +
      "?game=" +
      encodeURIComponent(gameEl.value) +
      "&region=" +
      encodeURIComponent(regionEl.value);

    fetch(url, { signal: abort.signal, headers: { Accept: "application/json" } })
      .then(function (r) {
        if (!r.ok) {
          throw new Error("HTTP " + r.status);
        }
        return r.json();
      })
      .then(function (data) {
        if (myReq !== reqId) return;
        cache[key] = data;
        setLoading(false, false);
        render(data);
      })
      .catch(function (err) {
        if (err && err.name === "AbortError") return;
        if (myReq !== reqId) return;
        setLoading(false, false);
        if (cached) {
          if (statusEl) statusEl.textContent = "Showing last loaded data.";
          return;
        }
        if (statusEl) statusEl.textContent = "";
        if (noteEl) {
          noteEl.hidden = false;
          noteEl.textContent = "Population is temporarily unavailable.";
        }
        showEmpty(
          "Couldn’t load population",
          "The feed didn’t respond — try again in a moment."
        );
      });
  }

  function wireSeg(kind, selectEl) {
    var wrap = root.querySelector('[data-pop-seg="' + kind + '"]');
    if (!wrap || !selectEl) return;
    wrap.querySelectorAll(".PopSeg-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var value = btn.getAttribute("data-value") || "";
        if (!value || selectEl.value === value) return;
        setSelectValue(selectEl, value);
        syncSeg(kind, value);
        load({ keepList: true });
      });
    });
  }

  wireSeg("region", regionEl);

  document.querySelectorAll(".ha-nav-link[data-game]").forEach(function (a) {
    a.addEventListener("click", function (ev) {
      var g = a.getAttribute("data-game");
      if (!g || !gameEl) return;
      if (a.classList.contains("is-soon") || a.getAttribute("data-has-live-pop") === "0") {
        ev.preventDefault();
        return;
      }
      if (a.getAttribute("href") && a.getAttribute("href").indexOf("/pop") !== -1) {
        ev.preventDefault();
        if (
          ![].some.call(gameEl.options, function (o) {
            return o.value === g;
          })
        ) {
          return;
        }
        if (gameEl.value === g) return;
        gameEl.value = g;
        syncHeaderGame(g);
        syncGameName();
        load({ keepList: true });
      }
    });
  });

  load();
})();
