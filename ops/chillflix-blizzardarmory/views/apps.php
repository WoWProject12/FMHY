<?php
declare(strict_types=1);
$siteName = (string) (ba_config()['site_name'] ?? 'HiddenArmory');
$counts = is_array($download_counts ?? null) ? $download_counts : AppDownloads::counts();
$preferred = AppDownloads::preferredKey();
if ($preferred === 'macos') {
    $preferred = 'mac';
}
$markSrc = ba_asset('brand/icon-192.png');
$previewSrc = ba_url('/');
$dlIcon = '<svg aria-hidden="true" fill="none" height="15" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="15"><path d="M12 3v12"/><path d="m7 11 5 5 5-5"/><path d="M5 21h14"/></svg>';
$shareIcon = '<svg aria-hidden="true" fill="none" height="15" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="15"><path d="M12 3v12"/><path d="m8 7 4-4 4 4"/><path d="M5 14v5a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-5"/></svg>';

$dlLabel = static function (int $n): string {
    if ($n <= 0) {
        return '0 downloads';
    }
    return number_format($n) . ' download' . ($n === 1 ? '' : 's');
};

$pkg = static function (string $key) use ($counts, $dlLabel): array {
    $file = (string) (AppDownloads::packages()[$key]['file'] ?? '');
    $bytes = $file !== '' ? AppDownloads::fileBytes($file) : 0;
    $ready = $file !== '' && $bytes > 0;
    return [
        'file' => $file,
        'ready' => $ready,
        'size' => $bytes > 0 ? AppDownloads::formatBytes($bytes) : '',
        'count' => (int) ($counts[$key] ?? 0),
        'count_label' => $dlLabel((int) ($counts[$key] ?? 0)),
        'href' => $ready ? ba_url('/download/' . rawurlencode($key)) : '#',
    ];
};

$android = $pkg('android');
$windows = $pkg('windows');
$mac = $pkg('macos');
$linux = $pkg('linux');
$tabs = [
    'android' => 'Android',
    'windows' => 'Windows',
    'mac' => 'Mac',
    'linux' => 'Linux',
    'ios' => 'iPhone',
];
if (!isset($tabs[$preferred])) {
    $preferred = 'android';
}
?>
<section class="app-page" id="ba-apps" data-ha-apps data-detected="<?= ba_e($preferred) ?>">
  <header class="app-head">
    <p class="app-kicker">Get the app</p>
    <h1 class="app-title"><?= ba_e($siteName) ?> on every screen</h1>
    <p class="app-lede">Same armory. Same auctions. Own window — no browser bar.</p>
  </header>

  <div class="app-stage">
    <div class="app-stage-main">
      <div class="app-os" id="appOs" data-os="<?= ba_e($preferred) ?>" role="tablist" aria-label="Choose a system">
        <?php foreach ($tabs as $key => $label): ?>
          <button
            type="button"
            class="app-os-btn<?= $key === $preferred ? ' is-on is-you' : '' ?>"
            data-app-os="<?= ba_e($key) ?>"
            role="tab"
            aria-selected="<?= $key === $preferred ? 'true' : 'false' ?>"
          >
            <span><?= ba_e($label) ?></span><em class="app-os-you"<?= $key === $preferred ? '' : ' hidden' ?>>You</em>
          </button>
        <?php endforeach; ?>
      </div>

      <article class="app-os-pane app-card<?= $preferred === 'android' ? ' is-on' : '' ?>" data-app-pane="android"<?= $preferred === 'android' ? '' : ' hidden' ?>>
        <p class="app-detect" data-detect="android"<?= $preferred === 'android' ? '' : ' hidden' ?>>This phone can install the Android app.</p>
        <?php if ($android['ready']): ?>
          <div class="app-file">
            <span class="app-file-mark"><img src="<?= ba_e($markSrc) ?>" width="22" height="22" alt=""></span>
            <div class="app-file-copy">
              <strong>Android</strong>
              <span class="app-file-meta">APK · <?= ba_e($android['size']) ?> · <?= ba_e($android['count_label']) ?></span>
            </div>
            <a class="app-dl" href="<?= ba_e($android['href']) ?>"><?= $dlIcon ?><span>Download</span></a>
          </div>
        <?php else: ?>
          <p class="app-empty">The Android build isn’t on this server yet.</p>
        <?php endif; ?>
      </article>

      <article class="app-os-pane app-card<?= $preferred === 'windows' ? ' is-on' : '' ?>" data-app-pane="windows"<?= $preferred === 'windows' ? '' : ' hidden' ?>>
        <p class="app-detect" data-detect="windows"<?= $preferred === 'windows' ? '' : ' hidden' ?>>This PC can run the Windows app.</p>
        <?php if ($windows['ready']): ?>
          <div class="app-file">
            <span class="app-file-mark"><img src="<?= ba_e($markSrc) ?>" width="22" height="22" alt=""></span>
            <div class="app-file-copy">
              <strong>Windows</strong>
              <span class="app-file-meta">Portable ZIP · <?= ba_e($windows['size']) ?> · <?= ba_e($windows['count_label']) ?></span>
            </div>
            <a class="app-dl" href="<?= ba_e($windows['href']) ?>"><?= $dlIcon ?><span>Download</span></a>
          </div>
        <?php else: ?>
          <p class="app-empty">The Windows build isn’t on this server yet.</p>
        <?php endif; ?>
      </article>

      <article class="app-os-pane app-card<?= $preferred === 'mac' ? ' is-on' : '' ?>" data-app-pane="mac"<?= $preferred === 'mac' ? '' : ' hidden' ?>>
        <p class="app-detect" data-detect="mac"<?= $preferred === 'mac' ? '' : ' hidden' ?>>This Mac can run the desktop app.</p>
        <?php if ($mac['ready']): ?>
          <div class="app-file">
            <span class="app-file-mark"><img src="<?= ba_e($markSrc) ?>" width="22" height="22" alt=""></span>
            <div class="app-file-copy">
              <strong>macOS</strong>
              <span class="app-file-meta">App ZIP · <?= ba_e($mac['size']) ?> · <?= ba_e($mac['count_label']) ?></span>
            </div>
            <a class="app-dl" href="<?= ba_e($mac['href']) ?>"><?= $dlIcon ?><span>Download</span></a>
          </div>
        <?php else: ?>
          <p class="app-empty">The Mac build isn’t on this server yet.</p>
        <?php endif; ?>
      </article>

      <article class="app-os-pane app-card<?= $preferred === 'linux' ? ' is-on' : '' ?>" data-app-pane="linux"<?= $preferred === 'linux' ? '' : ' hidden' ?>>
        <p class="app-detect" data-detect="linux"<?= $preferred === 'linux' ? '' : ' hidden' ?>>This desktop can run the Linux AppImage.</p>
        <?php if ($linux['ready']): ?>
          <div class="app-file">
            <span class="app-file-mark"><img src="<?= ba_e($markSrc) ?>" width="22" height="22" alt=""></span>
            <div class="app-file-copy">
              <strong>Linux</strong>
              <span class="app-file-meta">AppImage · <?= ba_e($linux['size']) ?> · <?= ba_e($linux['count_label']) ?></span>
            </div>
            <a class="app-dl" href="<?= ba_e($linux['href']) ?>"><?= $dlIcon ?><span>Download</span></a>
          </div>
        <?php else: ?>
          <p class="app-empty">The Linux build isn’t on this server yet.</p>
        <?php endif; ?>
      </article>

      <article class="app-os-pane app-card<?= $preferred === 'ios' ? ' is-on' : '' ?>" data-app-pane="ios"<?= $preferred === 'ios' ? '' : ' hidden' ?>>
        <p class="app-detect" data-ios-hint data-detect="ios">iPhone and iPad share one Home Screen app. Add it from Safari — Apple does not allow a file download.</p>
        <div class="app-file">
          <span class="app-file-mark"><img src="<?= ba_e($markSrc) ?>" width="22" height="22" alt=""></span>
          <div class="app-file-copy">
            <strong>iPhone</strong>
            <span class="app-file-meta">Home Screen · Safari</span>
          </div>
          <button type="button" class="app-dl" id="appIosAdd"><?= $shareIcon ?><span>Add</span></button>
        </div>
        <ol class="app-ios-mini" id="appIosSheet" hidden>
          <li><strong>Share</strong> the square with the arrow in Safari.</li>
          <li><strong>Add to Home Screen</strong> — scroll the list if needed.</li>
          <li><strong>Add</strong> — the HiddenArmory icon lands on the Home Screen.</li>
        </ol>
      </article>
    </div>

    <aside class="app-visual">
      <div class="app-device" id="appDevice" data-kind="<?= in_array($preferred, ['windows', 'mac', 'linux'], true) ? 'desk' : 'phone' ?>">
        <div class="app-phone">
          <span class="app-phone-aura"></span>
          <div class="app-phone-frame">
            <span class="app-phone-hole"></span>
            <div class="app-phone-screen" id="appPhoneScreen">
              <span class="app-preview-boot" aria-hidden="true"><img src="<?= ba_e($markSrc) ?>" width="44" height="44" alt=""></span>
              <iframe class="app-preview app-preview--phone" id="appPreviewPhone" src="<?= ba_e($previewSrc) ?>" title="HiddenArmory preview" loading="lazy" referrerpolicy="same-origin"></iframe>
            </div>
            <span class="app-phone-home"></span>
          </div>
        </div>
        <div class="app-desk">
          <span class="app-desk-aura"></span>
          <div class="app-desk-frame">
            <div class="app-desk-bar"><i></i><i></i><i></i></div>
            <div class="app-desk-screen" id="appDeskScreen">
              <span class="app-preview-boot" aria-hidden="true"><img src="<?= ba_e($markSrc) ?>" width="44" height="44" alt=""></span>
              <iframe class="app-preview app-preview--desk" id="appPreviewDesk" data-src="<?= ba_e($previewSrc) ?>" title="HiddenArmory desktop preview" loading="lazy" referrerpolicy="same-origin"></iframe>
            </div>
          </div>
        </div>
      </div>
      <p class="app-preview-hint">Preview — tap around, it is the real site</p>
    </aside>
  </div>

  <ol class="app-steps<?= $preferred === 'android' ? '' : '' ?>" data-app-steps="android"<?= $preferred === 'android' ? '' : ' hidden' ?>>
    <li class="app-step">
      <span class="app-step-n">01</span>
      <strong>Download</strong>
      <p>Tap the button. Your phone saves <em>HiddenArmory-Android.apk</em>.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">02</span>
      <strong>Allow once</strong>
      <p>Chrome or Samsung Internet will ask. Allow HiddenArmory, then install.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">03</span>
      <strong>Open</strong>
      <p>Launch from the app icon. Armory, auctions, and population are ready.</p>
    </li>
  </ol>

  <ol class="app-steps" data-app-steps="windows"<?= $preferred === 'windows' ? '' : ' hidden' ?>>
    <li class="app-step">
      <span class="app-step-n">01</span>
      <strong>Download</strong>
      <p>One ZIP file. Unzip it — no installer needed.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">02</span>
      <strong>Run it</strong>
      <p>Open the folder and run <em>HiddenArmory.exe</em>. If Windows warns, choose More info → Run anyway.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">03</span>
      <strong>Browse</strong>
      <p>HiddenArmory opens in its own window. Pin it to the taskbar if you want.</p>
    </li>
  </ol>

  <ol class="app-steps" data-app-steps="mac"<?= $preferred === 'mac' ? '' : ' hidden' ?>>
    <li class="app-step">
      <span class="app-step-n">01</span>
      <strong>Unzip</strong>
      <p>Open the ZIP, then drag <em>HiddenArmory</em> into Applications.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">02</span>
      <strong>Open once</strong>
      <p>Right-click → <em>Open</em> → <em>Open</em>. After that, a normal click is enough.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">03</span>
      <strong>Browse</strong>
      <p>It sits in the Dock. Same site, same armory.</p>
    </li>
  </ol>

  <ol class="app-steps" data-app-steps="linux"<?= $preferred === 'linux' ? '' : ' hidden' ?>>
    <li class="app-step">
      <span class="app-step-n">01</span>
      <strong>Download</strong>
      <p>Save <em>HiddenArmory-Linux.AppImage</em>.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">02</span>
      <strong>Make it runnable</strong>
      <p><em>chmod +x HiddenArmory-Linux.AppImage</em>, then run it.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">03</span>
      <strong>Browse</strong>
      <p>HiddenArmory opens in its own window on your desktop.</p>
    </li>
  </ol>

  <ol class="app-steps" data-app-steps="ios"<?= $preferred === 'ios' ? '' : ' hidden' ?>>
    <li class="app-step">
      <span class="app-step-n">01</span>
      <strong>Safari</strong>
      <p>Open this page in Safari on the iPhone or iPad.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">02</span>
      <strong>Share</strong>
      <p>Tap Share, then <em>Add to Home Screen</em>, then <em>Add</em>.</p>
    </li>
    <li class="app-step">
      <span class="app-step-n">03</span>
      <strong>Open</strong>
      <p>Launch the icon. No Safari bar. One app covers iPhone and iPad.</p>
    </li>
  </ol>

  <p class="app-foot">The apps wrap the site. iPhone uses Safari because Apple will not let us host an install file.</p>
  <button type="button" class="AppsInstallBtn" data-ha-install hidden>Install on this device</button>
</section>
<script src="<?= ba_e(ba_asset('apps.js')) ?>" defer></script>
