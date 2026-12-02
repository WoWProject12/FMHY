/**
 * Homepage hero: live idle 3D character + gentle yaw sway.
 * Decorative only — pointer events stay on the search UI.
 */
import { generateModels } from "./vendor/wow-model-viewer.js";

(async function () {
  var host = document.getElementById("home_model_3d");
  if (!host) return;

  var contentPath = host.getAttribute("data-content-path") || "";
  var env = host.getAttribute("data-env") || "live";
  var character;
  try {
    character = JSON.parse(host.getAttribute("data-character") || "{}");
  } catch (e) {
    return;
  }
  if (!character || !character.race) return;

  function sleep(ms) {
    return new Promise(function (r) {
      setTimeout(r, ms);
    });
  }

  function getRenderer(viewer) {
    return viewer && (viewer.renderer || viewer);
  }

  window.CONTENT_PATH = contentPath;
  window.WOTLK_TO_RETAIL_DISPLAY_ID_API =
    window.WOTLK_TO_RETAIL_DISPLAY_ID_API ||
    "https://wotlk.murlocvillage.com/api/items";

  var raceGender = character.race * 2 - 1 + character.gender;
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

  for (var i = 0; i < 60; i++) {
    if (typeof jQuery !== "undefined" && typeof ZamModelViewer !== "undefined") break;
    await sleep(16);
  }
  if (typeof jQuery === "undefined" || typeof ZamModelViewer === "undefined") {
    return;
  }

  try {
    await Promise.race([metaWarm, sleep(2500)]);
  } catch (e) {}

  var box = host.getBoundingClientRect();
  var waits = 0;
  while ((box.width < 80 || box.height < 80) && waits < 40) {
    await sleep(50);
    box = host.getBoundingClientRect();
    waits++;
  }
  if (box.width < 80 || box.height < 80) return;

  var aspect = Math.max(0.45, Math.min(1.35, box.width / Math.max(1, box.height)));
  var viewer;
  try {
    viewer = await generateModels(aspect, "#home_model_3d", character, env);
  } catch (e) {
    console.warn("home hero 3D failed", e);
    return;
  }

  var canvas = host.querySelector("canvas");
  if (!canvas) return;

  // Transparent clear so the race backdrop shows through.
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
    if (typeof viewer.setAnimation === "function") viewer.setAnimation("Stand");
    if (typeof viewer.setAnimPaused === "function") viewer.setAnimPaused(false);
    if (typeof viewer.setZenith === "function") viewer.setZenith(Math.PI / 2);
  } catch (e) {}

  // Frame a bit larger / lower for the hero silhouette.
  try {
    var r = getRenderer(viewer);
    if (r && typeof r.distance === "number" && r.distance > 0) {
      var d = r.distance * 0.95;
      if (typeof viewer.setDistance === "function") viewer.setDistance(d);
      else r.distance = d;
    }
    if (r && r.lookAt && typeof r.lookAt.y === "number") {
      r.lookAt.y += Math.max(0.08, Math.abs(r.distance || 1) * 0.03);
    }
  } catch (e) {}

  host.classList.add("is-ready");
  var art = host.closest(".HomeHero-art");
  if (art) art.classList.add("has-live-3d");

  // Slow living yaw sway + keep Stand looping.
  var baseAz = 0;
  try {
    if (typeof viewer.getAzimuth === "function") baseAz = viewer.getAzimuth() || 0;
  } catch (e) {}
  var t0 = performance.now();
  var reduced =
    window.matchMedia &&
    window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  function tick(now) {
    if (!viewer) return;
    try {
      if (!reduced) {
        var t = (now - t0) / 1000;
        var yaw = baseAz + Math.sin(t * 0.35) * 0.22;
        if (typeof viewer.setAzimuth === "function") viewer.setAzimuth(yaw);
        else if (getRenderer(viewer)) getRenderer(viewer).azimuth = yaw;
      }
      if (typeof viewer.setZenith === "function") viewer.setZenith(Math.PI / 2);
      // Nudge Stand every so often so one-shot emotes can't stick if API glitches.
      if (!reduced && Math.floor(t * 0.2) % 40 === 0) {
        /* no-op heartbeat */
      }
    } catch (e) {}
    requestAnimationFrame(tick);
  }
  requestAnimationFrame(tick);

  // Keep canvas sized with the hero art plane.
  if (typeof ResizeObserver !== "undefined") {
    var resizeTimer = null;
    new ResizeObserver(function () {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(function () {
        try {
          var b = host.getBoundingClientRect();
          var w = Math.max(1, Math.round(b.width));
          var h = Math.max(1, Math.round(b.height));
          var a = w / Math.max(1, h);
          var rr = getRenderer(viewer);
          if (rr && typeof rr.onResize === "function") rr.onResize(w, h, a);
          canvas.style.width = "100%";
          canvas.style.height = "100%";
        } catch (e) {}
      }, 120);
    }).observe(host);
  }
})();
