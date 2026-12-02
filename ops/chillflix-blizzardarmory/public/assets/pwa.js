/**
 * Register the HiddenArmory service worker + hide install/download UI
 * once the user is already inside an installed app (Android / desktop / PWA).
 */
(function () {
  var INSTALLED_KEY = "ha_installed";

  function readFlag() {
    try {
      return localStorage.getItem(INSTALLED_KEY) === "1";
    } catch (e) {
      return false;
    }
  }

  function writeFlag() {
    try {
      localStorage.setItem(INSTALLED_KEY, "1");
    } catch (e) {}
  }

  function isNativeShell() {
    return /HiddenArmory(?:Android|Desktop)\//i.test(navigator.userAgent || "");
  }

  function isStandaloneDisplay() {
    try {
      if (window.matchMedia && window.matchMedia("(display-mode: standalone)").matches) {
        return true;
      }
      if (window.matchMedia && window.matchMedia("(display-mode: minimal-ui)").matches) {
        return true;
      }
    } catch (e) {}
    return window.navigator.standalone === true;
  }

  function isInstalled() {
    return isNativeShell() || isStandaloneDisplay() || readFlag();
  }

  function markInstalledUi() {
    document.documentElement.classList.add("ha-installed");
    if (document.body) document.body.classList.add("ha-installed");
    document.querySelectorAll("[data-ha-apps], [data-ha-install]").forEach(function (el) {
      el.hidden = true;
      el.setAttribute("aria-hidden", "true");
    });
  }

  function maybeLeaveAppsPage() {
    try {
      if (!/\/apps\/?$/i.test(window.location.pathname)) return;
      var base = document.documentElement.getAttribute("data-ba-base") || "";
      var home = (base.replace(/\/$/, "") || "") + "/";
      window.location.replace(home || "/");
    } catch (e) {}
  }

  if (isInstalled()) {
    writeFlag();
    markInstalledUi();
    maybeLeaveAppsPage();
  }

  if (!("serviceWorker" in navigator) || isNativeShell()) {
    // Native shells already wrap the site — skip SW / install prompts.
  } else {
    var swUrl = "sw.js";
    try {
      var meta = document.querySelector('link[rel="manifest"]');
      if (meta && meta.href) {
        swUrl = new URL("sw.js", meta.href).href;
      }
    } catch (e) {}

    window.addEventListener("load", function () {
      if (isInstalled()) return;
      navigator.serviceWorker.register(swUrl).catch(function () {});
    });

    var deferred = null;
    window.addEventListener("beforeinstallprompt", function (e) {
      if (isInstalled()) return;
      e.preventDefault();
      deferred = e;
      window.__haInstallPrompt = function () {
        if (!deferred) return Promise.resolve(false);
        return deferred.prompt().then(function () {
          return deferred.userChoice.then(function (choice) {
            deferred = null;
            var ok = !!(choice && choice.outcome === "accepted");
            if (ok) {
              writeFlag();
              markInstalledUi();
            }
            return ok;
          });
        });
      };
      document.querySelectorAll("[data-ha-install]").forEach(function (btn) {
        if (document.documentElement.classList.contains("ha-installed")) return;
        btn.hidden = false;
        btn.addEventListener("click", function () {
          if (window.__haInstallPrompt) window.__haInstallPrompt();
        });
      });
    });

    window.addEventListener("appinstalled", function () {
      writeFlag();
      markInstalledUi();
    });
  }
})();
