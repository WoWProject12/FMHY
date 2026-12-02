<?php
declare(strict_types=1);
$siteName = (string) (ba_config()['site_name'] ?? 'HiddenArmory');
$counts = is_array($download_counts ?? null) ? $download_counts : AppDownloads::counts();
$preferred = AppDownloads::preferredKey();
$fmtCount = static function (int $n): string {
    if ($n <= 0) {
        return 'Be the first download';
    }
    return number_format($n) . ' download' . ($n === 1 ? '' : 's');
};
$platforms = [
    [
        'id' => 'android',
        'key' => 'android',
        'name' => 'Android phone',
        'badge' => 'APK app',
        'blurb' => 'Install the HiddenArmory app on your phone. Opens full-screen like any other app.',
        'cta' => 'Download Android app',
        'hint' => 'Tap the APK → Allow install from this browser if Android asks.',
        'kind' => 'file',
    ],
    [
        'id' => 'windows',
        'key' => 'windows',
        'name' => 'Windows PC',
        'badge' => 'Desktop app',
        'blurb' => 'Portable Windows app — unzip, then run HiddenArmory.exe. No installer needed.',
        'cta' => 'Download Windows app',
        'hint' => 'Unzip the folder and double-click HiddenArmory.exe.',
        'kind' => 'file',
    ],
    [
        'id' => 'mac',
        'key' => 'macos',
        'name' => 'Mac',
        'badge' => 'Desktop app',
        'blurb' => 'macOS app build. Drag it out of the zip and open it like a normal Mac app.',
        'cta' => 'Download Mac app',
        'hint' => 'Unsigned build — first launch: right-click the app → Open.',
        'kind' => 'file',
    ],
    [
        'id' => 'linux',
        'key' => 'linux',
        'name' => 'Linux',
        'badge' => 'AppImage',
        'blurb' => 'One AppImage file for most Linux desktops.',
        'cta' => 'Download Linux app',
        'hint' => 'chmod +x HiddenArmory-Linux.AppImage, then run it.',
        'kind' => 'file',
    ],
    [
        'id' => 'ios',
        'key' => 'ios',
        'name' => 'iPhone / iPad',
        'badge' => 'Home Screen app',
        'blurb' => 'Add HiddenArmory to your Home Screen — launches as its own app icon (no App Store needed).',
        'cta' => 'Install on iPhone',
        'hint' => 'Safari → Share → Add to Home Screen.',
        'kind' => 'pwa',
    ],
];

// Put the visitor's platform first so the real download is obvious.
usort($platforms, static function (array $a, array $b) use ($preferred): int {
    $aHit = ($a['key'] ?? '') === $preferred ? 0 : 1;
    $bHit = ($b['key'] ?? '') === $preferred ? 0 : 1;
    return $aHit <=> $bHit;
});

$totalDownloads = 0;
foreach ($counts as $n) {
    $totalDownloads += (int) $n;
}
?>
<section class="AppsPage" id="ba-apps" data-ha-apps>
  <header class="AppsHero">
    <p class="AppsEyebrow">Real apps · free download</p>
    <h1 class="AppsTitle">Download the <?= ba_e($siteName) ?> app</h1>
    <p class="AppsSub">
      These are installable apps for your phone and computer — not browser bookmarks.
      Same armory, auction house, and population, launched from your home screen or desktop.
    </p>
    <div class="AppsHero-meta">
      <span class="AppsHero-pill">Android APK</span>
      <span class="AppsHero-pill">Windows</span>
      <span class="AppsHero-pill">Mac</span>
      <span class="AppsHero-pill">Linux</span>
      <span class="AppsHero-pill">iPhone Home Screen</span>
      <?php if ($totalDownloads > 0): ?>
        <span class="AppsHero-pill is-count"><?= ba_e(number_format($totalDownloads)) ?> total downloads</span>
      <?php endif; ?>
    </div>
    <div class="AppsHead-actions">
      <button type="button" class="AppsInstallBtn" data-ha-install hidden>Install on this device</button>
      <a class="AppsGhostBtn" href="<?= ba_e(ba_url('/')) ?>">Keep using the website</a>
    </div>
  </header>

  <ol class="AppsList">
    <?php foreach ($platforms as $p): ?>
      <?php
        $isPwa = ($p['kind'] ?? '') === 'pwa';
        $key = (string) ($p['key'] ?? '');
        $pkgFile = $isPwa ? '' : (string) (AppDownloads::packages()[$key]['file'] ?? '');
        $bytes = $pkgFile !== '' ? AppDownloads::fileBytes($pkgFile) : 0;
        $ready = $isPwa || ($pkgFile !== '' && $bytes > 0);
        $href = $isPwa ? ba_url('/') : ($ready ? ba_url('/download/' . rawurlencode($key)) : '#');
        $count = !$isPwa && $key !== '' ? (int) ($counts[$key] ?? 0) : null;
        $isPreferred = $key === $preferred;
        $sizeLabel = $bytes > 0 ? AppDownloads::formatBytes($bytes) : '';
      ?>
      <li class="AppsRow AppsRow--<?= ba_e($p['id']) ?><?= $ready ? ' is-ready' : ' is-soon' ?><?= $isPreferred ? ' is-preferred' : '' ?>">
        <div class="AppsRow-icon" aria-hidden="true"></div>
        <div class="AppsRow-body">
          <div class="AppsRow-topline">
            <h2 class="AppsRow-name"><?= ba_e($p['name']) ?></h2>
            <span class="AppsRow-badge"><?= ba_e($p['badge']) ?></span>
            <?php if ($isPreferred): ?>
              <span class="AppsRow-forYou">For your device</span>
            <?php endif; ?>
          </div>
          <p class="AppsRow-blurb"><?= ba_e($p['blurb']) ?></p>
          <p class="AppsRow-hint"><?= ba_e($p['hint']) ?></p>
          <div class="AppsRow-stats">
            <?php if ($sizeLabel !== ''): ?>
              <span><?= ba_e($sizeLabel) ?></span>
            <?php endif; ?>
            <?php if ($pkgFile !== ''): ?>
              <span class="AppsRow-file"><?= ba_e($pkgFile) ?></span>
            <?php endif; ?>
            <?php if ($count !== null): ?>
              <span><?= ba_e($fmtCount($count)) ?></span>
            <?php endif; ?>
          </div>
        </div>
        <div class="AppsRow-action">
          <?php if ($isPwa): ?>
            <a class="AppsRow-cta" href="<?= ba_e($href) ?>"><?= ba_e($p['cta']) ?></a>
          <?php elseif ($ready): ?>
            <a class="AppsRow-cta" href="<?= ba_e($href) ?>"><?= ba_e($p['cta']) ?></a>
          <?php else: ?>
            <span class="AppsRow-cta is-disabled">Unavailable</span>
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ol>

  <aside class="AppsNote">
    <h2 class="AppsNote-title">After you install</h2>
    <p class="AppsNote-copy">
      Open HiddenArmory from your app icon — download buttons stay hidden inside the app so you’re not asked again.
      Still prefer the browser? The website keeps working the same way.
    </p>
  </aside>
</section>
