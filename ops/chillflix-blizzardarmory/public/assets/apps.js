/**
 * Platform picker for /apps — Discord-style primary download + dropdown.
 */
(function () {
  var root = document.querySelector("[data-apps-primary]");
  if (!root) return;

  var raw = root.getAttribute("data-apps-json") || "[]";
  var items = [];
  try {
    items = JSON.parse(raw);
  } catch (e) {
    return;
  }
  if (!Array.isArray(items) || !items.length) return;

  var byKey = {};
  items.forEach(function (item) {
    if (item && item.key) byKey[item.key] = item;
  });

  var download = root.querySelector("[data-apps-download]");
  var icon = root.querySelector("[data-apps-icon]");
  var label = root.querySelector("[data-apps-label]");
  var meta = root.querySelector("[data-apps-meta]");
  var tip = root.querySelector("[data-apps-tip]");
  var menu = root.querySelector(".AppsMenu");
  var icons = {};
  root.querySelectorAll("[data-apps-pick]").forEach(function (btn) {
    var key = btn.getAttribute("data-apps-pick");
    var svg = btn.querySelector(".AppsMenu-icon");
    if (key && svg) icons[key] = svg.innerHTML;
  });

  function setActive(key) {
    var item = byKey[key];
    if (!item || !download) return;

    download.href = item.href || "#";
    download.className =
      "AppsPrimary-btn AppsPrimary-btn--" + (item.id || "android") + (item.ready ? "" : " is-disabled");
    if (item.ready) download.removeAttribute("aria-disabled");
    else download.setAttribute("aria-disabled", "true");

    if (label) label.textContent = item.label || ("Download for " + (item.name || ""));
    if (icon && icons[key]) icon.innerHTML = icons[key];

    var bits = [];
    if (item.meta) bits.push(item.meta);
    if (item.size) bits.push(item.size);
    if (item.count > 0) bits.push(Number(item.count).toLocaleString() + " downloads");
    if (meta) meta.textContent = bits.join(" · ");
    if (tip) tip.textContent = item.tip || "";

    root.querySelectorAll("[data-apps-pick]").forEach(function (btn) {
      btn.classList.toggle("is-active", btn.getAttribute("data-apps-pick") === key);
    });

    if (menu) menu.open = false;
  }

  root.querySelectorAll("[data-apps-pick]").forEach(function (btn) {
    btn.addEventListener("click", function () {
      setActive(btn.getAttribute("data-apps-pick"));
    });
  });

  document.addEventListener("click", function (e) {
    if (!menu || !menu.open) return;
    if (menu.contains(e.target)) return;
    menu.open = false;
  });
})();
