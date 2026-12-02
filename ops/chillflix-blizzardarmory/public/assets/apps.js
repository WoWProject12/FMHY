/**
 * Toflix-style /apps OS tabs + phone/desk preview.
 */
(function () {
  var page = document.getElementById("ba-apps");
  if (!page) return;

  var detected = page.getAttribute("data-detected") || "android";
  var osRoot = document.getElementById("appOs");
  var device = document.getElementById("appDevice");

  function setOs(os) {
    var next = ["android", "windows", "mac", "linux", "ios"].indexOf(os) >= 0 ? os : "android";
    if (osRoot) {
      osRoot.dataset.os = next;
      osRoot.querySelectorAll("[data-app-os]").forEach(function (btn) {
        var key = btn.getAttribute("data-app-os");
        var on = key === next;
        btn.classList.toggle("is-on", on);
        btn.classList.toggle("is-you", key === detected);
        btn.setAttribute("aria-selected", on ? "true" : "false");
        var you = btn.querySelector(".app-os-you");
        if (you) you.hidden = key !== detected;
      });
    }

    document.querySelectorAll("[data-app-pane]").forEach(function (pane) {
      var on = pane.getAttribute("data-app-pane") === next;
      pane.classList.toggle("is-on", on);
      pane.hidden = !on;
    });

    document.querySelectorAll("[data-app-steps]").forEach(function (steps) {
      steps.hidden = steps.getAttribute("data-app-steps") !== next;
    });

    if (device) {
      device.dataset.kind = next === "windows" || next === "mac" || next === "linux" ? "desk" : "phone";
      var deskFrame = document.getElementById("appPreviewDesk");
      if (device.dataset.kind === "desk" && deskFrame && !deskFrame.getAttribute("src") && deskFrame.dataset.src) {
        deskFrame.src = deskFrame.dataset.src;
      }
    }

    document.querySelectorAll("[data-detect]").forEach(function (el) {
      if (el.hasAttribute("data-ios-hint")) return;
      var key = el.getAttribute("data-detect");
      el.hidden = !(key === detected && key === next);
    });
  }

  if (osRoot) {
    osRoot.querySelectorAll("[data-app-os]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        setOs(btn.getAttribute("data-app-os") || "android");
      });
    });
  }

  setOs(detected);

  document.querySelectorAll(".app-preview").forEach(function (frame) {
    frame.addEventListener("load", function () {
      var screen = frame.closest(".app-phone-screen, .app-desk-screen");
      if (screen) screen.classList.add("is-live");
    });
  });

  var iosAdd = document.getElementById("appIosAdd");
  var iosSheet = document.getElementById("appIosSheet");
  if (iosAdd && iosSheet) {
    iosAdd.addEventListener("click", function () {
      iosSheet.hidden = !iosSheet.hidden;
    });
  }
})();
