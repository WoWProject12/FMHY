<?php
declare(strict_types=1);
$bg = ba_url('/assets/renders/bg-hiddenarmory.jpg');
$portrait = ba_url('/assets/renders/endora-main-raw.png');
$shadow = ba_url('/assets/renders/fg-shadow.png');
$defaultGame = ArmoryGames::normalize((string) ($default_game ?? 'retail'));
$defaultRegion = ba_region((string) ($default_region ?? 'all'));
$needsRealm = false; // name search covers all realms; realm field is unused in the hero
// Undead male (Endora) wearing Endoraftw retail end-game transmog / epics.
$heroModel = [
    'skin' => 2,
    'face' => 1,
    'hairStyle' => 2,
    'hairColor' => 1,
    'facialStyle' => 1,
    'race' => 5,
    'gender' => 0,
    'items' => [
        [1, 64043],   // Warhelm of the Consecrated Flame (mog)
        [3, 743226],  // Pauldrons of the Consecrated Flame
        [16, 146518], // Silken Voodoo Drape (mog)
        [5, 185207],  // Bulwark of the Consecrated Flame (mog)
        [9, 713978],  // Spellbreaker's Bracers
        [17, 7495],   // Lu'selama transmog look
        [10, 743231], // Gauntlets of the Consecrated Flame
        [6, 743288],  // Girdle of Toxic Regret
        [7, 185210],  // Greaves of the Consecrated Flame (mog)
        [8, 140690],  // Scaled Fiend's Warboots (mog)
        [4, 9880],    // Lucky Shirt
    ],
];
$contentPath = rtrim(ba_url('/mv/modelviewer/live'), '/') . '/';
$modelJson = json_encode($heroModel, JSON_UNESCAPED_UNICODE);
?>
<section class="HomeHero" aria-label="HiddenArmory">
  <div class="HomeHero-bg" style="--home-bg:url('<?= ba_e($bg) ?>')">
    <div class="HomeHero-bgShade" aria-hidden="true"></div>
    <div class="HomeHero-fog HomeHero-fog--a" aria-hidden="true"></div>
    <div class="HomeHero-fog HomeHero-fog--b" aria-hidden="true"></div>
    <div class="HomeHero-embers" aria-hidden="true">
      <?php for ($i = 0; $i < 14; $i++): ?>
        <span style="--i:<?= $i ?>"></span>
      <?php endfor; ?>
    </div>
  </div>

  <div class="HomeHero-art" aria-hidden="true">
    <img class="HomeHero-shadow" src="<?= ba_e($shadow) ?>" alt="">
    <img class="HomeHero-portrait" src="<?= ba_e($portrait) ?>" alt="" decoding="async">
    <div
      id="home_model_3d"
      class="HomeHero-model"
      data-content-path="<?= ba_e($contentPath) ?>"
      data-env="live"
      data-character="<?= ba_e($modelJson) ?>"
    ></div>
  </div>
  <div class="HomeHero-veil" aria-hidden="true"></div>

  <div class="HomeHero-stage">
    <div class="HomeHero-copy">
      <p class="HomeHero-brand">
        <span class="HomeHero-brandKicker">Hidden</span>
        <span class="HomeHero-brandName">Armory</span>
      </p>
      <p class="HomeHero-lead">
        Armory mode · pick a client above, then type a character — matches appear as you type.
      </p>

      <form
        class="HomeSearch<?= $needsRealm ? ' is-with-realm' : '' ?>"
        id="ba-home-search"
        method="get"
        action="<?= ba_e(ba_url('/')) ?>"
        data-suggest-api="<?= ba_e(ba_url('/api/search')) ?>"
        role="search"
      >
        <input type="hidden" name="game" id="ba-home-game" value="<?= ba_e($defaultGame) ?>">
        <p class="HomeSearch-hint" id="ba-search-hint">
          Searching <strong id="ba-search-game-label"><?= ba_e((string) (ArmoryGames::get($defaultGame)['short'] ?? 'Forever')) ?></strong>
          <span aria-hidden="true">·</span> Enter to open · arrows to pick
        </p>
        <div class="HomeSearch-wrap">
          <div class="HomeSearch-shell">
            <label class="HomeSearch-region">
              <span class="visually-hidden">Region</span>
              <select name="region" aria-label="Region">
                <?php foreach (['all' => 'EU+US', 'eu' => 'EU', 'us' => 'US', 'kr' => 'KR', 'tw' => 'TW'] as $val => $label): ?>
                  <option value="<?= ba_e($val) ?>" <?= $defaultRegion === $val ? 'selected' : '' ?>><?= ba_e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="HomeSearch-realm" id="ba-home-realm-wrap" hidden>
              <span class="visually-hidden">Realm</span>
              <input
                type="text"
                name="realm"
                id="ba-home-realm"
                placeholder="Realm (optional)"
                autocomplete="off"
                spellcheck="false"
                value=""
                tabindex="-1"
              >
            </label>
            <span class="HomeSearch-ico" aria-hidden="true">
              <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            </span>
            <input
              type="search"
              name="q"
              id="ba-home-q"
              placeholder="Character name…"
              required
              minlength="2"
              autocomplete="off"
              spellcheck="false"
              enterkeyhint="search"
              value="<?= ba_e((string) ($search_query ?? '')) ?>"
              aria-autocomplete="list"
              aria-controls="ba-home-suggest"
              aria-expanded="false"
            >
            <span class="HomeSearch-spinner" id="ba-search-spinner" hidden aria-hidden="true"></span>
          </div>
          <ul class="HomeSuggest" id="ba-home-suggest" role="listbox" hidden></ul>
        </div>
      </form>
    </div>
  </div>

<section class="HomeApps" aria-label="Download HiddenArmory apps">
  <h2 class="HomeApps-title">Take HiddenArmory with you</h2>
  <p class="HomeApps-sub">Android app, Windows, Mac, Linux — plus installable web app for iPhone.</p>
  <div class="HomeApps-row">
    <a class="HomeApps-link is-primary" href="<?= ba_e(ba_url('/apps')) ?>">Get the apps</a>
    <a class="HomeApps-link" href="<?= ba_e(ba_asset('downloads/HiddenArmory-Android.apk')) ?>" download>Android</a>
    <a class="HomeApps-link" href="<?= ba_e(ba_asset('downloads/HiddenArmory-Windows.zip')) ?>" download>Windows</a>
    <a class="HomeApps-link" href="<?= ba_e(ba_asset('downloads/HiddenArmory-macOS.zip')) ?>" download>Mac</a>
    <a class="HomeApps-link" href="<?= ba_e(ba_asset('downloads/HiddenArmory-Linux.AppImage')) ?>" download>Linux</a>
    <button type="button" class="HomeApps-link" data-ha-install hidden>Install here</button>
  </div>
</section>
</section>


<?php
  $searchResults = is_array($search_results ?? null) ? $search_results : [];
  $searchQuery = trim((string) ($search_query ?? ''));
?>
<?php if ($searchQuery !== ''): ?>
  <?php
    $resultsClient = match ($defaultGame) {
        'retail' => 'retail',
        'mop' => 'mop',
        'classic', 'anniversary' => 'classic',
        default => 'forever',
    };
  ?>
  <section class="HomeResults HomeResults--frame HomeResults--<?= ba_e($resultsClient) ?> contain-max gutter-large" aria-label="Character search results">
    <div class="HomeResults-frame">
      <div class="HomeResults-frameHead">
        <span class="HomeResults-orb" aria-hidden="true"></span>
        <div>
          <h2 class="HomeResults-title">
            <?php if ($searchResults === []): ?>
              No characters matched “<?= ba_e($searchQuery) ?>”
            <?php else: ?>
              <?= count($searchResults) ?> match<?= count($searchResults) === 1 ? '' : 'es' ?> for “<?= ba_e($searchQuery) ?>”
            <?php endif; ?>
          </h2>
          <p class="HomeResults-client"><?= ba_e((string) (ArmoryGames::get($defaultGame)['label'] ?? 'Armory')) ?> · Armory search</p>
        </div>
      </div>
      <?php if (!empty($search_notice)): ?>
        <p class="HomeResults-notice" role="status"><?= ba_e((string) $search_notice) ?></p>
      <?php endif; ?>
      <?php if ($searchResults === []): ?>
        <p class="HomeResults-empty muted">Try another spelling or region. Forever needs first name (or first + surname).</p>
      <?php else: ?>
        <div class="HomeResults-listHead" aria-hidden="true">
          <span>Character</span>
          <span>Realm</span>
          <span>Level</span>
          <span>Class</span>
        </div>
        <ul class="HomeResults-list" data-infinite-root data-page-size="10">
          <?php foreach ($searchResults as $row): ?>
            <?php
              $url = (string) ($row['url'] ?? '#');
              $thumb = (string) ($row['thumbnail'] ?? '');
              $level = isset($row['level']) ? (int) $row['level'] : 0;
              $realm = (string) ($row['realm'] ?? '');
              $region = strtoupper((string) ($row['region'] ?? ''));
              $className = (string) ($row['class'] ?? '');
              $faction = (string) ($row['faction'] ?? '');
            ?>
            <li class="HomeResults-item" data-infinite-item>
              <a class="HomeResults-link" href="<?= ba_e($url) ?>">
                <span class="HomeResults-text">
                  <?php if ($thumb !== ''): ?>
                    <img class="HomeResults-thumb" src="<?= ba_e($thumb) ?>" alt="" width="40" height="40" loading="lazy">
                  <?php else: ?>
                    <span class="HomeResults-thumb HomeResults-thumb--empty" aria-hidden="true"></span>
                  <?php endif; ?>
                  <span class="HomeResults-identity">
                    <span class="HomeResults-name"><?= ba_e((string) ($row['name'] ?? '')) ?></span>
                    <span class="HomeResults-meta"><?= ba_e(trim($faction !== '' ? $faction : 'Character')) ?></span>
                  </span>
                </span>
                <span class="HomeResults-col HomeResults-col--realm"><?= ba_e(trim($realm . ($region !== '' ? ' · ' . $region : ''))) ?></span>
                <span class="HomeResults-col HomeResults-col--lvl"><?= $level > 0 ? ba_e((string) $level) : '—' ?></span>
                <span class="HomeResults-col HomeResults-col--class"><?= ba_e($className !== '' ? $className : '—') ?></span>
              </a>
            </li>
          <?php endforeach; ?>
          <li class="InfiniteSentinel" data-infinite-sentinel hidden aria-hidden="true"></li>
        </ul>
      <?php endif; ?>
    </div>
  </section>
<?php endif; ?>

<script>
  (function () {
    /* Search results: first page, then load more on scroll */
    document.querySelectorAll('[data-infinite-root]').forEach(function (root) {
      var pageSize = parseInt(root.getAttribute('data-page-size') || '10', 10) || 10;
      var items = Array.prototype.slice.call(root.querySelectorAll('[data-infinite-item]'));
      var sentinel = root.querySelector('[data-infinite-sentinel]');
      var visible = 0;
      function paint() {
        items.forEach(function (el, idx) { el.hidden = idx >= visible; });
        if (sentinel) {
          var moreLeft = items.length - visible;
          sentinel.hidden = moreLeft <= 0;
          sentinel.textContent = '';
          sentinel.classList.remove('InfiniteMore');
          sentinel.removeAttribute('role');
          sentinel.removeAttribute('tabindex');
        }
      }
      function more() {
        if (visible >= items.length) { paint(); return; }
        visible = Math.min(items.length, visible + pageSize);
        paint();
      }
      if (sentinel && typeof IntersectionObserver === 'function') {
        var io = new IntersectionObserver(function (entries) {
          for (var i = 0; i < entries.length; i++) {
            if (entries[i].isIntersecting) { more(); break; }
          }
        }, { root: null, rootMargin: '240px 0px', threshold: 0 });
        io.observe(sentinel);
      } else if (sentinel) {
        sentinel.addEventListener('click', function (ev) {
          ev.preventDefault();
          more();
        });
      }
      more();
    });
  })();
</script>
<script>
  (function () {
    var wh = {
      debug: function () {},
      defaultAnimation: 'Stand',
      WebP: { getImageExtension: function () { return '.webp'; }, supported: true },
      Wow: { Item: { INVENTORY_TYPE_BACK: 16 } }
    };
    try {
      Object.defineProperty(window, 'WH', {
        configurable: true,
        get: function () { return wh; },
        set: function (v) {
          if (v && typeof v === 'object') {
            for (var k in v) {
              if (Object.prototype.hasOwnProperty.call(v, k)) wh[k] = v[k];
            }
          }
          if (typeof wh.debug !== 'function') wh.debug = function () {};
          if (!wh.WebP || typeof wh.WebP.getImageExtension !== 'function') {
            wh.WebP = { getImageExtension: function () { return '.webp'; }, supported: true };
          }
        }
      });
    } catch (e) {
      window.WH = wh;
    }
  })();
</script>
<script type="module" src="<?= ba_e(ba_asset('home-hero.js')) ?>"></script>
