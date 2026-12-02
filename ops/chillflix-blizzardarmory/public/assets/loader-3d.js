/**
 * Page-loader workshop NPC — retail Zam model (gnome tinkerer).
 * Uses the same wow-model-viewer path as the armory paperdoll.
 */
import { generateModels } from "./vendor/wow-model-viewer.js";

var WORKSHOP_GNOME = {
  race: 7,
  gender: 0,
  skin: 5,
  face: 2,
  hairStyle: 4,
  hairColor: 1,
  facialStyle: 3,
  items: [
    // Simple leather / worker-ish look (display ids that exist on retail Zam)
    [5, 27324],
    [7, 27325],
    [8, 27326],
    [10, 27327],
  ],
};

var WORKSHOP_GOBLIN = {
  race: 9,
  gender: 0,
  skin: 3,
  face: 1,
  hairStyle: 2,
  hairColor: 4,
  facialStyle: 1,
  items: [
    [5, 27324],
    [7, 27325],
    [8, 27326],
    [10, 27327],
  ],
};

var liveViewer = null;
var bootToken = 0;
var yawTimer = null;

function sleep(ms) {
  return new Promise(function (r) {
    setTimeout(r, ms);
  });
}

function getRenderer(viewer) {
  return viewer && (viewer.renderer || viewer);
}

function destroyLoaderModel() {
  bootToken += 1;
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
    host.innerHTML = "";
  }
}

async function waitForLibs(maxMs) {
  var start = Date.now();
  while (Date.now() - start < (maxMs || 4000)) {
    if (typeof jQuery !== "undefined" && typeof ZamModelViewer !== "undefined") {
      return true;
    }
    await sleep(20);
  }
  return typeof jQuery !== "undefined" && typeof ZamModelViewer !== "undefined";
}

async function bootLoaderModel() {
  var host = document.getElementById("ba-loader-model");
  var pageLoader = document.getElementById("ba-page-loader");
  if (!host || !pageLoader || pageLoader.hidden) return;
  if (liveViewer) return;

  var token = ++bootToken;
  var contentPath =
    host.getAttribute("data-content-path") ||
    "/blizzardarmory/mv/modelviewer/live/";
  var env = host.getAttribute("data-env") || "live";

  if (!(await waitForLibs(5000))) return;
  if (token !== bootToken || pageLoader.hidden) return;

  window.CONTENT_PATH = contentPath;
  window.WOTLK_TO_RETAIL_DISPLAY_ID_API =
    window.WOTLK_TO_RETAIL_DISPLAY_ID_API ||
    "https://wotlk.murlocvillage.com/api/items";

  var character = Math.random() < 0.5 ? WORKSHOP_GNOME : WORKSHOP_GOBLIN;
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
      sleep(900),
    ]);
  } catch (e) {}

  if (token !== bootToken || pageLoader.hidden) return;

  var box = host.getBoundingClientRect();
  var waits = 0;
  while ((box.width < 60 || box.height < 60) && waits < 40) {
    await sleep(40);
    box = host.getBoundingClientRect();
    waits++;
  }
  if (box.width < 60 || box.height < 60) return;
  if (token !== bootToken || pageLoader.hidden) return;

  var aspect = Math.max(0.55, Math.min(1.25, box.width / Math.max(1, box.height)));
  host.innerHTML = "";
  try {
    liveViewer = await generateModels(aspect, "#ba-loader-model", character, env);
  } catch (e) {
    console.warn("loader 3D failed", e);
    liveViewer = null;
    return;
  }
  if (token !== bootToken) {
    destroyLoaderModel();
    return;
  }

  try {
    var list =
      typeof liveViewer.getListAnimations === "function"
        ? liveViewer.getListAnimations() || []
        : [];
    var preferred = [
      "EmoteWork",
      "Work",
      "WorkMine",
      "AttackUnarmed",
      "ReadyUnarmed",
      "Stand",
    ];
    var pick = "Stand";
    for (var i = 0; i < preferred.length; i++) {
      if (list.indexOf(preferred[i]) !== -1) {
        pick = preferred[i];
        break;
      }
    }
    if (typeof liveViewer.setAnimation === "function") liveViewer.setAnimation(pick);
    if (typeof liveViewer.setAnimPaused === "function") liveViewer.setAnimPaused(false);
    if (typeof liveViewer.setZenith === "function") liveViewer.setZenith(Math.PI / 2);
    if (typeof liveViewer.setDistance === "function") {
      var r = getRenderer(liveViewer);
      var d = r && r.distance ? r.distance * 0.92 : 1.1;
      liveViewer.setDistance(d);
    }
  } catch (e) {}

  host.classList.add("is-ready");
  var fallback = document.getElementById("ba-loader-fallback");
  if (fallback) fallback.hidden = true;

  var yaw = 0;
  yawTimer = window.setInterval(function () {
    if (!liveViewer || pageLoader.hidden) return;
    yaw += 0.012;
    try {
      if (typeof liveViewer.setAzimuth === "function") {
        liveViewer.setAzimuth(Math.sin(yaw) * 0.35);
      }
    } catch (e) {}
  }, 40);
}

window.__baBootLoaderNpc = bootLoaderModel;
window.__baDestroyLoaderNpc = destroyLoaderModel;
