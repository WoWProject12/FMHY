/**
 * Realm population browser — Ironforge methodology (Classic) /
 * Blizzard PvP ladders (Retail).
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
  var barEl = document.getElementById("ba-pop-bar");
  var totalEl = document.getElementById("ba-pop-total");
  var totalLabelEl = document.getElementById("ba-pop-total-label");
  var allianceEl = document.getElementById("ba-pop-alliance");
  var hordeEl = document.getElementById("ba-pop-horde");
  var weekEl = document.getElementById("ba-pop-week");
  var weekLabelEl = document.getElementById("ba-pop-week-label");
  var barA = document.getElementById("ba-pop-bar-a");
  var barH = document.getElementById("ba-pop-bar-h");
  var subEl = document.getElementById("ba-pop-sub");
  var abort = null;

  function fmt(n) {
    return Number(n || 0).toLocaleString();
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

  function renderRealmRow(r) {
    var row = document.createElement("div");
    row.className = "PopRealm";
    row.innerHTML =
      '<span class="PopRealm-name">' +
      escapeHtml(r.name || "") +
      "</span>" +
      '<span class="PopRealm-total">' +
      fmt(r.total) +
      "</span>" +
      factionBar(r.alliance || 0, r.horde || 0, r.total || 0) +
      '<span class="PopRealm-split">' +
      fmt(r.alliance) +
      " / " +
      fmt(r.horde) +
      "</span>";
    return row;
  }

  function renderGroup(g) {
    var section = document.createElement("section");
    section.className = "PopGroup";
    var t = groupTotals(g);
    var head = document.createElement("header");
    head.className = "PopGroup-head";
    head.innerHTML =
      '<div class="PopGroup-title">' +
      "<strong>" +
      escapeHtml(g.name || "Group") +
      "</strong>" +
      '<span class="PopGroup-meta">' +
      escapeHtml(
        [g.locale, g.realm_type, g.language, g.region]
          .filter(Boolean)
          .join(" · ")
      ) +
      "</span></div>" +
      '<div class="PopGroup-count">' +
      fmt(t.total) +
      "</div>" +
      factionBar(t.alliance, t.horde, t.total);
    section.appendChild(head);

    var table = document.createElement("div");
    table.className = "PopRealms";
    groupServers(g).forEach(function (r) {
      table.appendChild(renderRealmRow(r));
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
    if (!el) return;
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

  function wireSeg(kind, selectEl) {
    var wrap = root.querySelector('[data-pop-seg="' + kind + '"]');
    if (!wrap || !selectEl) return;
    wrap.querySelectorAll(".PopSeg-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var value = btn.getAttribute("data-value") || "";
        if (!value) return;
        setSelectValue(selectEl, value);
        syncSeg(kind, value);
        if (kind === "game") syncHeaderGame(value);
        load();
      });
    });
  }

  function retailClarityNote(data) {
    if (!data) return null;
    var src = data.source || "";
    if (src !== "blizzard-pvp" && src !== "blizzard-pvp+wcl" && src !== "wcl") {
      return data.notice || null;
    }
    var total = Number((data.totals && data.totals.total) || 0);
    var parts = data.parts || {};
    var detail = "";
    if (parts.pvp || parts.wcl) {
      var cov = parts.wcl_coverage || {};
      var covBits = [];
      if (cov.encounters) covBits.push(cov.encounters + " bosses");
      if (cov.pages_fetched) covBits.push(fmt(cov.pages_fetched) + " ranking pages");
      detail =
        " Breakdown: " +
        fmt(parts.pvp || 0) +
        " from PvP ladders" +
        (parts.wcl
          ? ", " +
            fmt(parts.wcl) +
            " new from WCL" +
            (parts.wcl_zone ? " (" + parts.wcl_zone + ")" : "") +
            (covBits.length ? " [" + covBits.join(" · ") + "]" : "")
          : "") +
        ". Not every WCL upload — V1 only exposes ranked parse pages.";
    }
    var base =
      "Not total Retail population. " +
      fmt(total) +
      " unique ladder/logging characters in this filter — a sample, not “players online.”" +
      detail;
    return data.notice ? base + " " + data.notice : base;
  }

  function render(data) {
    if (!listEl) return;
    listEl.innerHTML = "";
    if (noteEl) {
      var note = retailClarityNote(data);
      if (note) {
        noteEl.hidden = false;
        noteEl.textContent = note;
      } else {
        noteEl.hidden = true;
        noteEl.textContent = "";
      }
    }
    if (subEl) {
      if (data && (data.source === "blizzard-pvp+wcl" || data.source === "wcl")) {
        subEl.textContent =
          "Retail sample = Blizzard PvP ladders + Warcraft Logs current-tier raid rankings. Not live online counts and not the full player base.";
      } else if (data && data.source === "blizzard-pvp") {
        subEl.textContent =
          "Retail sample = unique characters on current-season PvP ladders (2v2 / 3v3 / RBG / Shuffle / Blitz). Not live online counts and not the full player base.";
      } else if (data && data.methodology) {
        subEl.textContent = data.methodology;
      }
    }

    var totals = (data && data.totals) || {};
    var total = Number(totals.total || 0);
    var alliance = Number(totals.alliance || 0);
    var horde = Number(totals.horde || 0);
    if (summaryEl) summaryEl.hidden = !(data && data.supported && total > 0);
    if (barEl) barEl.hidden = !(data && data.supported && total > 0);
    if (totalEl) totalEl.textContent = fmt(total);
    if (totalLabelEl) {
      totalLabelEl.textContent =
        data && (data.source === "blizzard-pvp+wcl" || data.source === "wcl")
          ? "PvP + WCL chars"
          : data && data.source === "blizzard-pvp"
            ? "PvP ladder chars"
            : "Sampled chars";
    }
    if (allianceEl) allianceEl.textContent = fmt(alliance);
    if (hordeEl) hordeEl.textContent = fmt(horde);
    if (weekLabelEl) {
      weekLabelEl.textContent =
        data && data.source === "blizzard-pvp" ? "Season" : "Week";
    }
    if (weekEl) {
      weekEl.textContent =
        data && data.week != null
          ? String(data.week) + (data.as_of ? " · " + data.as_of : "")
          : data && data.as_of
            ? data.as_of
            : "—";
    }
    if (barA && barH && total > 0) {
      barA.style.width = (100 * alliance) / total + "%";
      barH.style.width = (100 * horde) / total + "%";
    }

    var displayGroups = buildDisplayGroups(data);
    if (!displayGroups.length) {
      if (statusEl) {
        statusEl.textContent =
          (data && data.notice) || "No population rows for this filter.";
      }
      return;
    }
    if (statusEl) {
      statusEl.textContent =
        displayGroups.length +
        " groups · " +
        ((data && data.realms && data.realms.length) || 0) +
        " realms · source " +
        ((data && data.source) || "ironforge.pro");
    }

    displayGroups.forEach(function (g) {
      listEl.appendChild(renderGroup(g));
    });
  }

  function load() {
    if (!api || !gameEl || !regionEl) return;
    if (abort) abort.abort();
    abort = new AbortController();
    if (statusEl) statusEl.textContent = "Loading population…";
    if (listEl) listEl.innerHTML = "";
    syncSeg("game", gameEl.value);
    syncSeg("region", regionEl.value);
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
      .then(render)
      .catch(function (err) {
        if (err && err.name === "AbortError") return;
        if (statusEl) statusEl.textContent = "Population request failed.";
        if (noteEl) {
          noteEl.hidden = false;
          noteEl.textContent = "Could not reach the population API.";
        }
      });
  }

  wireSeg("game", gameEl);
  wireSeg("region", regionEl);
  if (gameEl) gameEl.addEventListener("change", load);
  if (regionEl) regionEl.addEventListener("change", load);

  // Header game pills stay in sync with Pop client toggle
  document.querySelectorAll(".ha-nav-link[data-game]").forEach(function (a) {
    a.addEventListener("click", function (ev) {
      var g = a.getAttribute("data-game");
      if (!g || !gameEl) return;
      if (a.getAttribute("href") && a.getAttribute("href").indexOf("/pop") !== -1) {
        ev.preventDefault();
        if (![].some.call(gameEl.options, function (o) { return o.value === g; })) {
          return;
        }
        gameEl.value = g;
        syncSeg("game", g);
        syncHeaderGame(g);
        load();
      }
    });
  });

  load();
})();
