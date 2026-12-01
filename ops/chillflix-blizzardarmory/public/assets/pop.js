/**
 * Realm population browser — Ironforge methodology snapshot.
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

    var groups = (data && data.groups) || [];
    if (!groups.length) {
      if (statusEl) {
        statusEl.textContent =
          (data && data.notice) || "No population rows for this filter.";
      }
      return;
    }
    if (statusEl) {
      statusEl.textContent =
        groups.length +
        " groups · " +
        ((data && data.realms && data.realms.length) || 0) +
        " realms · source " +
        ((data && data.source) || "ironforge.pro");
    }

    groups.forEach(function (g) {
      var section = document.createElement("section");
      section.className = "PopGroup";
      var head = document.createElement("header");
      head.className = "PopGroup-head";
      head.innerHTML =
        '<div class="PopGroup-title">' +
        '<strong>' +
        escapeHtml(g.name || "Group") +
        "</strong>" +
        '<span class="PopGroup-meta">' +
        escapeHtml(
          [g.locale, g.realm_type, g.language].filter(Boolean).join(" · ")
        ) +
        "</span></div>" +
        '<div class="PopGroup-count">' +
        fmt(g.total) +
        "</div>" +
        factionBar(g.alliance || 0, g.horde || 0, g.total || 0);
      section.appendChild(head);

      var table = document.createElement("div");
      table.className = "PopRealms";
      (g.servers || []).forEach(function (r) {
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
        table.appendChild(row);
      });
      section.appendChild(table);
      listEl.appendChild(section);
    });
  }

  function escapeHtml(s) {
    return String(s)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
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
