(function () {
  var tabs = document.querySelectorAll(".CharacterHeader-links button");
  var panelIds = [
    "character",
    "collections",
    "pvp",
    "reputation",
  ];

  function showTab(id) {
    tabs.forEach(function (b) {
      var on = b.dataset.tab === id;
      b.classList.toggle("is-active", on);
      if (b.hasAttribute("aria-selected")) {
        b.setAttribute("aria-selected", on ? "true" : "false");
      }
    });
    panelIds.forEach(function (pid) {
      var panel = document.getElementById("tab-" + pid);
      if (panel) panel.hidden = pid !== id;
    });
  }

  tabs.forEach(function (btn) {
    btn.addEventListener("click", function () {
      showTab(btn.dataset.tab);
    });
  });

  document.querySelectorAll("[data-tab-jump]").forEach(function (el) {
    el.addEventListener("click", function () {
      showTab(el.getAttribute("data-tab-jump"));
    });
  });

  var hiddenShareBtn = document.getElementById("ba-hidden-share");
  if (hiddenShareBtn) {
    hiddenShareBtn.addEventListener("click", function () {
      var raw = hiddenShareBtn.getAttribute("data-share-url") || "";
      if (!raw) return;
      // Always copy a full absolute URL — relative /blizzardarmory/h/... is useless to paste.
      var url = raw;
      try {
        url = new URL(raw, window.location.origin).href;
      } catch (e) {}
      var label = hiddenShareBtn.querySelector(".CharacterHeader-hiddenShareLabel");
      function markCopied() {
        hiddenShareBtn.classList.add("is-copied");
        if (label) label.textContent = "Link copied";
        window.setTimeout(function () {
          hiddenShareBtn.classList.remove("is-copied");
          if (label) label.textContent = "Copy hidden link";
        }, 1600);
      }
      function fallbackCopy() {
        var ta = document.createElement("textarea");
        ta.value = url;
        ta.setAttribute("readonly", "");
        ta.style.cssText = "position:fixed;left:-9999px;top:0";
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        var ok = false;
        try {
          ok = document.execCommand("copy");
        } catch (err) {}
        document.body.removeChild(ta);
        if (ok) {
          markCopied();
        } else {
          window.prompt("Copy hidden link", url);
        }
      }
      if (navigator.clipboard && window.isSecureContext && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(url).then(markCopied).catch(fallbackCopy);
      } else {
        fallbackCopy();
      }
    });
  }

  var qualityBtn = document.getElementById("ba-quality");
  var renderRoot = document.getElementById("ba-render");
  var animBar = document.getElementById("ba-anims");
  /**
   * HD = live 3D when available (else HD 2D portrait).
   * SD = Forever 2D portrait (SD asset, falling back to HD image if SD fails).
   */
  function ensurePortraitSources() {
    if (!renderRoot) return;
    var hdImg = renderRoot.querySelector(".CharacterProfile-image.is-hd");
    var sdImg = renderRoot.querySelector(".CharacterProfile-image.is-sd");
    var fbHd = renderRoot.getAttribute("data-fallback-hd") || "";
    var fbSd = renderRoot.getAttribute("data-fallback-sd") || fbHd;
    if (hdImg && !hdImg.getAttribute("src") && fbHd) hdImg.src = fbHd;
    if (sdImg) {
      if (!sdImg.getAttribute("src")) sdImg.src = fbSd || fbHd;
      // If SD URL is blank/same-broken, prefer HD file for the SD slot.
      if (!sdImg.getAttribute("src") && hdImg && hdImg.getAttribute("src")) {
        sdImg.src = hdImg.getAttribute("src");
      }
      if (!sdImg.dataset.baErrBound) {
        sdImg.dataset.baErrBound = "1";
        sdImg.addEventListener("error", function () {
          var alt =
            (hdImg && hdImg.getAttribute("src")) ||
            renderRoot.getAttribute("data-fallback-hd") ||
            "";
          if (alt && sdImg.getAttribute("src") !== alt) {
            sdImg.src = alt;
          } else if (hdImg) {
            renderRoot.classList.add("is-sd-fallback-hd");
            hdImg.hidden = false;
            sdImg.hidden = true;
          }
        });
      }
    }
  }
  function setQuality(hd) {
    if (qualityBtn) {
      qualityBtn.classList.toggle("is-selected", hd);
      qualityBtn.setAttribute("aria-pressed", hd ? "true" : "false");
    }
    document.querySelectorAll("[data-quality-label]").forEach(function (el) {
      el.classList.toggle(
        "is-selected",
        (el.getAttribute("data-quality-label") === "hd") === hd
      );
    });
    if (!renderRoot) return;
    ensurePortraitSources();
    renderRoot.classList.toggle("is-sd", !hd);
    renderRoot.classList.toggle("prefer-2d", !hd);
    renderRoot.classList.remove("is-sd-fallback-hd");
    var hdImg = renderRoot.querySelector(".CharacterProfile-image.is-hd");
    var sdImg = renderRoot.querySelector(".CharacterProfile-image.is-sd");
    if (hdImg && sdImg) {
      hdImg.hidden = !hd;
      sdImg.hidden = hd;
      if (!hd) {
        // Force a decode/paint in case the browser deferred the hidden SD asset.
        try {
          sdImg.decode && sdImg.decode().catch(function () {});
        } catch (e) {}
      }
    }
    if (animBar) {
      var modelReady = document.getElementById("model_3d");
      animBar.hidden = !hd || !(modelReady && modelReady.classList.contains("is-ready"));
    }
  }
  ensurePortraitSources();
  if (qualityBtn) {
    qualityBtn.addEventListener("click", function () {
      setQuality(!qualityBtn.classList.contains("is-selected"));
    });
  }

  if (animBar) {
    animBar.addEventListener("click", function (ev) {
      var btn = ev.target.closest("[data-anim]");
      if (!btn) return;
      var name = btn.getAttribute("data-anim");
      if (!name) return;
      animBar.querySelectorAll(".BaAnimBar-btn").forEach(function (b) {
        b.classList.toggle("is-active", b === btn);
      });
      if (typeof window.__baSetAnimation === "function") {
        window.__baSetAnimation(name, btn.getAttribute("data-anim-fallbacks"));
      }
    });
  }

  var saveBtn = document.getElementById("ba-save-portrait");
  if (saveBtn) {
    saveBtn.addEventListener("click", function () {
      var canvas = document.querySelector("#model_3d canvas");
      if (
        canvas &&
        document.getElementById("model_3d")?.classList.contains("is-ready")
      ) {
        try {
          var a = document.createElement("a");
          a.href = canvas.toDataURL("image/png");
          a.download = "character.png";
          a.click();
          return;
        } catch (e) {}
      }
      var img = document.querySelector(
        ".CharacterProfile-image.is-hd:not([hidden]), .CharacterProfile-image.is-sd:not([hidden]), .CharacterProfile-image"
      );
      if (!img) return;
      var a2 = document.createElement("a");
      a2.href = img.currentSrc || img.src;
      a2.download = "character.png";
      a2.target = "_blank";
      a2.click();
    });
  }

  /* Collections payload: first page is SSR'd; the rest hydrate from JSON on demand. */
  var collectionsData = null;
  (function loadCollectionsData() {
    var el = document.getElementById("ba-collections-data");
    if (!el) return;
    try {
      collectionsData = JSON.parse(el.textContent || "{}");
    } catch (e) {
      collectionsData = null;
    }
  })();

  function escapeHtml(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function collectionSearchBlob(row, key) {
    if (key === "toys") {
      return String(row.name || "") + " " + String(row.source_description || row.source || "");
    }
    return String(row.name || "");
  }

  function renderCollectionItem(row, key, pawIcon) {
    if (key === "toys") {
      var qClass = row.quality_class || "q1";
      var iconUrl = row.icon || row.image || "";
      var sourceLabel = String(row.source_description || row.source || "").trim();
      var search = collectionSearchBlob(row, key).toLowerCase();
      var fav = row.favorite ? ' Toy--favorite' : "";
      var favBadge = row.favorite
        ? '<span class="Toy-favorite" title="Favorite" aria-label="Favorite">★</span>'
        : "";
      var img = iconUrl
        ? '<img class="Icon-image" src="' +
          escapeHtml(iconUrl) +
          '" alt="" width="56" height="56" loading="lazy" decoding="async">'
        : '<span class="Toy-icon-empty" aria-hidden="true"></span>';
      var srcHtml = sourceLabel
        ? '<span class="Toy-source">' + escapeHtml(sourceLabel) + "</span>"
        : "";
      return (
        '<button type="button" class="Toy ' +
        escapeHtml(qClass) +
        fav +
        '" data-toy-name="' +
        escapeHtml(search) +
        '" data-ba-tip-toy="' +
        (row.id || 0) +
        '" data-infinite-item aria-label="' +
        escapeHtml(row.name || "Toy") +
        '"><span class="Toy-icon GameIcon ' +
        escapeHtml(qClass) +
        '">' +
        favBadge +
        img +
        '</span><span class="Toy-name">' +
        escapeHtml(row.name || "") +
        "</span>" +
        srcHtml +
        "</button>"
      );
    }

    var quality = String(row.quality || (key === "pets" ? "UNCOMMON" : "COMMON")).toUpperCase();
    var renderUrl = row.image || row.icon || "";
    var search = String(row.name || "").toLowerCase();
    var nameAttr = key === "mounts" ? "data-mount-name" : "data-pet-name";
    var renderHtml = renderUrl
      ? '<div class="Pet-render" role="img" aria-label="' +
        escapeHtml(row.name || "") +
        '" style="background-image:url(\'' +
        escapeHtml(renderUrl) +
        "')\"></div>"
      : '<div class="Pet-render Pet-render-none" aria-hidden="true"></div>';
    var levelHtml = "";
    if (key === "pets") {
      levelHtml =
        '<div class="Pet-level"><img class="Pet-icon-stat" src="' +
        escapeHtml(pawIcon || "") +
        '" alt="" width="18" height="18"><span>LEVEL ' +
        Math.max(1, parseInt(row.level || 1, 10) || 1) +
        "</span></div>";
    }
    return (
      '<article class="Pet Pet--hover Pet--' +
      escapeHtml(quality) +
      '" ' +
      nameAttr +
      '="' +
      escapeHtml(search) +
      '" data-infinite-item><div class="Pet-render-container">' +
      renderHtml +
      '</div><div class="Pet-info"><div class="Pet-info-basic"><span class="Pet-name">' +
      escapeHtml(row.name || "") +
      "</span>" +
      levelHtml +
      "</div></div></article>"
    );
  }

  /* Paged lists: first page SSR, then hydrate more as you scroll (IntersectionObserver) */
  function setupInfiniteRoot(root) {
    if (!root || root.__baInfinite) return;
    root.__baInfinite = true;
    var pageSize = parseInt(root.getAttribute("data-page-size") || "10", 10) || 10;
    var sentinel =
      (root.parentElement &&
        root.parentElement.querySelector("[data-infinite-sentinel]")) ||
      root.querySelector("[data-infinite-sentinel]");
    var collectionKey = root.getAttribute("data-collection-key") || "";
    var visible = 0;
    var filter = "";
    var hydrated = root.querySelectorAll("[data-infinite-item]").length;
    var loadingMore = false;
    var io = null;

    function sourceRows() {
      if (!collectionsData || !collectionKey) return null;
      var rows = collectionsData[collectionKey];
      return Array.isArray(rows) ? rows : null;
    }

    function matchingIndexes() {
      var rows = sourceRows();
      if (!rows) return null;
      var out = [];
      var q = filter;
      for (var i = 0; i < rows.length; i++) {
        var blob = collectionSearchBlob(rows[i], collectionKey).toLowerCase();
        if (!q || blob.indexOf(q) !== -1) out.push(i);
      }
      return out;
    }

    function ensureHydrated(upto) {
      var rows = sourceRows();
      if (!rows) return;
      var matches = matchingIndexes() || [];
      var need = Math.min(upto, matches.length);
      while (hydrated < need) {
        var idx = matches[hydrated];
        var html = renderCollectionItem(
          rows[idx],
          collectionKey,
          collectionsData && collectionsData.pawIcon
        );
        root.insertAdjacentHTML("beforeend", html);
        hydrated += 1;
      }
    }

    function matchingItems() {
      return Array.prototype.slice
        .call(root.querySelectorAll("[data-infinite-item]"))
        .filter(function (el) {
          return !el.classList.contains("is-search-hidden");
        });
    }

    function paint() {
      var rows = sourceRows();
      if (rows) {
        ensureHydrated(visible);
      }
      var items = Array.prototype.slice.call(
        root.querySelectorAll("[data-infinite-item]")
      );
      var matched = 0;
      items.forEach(function (el) {
        var searchHidden = el.classList.contains("is-search-hidden");
        if (searchHidden) {
          el.hidden = true;
          return;
        }
        matched += 1;
        el.hidden = matched > visible;
      });
      var totalMatched = rows ? (matchingIndexes() || []).length : matched;
      if (sentinel) {
        var more = totalMatched > visible;
        sentinel.hidden = !more;
        sentinel.textContent = "";
        sentinel.removeAttribute("role");
        sentinel.removeAttribute("tabindex");
        sentinel.classList.remove("InfiniteMore");
        sentinel.setAttribute("aria-hidden", more ? "false" : "true");
      }
    }

    function revealMore() {
      if (loadingMore) return;
      var rows = sourceRows();
      var total = rows
        ? (matchingIndexes() || []).length
        : matchingItems().length;
      if (visible >= total) {
        paint();
        return;
      }
      loadingMore = true;
      visible = Math.min(total, visible + pageSize);
      paint();
      loadingMore = false;
    }

    function resetAndShowFirstPage() {
      visible = 0;
      revealMore();
    }

    function applyFilter(q) {
      filter = String(q || "")
        .trim()
        .toLowerCase();
      var rows = sourceRows();
      if (rows) {
        root.innerHTML = "";
        hydrated = 0;
        visible = 0;
        revealMore();
        var emptyId =
          collectionKey === "pets"
            ? "collections-pet-empty"
            : collectionKey === "mounts"
              ? "collections-mount-empty"
              : "collections-toy-empty";
        var emptyEl = document.getElementById(emptyId);
        if (emptyEl) {
          emptyEl.hidden = (matchingIndexes() || []).length > 0;
        }
        return;
      }
      // Legacy DOM-only grids
      var attr =
        collectionKey === "toys"
          ? "data-toy-name"
          : collectionKey === "mounts"
            ? "data-mount-name"
            : "data-pet-name";
      Array.prototype.forEach.call(
        root.querySelectorAll("[data-infinite-item]"),
        function (el) {
          var name = (el.getAttribute(attr) || "").toLowerCase();
          var on = !filter || name.indexOf(filter) !== -1;
          el.classList.toggle("is-search-hidden", !on);
        }
      );
      resetAndShowFirstPage();
    }

    root.__baInfiniteReset = resetAndShowFirstPage;
    root.__baInfinitePaint = paint;
    root.__baInfiniteFilter = applyFilter;

    if (sentinel && typeof IntersectionObserver === "function") {
      sentinel.hidden = true;
      sentinel.textContent = "";
      sentinel.classList.remove("InfiniteMore");
      io = new IntersectionObserver(
        function (entries) {
          for (var i = 0; i < entries.length; i++) {
            if (entries[i].isIntersecting) {
              revealMore();
              break;
            }
          }
        },
        { root: null, rootMargin: "240px 0px", threshold: 0 }
      );
      io.observe(sentinel);
    } else if (sentinel) {
      // Very old browsers: keep a quiet click fallback without "Show N more" chrome.
      sentinel.hidden = true;
      sentinel.addEventListener("click", function (ev) {
        ev.preventDefault();
        revealMore();
      });
    }

    // SSR already painted first page — count those as visible/hydrated.
    visible = root.querySelectorAll("[data-infinite-item]").length || pageSize;
    paint();
  }

  document.querySelectorAll("[data-infinite-root]").forEach(setupInfiniteRoot);

  /* Collections: Pet Journal / Mounts / Toys subnav + search */
  var collectionsRoot = document.getElementById("tab-collections");
  if (collectionsRoot) {
    var subnavBtns = collectionsRoot.querySelectorAll(
      "[data-collections-panel]"
    );
    function showCollectionsPanel(id) {
      subnavBtns.forEach(function (b) {
        b.classList.toggle("is-active", b.getAttribute("data-collections-panel") === id);
      });
      collectionsRoot
        .querySelectorAll("[data-collections-body]")
        .forEach(function (panel) {
          panel.hidden = panel.getAttribute("data-collections-body") !== id;
        });
      // Re-check sentinels after a panel becomes visible.
      collectionsRoot.querySelectorAll("[data-infinite-root]").forEach(function (root) {
        if (typeof root.__baInfinitePaint === "function") root.__baInfinitePaint();
      });
    }
    subnavBtns.forEach(function (btn) {
      btn.addEventListener("click", function () {
        showCollectionsPanel(btn.getAttribute("data-collections-panel"));
      });
    });

    function bindCollectionSearch(inputId) {
      var input = document.getElementById(inputId);
      if (!input) return;
      input.addEventListener("input", function () {
        var q = (input.value || "").trim().toLowerCase();
        var body = input.closest("[data-collections-body]");
        var infinite = body && body.querySelector("[data-infinite-root]");
        if (infinite && typeof infinite.__baInfiniteFilter === "function") {
          infinite.__baInfiniteFilter(q);
          return;
        }
      });
    }
    bindCollectionSearch("collections-pet-search");
    bindCollectionSearch("collections-mount-search");
    bindCollectionSearch("collections-toy-search");
  }
})();

// 3D viewer lives in armory-3d.js (classic script, no dynamic import)

// Local Forever tooltips (talents + items) — no Wowhead dependency
(function () {
  var tipEl = null;
  var openBtn = null;

  function ensureTip() {
    if (tipEl) return tipEl;
    tipEl = document.createElement("div");
    tipEl.className = "BaTip";
    tipEl.hidden = true;
    tipEl.setAttribute("role", "tooltip");
    document.body.appendChild(tipEl);
    return tipEl;
  }

  function escapeHtml(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function nl2brEscaped(s) {
    return escapeHtml(s).replace(/\r\n|\n|\r/g, "<br>");
  }

  function renderTalent(data) {
    var rank = Number(data.rank || 0);
    var max = Number(data.max_rank || 1);
    var ranks = Array.isArray(data.ranks) ? data.ranks : [];
    function rankText(want) {
      for (var i = 0; i < ranks.length; i++) {
        if (Number(ranks[i].rank) === want) return String(ranks[i].text || "");
      }
      return "";
    }
    var desc = String(data.description || "");
    if (!desc) desc = rankText(rank > 0 ? rank : 1);
    var next = String(data.next_rank || "");
    if (!next && rank > 0 && rank < max) next = rankText(rank + 1);

    var html =
      '<div class="BaTip-name">' +
      escapeHtml(data.name || "Talent") +
      "</div>" +
      '<div class="BaTip-rankline">Rank ' +
      rank +
      "/" +
      max +
      "</div>";
    if (Number(data.points_required) > 0) {
      html +=
        '<div class="BaTip-req">Requires ' +
        Number(data.points_required) +
        " points in " +
        escapeHtml(data.tree || "Talents") +
        "</div>";
    }
    if (data.requires) {
      html +=
        '<div class="BaTip-req">Requires ' +
        escapeHtml(data.requires) +
        "</div>";
    }
    if (desc) {
      html += '<div class="BaTip-desc">' + nl2brEscaped(desc) + "</div>";
    } else {
      html += '<div class="BaTip-desc muted">No description yet.</div>';
    }
    if (next && rank < max) {
      html +=
        '<div class="BaTip-nextLabel">Next rank:</div>' +
        '<div class="BaTip-next">' +
        nl2brEscaped(next) +
        "</div>";
    }
    return html;
  }

  function renderItem(data) {
    var q = escapeHtml(data.quality_class || "q1");
    var html =
      '<div class="BaTip-name ' +
      q +
      '">' +
      escapeHtml(data.name || "Item") +
      "</div>";
    if (data.name_description) {
      var phaseStyle = "";
      var c = data.name_description_color;
      if (c && c.r != null && c.g != null && c.b != null) {
        phaseStyle =
          ' style="color:rgba(' +
          Number(c.r) +
          "," +
          Number(c.g) +
          "," +
          Number(c.b) +
          "," +
          (c.a != null ? Number(c.a) : 1) +
          ')"';
      }
      html +=
        '<div class="BaTip-phase"' +
        phaseStyle +
        ">" +
        escapeHtml(data.name_description) +
        "</div>";
    }
    if (Number(data.level) > 0) {
      html +=
        '<div class="BaTip-ilvl">Item Level ' + Number(data.level) + "</div>";
    }
    if (data.binding) {
      html +=
        '<div class="BaTip-line">' + escapeHtml(data.binding) + "</div>";
    }
    if (data.unique) {
      html += '<div class="BaTip-line">Unique</div>';
    }
    if (data.slot_label || data.subclass) {
      html += '<div class="BaTip-slotRow">';
      html +=
        '<span class="BaTip-slot">' +
        escapeHtml(data.slot_label || "") +
        "</span>";
      if (data.subclass) {
        html +=
          '<span class="BaTip-subclass">' +
          escapeHtml(data.subclass) +
          "</span>";
      }
      html += "</div>";
    }
    var weapon = data.weapon;
    if (weapon && (weapon.damage_display || weapon.damage_min)) {
      html += '<div class="BaTip-weaponRow">';
      html +=
        '<span>' +
        escapeHtml(
          weapon.damage_display ||
            weapon.damage_min + " - " + weapon.damage_max + " Damage"
        ) +
        "</span>";
      if (Number(weapon.speed) > 0) {
        html +=
          '<span>Speed ' + Number(weapon.speed).toFixed(2) + "</span>";
      }
      html += "</div>";
      if (Number(weapon.dps) > 0) {
        html +=
          '<div class="BaTip-dps">(' +
          Number(weapon.dps).toFixed(2) +
          " damage per second)</div>";
      }
    }
    if (Number(data.armor) > 0) {
      html +=
        '<div class="BaTip-armor">' + Number(data.armor) + " Armor</div>";
    }
    var stats = Array.isArray(data.stats) ? data.stats : [];
    if (stats.length) {
      html += '<div class="BaTip-stats">';
      stats.forEach(function (line) {
        var text = typeof line === "string" ? line : String((line && line.text) || "");
        if (!text) return;
        var cls = "BaTip-stat";
        if (line && line.negated) cls += " is-negated";
        if (line && line.equip_bonus) cls += " is-bonus";
        html += '<div class="' + cls + '">' + escapeHtml(text) + "</div>";
      });
      html += "</div>";
    }
    var enchants = Array.isArray(data.enchants) ? data.enchants : [];
    enchants.forEach(function (line) {
      html +=
        '<div class="BaTip-enchant">' + escapeHtml(line) + "</div>";
    });
    var sockets = Array.isArray(data.sockets) ? data.sockets : [];
    sockets.forEach(function (line) {
      html +=
        '<div class="BaTip-socket">' + escapeHtml(line) + "</div>";
    });
    if (data.durability) {
      html +=
        '<div class="BaTip-line">Durability ' +
        escapeHtml(String(data.durability).replace("/", " / ")) +
        "</div>";
    }
    if (Number(data.required_level) > 0) {
      html +=
        '<div class="BaTip-line">Requires Level ' +
        Number(data.required_level) +
        "</div>";
    }
    var spells = Array.isArray(data.spells) ? data.spells : [];
    spells.forEach(function (line) {
      html +=
        '<div class="BaTip-effect">' + nl2brEscaped(line) + "</div>";
    });
    ["equip", "use", "chance_on_hit"].forEach(function (key) {
      if (data[key]) {
        html +=
          '<div class="BaTip-effect">' +
          nl2brEscaped(data[key]) +
          "</div>";
      }
    });
    var setInfo = data.set;
    if (typeof setInfo === "string" && setInfo) {
      html += '<div class="BaTip-set">' + escapeHtml(setInfo) + "</div>";
    } else if (setInfo && typeof setInfo === "object") {
      html +=
        '<div class="BaTip-set">' +
        escapeHtml(setInfo.display || setInfo.name || "Set") +
        "</div>";
      var setItems = Array.isArray(setInfo.items) ? setInfo.items : [];
      setItems.forEach(function (piece) {
        if (!piece || !piece.name) return;
        html +=
          '<div class="BaTip-setItem' +
          (piece.equipped ? " is-equipped" : "") +
          '">' +
          escapeHtml(piece.name) +
          "</div>";
      });
      var setFx = Array.isArray(setInfo.effects) ? setInfo.effects : [];
      setFx.forEach(function (fx) {
        if (!fx || !fx.text) return;
        html +=
          '<div class="BaTip-setEffect' +
          (fx.active ? " is-active" : "") +
          '">' +
          escapeHtml(fx.text) +
          "</div>";
      });
    }
    if (data.description) {
      html +=
        '<div class="BaTip-desc">' +
        nl2brEscaped(data.description) +
        "</div>";
    }
    if (data.flavor) {
      html +=
        '<div class="BaTip-flavor">' +
        nl2brEscaped(data.flavor) +
        "</div>";
    }
    if (data.sell_price) {
      html +=
        '<div class="BaTip-sell">Sell Price: <span class="BaTip-money">' +
        escapeHtml(data.sell_price) +
        "</span></div>";
    }
    return html;
  }

  function positionTip(anchor) {
    var el = ensureTip();
    var rect = anchor.getBoundingClientRect();
    var pad = 10;
    var tipW = el.offsetWidth || 260;
    var tipH = el.offsetHeight || 120;
    var left = rect.left + rect.width / 2 - tipW / 2;
    var top = rect.top - tipH - pad;
    if (top < pad) {
      top = rect.bottom + pad;
    }
    if (top + tipH > window.innerHeight - pad) {
      top = Math.max(pad, window.innerHeight - tipH - pad);
    }
    if (left < pad) left = pad;
    if (left + tipW > window.innerWidth - pad) {
      left = window.innerWidth - tipW - pad;
    }
    // Fixed to viewport — no page scroll jump when opening tips.
    el.style.left = Math.round(left) + "px";
    el.style.top = Math.round(top) + "px";
  }

  function closeTip() {
    if (!tipEl) return;
    tipEl.hidden = true;
    tipEl.innerHTML = "";
    if (openBtn) {
      openBtn.classList.remove("is-tip-open");
      openBtn = null;
    }
  }

  function openTip(btn, data) {
    var el = ensureTip();
    if (openBtn === btn && !el.hidden) {
      closeTip();
      return;
    }
    closeTip();
    var html =
      data.kind === "talent" ? renderTalent(data) : renderItem(data);
    el.innerHTML = html;
    el.hidden = false;
    openBtn = btn;
    btn.classList.add("is-tip-open");
    positionTip(btn);
  }

  var itemTips = {};
  try {
    var tipNode = document.getElementById("ba-item-tips");
    if (tipNode && tipNode.textContent) {
      itemTips = JSON.parse(tipNode.textContent) || {};
    }
  } catch (err) {
    itemTips = {};
  }

  var toyTips = {};
  try {
    var toyTipNode = document.getElementById("ba-toy-tips");
    if (toyTipNode && toyTipNode.textContent) {
      toyTips = JSON.parse(toyTipNode.textContent) || {};
    }
  } catch (err) {
    toyTips = {};
  }

  var appearanceBar = document.getElementById("ba-appearance");
  if (appearanceBar) {
    var modeNow =
      (document.getElementById("model_3d") &&
        document.getElementById("model_3d").getAttribute("data-appearance")) ||
      appearanceBar.getAttribute("data-mode") ||
      "transmog";
    appearanceBar.querySelectorAll("[data-appearance]").forEach(function (b) {
      b.classList.toggle(
        "is-active",
        b.getAttribute("data-appearance") === modeNow
      );
    });
    appearanceBar.addEventListener("click", function (ev) {
      var btn = ev.target && ev.target.closest
        ? ev.target.closest("[data-appearance]")
        : null;
      if (!btn) return;
      var mode = btn.getAttribute("data-appearance") || "transmog";
      if (typeof window.__baSetModelAppearance === "function") {
        window.__baSetModelAppearance(mode);
      }
    });
  }

  document.addEventListener("click", function (ev) {
    var slotBtn =
      ev.target && ev.target.closest
        ? ev.target.closest("[data-ba-tip-slot]")
        : null;
    if (slotBtn) {
      ev.preventDefault();
      var slot = slotBtn.getAttribute("data-ba-tip-slot") || "";
      var slotData = itemTips[slot] || { kind: "item", name: "Unknown" };
      openTip(slotBtn, slotData);
      return;
    }
    var toyBtn =
      ev.target && ev.target.closest
        ? ev.target.closest("[data-ba-tip-toy]")
        : null;
    if (toyBtn) {
      ev.preventDefault();
      var toyId = toyBtn.getAttribute("data-ba-tip-toy") || "";
      var toyData =
        toyTips[toyId] ||
        toyTips[String(toyId)] || {
          kind: "item",
          name: toyBtn.getAttribute("aria-label") || "Toy",
          slot_label: "Toy",
          subclass: "Toy",
          quality_class: "q1",
        };
      openTip(toyBtn, toyData);
      return;
    }
    var btn = ev.target && ev.target.closest
      ? ev.target.closest("[data-ba-tip]")
      : null;
    if (btn) {
      ev.preventDefault();
      var raw = btn.getAttribute("data-ba-tip") || "{}";
      var data;
      try {
        data = JSON.parse(raw);
      } catch (err) {
        data = { kind: "item", name: "Unknown" };
      }
      openTip(btn, data || {});
      return;
    }
    if (tipEl && !tipEl.hidden && tipEl.contains(ev.target)) {
      return;
    }
    closeTip();
  });

  document.addEventListener("keydown", function (ev) {
    if (ev.key === "Escape") closeTip();
  });

  window.addEventListener(
    "resize",
    function () {
      if (openBtn && tipEl && !tipEl.hidden) positionTip(openBtn);
    },
    { passive: true }
  );

  window.addEventListener(
    "scroll",
    function () {
      if (openBtn && tipEl && !tipEl.hidden) positionTip(openBtn);
    },
    { passive: true }
  );

  // Fit each talent canvas to stage width (no horizontal scroll).
  function fitRetailTalentStages(scope) {
    var root = scope || document;
    root.querySelectorAll(".RetailTalentTree-stage").forEach(function (stage) {
      if (stage.closest("[hidden]")) return;
      var canvas = stage.querySelector(".RetailTalentTree-canvas");
      if (!canvas) return;
      var styles = window.getComputedStyle(stage);
      var designW = parseFloat(styles.getPropertyValue("--talent-dw")) || 900;
      var designH = parseFloat(styles.getPropertyValue("--talent-dh")) || 1080;
      var width = stage.clientWidth || stage.offsetWidth || 0;
      if (width <= 0) return;
      var scale = Math.min(1, width / designW);
      stage.style.setProperty("--talent-scale", String(scale));
      stage.style.height = designH * scale + "px";
    });
  }

  // Retail specialization tabs + copy talent build.
  document.querySelectorAll("[data-retail-specs]").forEach(function (root) {
    var tabs = root.querySelectorAll(".RetailSpecs-tab");
    var boards = root.querySelectorAll("[data-retail-board]");
    var copyBtn = root.querySelector("[data-retail-copy]");
    var activeLine = root.querySelector("[data-retail-active-line]");
    if (!tabs.length) return;

    function setCopyCode(code) {
      if (!copyBtn) return;
      code = code || "";
      copyBtn.setAttribute("data-loadout-code", code);
      copyBtn.disabled = !code;
      copyBtn.classList.remove("is-copied");
      copyBtn.title = code || "No loadout code";
      var label = copyBtn.querySelector(".RetailSpecs-copyLabel");
      if (label) label.textContent = "Copy build";
    }

    function setActiveLine(name, hero) {
      if (!activeLine) return;
      activeLine.replaceChildren();
      activeLine.appendChild(document.createTextNode(name || "Specialization"));
      if (hero) {
        var sep = document.createElement("span");
        sep.className = "RetailSpecs-activeSep";
        sep.textContent = "·";
        var heroEl = document.createElement("span");
        heroEl.className = "RetailSpecs-heroName";
        heroEl.textContent = hero;
        activeLine.appendChild(document.createTextNode(" "));
        activeLine.appendChild(sep);
        activeLine.appendChild(document.createTextNode(" "));
        activeLine.appendChild(heroEl);
      }
    }

    function showSpec(name) {
      var activeCode = "";
      var heroName = "";
      tabs.forEach(function (tab) {
        var on = tab.getAttribute("data-retail-spec") === name;
        tab.classList.toggle("is-active", on);
        if (on) {
          tab.setAttribute("aria-current", "true");
          activeCode = tab.getAttribute("data-loadout-code") || "";
          heroName = tab.getAttribute("data-hero-name") || "";
        } else {
          tab.removeAttribute("aria-current");
        }
      });
      boards.forEach(function (board) {
        var on = board.getAttribute("data-retail-board") === name;
        board.hidden = !on;
        board.classList.toggle("is-active", on);
        if (on) {
          activeCode = board.getAttribute("data-loadout-code") || activeCode;
        }
      });
      setActiveLine(name, heroName);
      setCopyCode(activeCode);
      window.requestAnimationFrame(function () {
        fitRetailTalentStages(root);
      });
    }

    tabs.forEach(function (tab) {
      tab.addEventListener("click", function () {
        showSpec(tab.getAttribute("data-retail-spec") || "");
      });
    });

    if (copyBtn) {
      copyBtn.addEventListener("click", function () {
        var code = copyBtn.getAttribute("data-loadout-code") || "";
        if (!code) return;
        var label = copyBtn.querySelector(".RetailSpecs-copyLabel");
        function markCopied() {
          copyBtn.classList.add("is-copied");
          if (label) label.textContent = "Copied";
          window.setTimeout(function () {
            copyBtn.classList.remove("is-copied");
            if (label) label.textContent = "Copy build";
          }, 1600);
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(code).then(markCopied).catch(function () {
            window.prompt("Copy talent build", code);
          });
        } else {
          window.prompt("Copy talent build", code);
          markCopied();
        }
      });
    }
  });

  fitRetailTalentStages(document);
  window.addEventListener(
    "resize",
    function () {
      fitRetailTalentStages(document);
    },
    { passive: true }
  );
})();
