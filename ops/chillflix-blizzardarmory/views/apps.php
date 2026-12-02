<?php
declare(strict_types=1);
$siteName = (string) (ba_config()['site_name'] ?? 'HiddenArmory');
$counts = is_array($download_counts ?? null) ? $download_counts : AppDownloads::counts();
$preferred = AppDownloads::preferredKey();

$icons = [
    'android' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M17.6 9.48l1.84-3.18a.5.5 0 10-.87-.5l-1.86 3.22A7.9 7.9 0 0012 8c-1.64 0-3.15.5-4.41 1.34L5.73 5.8a.5.5 0 10-.87.5l1.84 3.18A7.96 7.96 0 004 16.5V17a1 1 0 001 1h1v2.5a1.5 1.5 0 003 0V18h6v2.5a1.5 1.5 0 003 0V18h1a1 1 0 001-1v-.5a7.96 7.96 0 00-2.4-7.02zM9.5 14.25a1 1 0 110-2 1 1 0 010 2zm5 0a1 1 0 110-2 1 1 0 010 2z"/></svg>',
    'windows' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M3 5.5l8.2-1.15V11H3V5.5zm9.2-1.3L21 3v8H12.2V4.2zM3 12.5h8.2V19.7L3 18.5v-6zm9.2 0H21V21l-8.8-1.25V12.5z"/></svg>',
    'mac' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M16.7 12.6c0-2.2 1.8-3.3 1.9-3.4-1-1.5-2.7-1.7-3.2-1.7-1.4-.1-2.7.8-3.4.8-.7 0-1.8-.8-3-.8-1.5 0-2.9.9-3.7 2.3-1.6 2.7-.4 6.8 1.1 9 0 0 .9 1.4 2.1 1.3.8-.1 1.2-.6 2.2-.6s1.4.6 2.3.6c1.1 0 1.8-1.3 1.8-1.3.1 0 1.3-1 1.7-2.1-1.5-.6-2-2.1-1.8-3.1zM14.8 6.7c.6-.7 1-1.7.9-2.7-.9.1-1.9.6-2.5 1.3-.6.6-1.1 1.6-.9 2.5.9.1 1.9-.4 2.5-1.1z"/></svg>',
    'linux' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M12.5 2.4c-.8 0-1.6.5-2.1 1.4-.4.7-.5 1.5-.4 2.3l.2 1.4c-1.6.6-2.7 2-2.7 3.8 0 .6.1 1.1.4 1.6-.8.7-1.3 1.7-1.3 2.9 0 1.2.6 2.2 1.5 2.8-.2.5-.3 1-.3 1.5 0 1.7 1.1 3.1 2.9 3.6.5.8 1.5 1.3 2.6 1.3s2.1-.5 2.6-1.3c1.8-.5 2.9-1.9 2.9-3.6 0-.5-.1-1-.3-1.5.9-.6 1.5-1.6 1.5-2.8 0-1.2-.5-2.2-1.3-2.9.3-.5.4-1 .4-1.6 0-1.8-1.1-3.2-2.7-3.8l.2-1.4c.1-.8 0-1.6-.4-2.3-.5-.9-1.3-1.4-2.1-1.4zm-1.7 4.2c.3-.1.6-.1.9-.1h.6c.3 0 .6 0 .9.1l-.2 1.3h-2l-.2-1.3zm-.8 2.6h3.9c.9.3 1.5 1.1 1.5 2.1 0 .5-.2 1-.5 1.3H10c-.3-.3-.5-.8-.5-1.3 0-1 .6-1.8 1.5-2.1zm-2.3 5.1c.4 0 .8.1 1.1.3h4.4c.3-.2.7-.3 1.1-.3.7 0 1.3.4 1.3 1.1 0 .5-.3.9-.7 1.1l-.5.2c.1.3.2.7.2 1 0 1.1-.7 2-1.8 2.3l-.4.1-.2.4c-.2.4-.7.7-1.2.7s-1-.3-1.2-.7l-.2-.4-.4-.1c-1.1-.3-1.8-1.2-1.8-2.3 0-.3.1-.7.2-1l-.5-.2c-.4-.2-.7-.6-.7-1.1 0-.7.6-1.1 1.3-1.1z"/></svg>',
    'ios' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M16.7 12.6c0-2.2 1.8-3.3 1.9-3.4-1-1.5-2.7-1.7-3.2-1.7-1.4-.1-2.7.8-3.4.8-.7 0-1.8-.8-3-.8-1.5 0-2.9.9-3.7 2.3-1.6 2.7-.4 6.8 1.1 9 0 0 .9 1.4 2.1 1.3.8-.1 1.2-.6 2.2-.6s1.4.6 2.3.6c1.1 0 1.8-1.3 1.8-1.3.1 0 1.3-1 1.7-2.1-1.5-.6-2-2.1-1.8-3.1zM14.8 6.7c.6-.7 1-1.7.9-2.7-.9.1-1.9.6-2.5 1.3-.6.6-1.1 1.6-.9 2.5.9.1 1.9-.4 2.5-1.1z"/></svg>',
];

$platforms = [
    [
        'id' => 'android',
        'key' => 'android',
        'name' => 'Android',
        'meta' => 'APK',
        'cta' => 'Download',
        'kind' => 'file',
    ],
    [
        'id' => 'windows',
        'key' => 'windows',
        'name' => 'Windows',
        'meta' => 'ZIP · EXE',
        'cta' => 'Download',
        'kind' => 'file',
    ],
    [
        'id' => 'mac',
        'key' => 'macos',
        'name' => 'Mac',
        'meta' => 'App',
        'cta' => 'Download',
        'kind' => 'file',
    ],
    [
        'id' => 'linux',
        'key' => 'linux',
        'name' => 'Linux',
        'meta' => 'AppImage',
        'cta' => 'Download',
        'kind' => 'file',
    ],
    [
        'id' => 'ios',
        'key' => 'ios',
        'name' => 'iPhone',
        'meta' => 'Home Screen',
        'cta' => 'Install',
        'kind' => 'pwa',
    ],
];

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
    <div class="AppsHero-copy">
      <h1 class="AppsTitle">Get the app</h1>
      <p class="AppsSub">Install <?= ba_e($siteName) ?> on your phone or PC.</p>
    </div>
    <?php if ($totalDownloads > 0): ?>
      <p class="AppsHero-count"><?= ba_e(number_format($totalDownloads)) ?> downloads</p>
    <?php endif; ?>
    <button type="button" class="AppsInstallBtn" data-ha-install hidden>Install here</button>
  </header>

  <ul class="AppsList">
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
        $icon = $icons[$p['id']] ?? '';
        $metaBits = array_filter([
            (string) ($p['meta'] ?? ''),
            $sizeLabel,
            $count !== null && $count > 0 ? (number_format($count) . '↓') : '',
        ], static fn (string $s): bool => $s !== '');
      ?>
      <li class="AppsRow AppsRow--<?= ba_e($p['id']) ?><?= $isPreferred ? ' is-preferred' : '' ?>">
        <span class="AppsRow-icon"><?= $icon ?></span>
        <div class="AppsRow-body">
          <div class="AppsRow-name">
            <?= ba_e($p['name']) ?>
            <?php if ($isPreferred): ?><span class="AppsRow-you">You</span><?php endif; ?>
          </div>
          <div class="AppsRow-meta"><?= ba_e(implode(' · ', $metaBits)) ?></div>
        </div>
        <?php if ($isPwa): ?>
          <a class="AppsRow-cta" href="<?= ba_e($href) ?>"><?= ba_e($p['cta']) ?></a>
        <?php elseif ($ready): ?>
          <a class="AppsRow-cta" href="<?= ba_e($href) ?>"><?= ba_e($p['cta']) ?></a>
        <?php else: ?>
          <span class="AppsRow-cta is-disabled">Soon</span>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
