/**
 * Global header game tabs + polished hero search suggest + page transitions.
 */
(function () {
  var form = document.getElementById("ba-home-search");
  var gameInput = document.getElementById("ba-home-game");
  var realmWrap = document.getElementById("ba-home-realm-wrap");
  var realmInput = document.getElementById("ba-home-realm");
  var qInput = document.getElementById("ba-home-q");
  var gameLabel = document.getElementById("ba-search-game-label");
  var spinner = document.getElementById("ba-search-spinner");
  var navLinks = document.querySelectorAll(".ha-nav-link, .ha-dock a[data-game]");
  var isCharacter = document.body.classList.contains("page-character");
  var isAh = document.body.classList.contains("page-ah");
  var isPop = document.body.classList.contains("page-pop");
  var pageLoader = document.getElementById("ba-page-loader");
  var loaderMsg = document.getElementById("ba-page-loader-msg");
  var loaderPct = document.getElementById("ba-page-loader-pct");
  var loaderFill = document.getElementById("ba-page-loader-fill");
  var leaving = false;
  var progressTimer = null;
  var messageTimer = null;
  var messageSwapTimer = null;
  var progress = 0;
  var msgIndex = 0;
  var LOADER_MESSAGES = [
    "Warming up the forge…",
    "Gnome is tightening the bolts…",
    "Polishing the paperdoll stand…",
    "Sorting transmog crates…",
    "Goblin says “almost done!”…",
    "Filing the character dossier…",
    "Oil for the gears…",
    "Hammering out the details…",
    "Dusting off rare toys…",
    "Checking the anvil twice…",
    "Crafting something shiny…",
    "Workshop goblin on coffee break… wait, no—",
    "Aligning Mechagnome limbs…",
    "Fetching legends from the archive…",
  ];

  function setLoaderProgress(n) {
    progress = Math.max(0, Math.min(100, Math.round(n)));
    if (loaderPct) loaderPct.textContent = progress + "%";
    if (loaderFill) loaderFill.style.width = progress + "%";
  }

  function nextLoaderMessage() {
    if (!loaderMsg) return;
    msgIndex = (msgIndex + 1) % LOADER_MESSAGES.length;
    loaderMsg.classList.add("is-swap");
    if (messageSwapTimer) window.clearTimeout(messageSwapTimer);
    messageSwapTimer = window.setTimeout(function () {
      messageSwapTimer = null;
      if (!loaderMsg) return;
      loaderMsg.textContent = LOADER_MESSAGES[msgIndex];
      loaderMsg.classList.remove("is-swap");
    }, 160);
  }

  function stopLoaderMotion() {
    if (progressTimer) {
      window.clearInterval(progressTimer);
      progressTimer = null;
    }
    if (messageTimer) {
      window.clearInterval(messageTimer);
      messageTimer = null;
    }
    if (messageSwapTimer) {
      window.clearTimeout(messageSwapTimer);
      messageSwapTimer = null;
    }
  }

  function startLoaderMotion(from) {
    stopLoaderMotion();
    setLoaderProgress(typeof from === "number" ? from : 1);
    if (loaderMsg) {
      msgIndex = Math.floor(Math.random() * LOADER_MESSAGES.length);
      loaderMsg.textContent = LOADER_MESSAGES[msgIndex];
      loaderMsg.classList.remove("is-swap");
    }
    progressTimer = window.setInterval(function () {
      if (progress >= 92) return;
      // Ease toward ~90% while waiting — never fake a stuck 100.
      var step = progress < 30 ? 3 : progress < 60 ? 2 : progress < 80 ? 1 : 1;
      setLoaderProgress(progress + step);
    }, 120);
    messageTimer = window.setInterval(nextLoaderMessage, 1700);
  }

  function finishLoaderMotion(done) {
    stopLoaderMotion();
    setLoaderProgress(100);
    if (loaderMsg) {
      loaderMsg.classList.remove("is-swap");
      loaderMsg.textContent = "Ready!";
    }
    // Keep the workshop NPC on screen through the Ready beat.
    window.setTimeout(function () {
      if (typeof done === "function") done();
    }, 520);
  }

  function bootLoaderNpc() {
    if (typeof window.__baBootLoaderNpc === "function") {
      try {
        window.__baBootLoaderNpc();
      } catch (e) {}
    }
  }

  function destroyLoaderNpc() {
    if (typeof window.__baDestroyLoaderNpc === "function") {
      try {
        window.__baDestroyLoaderNpc();
      } catch (e) {}
    }
  }

  function showPageLoader() {
    if (leaving) return;
    leaving = true;
    readyScheduled = false;
    document.body.classList.add("is-leaving");
    document.body.classList.remove("is-ready", "is-entering");
    if (pageLoader) {
      pageLoader.classList.remove("is-boot");
      pageLoader.hidden = false;
      pageLoader.setAttribute("aria-hidden", "false");
      // Never revive the SVG cartoon — only the retail Zam NPC.
      var fallback = document.getElementById("ba-loader-fallback");
      if (fallback) fallback.hidden = true;
      startLoaderMotion(1);
      bootLoaderNpc();
    }
  }

  function hidePageLoader() {
    leaving = false;
    document.body.classList.remove("is-leaving");
    stopLoaderMotion();
    if (pageLoader) {
      pageLoader.hidden = true;
      pageLoader.classList.remove("is-boot");
      pageLoader.setAttribute("aria-hidden", "true");
    }
    // Destroy after hide so the NPC doesn't vanish during the Ready flash.
    window.setTimeout(destroyLoaderNpc, 40);
  }

  var readyScheduled = false;

  function markReady() {
    function reveal() {
      hidePageLoader();
      document.body.classList.remove("is-entering");
      requestAnimationFrame(function () {
        document.body.classList.add("is-ready");
      });
    }

    function finishAndReveal() {
      if (pageLoader && (!pageLoader.hidden || pageLoader.classList.contains("is-boot"))) {
        finishLoaderMotion(reveal);
        return;
      }
      reveal();
    }

    // Non-character pages: keep the old fast reveal.
    var bootVisible =
      pageLoader &&
      (!pageLoader.hidden || pageLoader.classList.contains("is-boot"));
    if (!isCharacter || !bootVisible) {
      finishAndReveal();
      return;
    }

    // Character boots: wait for window load + workshop NPC hold + paperdoll
    // (or a soft timeout). DOMContentLoaded alone was hiding him too early.
    if (readyScheduled) return;
    readyScheduled = true;
    bootLoaderNpc();

    var started = Date.now();
    var modelSeenAt = 0;
    var profileReadyAt = 0;
    var loadFired = document.readyState === "complete";
    var profileReady = !document.getElementById("model_3d");
    if (profileReady) profileReadyAt = Date.now();
    // Keep the workshop NPC up long enough to read — paperdoll "ready" was too early.
    var minPageMs = 5500;
    var minModelMs = 4500;
    var afterProfileMs = 1800;
    var profileGraceMs = 10000;
    var maxMs = 18000;

    function onLoad() {
      loadFired = true;
    }
    if (!loadFired) {
      window.addEventListener("load", onLoad, { once: true });
    }
    window.__baNotifyProfileReady = function () {
      if (!profileReady) profileReadyAt = Date.now();
      profileReady = true;
    };

    (function waitAll() {
      var host = document.getElementById("ba-loader-model");
      var modelOk =
        host &&
        host.classList.contains("is-ready") &&
        !!host.querySelector("canvas");
      if (modelOk && !modelSeenAt) modelSeenAt = Date.now();
      var paper = document.getElementById("model_3d");
      if (paper && paper.classList.contains("is-ready")) {
        if (!profileReady) profileReadyAt = Date.now();
        profileReady = true;
      }

      var elapsed = Date.now() - started;
      var modelHeld =
        !!modelSeenAt && Date.now() - modelSeenAt >= minModelMs;
      var profileSettled =
        !!profileReadyAt && Date.now() - profileReadyAt >= afterProfileMs;
      var profileTimedOut = elapsed >= profileGraceMs;

      var contentOk =
        loadFired && (profileSettled || profileTimedOut);
      var pageHeld = elapsed >= minPageMs;
      var canReveal = contentOk && modelHeld && pageHeld;
      var modelMissingTooLong = loadFired && !modelOk && elapsed >= 9000;
      if (canReveal || modelMissingTooLong || elapsed >= maxMs) {
        finishAndReveal();
        return;
      }
      if (loadFired && modelOk && progress < 94) {
        setLoaderProgress(Math.min(94, progress + 1));
      } else if (!loadFired && progress > 86) {
        setLoaderProgress(86);
      }
      window.setTimeout(waitAll, 140);
    })();
  }

  function sameOriginNav(href) {
    if (!href || href.charAt(0) === "#") return false;
    try {
      var url = new URL(href, window.location.href);
      if (url.origin !== window.location.origin) return false;
      if (url.href.split("#")[0] === window.location.href.split("#")[0]) return false;
      return true;
    } catch (e) {
      return false;
    }
  }

  function shouldInterceptClick(ev, a) {
    if (!a || ev.defaultPrevented) return false;
    if (ev.button !== 0) return false;
    if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return false;
    if (a.target && a.target !== "" && a.target !== "_self") return false;
    if (a.hasAttribute("download")) return false;
    if (a.getAttribute("data-no-loader") === "1") return false;
    return sameOriginNav(a.href);
  }

  document.addEventListener(
    "click",
    function (ev) {
      var a = ev.target && ev.target.closest ? ev.target.closest("a[href]") : null;
      if (!shouldInterceptClick(ev, a)) return;
      // Home game tabs stay in-page — header handler already preventDefaults them.
      // AH feature link and AH-page game switches navigate normally / are handled elsewhere.
      if (
        !isCharacter &&
        !isAh &&
        a.matches(".ha-nav-link[data-game], .ha-dock a[data-game]") &&
        a.getAttribute("data-no-game") !== "1"
      ) {
        return;
      }
      showPageLoader();
    },
    true
  );

  document.addEventListener(
    "submit",
    function (ev) {
      var f = ev.target;
      if (!f || f.tagName !== "FORM") return;
      if (f.getAttribute("data-no-loader") === "1") return;
      var action = f.getAttribute("action") || window.location.href;
      if (!sameOriginNav(action) && action.indexOf("#") === 0) return;
      showPageLoader();
    },
    true
  );

  // Character boot: loader is already visible — start progress + retail 3D gnome/goblin.
  if (pageLoader && pageLoader.classList.contains("is-boot")) {
    startLoaderMotion(8);
    bootLoaderNpc();
  }

  window.addEventListener("pageshow", function (ev) {
    // bfcache restore / back-forward: clear any stuck overlay.
    if (ev.persisted) hidePageLoader();
    markReady();
  });
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", markReady);
  } else {
    markReady();
  }

  function clientSkin(game) {
    if (game === "retail") return "retail";
    if (game === "mop") return "mop";
    if (game === "classic" || game === "anniversary") return "classic";
    return "forever";
  }

  function ahGameFor(game) {
    var link = document.querySelector('.ha-nav-link[data-game="' + game + '"]');
    if (link && link.getAttribute("data-supports-ah") === "1") return game;
    return "retail";
  }

  function popGameFor(game) {
    return game || "classic";
  }

  function goMode(nextMode) {
    var wrap =
      document.querySelector(".ha-mode") ||
      document.querySelector(".ha-dock-mode");
    if (!wrap) return;
    var href =
      nextMode === "ah"
        ? wrap.getAttribute("data-ah-href")
        : nextMode === "pop"
          ? wrap.getAttribute("data-pop-href")
          : wrap.getAttribute("data-armory-href");
    if (!href) return;
    showPageLoader();
    window.location.href = href;
  }

  // Legacy binary toggle (if present) + chip links already navigate via href.
  function wireModeToggle(btn) {
    if (!btn) return;
    btn.addEventListener("click", function () {
      var onAh = btn.getAttribute("aria-checked") === "true";
      goMode(onAh ? "armory" : "ah");
    });
  }
  wireModeToggle(document.getElementById("ba-mode-toggle"));
  wireModeToggle(document.getElementById("ba-mode-toggle-dock"));

  function setGame(game, needsRealm, shortLabel) {
    game = game || "forever";
    // Realm is never required in the hero — name search covers all realms / EU+US.
    needsRealm = false;
    if (gameInput) gameInput.value = game;
    if (form) form.classList.remove("is-with-realm");
    if (realmWrap && realmInput) {
      realmWrap.hidden = true;
      realmInput.required = false;
      realmInput.value = "";
    }
    if (qInput) {
      qInput.placeholder = "Character name…";
    }
    if (gameLabel) {
      gameLabel.textContent =
        shortLabel ||
        (document.querySelector('.ha-nav-link[data-game="' + game + '"]') || {})
          .textContent ||
        game;
    }
    navLinks.forEach(function (link) {
      var on = link.getAttribute("data-game") === game;
      link.classList.toggle("is-on", on);
      if (link.hasAttribute("aria-selected")) {
        link.setAttribute("aria-selected", on ? "true" : "false");
      }
    });
    document.body.setAttribute("data-active-game", game);
    ["forever", "retail", "mop", "classic"].forEach(function (skin) {
      document.body.classList.toggle("client-" + skin, clientSkin(game) === skin);
    });
    // Keep Armory / AH / Pop destinations tied to the selected client.
    var ahGame = ahGameFor(game);
    var popGame = popGameFor(game);
    document.querySelectorAll(".ha-mode, .ha-dock-mode").forEach(function (wrap) {
      try {
        var armoryUrl = new URL(wrap.getAttribute("data-armory-href") || "/", window.location.href);
        armoryUrl.searchParams.set("game", game);
        wrap.setAttribute("data-armory-href", armoryUrl.pathname + armoryUrl.search);
        var ahUrl = new URL(wrap.getAttribute("data-ah-href") || "/ah", window.location.href);
        ahUrl.searchParams.set("game", ahGame);
        wrap.setAttribute("data-ah-href", ahUrl.pathname + ahUrl.search);
        var popUrl = new URL(wrap.getAttribute("data-pop-href") || "/pop", window.location.href);
        popUrl.searchParams.set("game", popGame);
        wrap.setAttribute("data-pop-href", popUrl.pathname + popUrl.search);
      } catch (e) {}
      wrap.querySelectorAll("a[data-mode]").forEach(function (a) {
        var mode = a.getAttribute("data-mode");
        a.href =
          mode === "ah"
            ? wrap.getAttribute("data-ah-href")
            : mode === "pop"
              ? wrap.getAttribute("data-pop-href")
              : wrap.getAttribute("data-armory-href");
      });
    });
    if (qInput && (qInput.value || "").trim().length >= 2) {
      qInput.dispatchEvent(new Event("input", { bubbles: true }));
    }
  }

  navLinks.forEach(function (link) {
    link.addEventListener("click", function (ev) {
      if (isCharacter || isAh) return;
      if (link.getAttribute("data-no-game") === "1") return;
      if (!link.getAttribute("data-game")) return;
      ev.preventDefault();
      setGame(
        link.getAttribute("data-game") || "forever",
        link.getAttribute("data-requires-realm") === "1",
        (link.textContent || "").trim()
      );
      if (qInput) qInput.focus();
    });
  });

  /* Live similar-name suggestions */
  (function () {
    var input = qInput;
    var list = document.getElementById("ba-home-suggest");
    var regionEl = form && form.querySelector('select[name="region"]');
    if (!input || !list || !form) return;
    var timer = null;
    var seq = 0;
    var active = -1;
    var apiBase = form.getAttribute("data-suggest-api") || "";

    function setSpinner(on) {
      if (!spinner) return;
      spinner.hidden = !on;
      form.classList.toggle("is-loading", !!on);
    }

    function hide() {
      list.hidden = true;
      list.innerHTML = "";
      active = -1;
      input.setAttribute("aria-expanded", "false");
      input.removeAttribute("aria-activedescendant");
      setSpinner(false);
    }

    function paintActive() {
      var items = list.querySelectorAll(".HomeSuggest-item");
      items.forEach(function (el, idx) {
        var on = idx === active;
        el.classList.toggle("is-active", on);
        el.setAttribute("aria-selected", on ? "true" : "false");
        if (on) {
          input.setAttribute("aria-activedescendant", el.id);
          try {
            el.scrollIntoView({ block: "nearest" });
          } catch (e) {}
        }
      });
      if (active < 0) input.removeAttribute("aria-activedescendant");
    }

    function showStatus(text, kind) {
      list.innerHTML = "";
      var li = document.createElement("li");
      li.className = "HomeSuggest-status" + (kind ? " HomeSuggest-status--" + kind : "");
      li.setAttribute("role", "presentation");
      li.textContent = text;
      list.appendChild(li);
      list.hidden = false;
      input.setAttribute("aria-expanded", "true");
      active = -1;
    }

    function showRows(rows) {
      list.innerHTML = "";
      active = -1;
      if (!rows || !rows.length) {
        showStatus("No characters matched — try another spelling or region", "empty");
        return;
      }
      rows.slice(0, 8).forEach(function (row, idx) {
        var li = document.createElement("li");
        li.className = "HomeSuggest-item";
        li.setAttribute("role", "option");
        li.id = "ba-suggest-" + idx;
        li.setAttribute("aria-selected", "false");
        var a = document.createElement("a");
        a.className = "HomeSuggest-link";
        a.href = row.url || "#";
        a.tabIndex = -1;
        var thumb = row.thumbnail || "";
        var meta = [
          row.realm,
          String(row.region || "").toUpperCase(),
          row.level ? "Lvl " + row.level : "",
          row.class,
          row.faction,
        ]
          .filter(Boolean)
          .join(" · ");
        a.innerHTML =
          (thumb
            ? '<img class="HomeSuggest-thumb" alt="" width="36" height="36" loading="lazy" referrerpolicy="no-referrer" decoding="async">'
            : '<span class="HomeSuggest-thumb HomeSuggest-thumb--empty" aria-hidden="true"></span>') +
          '<span class="HomeSuggest-text">' +
          '<span class="HomeSuggest-name"></span>' +
          '<span class="HomeSuggest-meta"></span>' +
          "</span>";
        if (thumb) a.querySelector(".HomeSuggest-thumb").src = thumb;
        a.querySelector(".HomeSuggest-name").textContent = row.name || "";
        a.querySelector(".HomeSuggest-meta").textContent = meta;
        li.appendChild(a);
        list.appendChild(li);
      });
      list.hidden = false;
      input.setAttribute("aria-expanded", "true");
    }

    function fetchSuggest() {
      var q = (input.value || "").trim();
      if (q.length < 2) {
        hide();
        return;
      }
      var my = ++seq;
      setSpinner(true);
      var game = (gameInput && gameInput.value) || "retail";
      var region = (regionEl && regionEl.value) || "eu";
      var realmEl = form.querySelector('input[name="realm"]');
      var realm = (realmEl && !realmEl.closest("[hidden]") && realmEl.value) || "";
      var url =
        apiBase +
        "?q=" +
        encodeURIComponent(q) +
        "&region=" +
        encodeURIComponent(region) +
        "&game=" +
        encodeURIComponent(game) +
        "&limit=8";
      if (realm) url += "&realm=" + encodeURIComponent(realm);
      fetch(url, { headers: { Accept: "application/json" } })
        .then(function (r) {
          return r.json();
        })
        .then(function (data) {
          if (my !== seq) return;
          setSpinner(false);
          showRows((data && data.results) || []);
        })
        .catch(function () {
          if (my !== seq) return;
          setSpinner(false);
          showStatus("Couldn’t reach search — try again", "error");
        });
    }

    function openActive() {
      var items = list.querySelectorAll(".HomeSuggest-link");
      if (active >= 0 && items[active]) {
        showPageLoader();
        window.location.href = items[active].href;
        return true;
      }
      return false;
    }

    input.addEventListener("input", function () {
      if (timer) clearTimeout(timer);
      timer = setTimeout(fetchSuggest, 180);
    });
    input.addEventListener("focus", function () {
      if ((input.value || "").trim().length >= 2) fetchSuggest();
    });
    if (regionEl) {
      regionEl.addEventListener("change", function () {
        if ((input.value || "").trim().length >= 2) fetchSuggest();
      });
    }
    var realmInput = form.querySelector('input[name="realm"]');
    if (realmInput) {
      realmInput.addEventListener("input", function () {
        if (timer) clearTimeout(timer);
        timer = setTimeout(function () {
          if ((input.value || "").trim().length >= 2) fetchSuggest();
        }, 180);
      });
    }
    document.addEventListener("click", function (ev) {
      if (!form.contains(ev.target)) hide();
    });
    input.addEventListener("keydown", function (ev) {
      var items = list.querySelectorAll(".HomeSuggest-item");
      var open = !list.hidden && items.length > 0;
      if (ev.key === "Escape") {
        hide();
        return;
      }
      if (ev.key === "ArrowDown" && open) {
        ev.preventDefault();
        active = active < items.length - 1 ? active + 1 : 0;
        paintActive();
        return;
      }
      if (ev.key === "ArrowUp" && open) {
        ev.preventDefault();
        active = active > 0 ? active - 1 : items.length - 1;
        paintActive();
        return;
      }
      if (ev.key === "Enter" && open && active >= 0) {
        ev.preventDefault();
        openActive();
      }
    });
  })();
})();
