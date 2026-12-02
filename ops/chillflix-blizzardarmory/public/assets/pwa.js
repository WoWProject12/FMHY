/**
 * Register the HiddenArmory service worker + expose an install prompt helper.
 */
(function () {
  if (!("serviceWorker" in navigator)) return;

  var base = document.documentElement.getAttribute("data-ba-base") || "";
  var swUrl = (base.replace(/\/$/, "") || "") + "/sw.js";
  // Resolve relative to current path under /blizzardarmory/
  try {
    swUrl = new URL("sw.js", window.location.href.replace(/\/[^/]*$/, "/")).pathname;
    // Prefer site base when available
    var meta = document.querySelector('link[rel="manifest"]');
    if (meta && meta.href) {
      swUrl = new URL("sw.js", meta.href).href;
    }
  } catch (e) {}

  window.addEventListener("load", function () {
    navigator.serviceWorker.register(swUrl).catch(function () {});
  });

  var deferred = null;
  window.addEventListener("beforeinstallprompt", function (e) {
    e.preventDefault();
    deferred = e;
    window.__haInstallPrompt = function () {
      if (!deferred) return Promise.resolve(false);
      return deferred.prompt().then(function () {
        return deferred.userChoice.then(function (choice) {
          deferred = null;
          return choice && choice.outcome === "accepted";
        });
      });
    };
    document.querySelectorAll("[data-ha-install]").forEach(function (btn) {
      btn.hidden = false;
      btn.addEventListener("click", function () {
        if (window.__haInstallPrompt) window.__haInstallPrompt();
      });
    });
  });
})();
