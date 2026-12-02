/**
 * Forever paperdoll 3D — local ESM.
 * Forever HD/SD portrait is a second character that overlaps the weapon row;
 * keep it hidden whenever 3D is active and only restore it if 3D fails.
 */
import { generateModels } from "./vendor/wow-model-viewer.js";

(async function () {
  var el = document.getElementById("model_3d");
  if (!el) return;

  var render = document.getElementById("ba-render");
  var contentPath = el.getAttribute("data-content-path") || "";
  var env = el.getAttribute("data-env") || "live";
  // Honor last Tmog/Gear choice across soft reloads.
  try {
    var prefer = sessionStorage.getItem("ba-appearance");
    if (prefer === "real" || prefer === "transmog") {
      var preferredRaw = el.getAttribute(
        prefer === "real" ? "data-character-real" : "data-character-transmog"
      );
      if (preferredRaw) {
        el.setAttribute("data-character", preferredRaw);
        el.setAttribute("data-appearance", prefer);
      }
    }
  } catch (e) {}

  var character;
  try {
    character = JSON.parse(el.getAttribute("data-character") || "{}");
  } catch (e) {
    return;
  }
  if (!character || !character.race) return;

  window.__baSetModelAppearance = function (mode) {
    var nextMode = mode === "real" ? "real" : "transmog";
    var raw = el.getAttribute(
      nextMode === "real" ? "data-character-real" : "data-character-transmog"
    );
    if (!raw) return;
    var nextCharacter;
    try {
      nextCharacter = JSON.parse(raw);
    } catch (e) {
      return;
    }
    if (!nextCharacter || !nextCharacter.race) return;
    try {
      sessionStorage.setItem("ba-appearance", nextMode);
    } catch (e) {}
    el.setAttribute("data-character", raw);
    el.setAttribute("data-appearance", nextMode);
    var bar = document.getElementById("ba-appearance");
    if (bar) {
      bar.setAttribute("data-mode", nextMode);
      bar.querySelectorAll("[data-appearance]").forEach(function (b) {
        b.classList.toggle(
          "is-active",
          b.getAttribute("data-appearance") === nextMode
        );
      });
    }
    // Rebuild the paperdoll in place — avoid a full profile reload.
    if (typeof window.__baBootModel === "function") {
      window.__baBootModel(nextCharacter);
      return;
    }
    window.location.reload();
  };

  function sleep(ms) {
    return new Promise(function (r) {
      setTimeout(r, ms);
    });
  }

  function raf() {
    return new Promise(function (r) {
      requestAnimationFrame(function () {
        requestAnimationFrame(r);
      });
    });
  }

  /** 3D in progress / live — never show Forever portrait (the “weapon guy”). */
  function hideForeverPortrait() {
    if (!render) return;
    render.classList.remove("show-fallback-portrait");
    render.classList.remove("has-live-3d");
    render.classList.add("has-3d-stage");
  }

  /** Live WebGL character is up. */
  function showLive() {
    el.classList.remove("is-loading", "is-failed");
    el.classList.add("is-ready");
    if (render) {
      render.classList.add("has-live-3d");
      render.classList.remove("has-3d-stage");
      render.classList.remove("show-fallback-portrait");
    }
  }

  /** 3D gave up — inject Forever portrait only then (not present in DOM by default). */
  function showFallbackPortrait() {
    el.classList.add("is-failed");
    el.classList.remove("is-loading", "is-ready");
    if (!render) return;
    render.classList.remove("has-live-3d");
    render.classList.remove("has-3d-stage");
    render.classList.add("show-fallback-portrait");
    if (render.querySelector(".CharacterProfile-image")) return;
    var hd = render.getAttribute("data-fallback-hd") || "";
    var sd = render.getAttribute("data-fallback-sd") || hd;
    var shadow = render.getAttribute("data-fallback-shadow") || "";
    var alt = render.getAttribute("data-fallback-alt") || "";
    if (shadow) {
      var sh = document.createElement("img");
      sh.className = "CharacterProfile-shadow";
      sh.src = shadow;
      sh.alt = "";
      sh.setAttribute("aria-hidden", "true");
      render.appendChild(sh);
    }
    if (hd) {
      var hdImg = document.createElement("img");
      hdImg.className = "CharacterProfile-image is-hd";
      hdImg.src = hd;
      hdImg.alt = alt;
      render.appendChild(hdImg);
      if (sd) {
        var sdImg = document.createElement("img");
        sdImg.className = "CharacterProfile-image is-sd";
        sdImg.src = sd;
        sdImg.alt = "";
        sdImg.hidden = true;
        render.appendChild(sdImg);
      }
    }
  }

  function getRenderer(viewer) {
    return viewer && (viewer.renderer || viewer);
  }

  function actorList(viewer) {
    var r = getRenderer(viewer);
    return (r && r.actors) || viewer.actors || [];
  }

  async function awaitReady(viewer, timeoutMs) {
    var r = getRenderer(viewer);
    var promises = (r && r.actorPromises) || viewer.actorPromises || [];
    if (promises && promises.length) {
      try {
        await Promise.race([
          Promise.all(
            promises.map(function (p) {
              return Promise.resolve(p).catch(function () {
                return null;
              });
            })
          ),
          sleep(Math.min(timeoutMs, 4000)),
        ]);
      } catch (e) {}
    }

    var isQ =
      typeof ZamModelViewer !== "undefined" &&
      typeof ZamModelViewer.isQuiescent === "function"
        ? ZamModelViewer.isQuiescent
        : null;

    var start = Date.now();
    var sawActorAt = 0;
    var quiet = 0;
    while (Date.now() - start < timeoutMs) {
      if (actorList(viewer).length > 0) {
        if (!sawActorAt) sawActorAt = Date.now();
        // Paint ASAP once an actor exists — don't wait forever for quiescent.
        if (Date.now() - sawActorAt >= 120) return true;
      }
      if (isQ) {
        try {
          if (isQ(viewer) && sawActorAt) {
            quiet++;
            if (quiet >= 2) return true;
          } else {
            quiet = 0;
          }
        } catch (e) {
          quiet = 0;
        }
      } else if (sawActorAt) {
        await sleep(200);
        return true;
      }
      await sleep(50);
    }
    return !!sawActorAt;
  }

  /**
   * Resize via Zam onResize only. Never assign canvas.width (clears buffer).
   * Snapshot auto-frame values so applyPaperdollFrame can adjust without compounding.
   */
  function syncSize(viewer) {
    var box = el.getBoundingClientRect();
    var canvas = el.querySelector("canvas");
    if (!canvas || box.width < 40 || box.height < 40) return false;
    var w = Math.max(1, Math.round(box.width));
    var h = Math.max(1, Math.round(box.height));
    var aspect = w / h;
    try {
      var r = getRenderer(viewer);
      if (r && typeof r.onResize === "function") {
        r.onResize(w, h, aspect);
      } else if (r && typeof r.resize === "function") {
        r.resize(w, h);
        if (viewer.aspect != null) viewer.aspect = aspect;
      }
      canvas.style.width = "100%";
      canvas.style.height = "100%";
      // Do not force Stand here — resize would interrupt Walk/Dance/etc.
      // Capture Zam's post-resize auto frame as the baseline for our paperdoll bias.
      if (r && typeof r.distance === "number" && r.distance > 0) {
        viewer.__baAutoDist = r.distance;
      }
      if (r && r.lookAt && typeof r.lookAt.y === "number") {
        viewer.__baAutoLookY = r.lookAt.y;
      } else if (r && typeof r.elevation === "number") {
        viewer.__baAutoElev = r.elevation;
      }
    } catch (e) {}
    return true;
  }

  /**
   * Fit full body (both feet) in the lowered paperdoll stage.
   * Must run after syncSize. Uses absolute values from the last auto snapshot.
   */
  function applyPaperdollFrame(viewer) {
    try {
      var r = getRenderer(viewer);
      if (!r) return;
      var base =
        typeof viewer.__baAutoDist === "number" && viewer.__baAutoDist > 0
          ? viewer.__baAutoDist
          : typeof r.distance === "number"
            ? r.distance
            : 0;
      if (!(base > 0)) return;

      // Slight zoom-out from auto-fit so soles clear the stage edge.
      var next = base * 1.08;
      if (typeof viewer.setDistance === "function") viewer.setDistance(next);
      else r.distance = next;

      // Look a bit higher (chest) so the body sits lower in the canvas; the
      // taller lowered stage keeps both feet inside the clip.
      if (r.lookAt && typeof r.lookAt.y === "number") {
        var baseY =
          typeof viewer.__baAutoLookY === "number"
            ? viewer.__baAutoLookY
            : r.lookAt.y;
        r.lookAt.y = baseY + Math.max(0.12, Math.abs(next) * 0.045);
      } else if (typeof r.elevation === "number") {
        var baseE =
          typeof viewer.__baAutoElev === "number" ? viewer.__baAutoElev : r.elevation;
        r.elevation = baseE + 0.06;
      }
    } catch (e) {}
  }

  function destroyViewer(viewer) {
    try {
      if (viewer && viewer.__baZenithLock) clearInterval(viewer.__baZenithLock);
    } catch (e) {}
    try {
      if (viewer && typeof viewer.destroy === "function") viewer.destroy();
    } catch (e) {}
    try {
      var r = getRenderer(viewer);
      if (r && typeof r.destroy === "function") r.destroy();
    } catch (e) {}
  }

  el.hidden = false;
  el.classList.add("is-loading");
  el.classList.remove("is-ready", "is-failed");
  hideForeverPortrait(); // kill the weapon-row “second guy” immediately

  window.CONTENT_PATH = contentPath;
  window.WOTLK_TO_RETAIL_DISPLAY_ID_API =
    window.WOTLK_TO_RETAIL_DISPLAY_ID_API ||
    "https://wotlk.murlocvillage.com/api/items";

  /** Zam ChrModelId for races where race*2-1+gender 404s (Dracthyr, Earthen…). */
  var CHR_MODEL_IDS = {
    "52_0": 89,
    "52_1": 128,
    "70_0": 89,
    "70_1": 128,
    "75_0": 127,
    "75_1": 128,
    "76_0": 127,
    "76_1": 128,
    "84_0": 195,
    "84_1": 196,
    "25_0": 47,
    "25_1": 48,
    "26_0": 47,
    "26_1": 48,
  };

  function resolveViewerCharacter(raw) {
    if (!raw || !raw.race) return raw;
    var race = parseInt(raw.race_id || raw.race, 10) || 0;
    var gender = parseInt(raw.gender, 10) > 0 ? 1 : 0;
    var chrId =
      parseInt(raw.chr_model_id, 10) ||
      CHR_MODEL_IDS[race + "_" + gender] ||
      race * 2 - 1 + gender;
    // Viewer fetches meta/character/{race*2-1+gender}.json — invent race so the
    // formula lands on the real Zam ChrModelId.
    var viewerRace = Math.floor((chrId + 1 - gender) / 2);
    if (viewerRace < 1) viewerRace = race || 1;
    return Object.assign({}, raw, {
      race: viewerRace,
      gender: gender,
      chr_model_id: chrId,
      race_id: race || raw.race_id || viewerRace,
    });
  }

  function armorMetaSupportsRace(meta, raceId) {
    var mf = meta && meta.ModelFiles ? meta.ModelFiles : null;
    var keys = mf ? Object.keys(mf) : [];
    // No ModelFiles = texture/geoset-only piece; OK unless caller overrides.
    if (!keys.length) return "texture";
    for (var i = 0; i < keys.length; i++) {
      var rows = mf[keys[i]] || [];
      for (var j = 0; j < rows.length; j++) {
        var r = parseInt(rows[j] && rows[j].Race, 10);
        if (r === raceId || r === 0) return "yes";
      }
    }
    return "no";
  }

  async function fetchArmorMeta(slot, displayId) {
    var res = await fetch(
      contentPath + "meta/armor/" + slot + "/" + displayId + ".json",
      { credentials: "same-origin" }
    );
    if (!res || !res.ok) return null;
    return res.json();
  }

  /**
   * Older transmogs often lack Mechagnome (etc.) meshes — they hide geosets and
   * attach nothing. Swap those slots to real-gear display IDs when available.
   */
  async function filterUnsupportedArmorItems(raw) {
    if (!raw || !Array.isArray(raw.items) || !raw.items.length) return raw;
    var raceId = parseInt(raw.race_id || raw.race, 10) || 0;
    if (raceId <= 0) return raw;
    var fallbacks = raw.item_fallbacks || {};
    var armorSlots = {
      1: 1,
      3: 1,
      4: 1,
      5: 1,
      6: 1,
      7: 1,
      8: 1,
      9: 1,
      10: 1,
      16: 1,
      19: 1,
      20: 1,
    };
    var kept = await Promise.all(
      raw.items.map(async function (pair) {
        if (!pair || pair.length < 2) return null;
        var slot = parseInt(pair[0], 10) || 0;
        var displayId = parseInt(pair[1], 10) || 0;
        if (!armorSlots[slot] || displayId <= 0) return pair;
        try {
          var meta = await fetchArmorMeta(slot, displayId);
          if (!meta) return pair;
          var support = armorMetaSupportsRace(meta, raceId);
          // Geoset-only boots/pants on Mechagnome still blank the lower body.
          var needsMesh = support === "yes" || (support === "texture" && slot !== 7 && slot !== 8);
          if (needsMesh && support !== "no") return pair;

          var fb = parseInt(fallbacks[slot] || fallbacks[String(slot)], 10) || 0;
          if (fb > 0 && fb !== displayId) {
            var fbMeta = await fetchArmorMeta(slot, fb);
            if (fbMeta && armorMetaSupportsRace(fbMeta, raceId) === "yes") {
              return [slot, fb];
            }
          }
          // Last resort: omit so customization limbs can show.
          return null;
        } catch (e) {
          return pair;
        }
      })
    );
    return Object.assign({}, raw, {
      items: kept.filter(function (p) {
        return !!p;
      }),
    });
  }

  character = resolveViewerCharacter(character);

  // Race meta does not need Zam — start warming the proxy cache immediately.
  var raceGender =
    parseInt(character.chr_model_id, 10) ||
    character.race * 2 - 1 + character.gender;
  var metaWarm = Promise.all([
    fetch(contentPath + "meta/character/" + raceGender + ".json", {
      credentials: "same-origin",
    }).catch(function () {
      return null;
    }),
    fetch(
      contentPath + "meta/charactercustomization/" + raceGender + ".json",
      { credentials: "same-origin" }
    ).catch(function () {
      return null;
    }),
  ]);

  // defer scripts + module order usually means libs are ready; poll briefly if not.
  for (var i = 0; i < 60; i++) {
    if (typeof jQuery !== "undefined" && typeof ZamModelViewer !== "undefined") break;
    await sleep(16);
  }
  if (typeof jQuery === "undefined" || typeof ZamModelViewer === "undefined") {
    showFallbackPortrait();
    return;
  }

  try {
    // Don't stall boot — character/customization metas are also preloaded in <head>.
    await Promise.race([metaWarm, sleep(600)]);
  } catch (e) {}

  var lastErr = null;
  var liveViewer = null;
  var bootGeneration = 0;
  var activeResizeObserver = null;
  var activeCleanups = [];

  function clearBootSideEffects() {
    activeCleanups.forEach(function (fn) {
      try {
        fn();
      } catch (e) {}
    });
    activeCleanups = [];
    if (activeResizeObserver) {
      try {
        activeResizeObserver.disconnect();
      } catch (e) {}
      activeResizeObserver = null;
    }
  }

  async function bootModel(nextCharacter) {
    character = resolveViewerCharacter(nextCharacter || character);
    if (!character || !character.race) return;
    var gen = ++bootGeneration;
    lastErr = null;
    clearBootSideEffects();
    if (liveViewer) {
      destroyViewer(liveViewer);
      liveViewer = null;
    }
    el.innerHTML = "";
    el.hidden = false;
    el.classList.add("is-loading");
    el.classList.remove("is-ready", "is-failed");
    hideForeverPortrait();

  for (var attempt = 0; attempt < 5; attempt++) {
    if (gen !== bootGeneration) return;
    try {
      var box = el.getBoundingClientRect();
      var waits = 0;
      while ((box.width < 80 || box.height < 80) && waits < 60) {
        await sleep(50);
        box = el.getBoundingClientRect();
        waits++;
      }
      if (box.width < 80 || box.height < 80) {
        lastErr = lastErr || new Error("model stage too small");
        await sleep(350);
        continue;
      }

      var aspect = Math.max(
        0.5,
        Math.min(1.5, box.width / Math.max(1, box.height))
      );

      if (liveViewer) {
        destroyViewer(liveViewer);
        liveViewer = null;
      }
      el.innerHTML = "";
      hideForeverPortrait();
      el.classList.add("is-loading");
      el.classList.remove("is-ready", "is-failed");

      // Server already resolved race-safe armor displays — skip client meta scan.
      var bootCharacter = character;
      if (!character.armor_resolved) {
        try {
          bootCharacter = await Promise.race([
            filterUnsupportedArmorItems(character),
            sleep(800).then(function () {
              return character;
            }),
          ]);
        } catch (e) {
          bootCharacter = character;
        }
      }
      if (gen !== bootGeneration) return;

      var viewer = await generateModels(aspect, "#model_3d", bootCharacter, env);
      if (gen !== bootGeneration) {
        destroyViewer(viewer);
        return;
      }
      liveViewer = viewer;

      if (!el.querySelector("canvas")) throw new Error("no canvas");

      // Paint as soon as an actor exists — textures can finish after is-ready.
      if (!(await awaitReady(viewer, 2800))) {
        throw new Error("character actor not ready");
      }

      syncSize(viewer);
      await raf();

      if (!el.querySelector("canvas") || actorList(viewer).length < 1) {
        throw new Error("viewer incomplete after settle");
      }
      // Soft settle: show the model even if Zam is still finishing texture uploads.
      if (typeof window.__baNotifyProfileReady === "function") {
        try {
          window.__baNotifyProfileReady();
        } catch (e) {}
      }

      applyPaperdollFrame(viewer);

      // Zam uses EmoteDance / EmoteFlex / EmoteCheer / EmoteWave (not Dance/Flex).
      var ANIM_ALIASES = {
        Stand: ["Stand"],
        Walk: ["Walk"],
        Run: ["Run"],
        Dance: ["EmoteDance", "EmoteDanceOnce", "EmoteDanceSpecial", "Dance"],
        EmoteDance: ["EmoteDance", "EmoteDanceOnce", "EmoteDanceSpecial", "Dance"],
        Flex: ["EmoteFlex", "Flex"],
        EmoteFlex: ["EmoteFlex", "Flex"],
        Muscle: ["EmoteFlex", "Flex"],
        Cheer: ["EmoteCheer", "Cheer"],
        EmoteCheer: ["EmoteCheer", "Cheer"],
        Wave: ["EmoteWave", "Wave"],
        EmoteWave: ["EmoteWave", "Wave"],
      };
      function listAnims() {
        try {
          if (typeof viewer.getListAnimations === "function") {
            return viewer.getListAnimations() || [];
          }
        } catch (e) {}
        return [];
      }
      function animCandidates(wanted, fallbacksAttr) {
        var out = [];
        var seen = {};
        function push(n) {
          if (!n) return;
          var key = String(n);
          if (seen[key.toLowerCase()]) return;
          seen[key.toLowerCase()] = true;
          out.push(key);
        }
        (ANIM_ALIASES[wanted] || []).forEach(push);
        push(wanted);
        String(fallbacksAttr || "")
          .split(",")
          .forEach(function (part) {
            push(part.trim());
          });
        return out;
      }
      function resolveAnimName(wanted, available, fallbacksAttr) {
        var candidates = animCandidates(wanted, fallbacksAttr);
        if (!candidates.length) return null;
        if (!available || !available.length) return candidates[0];
        var lowerMap = {};
        available.forEach(function (a) {
          lowerMap[String(a).toLowerCase()] = a;
        });
        for (var i = 0; i < candidates.length; i++) {
          var hit = lowerMap[candidates[i].toLowerCase()];
          if (hit) return hit;
        }
        // Substring fallback: Dance → EmoteDance
        for (var j = 0; j < candidates.length; j++) {
          var needle = candidates[j].toLowerCase();
          for (var k = 0; k < available.length; k++) {
            var hay = String(available[k]).toLowerCase();
            if (hay.indexOf(needle) !== -1 || needle.indexOf(hay) !== -1) {
              return available[k];
            }
          }
        }
        return null;
      }
      window.__baSetAnimation = function (name, fallbacksAttr) {
        try {
          var available = listAnims();
          var tries = animCandidates(name, fallbacksAttr);
          var preferred = resolveAnimName(name, available, fallbacksAttr);
          if (preferred) {
            tries = [preferred].concat(
              tries.filter(function (t) {
                return t.toLowerCase() !== preferred.toLowerCase();
              })
            );
          }
          var actor =
            (viewer.renderer &&
              viewer.renderer.actors &&
              viewer.renderer.actors[0]) ||
            null;
          var used = null;
          for (var ti = 0; ti < tries.length; ti++) {
            try {
              // Prefer actor API with loop flag when available; emotes are one-shots otherwise.
              if (actor && typeof actor.setAnimation === "function") {
                actor.setAnimation(tries[ti], true);
              } else if (typeof viewer.setAnimation === "function") {
                viewer.setAnimation(tries[ti]);
              }
              used = tries[ti];
              break;
            } catch (errTry) {}
          }
          if (typeof viewer.setAnimPaused === "function") {
            viewer.setAnimPaused(false);
          }
          return used;
        } catch (e) {
          console.warn("setAnimation failed", name, e);
          return null;
        }
      };
      try {
        var animBar = document.getElementById("ba-anims");
        if (animBar) {
          var available = listAnims();
          animBar.querySelectorAll("[data-anim]").forEach(function (btn) {
            var want = btn.getAttribute("data-anim");
            var fb = btn.getAttribute("data-anim-fallbacks");
            // Keep buttons visible; only hide when we know the model lacks every alias.
            if (available && available.length && !resolveAnimName(want, available, fb)) {
              btn.hidden = true;
            } else {
              btn.hidden = false;
            }
          });
          var prefer2d =
            render && render.classList.contains("prefer-2d");
          animBar.hidden = !!prefer2d;
        }
        window.__baSetAnimation("Stand");
      } catch (e) {}

      // Yaw only — lock pitch/zenith so drag never tilts up/down.
      var lockedZenith = Math.PI / 2;
      function lockYawOnly() {
        try {
          if (typeof viewer.setZenith === "function") viewer.setZenith(lockedZenith);
          var rr = getRenderer(viewer);
          if (rr && typeof rr.zenith === "number") rr.zenith = lockedZenith;
        } catch (e) {}
      }
      lockYawOnly();
      var zenithLock = setInterval(lockYawOnly, 50);
      viewer.__baZenithLock = zenithLock;

      showLive();

      // Keep WebGL clear transparent so the Forever race background shows through.
      var canvas = null;
      try {
        canvas = el.querySelector("canvas");
        if (canvas) {
          var gl = canvas.getContext("webgl2") || canvas.getContext("webgl");
          if (gl && gl.clearColor) {
            var _clear = gl.clear.bind(gl);
            gl.clearColor(0, 0, 0, 0);
            gl.clear = function (mask) {
              gl.clearColor(0, 0, 0, 0);
              return _clear(mask);
            };
          }
        }
      } catch (e) {}

      // Custom controls: vertical swipe/wheel scrolls the page; horizontal drag
      // rotates yaw. Strip Zam's own drag/zoom handlers so they can't steal scroll.
      try {
        el.style.pointerEvents = "auto";
        el.style.touchAction = "pan-y";
        if (canvas) {
          canvas.style.pointerEvents = "auto";
          canvas.style.touchAction = "pan-y";
        }

        if (window.jQuery) {
          var $ = window.jQuery;
          [el, canvas, getRenderer(viewer)].filter(Boolean).forEach(function (node) {
            try {
              $(node).off(
                "touchstart touchmove touchend touchcancel mousedown mousemove mouseup mouseleave wheel mousewheel DOMMouseScroll"
              );
            } catch (e) {}
          });
        }

        function passWheelThrough(ev) {
          ev.stopImmediatePropagation();
        }
        el.addEventListener("wheel", passWheelThrough, true);
        if (canvas) canvas.addEventListener("wheel", passWheelThrough, true);
        activeCleanups.push(function () {
          el.removeEventListener("wheel", passWheelThrough, true);
          if (canvas) canvas.removeEventListener("wheel", passWheelThrough, true);
        });

        var mode = null; // null | 'scroll' | 'yaw'
        var lastX = 0;
        var startX = 0;
        var startY = 0;
        var yawSensitivity = 0.01;

        function readAzimuth() {
          try {
            if (typeof viewer.getAzimuth === "function") return viewer.getAzimuth();
            var rr = getRenderer(viewer);
            if (rr && typeof rr.azimuth === "number") return rr.azimuth;
          } catch (e) {}
          return 0;
        }
        function writeAzimuth(a) {
          try {
            if (typeof viewer.setAzimuth === "function") viewer.setAzimuth(a);
            var rr = getRenderer(viewer);
            if (rr) rr.azimuth = a;
          } catch (e) {}
          lockYawOnly();
        }
        function pointFromEvent(ev) {
          if (ev.touches && ev.touches[0]) return ev.touches[0];
          if (ev.changedTouches && ev.changedTouches[0]) return ev.changedTouches[0];
          return ev;
        }
        function onDown(ev) {
          var p = pointFromEvent(ev);
          startX = lastX = p.clientX;
          startY = p.clientY;
          mode = null;
        }
        function onMove(ev) {
          var p = pointFromEvent(ev);
          var dx = p.clientX - startX;
          var dy = p.clientY - startY;
          if (mode == null && (Math.abs(dx) > 10 || Math.abs(dy) > 10)) {
            mode = Math.abs(dx) > Math.abs(dy) ? "yaw" : "scroll";
            if (mode === "yaw") {
              el.classList.add("is-yawing");
              el.style.touchAction = "none";
              try {
                el.setPointerCapture && ev.pointerId != null && el.setPointerCapture(ev.pointerId);
              } catch (e) {}
            }
          }
          if (mode === "yaw") {
            if (ev.cancelable) ev.preventDefault();
            ev.stopPropagation();
            var step = p.clientX - lastX;
            lastX = p.clientX;
            // Drag right → rotate character right (match typical armory feel)
            writeAzimuth(readAzimuth() - step * yawSensitivity);
          }
        }
        function onUp() {
          mode = null;
          el.classList.remove("is-yawing");
          el.style.touchAction = "pan-y";
          lockYawOnly();
        }

        el.addEventListener("pointerdown", onDown, { passive: true });
        el.addEventListener("pointermove", onMove, { passive: false });
        el.addEventListener("pointerup", onUp, { passive: true });
        el.addEventListener("pointercancel", onUp, { passive: true });
        el.addEventListener("touchstart", onDown, { passive: true });
        el.addEventListener("touchmove", onMove, { passive: false });
        el.addEventListener("touchend", onUp, { passive: true });
        el.addEventListener("touchcancel", onUp, { passive: true });
        activeCleanups.push(function () {
          el.removeEventListener("pointerdown", onDown, { passive: true });
          el.removeEventListener("pointermove", onMove, { passive: false });
          el.removeEventListener("pointerup", onUp, { passive: true });
          el.removeEventListener("pointercancel", onUp, { passive: true });
          el.removeEventListener("touchstart", onDown, { passive: true });
          el.removeEventListener("touchmove", onMove, { passive: false });
          el.removeEventListener("touchend", onUp, { passive: true });
          el.removeEventListener("touchcancel", onUp, { passive: true });
        });
      } catch (e) {}


      if (typeof ResizeObserver !== "undefined") {
        var resizeTimer = null;
        activeResizeObserver = new ResizeObserver(function () {
          clearTimeout(resizeTimer);
          resizeTimer = setTimeout(function () {
            syncSize(viewer);
            applyPaperdollFrame(viewer);
            lockYawOnly();
          }, 150);
        });
        activeResizeObserver.observe(el);
      }

      lastErr = null;
      break;
    } catch (err) {
      if (gen !== bootGeneration) return;
      lastErr = err;
      console.warn("armory 3D attempt " + (attempt + 1), err);
      hideForeverPortrait();
      el.classList.remove("is-ready");
      el.classList.add("is-loading");
      if (liveViewer) {
        destroyViewer(liveViewer);
        liveViewer = null;
      }
      await sleep(450 * (attempt + 1));
    }
  }

  if (gen !== bootGeneration) return;
  if (lastErr || !el.classList.contains("is-ready")) {
    if (lastErr) console.error(lastErr);
    if (liveViewer) destroyViewer(liveViewer);
    el.innerHTML = "";
    showFallbackPortrait(); // never leave a blank black stage
  }
  if (typeof window.__baNotifyProfileReady === "function") {
    try {
      window.__baNotifyProfileReady();
    } catch (e) {}
  }
  }

  window.__baBootModel = bootModel;
  await bootModel(character);
})();
