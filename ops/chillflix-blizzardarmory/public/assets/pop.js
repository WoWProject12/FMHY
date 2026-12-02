/**
 * Realm population browser — fast toggles, clean player-facing stats.
 */
(function () {
  var root = document.getElementById("ba-pop");
  if (!root) return;
  var api = root.getAttribute("data-api") || "";
  var gameEl = document.getElementById("ba-pop-game");
  var regionEl = document.getElementById("ba-pop-region");
  var statusEl = document.getElementById("ba-pop-status");
  var noteEl = document.getElementById("ba-pop-note");
  var listEl = document.getElementById("ba-pop-list");
  var summaryEl = document.getElementById("ba-pop-summary");
  var barWrap = document.getElementById("ba-pop-bar");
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

  function escapeHtml(s) {
    return String(s)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function groupServers(g) {
    if (!g) return [];
    if (Array.isArray(g.servers) && g.servers.length) return g.servers;
    if (Array.isArray(g.realms) && g.realms.length) return g.realms;
    return [];
  }

  function groupTotals(g) {
    var servers = groupServers(g);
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
    if (!total && servers.length) {
      servers.forEach(function (r) {
        alliance += Number(r.alliance || 0);
        horde += Number(r.horde || 0);
        total += Number(r.total || 0);
      });
    }
    return { alliance: alliance, horde: horde, total: total };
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
    if (/could not|returning errors|not configured|try again|no realms|http 500|unavailable|temporarily/i.test(n)) {
      if (/forever/i.test(n)) return "Forever population is temporarily unavailable.";
      if (/classic era|era’s|era'/i.test(n)) return "Classic Era population is temporarily unavailable.";
      if (/could not reach|try again/i.test(n)) return "Population is temporarily unavailable. Try again shortly.";
      if (/not configured/i.test(n)) return "Population is temporarily unavailable.";
      return "No population data for this filter right now.";
    }
    return null;
  }

  function renderRealmRow(r, rank) {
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
      fmt(r.total) +
      "</span>" +
      factionBar(r.alliance || 0, r.horde || 0, r.total || 0) +
      '<span class="PopRealm-split">' +
      '<span class="is-a">' +
      fmt(r.alliance) +
      "</span>" +
      "<i>/</i>" +
      '<span class="is-h">' +
      fmt(r.horde) +
      "</span></span>";
    return row;
  }

  function renderGroup(g, index) {
    var section = document.createElement("section");
    section.className = "PopGroup";
    section.style.setProperty("--pop-i", String(index));
    var t = groupTotals(g);
    var servers = groupServers(g);
    var head = document.createElement("header");
    head.className = "PopGroup-head";
    head.innerHTML =
      '<div class="PopGroup-title">' +
      "<strong>" +
      escapeHtml(g.name || "Realms") +
      "</strong>" +
      '<span class="PopGroup-meta">' +
      escapeHtml(servers.length + (servers.length === 1 ? " realm" : " realms")) +
      "</span></div>" +
      '<div class="PopGroup-count">' +
      fmt(t.total) +
      "</div>" +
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
    var usable = groups.filter(function (g) {
      return groupServers(g).length > 0;
    });
    if (usable.length) return usable;

    var realms = (data && data.realms) || [];
    if (!realms.length) return [];

    var byRegion = {};
    realms.forEach(function (r) {
      var key = String((r && r.region) || "ALL").toUpperCase();
      if (!byRegion[key]) {
        byRegion[key] = {
          name: key,
          region: key,
          alliance: 0,
          horde: 0,
          total: 0,
          servers: [],
        };
      }
      byRegion[key].servers.push(r);
      byRegion[key].alliance += Number(r.alliance || 0);
      byRegion[key].horde += Number(r.horde || 0);
      byRegion[key].total += Number(r.total || 0);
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
    var hasData = !!(data && data.supported && total > 0);

    if (summaryEl) summaryEl.hidden = !hasData;

    animateValue(totalEl, fmt(total));
    animateValue(allianceEl, fmt(alliance));
    animateValue(hordeEl, fmt(horde));

    if (weekEl) {
      weekEl.textContent =
        relativeTime(data && data.as_of) ||
        (data && data.week != null ? "Week " + data.week : "");
    }

    var ap = total > 0 ? (100 * alliance) / total : 50;
    var hp = total > 0 ? (100 * horde) / total : 50;
    if (pctA) pctA.textContent = ap.toFixed(0) + "%";
    if (pctH) pctH.textContent = hp.toFixed(0) + "%";
    if (barA && barH && total > 0) {
      barA.style.width = ap + "%";
      barH.style.width = hp + "%";
    }

    var displayGroups = buildDisplayGroups(data);
    listEl.innerHTML = "";
    if (!displayGroups.length) {
      if (statusEl) statusEl.textContent = note || "No realms for this filter.";
      return;
    }

    var realmCount = (data && data.realms && data.realms.length) || 0;
    if (statusEl) {
      statusEl.textContent =
        fmt(realmCount) + (realmCount === 1 ? " realm" : " realms");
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
        if (statusEl) statusEl.textContent = "Couldn’t load population.";
        if (noteEl) {
          noteEl.hidden = false;
          noteEl.textContent = "Population is temporarily unavailable.";
        }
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
      if (a.getAttribute("href") && a.getAttribute("href").indexOf("/pop") !== -1) {
        ev.preventDefault();
        if (![].some.call(gameEl.options, function (o) { return o.value === g; })) {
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
