/**
 * Page-loader workshop NPC — same retail Zam path as the homepage undead hero.
 * Auto-boots whenever #ba-page-loader is visible. Single-flight so concurrent
 * boots (module + header + MutationObserver) cannot wipe each other's canvas.
 */
import { generateModels } from "./vendor/wow-model-viewer.js";

var liveViewer = null;
var bootToken = 0;
var bootInFlight = false;
var yawTimer = null;
var watching = false;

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
  if (fallback) fallback.hidden = false;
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

  // Same raceGender formula as homepage hero.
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

  // Transparent clear so the dark panel shows through (same trick as home hero).
  try {
    var gl = canvas.getContext("webgl2") || canvas.getContext("webgl");
    if (gl && gl.clearColor) {
      var _clear = gl.clear.bind(gl);
      gl.clearColor(0, 0, 0, 0);
      gl.clear = function (mask) {
        gl.clearColor(0, 0, 0, 0);
        return _clear(mask);
      };
    }
  } catch (e) {}

  try {
    var list =
      typeof liveViewer.getListAnimations === "function"
        ? liveViewer.getListAnimations() || []
        : [];
    var preferred = [
      "EmoteWork",
      "Work",
      "WorkMine",
      "Attack2H",
      "Ready2H",
      "CombatReady2H",
      "Attack1H",
      "Ready1H",
      "Stand",
    ];
    var pick = "Stand";
    for (var ai = 0; ai < preferred.length; ai++) {
      if (list.indexOf(preferred[ai]) !== -1) {
        pick = preferred[ai];
        break;
      }
    }
    if (typeof liveViewer.setAnimation === "function") liveViewer.setAnimation(pick);
    if (typeof liveViewer.setAnimPaused === "function") liveViewer.setAnimPaused(false);
    if (typeof liveViewer.setZenith === "function") liveViewer.setZenith(Math.PI / 2);
    var r = getRenderer(liveViewer);
    if (r && typeof r.distance === "number" && r.distance > 0) {
      var d = r.distance * 0.92;
      if (typeof liveViewer.setDistance === "function") liveViewer.setDistance(d);
      else r.distance = d;
    }
    if (r && r.lookAt && typeof r.lookAt.y === "number") {
      r.lookAt.y += Math.max(0.06, Math.abs(r.distance || 1) * 0.025);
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
  if (yawTimer) clearInterval(yawTimer);
  yawTimer = window.setInterval(function () {
    if (!liveViewer || !loaderVisible()) return;
    try {
      var t = (performance.now() - t0) / 1000;
      var yaw = baseAz + Math.sin(t * 0.4) * 0.35;
      if (typeof liveViewer.setAzimuth === "function") liveViewer.setAzimuth(yaw);
      if (typeof liveViewer.setZenith === "function") liveViewer.setZenith(Math.PI / 2);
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
