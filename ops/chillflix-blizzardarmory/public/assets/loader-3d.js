/**
 * Page-loader workshop NPC — retail Zam gnome/goblin with a mining pick,
 * looping a dig / WorkMine anim. No separate prop canvas (table framing failed).
 */
import { generateModels } from "./vendor/wow-model-viewer.js";

var liveViewer = null;
var bootToken = 0;
var bootInFlight = false;
var yawTimer = null;
var watching = false;

// Mining Pick (item 2901) — 2H axe subclass, so slot 17 (not 13/21).
var PICK_SLOT = 17;
var PICK_DISPLAY_ID = 1379;

function sleep(ms) {
  return new Promise(function (r) {
    setTimeout(r, ms);
  });
}

function getRenderer(viewer) {
  return viewer && (viewer.renderer || viewer);
}

function pageLoaderEl() {
  return document.getElementById("ba-page-loader");
}

function loaderVisible() {
  var el = pageLoaderEl();
  return !!(el && !el.hidden);
}

function destroyLoaderModel() {
  bootToken += 1;
  bootInFlight = false;
  if (yawTimer) {
    clearInterval(yawTimer);
    yawTimer = null;
  }
  if (liveViewer) {
    try {
      if (typeof liveViewer.destroy === "function") liveViewer.destroy();
    } catch (e) {}
    try {
      var r = getRenderer(liveViewer);
      if (r && typeof r.destroy === "function") r.destroy();
    } catch (e) {}
    liveViewer = null;
  }
  var host = document.getElementById("ba-loader-model");
  if (host) {
    host.classList.remove("is-ready");
    while (host.firstChild) host.removeChild(host.firstChild);
  }
  var fallback = document.getElementById("ba-loader-fallback");
  if (fallback) fallback.hidden = true;
}

function clearCanvas(host) {
  try {
    var canvas = host && host.querySelector("canvas");
    var gl = canvas && (canvas.getContext("webgl2") || canvas.getContext("webgl"));
    if (gl && gl.clearColor) {
      var _clear = gl.clear.bind(gl);
      gl.clearColor(0, 0, 0, 0);
      gl.clear = function (mask) {
        gl.clearColor(0, 0, 0, 0);
        return _clear(mask);
      };
    }
  } catch (e) {}
}

async function waitForLibs(maxMs) {
  var start = Date.now();
  while (Date.now() - start < (maxMs || 8000)) {
    if (typeof jQuery !== "undefined" && typeof ZamModelViewer !== "undefined") {
      return true;
    }
    await sleep(25);
  }
  return typeof jQuery !== "undefined" && typeof ZamModelViewer !== "undefined";
}

function readCharacter(host) {
  try {
    return JSON.parse(host.getAttribute("data-character") || "{}");
  } catch (e) {
    return null;
  }
}

function ensureWhShim() {
  if (!window.WH || typeof window.WH !== "object") {
    window.WH = {
      debug: function () {},
      defaultAnimation: "Stand",
      WebP: { getImageExtension: function () { return ".webp"; }, supported: true },
      Wow: { Item: { INVENTORY_TYPE_BACK: 16 } },
    };
    return;
  }
  if (typeof window.WH.debug !== "function") window.WH.debug = function () {};
  if (!window.WH.WebP || typeof window.WH.WebP.getImageExtension !== "function") {
    window.WH.WebP = {
      getImageExtension: function () {
        return ".webp";
      },
      supported: true,
    };
  }
}

function actorList(viewer) {
  var r = getRenderer(viewer);
  return (r && r.actors) || viewer.actors || [];
}

async function awaitActors(viewer, timeoutMs) {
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
        sleep(Math.min(timeoutMs || 3000, 4000)),
      ]);
    } catch (e) {}
  }
  var start = Date.now();
  var saw = 0;
  while (Date.now() - start < (timeoutMs || 3000)) {
    if (actorList(viewer).length > 0) {
      if (!saw) saw = Date.now();
      if (Date.now() - saw >= 150) return true;
    }
    await sleep(40);
  }
  return actorList(viewer).length > 0;
}

function applyDigAnim(viewer, name) {
  if (!viewer || !name) return false;
  var actor = actorList(viewer)[0] || null;
  if (!actor || typeof actor.setAnimation !== "function") return false;
  try {
    // Second arg true = loop (otherwise dig plays once then Stand).
    actor.setAnimation(name, true);
    if (typeof viewer.setAnimPaused === "function") viewer.setAnimPaused(false);
    return true;
  } catch (e) {
    return false;
  }
}

async function bootLoaderModel() {
  var host = document.getElementById("ba-loader-model");
  if (!host || !loaderVisible()) return false;
  if (liveViewer && host.classList.contains("is-ready") && host.querySelector("canvas")) {
    return true;
  }
  if (bootInFlight) return false;

  bootInFlight = true;
  window.__baBootInFlight = true;
  var token = ++bootToken;
  var contentPath =
    host.getAttribute("data-content-path") ||
    "/blizzardarmory/mv/modelviewer/live/";
  var env = host.getAttribute("data-env") || "live";
  var character = readCharacter(host);
  if (!character || !character.race) {
    bootInFlight = false;
    window.__baBootInFlight = false;
    return false;
  }

  // Always force the mining pick (2H).
  character.items = [[PICK_SLOT, PICK_DISPLAY_ID]];

  if (!(await waitForLibs(8000))) {
    bootInFlight = false;
    window.__baBootInFlight = false;
    return false;
  }
  if (token !== bootToken || !loaderVisible()) {
    bootInFlight = false;
    window.__baBootInFlight = false;
    return false;
  }

  window.CONTENT_PATH = contentPath;
  window.WOTLK_TO_RETAIL_DISPLAY_ID_API =
    window.WOTLK_TO_RETAIL_DISPLAY_ID_API ||
    "https://wotlk.murlocvillage.com/api/items";
  ensureWhShim();

  var raceGender = character.race * 2 - 1 + character.gender;
  try {
    await Promise.race([
      Promise.all([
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
        fetch(contentPath + "meta/item/" + PICK_DISPLAY_ID + ".json", {
          credentials: "same-origin",
        }).catch(function () {
          return null;
        }),
      ]),
      sleep(2500),
    ]);
  } catch (e) {}

  if (token !== bootToken || !loaderVisible()) {
    bootInFlight = false;
    window.__baBootInFlight = false;
    return false;
  }

  host.style.width = "220px";
  host.style.height = "220px";
  var box = host.getBoundingClientRect();
  var waits = 0;
  while ((box.width < 80 || box.height < 80) && waits < 50) {
    await sleep(40);
    box = host.getBoundingClientRect();
    waits++;
  }
  if (box.width < 80 || box.height < 80) {
    bootInFlight = false;
    window.__baBootInFlight = false;
    return false;
  }
  if (token !== bootToken || !loaderVisible()) {
    bootInFlight = false;
    window.__baBootInFlight = false;
    return false;
  }

  var aspect = Math.max(0.45, Math.min(1.35, box.width / Math.max(1, box.height)));
  while (host.firstChild) host.removeChild(host.firstChild);

  var viewer;
  try {
    viewer = await generateModels(aspect, "#ba-loader-model", character, env);
  } catch (e) {
    console.warn("loader 3D failed", e);
    bootInFlight = false;
    window.__baBootInFlight = false;
    liveViewer = null;
    return false;
  }

  if (token !== bootToken) {
    try {
      if (viewer && typeof viewer.destroy === "function") viewer.destroy();
    } catch (e) {}
    bootInFlight = false;
    window.__baBootInFlight = false;
    return false;
  }

  var canvas = host.querySelector("canvas");
  if (!canvas) {
    for (var cWait = 0; cWait < 30 && !canvas; cWait++) {
      await sleep(40);
      canvas = host.querySelector("canvas");
    }
  }
  if (!canvas) {
    console.warn("loader 3D: no canvas after generateModels");
    bootInFlight = false;
    window.__baBootInFlight = false;
    liveViewer = null;
    return false;
  }

  liveViewer = viewer;
  // Do NOT call updateItemViewer — that stacked a second pick.

  clearCanvas(host);

  if (!(await awaitActors(liveViewer, 3500))) {
    console.warn("loader 3D: actors not ready");
  }
  if (token !== bootToken) {
    bootInFlight = false;
    window.__baBootInFlight = false;
    return false;
  }

  var DIG_ANIMS = [
    "WorkMine",
    "Work",
    "WorkChop",
    "ReadyWorkMine",
    "EmoteWork",
    "EmoteWorkNoSheathe",
    "Attack2H",
  ];

  function listAnims() {
    try {
      return typeof liveViewer.getListAnimations === "function"
        ? liveViewer.getListAnimations() || []
        : [];
    } catch (e) {
      return [];
    }
  }

  function pickDigAnim(list) {
    var i;
    for (i = 0; i < DIG_ANIMS.length; i++) {
      if (list.indexOf(DIG_ANIMS[i]) !== -1) return DIG_ANIMS[i];
    }
    for (i = 0; i < list.length; i++) {
      var n = String(list[i] || "");
      if (/mine|dig|work/i.test(n) && !/death|walk|run|stand/i.test(n)) {
        return n;
      }
    }
    return null;
  }

  var digAnim = null;
  var animList = [];
  for (var aw = 0; aw < 30; aw++) {
    animList = listAnims();
    digAnim = pickDigAnim(animList);
    if (digAnim) break;
    // Even with an empty list, try known dig names once actors exist.
    if (actorList(liveViewer).length) {
      for (var ti = 0; ti < DIG_ANIMS.length; ti++) {
        if (applyDigAnim(liveViewer, DIG_ANIMS[ti])) {
          digAnim = DIG_ANIMS[ti];
          break;
        }
      }
      if (digAnim) break;
    }
    await sleep(60);
    if (token !== bootToken) {
      bootInFlight = false;
      window.__baBootInFlight = false;
      return false;
    }
  }
  if (!digAnim) digAnim = "WorkMine";
  applyDigAnim(liveViewer, digAnim);
  window.__baLoaderAnim = digAnim;
  window.__baLoaderAnimList = animList;

  try {
    if (typeof liveViewer.setZenith === "function") liveViewer.setZenith(Math.PI / 2);
    var r = getRenderer(liveViewer);
    if (r && typeof r.distance === "number" && r.distance > 0) {
      var d = r.distance * 0.95;
      if (typeof liveViewer.setDistance === "function") liveViewer.setDistance(d);
      else r.distance = d;
    }
  } catch (e) {}

  host.classList.add("is-ready");
  var fallback = document.getElementById("ba-loader-fallback");
  if (fallback) fallback.hidden = true;

  var baseAz = 0;
  try {
    if (typeof liveViewer.getAzimuth === "function") baseAz = liveViewer.getAzimuth() || 0;
  } catch (e) {}
  var t0 = performance.now();
  var lastAnimNudge = 0;
  if (yawTimer) clearInterval(yawTimer);
  yawTimer = window.setInterval(function () {
    if (!liveViewer || !loaderVisible()) return;
    try {
      var t = (performance.now() - t0) / 1000;
      // Keep yaw almost still while digging — sway made it look idle.
      var yaw = baseAz + Math.sin(t * 0.25) * 0.08;
      if (typeof liveViewer.setAzimuth === "function") liveViewer.setAzimuth(yaw);
      if (typeof liveViewer.setZenith === "function") liveViewer.setZenith(Math.PI / 2);
      if (t - lastAnimNudge > 1.2) {
        lastAnimNudge = t;
        // Re-resolve if the list hydrated late.
        var late = listAnims();
        if (late.length) {
          var better = pickDigAnim(late);
          if (better) digAnim = better;
        }
        applyDigAnim(liveViewer, digAnim);
      }
    } catch (e) {}
  }, 40);

  bootInFlight = false;
  window.__baBootInFlight = false;
  return true;
}

function ensureWatching() {
  if (watching) return;
  watching = true;
  var el = pageLoaderEl();
  if (!el || typeof MutationObserver === "undefined") return;
  var obs = new MutationObserver(function () {
    if (loaderVisible()) {
      bootLoaderModel();
    } else {
      destroyLoaderModel();
    }
  });
  obs.observe(el, { attributes: true, attributeFilter: ["hidden", "class"] });
}

window.__baBootLoaderNpc = bootLoaderModel;
window.__baDestroyLoaderNpc = destroyLoaderModel;

ensureWatching();
if (loaderVisible()) {
  bootLoaderModel();
}
