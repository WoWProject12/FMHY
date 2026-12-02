<?php
declare(strict_types=1);
$siteName = (string) (ba_config()['site_name'] ?? 'HiddenArmory');
$dl = static fn (string $file): string => ba_asset('downloads/' . ltrim($file, '/'));
$has = static function (string $file): bool {
    $path = dirname(__DIR__) . '/public/assets/downloads/' . ltrim($file, '/');
    return is_file($path);
};
$platforms = [
    [
        'id' => 'android',
        'name' => 'Android',
        'blurb' => 'Install the HiddenArmory app and browse on your phone.',
        'file' => 'HiddenArmory-Android.apk',
        'cta' => 'Download APK',
        'hint' => 'Allow installs from this browser when Android asks.',
    ],
    [
        'id' => 'windows',
        'name' => 'Windows',
        'blurb' => 'Portable desktop app — no installer required.',
        'file' => 'HiddenArmory-Windows.zip',
        'cta' => 'Download for Windows',
        'hint' => 'Unzip and run HiddenArmory.exe.',
    ],
    [
        'id' => 'mac',
        'name' => 'macOS',
        'blurb' => 'Desktop shell for Mac, or install the web app from Safari.',
        'file' => 'HiddenArmory-macOS.zip',
        'cta' => 'Download for Mac',
        'hint' => 'Unsigned build — right-click → Open the first time.',
    ],
    [
        'id' => 'linux',
        'name' => 'Linux',
        'blurb' => 'AppImage for modern desktops.',
        'file' => 'HiddenArmory-Linux.AppImage',
        'cta' => 'Download AppImage',
        'hint' => 'chmod +x then run.',
    ],
    [
        'id' => 'ios',
        'name' => 'iPhone / iPad',
        'blurb' => 'Add HiddenArmory to your Home Screen for an app-like shell.',
        'file' => '',
        'cta' => 'Install web app',
        'hint' => 'Safari → Share → Add to Home Screen.',
        'pwa' => true,
    ],
];
?>
<section class="AppsPage" id="ba-apps">
  <header class="AppsHead">
    <p class="AppsEyebrow">Get the app</p>
    <h1 class="AppsTitle">HiddenArmory on every device</h1>
    <p class="AppsSub">
      Same armory, auction house, and population — as a phone app, desktop app, or installable web app.
    </p>
    <div class="AppsHead-actions">
      <button type="button" class="AppsInstallBtn" data-ha-install hidden>Install on this device</button>
      <a class="AppsGhostBtn" href="<?= ba_e(ba_url('/')) ?>">Open in browser</a>
    </div>
  </header>

  <div class="AppsGrid">
    <?php foreach ($platforms as $p): ?>
      <?php
        $ready = !empty($p['pwa']) || ($p['file'] !== '' && $has($p['file']));
        $href = !empty($p['pwa'])
          ? ba_url('/')
          : ($ready ? $dl($p['file']) : '#');
      ?>
      <article class="AppsCard AppsCard--<?= ba_e($p['id']) ?><?= $ready ? ' is-ready' : ' is-soon' ?>">
        <div class="AppsCard-icon" aria-hidden="true"></div>
        <h2 class="AppsCard-name"><?= ba_e($p['name']) ?></h2>
        <p class="AppsCard-blurb"><?= ba_e($p['blurb']) ?></p>
        <?php if (!empty($p['pwa'])): ?>
          <a class="AppsCard-cta" href="<?= ba_e($href) ?>"><?= ba_e($p['cta']) ?></a>
        <?php elseif ($ready): ?>
          <a class="AppsCard-cta" href="<?= ba_e($href) ?>" download><?= ba_e($p['cta']) ?></a>
        <?php else: ?>
          <span class="AppsCard-cta is-disabled">Building…</span>
        <?php endif; ?>
        <p class="AppsCard-hint"><?= ba_e($p['hint']) ?></p>
      </article>
    <?php endforeach; ?>
  </div>

  <section class="AppsHow" aria-label="Mobile tips">
    <h2 class="AppsHow-title">Play on Android</h2>
    <ol class="AppsHow-list">
      <li>Download the APK above (or tap <strong>Install on this device</strong> in Chrome).</li>
      <li>Open HiddenArmory — Armory, Auctions, and Population work full-screen.</li>
      <li>Add it to your home screen for one-tap launch.</li>
    </ol>
  </section>
</section>
<script src="<?= ba_e(ba_asset('pwa.js')) ?>" defer></script>
