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
  var allianceEl = document.getElementById("ba-pop-alliance");
  var hordeEl = document.getElementById("ba-pop-horde");
  var weekEl = document.getElementById("ba-pop-week");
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

    // Flat realm list (Retail Blizzard PvP, or Anniversary IFP) → region groups.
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

  function render(data) {
    if (!listEl) return;
    listEl.innerHTML = "";
    if (noteEl) {
      if (data && data.notice) {
        noteEl.hidden = false;
        noteEl.textContent = data.notice;
      } else {
        noteEl.hidden = true;
        noteEl.textContent = "";
      }
    }
    if (subEl && data && data.methodology) {
      subEl.textContent = data.methodology;
    }

    var totals = (data && data.totals) || {};
    var total = Number(totals.total || 0);
    var alliance = Number(totals.alliance || 0);
    var horde = Number(totals.horde || 0);
    if (summaryEl) summaryEl.hidden = !(data && data.supported && total > 0);
    if (barEl) barEl.hidden = !(data && data.supported && total > 0);
    if (totalEl) totalEl.textContent = fmt(total);
    if (allianceEl) allianceEl.textContent = fmt(alliance);
    if (hordeEl) hordeEl.textContent = fmt(horde);
    if (weekEl) {
      var weekLabel =
        data && data.source === "blizzard-pvp" ? "Season" : "Week";
      var weekParent = weekEl.closest && weekEl.closest(".PopStat");
      if (weekParent) {
        var label = weekParent.querySelector(".PopStat-label");
        if (label) label.textContent = weekLabel;
      }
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

  if (gameEl) gameEl.addEventListener("change", load);
  if (regionEl) regionEl.addEventListener("change", load);

  // Sync header game pills → this page (all clients stay on Pop)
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
        document.querySelectorAll(".ha-nav-link[data-game]").forEach(function (x) {
          x.classList.toggle("is-on", x.getAttribute("data-game") === g);
        });
        load();
        try {
          var u = new URL(window.location.href);
          u.searchParams.set("game", g);
          history.replaceState({}, "", u.pathname + u.search);
        } catch (e) {}
      }
    });
  });

  load();
})();
