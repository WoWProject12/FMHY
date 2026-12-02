<?php
declare(strict_types=1);
/** @var string $viewFile */
require_once dirname(__DIR__) . '/lib/PopulationService.php';
$config = ba_config();
$siteName = (string) ($config['site_name'] ?? 'HiddenArmory');
$pageTitle = $title ?? $siteName;
$isCharacter = isset($character) && is_array($character);
$isAh = !empty($is_ah);
$isPop = !empty($is_pop);
$isApps = !empty($is_apps);
$homeUrl = ba_url('/');
$ahUrl = ba_url('/ah');
$popUrl = ba_url('/pop');
$appsUrl = ba_url('/apps');
$games = ArmoryGames::all();
$activeGame = ArmoryGames::normalize((string) ($game ?? ($character['game'] ?? ($default_game ?? 'retail'))));
$ahGame = ArmoryGames::supportsAuctionHouse($activeGame) ? $activeGame : 'retail';
$popGame = $activeGame;
$mode = $isPop ? 'pop' : ($isAh ? 'ah' : ($isApps ? 'apps' : 'armory'));
$bodyClass = $isCharacter
  ? 'page-character'
  : ($isPop ? 'page-pop' : ($isAh ? 'page-ah' : ($isApps ? 'page-apps' : 'page-home')));
$clientSkin = match ($activeGame) {
    'retail' => 'retail',
    'mop' => 'mop',
    'classic', 'anniversary' => 'classic',
    default => 'forever',
};
?>
<!DOCTYPE html>
<html lang="en" data-ba-base="<?= ba_e(ba_base()) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <style>
    html, body { width: 100%; max-width: 100%; overflow-x: hidden; }
    body.page-character .wrap--armory { max-width: 100%; overflow-x: hidden; }
    body.is-entering .wrap,
    body.is-entering .footer { opacity: 0; }
    html.ha-installed [data-ha-apps],
    html.ha-installed [data-ha-install] { display: none !important; }
  </style>
  <script>
    (function () {
      try {
        if (window !== window.top) document.documentElement.classList.add("ha-preview");
        var ua = navigator.userAgent || "";
        var native = /HiddenArmory(?:Android|Desktop)\//i.test(ua);
        var standalone = (window.matchMedia && (
          window.matchMedia("(display-mode: standalone)").matches ||
          window.matchMedia("(display-mode: minimal-ui)").matches
        )) || window.navigator.standalone === true;
        var flagged = false;
        try { flagged = localStorage.getItem("ha_installed") === "1"; } catch (e) {}
        if (native || standalone || flagged) {
          document.documentElement.classList.add("ha-installed");
          try { localStorage.setItem("ha_installed", "1"); } catch (e) {}
        }
      } catch (e) {}
    })();
  </script>
  <title><?= ba_e($pageTitle) ?></title>
  <meta name="theme-color" content="#f8b700">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="HiddenArmory">
  <link rel="manifest" href="<?= ba_e(ba_url('/manifest.webmanifest')) ?>">
  <link rel="apple-touch-icon" href="<?= ba_e(ba_asset('brand/apple-touch-icon.png')) ?>">
  <link rel="icon" type="image/png" sizes="32x32" href="<?= ba_e(ba_asset('brand/favicon-32.png')) ?>">
  <link rel="icon" type="image/png" sizes="16x16" href="<?= ba_e(ba_asset('brand/favicon-16.png')) ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;600;700;800&family=Cormorant+Garamond:wght@600;700&family=IBM+Plex+Sans:wght@500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= ba_e(ba_asset('app.css')) ?>">
  <script src="<?= ba_e(ba_asset('vendor/jquery-3.6.0.min.js')) ?>" defer></script>
  <script src="<?= ba_e(ba_asset('vendor/zam-viewer.min.js')) ?>" defer></script>
  <script src="<?= ba_e(ba_asset('pwa.js')) ?>" defer></script>
  <?php
  // Kick off 3D viewer downloads while the character page HTML is still parsing.
  if ($isCharacter && is_array($character ?? null) && (!array_key_exists('preview_3d', $character) || !empty($character['preview_3d']))) {
      $baGame = ArmoryGames::normalize((string) ($game ?? $character['game'] ?? 'retail'));
      $baViewerEnv = ArmoryGames::viewerEnv($baGame);
      $baContentPath = rtrim(ba_url('/mv/modelviewer/' . $baViewerEnv), '/') . '/';
      $baModel = is_array($character['model'] ?? null) ? $character['model'] : [];
      $baRace = (int) ($baModel['race'] ?? 0);
      $baGender = (int) ($baModel['gender'] ?? 0);
      // Prefer Zam ChrModelId (Dracthyr/Earthen etc. break race*2-1+gender).
      $baRaceGender = (int) ($baModel['chr_model_id'] ?? 0);
      if ($baRaceGender <= 0) {
          $baRaceGender = $baRace > 0 ? ($baRace * 2 - 1 + $baGender) : 0;
      }
      echo '<link rel="preload" href="' . ba_e(ba_asset('vendor/jquery-3.6.0.min.js')) . '" as="script">' . "\n";
      echo '<link rel="preload" href="' . ba_e(ba_asset('vendor/zam-viewer.min.js')) . '" as="script">' . "\n";
      echo '<link rel="modulepreload" href="' . ba_e(ba_asset('armory-3d.js')) . '">' . "\n";
      echo '<link rel="modulepreload" href="' . ba_e(ba_asset('vendor/wow-model-viewer.js')) . '">' . "\n";
      if ($baRaceGender > 0) {
          echo '<link rel="preload" href="' . ba_e($baContentPath . 'meta/character/' . $baRaceGender . '.json') . '" as="fetch" crossorigin>' . "\n";
          echo '<link rel="preload" href="' . ba_e($baContentPath . 'meta/charactercustomization/' . $baRaceGender . '.json') . '" as="fetch" crossorigin>' . "\n";
      }
      // Warm a few armor metas the viewer will need right after boot.
      $baItems = is_array($baModel['items'] ?? null) ? $baModel['items'] : [];
      $armorPreload = 0;
      foreach ($baItems as $pair) {
          if ($armorPreload >= 6 || !is_array($pair) || count($pair) < 2) {
              continue;
          }
          $slot = (int) $pair[0];
          $displayId = (int) $pair[1];
          if ($slot <= 0 || $displayId <= 0) {
              continue;
          }
          // Weapons use meta/item — skip here.
          if (in_array($slot, [13, 14, 15, 17, 21, 22, 23, 25, 26], true)) {
              continue;
          }
          echo '<link rel="preload" href="' . ba_e($baContentPath . 'meta/armor/' . $slot . '/' . $displayId . '.json') . '" as="fetch" crossorigin>' . "\n";
          $armorPreload += 1;
      }
  }
  ?>
</head>
<body
  class="<?= ba_e($bodyClass) ?> is-entering client-<?= ba_e($clientSkin) ?>"
  data-active-game="<?= ba_e($activeGame) ?>"
  data-mode="<?= ba_e($mode) ?>"
>
  <div class="PageLoader<?= $isCharacter ? ' is-boot' : '' ?>" id="ba-page-loader"<?= $isCharacter ? '' : ' hidden' ?> aria-hidden="<?= $isCharacter ? 'false' : 'true' ?>">
    <div class="PageLoader-veil" aria-hidden="true"></div>
    <div class="PageLoader-panel" role="status" aria-live="polite" aria-atomic="true">
      <div class="PageLoader-workshop" aria-hidden="true">
        <?php
          $loaderMv = rtrim(ba_url('/mv/modelviewer/live'), '/') . '/';
          // Bare-headed digger with Mining Pick (2H slot 17, display 1379).
          // No separate table prop — just dig anim (WorkMine).
          $loaderNpc = (random_int(0, 1) === 0)
            ? [
                // Gnome male
                'race' => 7,
                'gender' => 0,
                'skin' => 5,
                'face' => 2,
                'hairStyle' => 4,
                'hairColor' => 1,
                'facialStyle' => 3,
                'items' => [
                  [17, 1379], // Mining Pick
                ],
              ]
            : [
                // Goblin male
                'race' => 9,
                'gender' => 0,
                'skin' => 3,
                'face' => 1,
                'hairStyle' => 2,
                'hairColor' => 4,
                'facialStyle' => 1,
                'items' => [
                  [17, 1379], // Mining Pick
                ],
              ];
          $loaderModelJson = json_encode($loaderNpc, JSON_UNESCAPED_UNICODE);
        ?>
        <div
          id="ba-loader-model"
          class="PageLoader-model"
          data-content-path="<?= ba_e($loaderMv) ?>"
          data-env="live"
          data-character="<?= ba_e($loaderModelJson) ?>"
        ></div>
        <?php /* SVG cartoon removed — it flashed before the retail model and looked like the "old" loader. */ ?>
        <svg id="ba-loader-fallback" class="PageLoader-gnome" viewBox="0 0 160 120" width="160" height="120" focusable="false" hidden>
          <defs>
            <linearGradient id="baAnvil" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="#6b7280"/>
              <stop offset="100%" stop-color="#374151"/>
            </linearGradient>
            <linearGradient id="baBench" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="#8b5a2b"/>
              <stop offset="100%" stop-color="#5c3a1a"/>
            </linearGradient>
          </defs>
          <rect class="gn-bench" x="18" y="78" width="124" height="14" rx="2" fill="url(#baBench)"/>
          <rect x="28" y="92" width="10" height="18" rx="1" fill="#4a2f14"/>
          <rect x="122" y="92" width="10" height="18" rx="1" fill="#4a2f14"/>
          <g class="gn-anvil">
            <rect x="88" y="62" width="42" height="10" rx="2" fill="url(#baAnvil)"/>
            <rect x="98" y="50" width="28" height="14" rx="2" fill="#9ca3af"/>
            <rect x="104" y="72" width="16" height="8" fill="#4b5563"/>
          </g>
          <g class="gn-sparks">
            <circle class="gn-spark s1" cx="112" cy="48" r="2" fill="#fde68a"/>
            <circle class="gn-spark s2" cx="120" cy="42" r="1.6" fill="#fbbf24"/>
            <circle class="gn-spark s3" cx="104" cy="40" r="1.4" fill="#fff7ed"/>
          </g>
          <g class="gn-body">
            <ellipse cx="58" cy="74" rx="16" ry="8" fill="#3f2a14"/>
            <rect x="46" y="48" width="24" height="28" rx="8" fill="#166534"/>
            <circle cx="58" cy="42" r="12" fill="#fbbf24"/>
            <path d="M46 36 Q58 10 70 36 Z" fill="#b91c1c"/>
            <circle class="gn-pom" cx="58" cy="14" r="3.5" fill="#f8fafc"/>
            <circle cx="54" cy="41" r="1.4" fill="#1f2937"/>
            <circle cx="62" cy="41" r="1.4" fill="#1f2937"/>
            <path d="M54 46 Q58 49 62 46" fill="none" stroke="#92400e" stroke-width="1.2" stroke-linecap="round"/>
            <rect x="40" y="54" width="8" height="14" rx="3" fill="#fbbf24"/>
            <g class="gn-arm">
              <rect x="66" y="52" width="8" height="16" rx="3" fill="#fbbf24"/>
              <g class="gn-hammer">
                <rect x="72" y="36" width="5" height="22" rx="1.5" fill="#78716c"/>
                <rect x="66" y="32" width="17" height="10" rx="2" fill="#a8a29e"/>
              </g>
            </g>
            <rect x="48" y="72" width="8" height="10" rx="2" fill="#14532d"/>
            <rect x="60" y="72" width="8" height="10" rx="2" fill="#14532d"/>
          </g>
        </svg>
      </div>
      <div class="PageLoader-copy">
        <span class="PageLoader-label">Loading</span>
        <span class="PageLoader-msg" id="ba-page-loader-msg">Warming up the forge…</span>
        <div class="PageLoader-meter" aria-hidden="true">
          <span class="PageLoader-meterFill" id="ba-page-loader-fill"></span>
        </div>
        <span class="PageLoader-pct" id="ba-page-loader-pct">0%</span>
      </div>
    </div>
  </div>
  <header class="site-header <?= $isCharacter ? 'site-header--armory' : ($isPop ? 'site-header--pop' : ($isAh ? 'site-header--ah' : ($isApps ? 'site-header--apps' : 'site-header--home'))) ?>" id="siteHeader">
    <div class="site-header-inner">
      <a class="brand" href="<?= ba_e($homeUrl) ?>" aria-label="<?= ba_e($siteName) ?>">
        <span class="brand-mark" aria-hidden="true">
          <img class="brand-mark-img" src="<?= ba_e(ba_asset('brand/mark.svg')) ?>" width="32" height="32" alt="">
        </span>
        <span class="brand-text" aria-hidden="true">Hidden <em>Armory</em></span>
      </a>
      <?php
        $showAppsEntry = !$isApps
          && !(class_exists('AppDownloads') && AppDownloads::isInstalledClient());
      ?>
      <?php if ($showAppsEntry): ?>
        <a
          class="ha-apps-entry<?= $isApps ? ' is-on' : '' ?>"
          data-ha-apps
          href="<?= ba_e($appsUrl) ?>"
          title="Download HiddenArmory apps"
        >Get app</a>
      <?php endif; ?>

      <div
        class="ha-mode ha-mode--tri is-<?= ba_e($mode) ?>"
        role="group"
        aria-label="Site mode"
        data-armory-href="<?= ba_e($homeUrl . '?game=' . rawurlencode($activeGame)) ?>"
        data-ah-href="<?= ba_e($ahUrl . '?game=' . rawurlencode($ahGame)) ?>"
        data-pop-href="<?= ba_e($popUrl . '?game=' . rawurlencode($popGame)) ?>"
      >
        <a
          class="ha-mode-chip<?= $mode === 'armory' ? ' is-on' : '' ?>"
          href="<?= ba_e($homeUrl . '?game=' . rawurlencode($activeGame)) ?>"
          data-mode="armory"
        >Armory</a>
        <a
          class="ha-mode-chip<?= $mode === 'ah' ? ' is-on' : '' ?>"
          href="<?= ba_e($ahUrl . '?game=' . rawurlencode($ahGame)) ?>"
          data-mode="ah"
          title="Auction House"
        ><span class="ha-mode-chip-full">Auction House</span><span class="ha-mode-chip-short">Auctions</span></a>
        <a
          class="ha-mode-chip<?= $mode === 'pop' ? ' is-on' : '' ?>"
          href="<?= ba_e($popUrl . '?game=' . rawurlencode($popGame)) ?>"
          data-mode="pop"
          title="Population"
        >Population</a>
      </div>

      <nav class="ha-nav" aria-label="Game client">
        <?php foreach ($games as $id => $meta): ?>
          <?php
            $supportsAh = ArmoryGames::supportsAuctionHouse($id);
            $supportsPop = PopulationService::supports($id);
            $hasLivePop = PopulationService::hasLiveCounts($id);
            if ($isPop) {
              $href = ba_url('/pop?game=' . rawurlencode($id));
              $disabled = false;
            } elseif ($isAh) {
              $href = $supportsAh
                ? ba_url('/ah?game=' . rawurlencode($id))
                : ba_url('/?game=' . rawurlencode($id));
              $disabled = !$supportsAh;
            } elseif ($isCharacter) {
              $href = ba_url('/?game=' . rawurlencode($id));
              $disabled = false;
            } else {
              $href = '#game-' . rawurlencode($id);
              $disabled = false;
            }
            $disabledTitle = $isAh && $disabled
              ? 'No Auction House for this client — opens Armory'
              : '';
            $popLocked = $isPop && !$hasLivePop;
            $popTitle = $popLocked
              ? 'Population for this client is coming soon'
              : '';
            if ($popLocked) {
              $href = '#';
              $disabled = true;
            }
          ?>
          <a
            href="<?= ba_e($href) ?>"
            class="ha-nav-link<?= $activeGame === $id ? ' is-on' : '' ?><?= !empty($disabled) ? ' is-disabled' : '' ?><?= $popLocked ? ' is-muted is-soon' : '' ?>"
            data-game="<?= ba_e($id) ?>"
            data-requires-realm="<?= !empty($meta['requires_realm']) ? '1' : '0' ?>"
            data-supports-ah="<?= $supportsAh ? '1' : '0' ?>"
            data-supports-pop="<?= $supportsPop ? '1' : '0' ?>"
            data-has-live-pop="<?= $hasLivePop ? '1' : '0' ?>"
            <?= $popLocked ? 'aria-disabled="true" tabindex="-1"' : '' ?>
            <?= !$isCharacter ? 'role="tab"' : '' ?>
            <?= !$isCharacter ? 'aria-selected="' . ($activeGame === $id ? 'true' : 'false') . '"' : '' ?>
            <?= $disabledTitle !== '' ? 'title="' . ba_e($disabledTitle) . '"' : ($popTitle !== '' ? 'title="' . ba_e($popTitle) . '"' : '') ?>
          ><?= ba_e($meta['short']) ?><?php if ($popLocked): ?><span class="ha-nav-soon">Soon</span><?php endif; ?></a>
        <?php endforeach; ?>
      </nav>
    </div>
  </header>

  <main class="<?= $isCharacter ? 'wrap wrap--armory' : ($isPop ? 'wrap wrap--pop' : ($isAh ? 'wrap wrap--ah' : ($isApps ? 'wrap wrap--apps' : 'wrap wrap--home'))) ?>">
    <?php require $viewFile; ?>
  </main>

  <?php
    $showAppsLink = !$isCharacter && !$isApps && empty($hide_apps_link)
      && !(class_exists('AppDownloads') && AppDownloads::isInstalledClient());
  ?>
  <?php if (!$isCharacter): ?>
  <footer class="footer footer--home">
    <span><?= ba_e($siteName) ?> · Not affiliated with Blizzard.</span>
    <?php if ($showAppsLink): ?>
      <a class="footer-apps" data-ha-apps href="<?= ba_e($appsUrl) ?>">
        <span class="footer-apps-label">Download apps</span>
        <span class="footer-apps-meta">Android · Windows · Mac · iPhone</span>
      </a>
    <?php endif; ?>
  </footer>
  <?php endif; ?>

  <script type="module" src="<?= ba_e(ba_asset('loader-3d.js')) ?>"></script>
  <script src="<?= ba_e(ba_asset('header.js')) ?>" defer></script>
</body>
</html>
