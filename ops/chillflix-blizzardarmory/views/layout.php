<?php
declare(strict_types=1);
/** @var string $viewFile */
$config = ba_config();
$siteName = (string) ($config['site_name'] ?? 'HiddenArmory');
$pageTitle = $title ?? $siteName;
$isCharacter = isset($character) && is_array($character);
$isAh = !empty($is_ah);
$homeUrl = ba_url('/');
$ahUrl = ba_url('/ah');
$games = ArmoryGames::all();
$activeGame = ArmoryGames::normalize((string) ($game ?? ($character['game'] ?? ($default_game ?? 'forever'))));
$ahGame = ArmoryGames::supportsAuctionHouse($activeGame) ? $activeGame : 'retail';
$mode = $isAh ? 'ah' : 'armory';
$bodyClass = $isCharacter ? 'page-character' : ($isAh ? 'page-ah' : 'page-home');
$clientSkin = match ($activeGame) {
    'retail' => 'retail',
    'mop' => 'mop',
    'classic', 'anniversary' => 'classic',
    default => 'forever',
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <style>
    html, body { width: 100%; max-width: 100%; overflow-x: hidden; }
    body.page-character .wrap--armory { max-width: 100%; overflow-x: hidden; }
    body.is-entering .wrap,
    body.is-entering .footer { opacity: 0; }
  </style>
  <title><?= ba_e($pageTitle) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;600;700;800&family=Cormorant+Garamond:wght@600;700&family=IBM+Plex+Sans:wght@500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= ba_e(ba_asset('app.css')) ?>">
  <?php
  // Kick off 3D viewer downloads while the character page HTML is still parsing.
  if ($isCharacter && is_array($character ?? null) && (!array_key_exists('preview_3d', $character) || !empty($character['preview_3d']))) {
      $baGame = ArmoryGames::normalize((string) ($game ?? $character['game'] ?? 'forever'));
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
  }
  ?>
</head>
<body
  class="<?= ba_e($bodyClass) ?> is-entering client-<?= ba_e($clientSkin) ?>"
  data-active-game="<?= ba_e($activeGame) ?>"
  data-mode="<?= ba_e($mode) ?>"
  <?php if ($isAh): ?>
    style="--ah-hall:url('<?= ba_e(ba_asset('renders/bg-auction-house-v2.svg')) ?>')"
  <?php endif; ?>
>
  <div class="PageLoader" id="ba-page-loader" hidden aria-hidden="true">
    <div class="PageLoader-veil" aria-hidden="true"></div>
    <div class="PageLoader-panel" role="status" aria-live="polite">
      <span class="PageLoader-ring" aria-hidden="true"></span>
      <span class="PageLoader-label">Loading</span>
    </div>
  </div>
  <header class="site-header <?= $isCharacter ? 'site-header--armory' : ($isAh ? 'site-header--ah' : 'site-header--home') ?>" id="siteHeader">
    <div class="site-header-inner">
      <a class="brand" href="<?= ba_e($homeUrl) ?>" aria-label="<?= ba_e($siteName) ?>">
        <span class="brand-mark" aria-hidden="true">
          <img class="brand-mark-img" src="<?= ba_e(ba_asset('brand/mark.svg')) ?>" width="32" height="32" alt="">
        </span>
        <span class="brand-text" aria-hidden="true">Hidden <em>Armory</em></span>
      </a>

      <div
        class="ha-mode<?= $isAh ? ' is-ah' : ' is-armory' ?>"
        role="group"
        aria-label="Site mode"
        data-armory-href="<?= ba_e($homeUrl . '?game=' . rawurlencode($activeGame)) ?>"
        data-ah-href="<?= ba_e($ahUrl . '?game=' . rawurlencode($ahGame)) ?>"
      >
        <a
          class="ha-mode-label<?= !$isAh ? ' is-on' : '' ?>"
          href="<?= ba_e($homeUrl . '?game=' . rawurlencode($activeGame)) ?>"
          data-mode="armory"
        >Armory</a>
        <button
          type="button"
          class="ha-mode-toggle"
          id="ba-mode-toggle"
          role="switch"
          aria-checked="<?= $isAh ? 'true' : 'false' ?>"
          aria-label="<?= $isAh ? 'Switch to Armory' : 'Switch to Auction House' ?>"
          data-mode="<?= ba_e($mode) ?>"
        >
          <span class="ha-mode-track" aria-hidden="true">
            <span class="ha-mode-knob"></span>
          </span>
        </button>
        <a
          class="ha-mode-label<?= $isAh ? ' is-on' : '' ?>"
          href="<?= ba_e($ahUrl . '?game=' . rawurlencode($ahGame)) ?>"
          data-mode="ah"
        >AH</a>
      </div>

      <nav class="ha-nav" aria-label="Game client">
        <?php foreach ($games as $id => $meta): ?>
          <?php
            $supportsAh = ArmoryGames::supportsAuctionHouse($id);
            if ($isAh) {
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
          ?>
          <a
            href="<?= ba_e($href) ?>"
            class="ha-nav-link<?= $activeGame === $id ? ' is-on' : '' ?><?= !empty($disabled) ? ' is-disabled' : '' ?>"
            data-game="<?= ba_e($id) ?>"
            data-requires-realm="<?= !empty($meta['requires_realm']) ? '1' : '0' ?>"
            data-supports-ah="<?= $supportsAh ? '1' : '0' ?>"
            <?= !$isCharacter ? 'role="tab"' : '' ?>
            <?= !$isCharacter ? 'aria-selected="' . ($activeGame === $id ? 'true' : 'false') . '"' : '' ?>
            <?= !empty($disabled) ? 'title="No Auction House for this client — opens Armory"' : '' ?>
          ><?= ba_e($meta['short']) ?></a>
        <?php endforeach; ?>
      </nav>
    </div>
  </header>

  <main class="<?= $isCharacter ? 'wrap wrap--armory' : ($isAh ? 'wrap wrap--ah' : 'wrap wrap--home') ?>">
    <?php require $viewFile; ?>
  </main>

  <nav class="ha-dock" aria-label="Mobile navigation">
    <div
      class="ha-dock-mode<?= $isAh ? ' is-ah' : ' is-armory' ?>"
      role="group"
      aria-label="Site mode"
      data-armory-href="<?= ba_e($homeUrl . '?game=' . rawurlencode($activeGame)) ?>"
      data-ah-href="<?= ba_e($ahUrl . '?game=' . rawurlencode($ahGame)) ?>"
    >
      <a class="ha-dock-mode-label<?= !$isAh ? ' is-on' : '' ?>" href="<?= ba_e($homeUrl . '?game=' . rawurlencode($activeGame)) ?>" data-mode="armory">Armory</a>
      <button
        type="button"
        class="ha-mode-toggle ha-mode-toggle--dock"
        id="ba-mode-toggle-dock"
        role="switch"
        aria-checked="<?= $isAh ? 'true' : 'false' ?>"
        aria-label="<?= $isAh ? 'Switch to Armory' : 'Switch to Auction House' ?>"
        data-mode="<?= ba_e($mode) ?>"
      >
        <span class="ha-mode-track" aria-hidden="true">
          <span class="ha-mode-knob"></span>
        </span>
      </button>
      <a class="ha-dock-mode-label<?= $isAh ? ' is-on' : '' ?>" href="<?= ba_e($ahUrl . '?game=' . rawurlencode($ahGame)) ?>" data-mode="ah">AH</a>
    </div>
    <?php foreach ($games as $id => $meta): ?>
      <?php
        $supportsAh = ArmoryGames::supportsAuctionHouse($id);
        if ($isAh) {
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
      ?>
      <a
        href="<?= ba_e($href) ?>"
        class="<?= $activeGame === $id ? 'is-on' : '' ?><?= !empty($disabled) ? ' is-disabled' : '' ?>"
        data-game="<?= ba_e($id) ?>"
        data-requires-realm="<?= !empty($meta['requires_realm']) ? '1' : '0' ?>"
        data-supports-ah="<?= $supportsAh ? '1' : '0' ?>"
      ><?= ba_e($meta['short']) ?></a>
    <?php endforeach; ?>
  </nav>

  <?php if (!$isCharacter): ?>
  <footer class="footer footer--home">
    <?= ba_e($siteName) ?> · Not affiliated with Blizzard.
  </footer>
  <?php endif; ?>

  <script src="<?= ba_e(ba_asset('header.js')) ?>" defer></script>
</body>
</html>
