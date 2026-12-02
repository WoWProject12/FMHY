<?php
declare(strict_types=1);
$siteName = (string) (ba_config()['site_name'] ?? 'HiddenArmory');
$counts = is_array($download_counts ?? null) ? $download_counts : AppDownloads::counts();
$fmt = static function (int $n): string {
    if ($n <= 0) {
        return 'No downloads yet';
    }
    return number_format($n) . ' download' . ($n === 1 ? '' : 's');
};
$platforms = [
    [
        'id' => 'android',
        'name' => 'Android',
        'blurb' => 'Phone app — full armory in a native shell.',
        'key' => 'android',
        'cta' => 'Download APK',
        'hint' => 'Allow installs from this browser when Android asks.',
    ],
    [
        'id' => 'windows',
        'name' => 'Windows',
        'blurb' => 'Portable desktop shell — unzip and run.',
        'key' => 'windows',
        'cta' => 'Download for Windows',
        'hint' => 'Run HiddenArmory.exe from the unzipped folder.',
    ],
    [
        'id' => 'mac',
        'name' => 'macOS',
        'blurb' => 'Desktop shell, or install the web app from Safari.',
        'key' => 'macos',
        'cta' => 'Download for Mac',
        'hint' => 'Unsigned build — right-click → Open the first time.',
    ],
    [
        'id' => 'linux',
        'name' => 'Linux',
        'blurb' => 'AppImage for modern desktops.',
        'key' => 'linux',
        'cta' => 'Download AppImage',
        'hint' => 'chmod +x then run.',
    ],
    [
        'id' => 'ios',
        'name' => 'iPhone / iPad',
        'blurb' => 'Add to Home Screen for an app-like shell.',
        'key' => '',
        'cta' => 'How to install',
        'hint' => 'Safari → Share → Add to Home Screen.',
        'pwa' => true,
    ],
];
?>
<section class="AppsPage" id="ba-apps" data-ha-apps>
  <header class="AppsHead">
    <p class="AppsEyebrow">Optional</p>
    <h1 class="AppsTitle">Install <?= ba_e($siteName) ?></h1>
    <p class="AppsSub">
      Prefer the browser? Stay here. Want a home-screen icon or desktop window? Grab a build below.
      Once installed, these prompts stay out of your way.
    </p>
    <div class="AppsHead-actions">
      <button type="button" class="AppsInstallBtn" data-ha-install hidden>Install on this device</button>
      <a class="AppsGhostBtn" href="<?= ba_e(ba_url('/')) ?>">Back to armory</a>
    </div>
  </header>

  <div class="AppsGrid">
    <?php foreach ($platforms as $p): ?>
      <?php
        $isPwa = !empty($p['pwa']);
        $key = (string) ($p['key'] ?? '');
        $ready = $isPwa || ($key !== '' && is_file(AppDownloads::absolutePath(AppDownloads::packages()[$key]['file'] ?? '')));
        $href = $isPwa ? ba_url('/') : ($ready ? ba_url('/download/' . rawurlencode($key)) : '#');
        $count = $key !== '' ? (int) ($counts[$key] ?? 0) : null;
      ?>
      <article class="AppsCard AppsCard--<?= ba_e($p['id']) ?><?= $ready ? ' is-ready' : ' is-soon' ?>">
        <div class="AppsCard-icon" aria-hidden="true"></div>
        <h2 class="AppsCard-name"><?= ba_e($p['name']) ?></h2>
        <p class="AppsCard-blurb"><?= ba_e($p['blurb']) ?></p>
        <?php if ($isPwa): ?>
          <a class="AppsCard-cta" href="<?= ba_e($href) ?>"><?= ba_e($p['cta']) ?></a>
        <?php elseif ($ready): ?>
          <a class="AppsCard-cta" href="<?= ba_e($href) ?>"><?= ba_e($p['cta']) ?></a>
          <p class="AppsCard-count"><?= ba_e($fmt($count ?? 0)) ?></p>
        <?php else: ?>
          <span class="AppsCard-cta is-disabled">Unavailable</span>
        <?php endif; ?>
        <p class="AppsCard-hint"><?= ba_e($p['hint']) ?></p>
      </article>
    <?php endforeach; ?>
  </div>
</section>
