<?php
declare(strict_types=1);
/** @var array $character */
$c = $character;
$classColor = $c['class_color'] ?? '#f58cba';
$classEnum = strtoupper(preg_replace('/\s+/', '', (string) ($c['class'] ?? 'PALADIN')) ?: 'PALADIN');

$leftSlots = ['HEAD', 'NECK', 'SHOULDER', 'BACK', 'CHEST', 'SHIRT', 'TABARD', 'WRIST'];
$rightSlots = ['HANDS', 'WAIST', 'LEGS', 'FEET', 'FINGER_1', 'FINGER_2', 'TRINKET_1', 'TRINKET_2'];
$bottomSlots = ['MAIN_HAND', 'OFF_HAND', 'RANGED'];

$bySlot = [];
foreach ($c['equipment'] ?? [] as $item) {
    $bySlot[$item['slot']] = $item;
}

$media = $c['media'] ?? [];
$local = $c['media_local'] ?? [];
$pickMedia = static function (array $media, array $local, string $key, string $fallback = '') : string {
    return (string) ($media[$key] ?? $local[$key] ?? $fallback);
};
$hdUrl = $pickMedia($media, $local, 'main_raw', (string) ($c['render'] ?? ''));
$sdUrl = $pickMedia($media, $local, 'main_sd_raw', $hdUrl);
// Never leave SD empty — fall back to HD / local render so the toggle always shows a photo.
if ($sdUrl === '') {
    $sdUrl = $hdUrl !== '' ? $hdUrl : $pickMedia($local, $media, 'main_raw', '');
}
if ($hdUrl === '' && $sdUrl !== '') {
    $hdUrl = $sdUrl;
}
// Prefer local race art so the paperdoll background never depends on CDN.
$bgUrl = (string) ($local['background'] ?? $media['background'] ?? '');
$shadowUrl = (string) ($local['shadow'] ?? $media['shadow'] ?? $pickMedia($media, $local, 'shadow'));

$modelJson = json_encode($c['model'] ?? new stdClass(), JSON_UNESCAPED_UNICODE);
$modelTransmogJson = json_encode($c['model_transmog'] ?? $c['model'] ?? new stdClass(), JSON_UNESCAPED_UNICODE);
$modelRealJson = json_encode($c['model_real'] ?? $c['model'] ?? new stdClass(), JSON_UNESCAPED_UNICODE);
$gameId = ArmoryGames::normalize((string) ($game ?? $c['game'] ?? 'retail'));
$gameMeta = ArmoryGames::get($gameId) ?? ArmoryGames::get('retail');
$isHiddenShare = !empty($hidden_share);
$displayName = $isHiddenShare ? 'Hidden' : (string) ($c['name'] ?? 'Unknown');
$hiddenShareUrl = (string) ($hidden_share_url ?? '');
if ($hiddenShareUrl === '' && !$isHiddenShare) {
    require_once dirname(__DIR__) . '/lib/HiddenShare.php';
    $hiddenShareUrl = HiddenShare::url(
        $gameId,
        (string) ($region ?? $c['region'] ?? 'eu'),
        (string) ($realm ?? $c['realm'] ?? ''),
        (string) ($c['name'] ?? '')
    );
}
$viewerEnv = ArmoryGames::viewerEnv($gameId);
$contentPath = rtrim(ba_url('/mv/modelviewer/' . $viewerEnv), '/') . '/';
$renderHost = ArmoryGames::renderPrefix($gameId, strtolower((string) ($region ?? $c['region'] ?? 'eu')));
$enable3d = array_key_exists('preview_3d', $c) ? !empty($c['preview_3d']) : true;
$hasTransmog = !empty($c['has_transmog']);
$appearanceMode = (string) ($c['appearance_mode'] ?? ($hasTransmog ? 'transmog' : 'real'));
$itemTips = [];
foreach ($c['equipment'] ?? [] as $eqItem) {
    if (!is_array($eqItem)) {
        continue;
    }
    $slotKey = (string) ($eqItem['slot'] ?? '');
    if ($slotKey === '') {
        continue;
    }
    $itemTips[$slotKey] = ba_item_tip_payload($eqItem);
}
$itemTipsJson = json_encode($itemTips, JSON_UNESCAPED_UNICODE) ?: '{}';
// Only tip payloads for the first toys page — full boxes are 600+ and bloated the HTML.
$toyTips = [];
$toyTipBudget = 12;
foreach ($c['toys'] ?? [] as $toyRow) {
    if ($toyTipBudget <= 0) {
        break;
    }
    if (!is_array($toyRow)) {
        continue;
    }
    $toyId = (int) ($toyRow['id'] ?? 0);
    if ($toyId <= 0) {
        continue;
    }
    $toyTips[(string) $toyId] = ba_toy_tip_payload($toyRow);
    $toyTipBudget -= 1;
}
$toyTipsJson = json_encode($toyTips, JSON_UNESCAPED_UNICODE) ?: '{}';

$levelClass = trim(
    (string) ((int) ($c['level'] ?? 0))
    . ' '
    . (string) ($c['race'] ?? '')
    . ' '
    . (string) ($c['class'] ?? '')
);

$emptyIcons = [
    'HEAD' => '133071', 'NECK' => '133289', 'SHOULDER' => '135053', 'BACK' => '133768',
    'CHEST' => '132721', 'SHIRT' => '135009', 'TABARD' => '135026', 'WRIST' => '132606',
    'HANDS' => '132961', 'WAIST' => '132515', 'LEGS' => '134582', 'FEET' => '132535',
    'FINGER_1' => '133345', 'FINGER_2' => '133345', 'TRINKET_1' => '133441', 'TRINKET_2' => '133441',
    'MAIN_HAND' => '135274', 'OFF_HAND' => '134955', 'RANGED' => '135489',
];

if (!function_exists('ba_profile_item')) {
    function ba_profile_item(?array $item, string $slot, array $emptyIcons, string $renderHost = 'forever-eu'): void
    {
        $label = ba_slot_label($slot);
        if ($item === null) {
            $file = $emptyIcons[$slot] ?? '134400';
            $src = ba_cached_media_url('https://render.worldofwarcraft.com/' . $renderHost . '/icons/56/' . $file . '.jpg');
            echo '<div class="CharacterProfile-item is-empty" title="' . ba_e($label) . '">';
            echo '<span class="CharacterProfile-itemIcon GameIcon GameIcon--empty">';
            echo '<img class="Icon-image" src="' . ba_e($src) . '" alt="' . ba_e($label) . '" width="56" height="56" decoding="async">';
            echo '</span>';
            echo '<div class="CharacterProfile-itemDetails"><div class="CharacterProfile-itemName">' . ba_e($label) . '</div></div>';
            echo '</div>';
            return;
        }
        $q = ba_e($item['quality_class'] ?? 'q1');
        $icon = (string) ($item['icon_url'] ?? '');
        $ilvl = (int) ($item['level'] ?? 0);
        $enchants = $item['enchants'] ?? [];
        $mogNote = (string) ($item['transmog'] ?? '');
        echo '<button type="button" class="CharacterProfile-item CharacterProfile-itemLink ' . $q . '" data-ba-tip-slot="' . ba_e($slot) . '">';
        echo '<span class="CharacterProfile-itemIcon GameIcon">';
        if ($icon !== '') {
            echo '<img class="Icon-image" src="' . ba_e($icon) . '" alt="' . ba_e($item['name']) . '" width="56" height="56" decoding="async">';
        }
        echo '</span>';
        echo '<div class="CharacterProfile-itemDetails">';
        echo '<div class="CharacterProfile-itemName">' . ba_e($item['name']) . '</div>';
        foreach ($enchants as $enc) {
            $encText = is_array($enc) ? (string) ($enc['display'] ?? $enc['display_string'] ?? '') : (string) $enc;
            if ($encText !== '') {
                echo '<div class="CharacterProfile-itemEnchant">' . ba_e($encText) . '</div>';
            }
        }
        if ($mogNote !== '') {
            echo '<div class="CharacterProfile-itemTransmog">Transmog: ' . ba_e($mogNote) . '</div>';
        }
        if ($ilvl > 0) {
            echo '<div class="CharacterProfile-itemLevel">' . $ilvl . '</div>';
        }
        echo '</div>';
        echo '</button>';
    }
}

$tabs = [
    'character' => 'Character',
    'collections' => 'Collections',
    'pvp' => 'Player vs Player',
    'reputation' => 'Reputation',
];

$overview = $c['stats_overview'] ?? [];
if ($overview === [] && !empty($c['stats'])) {
    foreach ($c['stats'] as $group) {
        foreach ($group['stats'] ?? [] as $stat) {
            $overview[] = $stat;
            if (count($overview) >= 8) {
                break 2;
            }
        }
    }
}
?>

<link rel="stylesheet" href="<?= ba_e(ba_asset('blizzard/character-profile.css')) ?>">
<link rel="stylesheet" href="<?= ba_e(ba_asset('blizzard/vendor-profile.css')) ?>">
<link rel="stylesheet" href="<?= ba_e(ba_asset('blizzard/forever-ui.css')) ?>">
<link rel="stylesheet" href="<?= ba_e(ba_asset('blizzard/forever-logos.css')) ?>">
<link rel="stylesheet" href="<?= ba_e(ba_asset('armory-overrides.css')) ?>">
<link href="https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">

<div class="Pane CharacterProfileApp CharacterProfileApp--mounted CharacterProfileApp--backgroundLoaded ProfilePage Pane--full"
     style="--class: <?= ba_e($classColor) ?>; --armory-bg: <?= $bgUrl !== '' ? 'url(' . ba_e($bgUrl) . ')' : 'none' ?>">
  <div class="Pane-bg" <?= $bgUrl !== '' ? 'style="background-image:url(' . ba_e($bgUrl) . ')"' : '' ?> aria-hidden="true">
    <div class="Pane-overlay"></div>
  </div>
  <div class="Pane-content">
  <?php if (!empty($error)): ?>
    <div class="banner warn"><?= ba_e($error) ?></div>
  <?php endif; ?>

  <?php
    $faction = strtolower((string) ($c['faction'] ?? ''));
    $factionLogo = $faction === 'alliance' ? 'Logo--alliance' : ($faction === 'horde' ? 'Logo--horde' : '');
  ?>
  <header class="CharacterHeader CharacterHeader--<?= ba_e($classEnum) ?>">
    <div class="CharacterHeader-character">
      <?php if ($factionLogo !== ''): ?>
        <div class="CharacterHeader-logoArea" aria-hidden="true">
          <div class="CharacterHeader-logo Logo <?= ba_e($factionLogo) ?> Logo--smaller"></div>
        </div>
      <?php elseif (!empty($c['portrait'])): ?>
        <img class="CharacterHeader-avatar" src="<?= ba_e($c['portrait']) ?>" alt="" width="56" height="56">
      <?php endif; ?>
      <div class="CharacterHeader-nameArea">
        <div class="CharacterHeader-nameRow">
          <h1 class="CharacterHeader-name" style="color: <?= ba_e($classColor) ?>"><?= ba_e($displayName) ?></h1>
          <?php if ($hiddenShareUrl !== '' && !$isHiddenShare): ?>
            <button
              type="button"
              class="CharacterHeader-hiddenShare"
              id="ba-hidden-share"
              data-share-url="<?= ba_e($hiddenShareUrl) ?>"
              title="Copy a link that hides this character’s name"
            >
              <span class="CharacterHeader-hiddenShareLabel">Copy hidden link</span>
            </button>
          <?php elseif ($isHiddenShare): ?>
            <span class="CharacterHeader-hiddenBadge" title="Name hidden on this shared link">Hidden link</span>
          <?php endif; ?>
        </div>
        <div class="CharacterHeader-details">
          <span class="CharacterHeader-detail"><?= ba_e((string) ($gameMeta['label'] ?? 'Midnight')) ?></span>
          <?php if (!$isHiddenShare): ?>
            <span class="CharacterHeader-detail"><?= ba_e((string) ($c['realm'] ?? '')) ?></span>
          <?php endif; ?>
          <span class="CharacterHeader-detail"><?= ba_e($levelClass) ?></span>
          <?php if (!$isHiddenShare && !empty($c['guild'])): ?>
            <span class="CharacterHeader-detail CharacterHeader-guild">&lt;<?= ba_e($c['guild']) ?>&gt;</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <nav class="CharacterHeader-links" role="tablist" aria-label="Armory sections">
      <?php foreach ($tabs as $id => $label): ?>
        <button type="button" class="List-item<?= $id === 'character' ? ' is-active' : '' ?>" data-tab="<?= ba_e($id) ?>"><?= ba_e($label) ?></button>
      <?php endforeach; ?>
    </nav>
  </header>

  <!-- CHARACTER -->
  <section class="tab-panel" id="tab-character">
    <div class="CharacterProfile">
      <div class="CharacterProfile-bg" aria-hidden="true">
        <div class="CharacterProfile-bgArt"></div>
        <div class="CharacterProfile-bgShade"></div>
        <div class="CharacterProfile-bgFog CharacterProfile-bgFog--a"></div>
        <div class="CharacterProfile-bgFog CharacterProfile-bgFog--b"></div>
        <div class="CharacterProfile-bgEmbers">
          <?php for ($baEmber = 0; $baEmber < 12; $baEmber++): ?>
            <span style="--i:<?= $baEmber ?>"></span>
          <?php endfor; ?>
        </div>
      </div>

      <div class="CharacterProfile-render<?= $enable3d ? ' has-3d-stage' : '' ?>"
           id="ba-render"
           <?php if ($enable3d): ?>
             data-fallback-hd="<?= ba_e($hdUrl) ?>"
             data-fallback-sd="<?= ba_e($sdUrl) ?>"
             data-fallback-shadow="<?= ba_e($shadowUrl) ?>"
             data-fallback-alt="<?= ba_e($displayName) ?>"
           <?php endif; ?>>
        <?php /* Portraits stay in DOM so SD/HD can switch 2D vs 3D (HD=3D when live). */ ?>
        <?php if ($shadowUrl !== ''): ?>
          <img class="CharacterProfile-shadow" src="<?= ba_e($shadowUrl) ?>" alt="" aria-hidden="true">
        <?php endif; ?>
        <?php if ($hdUrl !== ''): ?>
          <img class="CharacterProfile-image is-hd" src="<?= ba_e($hdUrl) ?>" alt="<?= ba_e($displayName) ?>" decoding="async">
          <img class="CharacterProfile-image is-sd" src="<?= ba_e($sdUrl) ?>" alt="" hidden decoding="async">
        <?php endif; ?>
        <?php if ($enable3d): ?>
          <div id="model_3d" class="CharacterProfile-model is-loading"
               data-autoload="1"
               data-content-path="<?= ba_e($contentPath) ?>"
               data-env="<?= ba_e($viewerEnv) ?>"
               data-viewer-module="<?= ba_e(ba_url('/assets/vendor/wow-model-viewer.js')) ?>"
               data-character="<?= ba_e($modelJson) ?>"
               data-character-transmog="<?= ba_e($modelTransmogJson) ?>"
               data-character-real="<?= ba_e($modelRealJson) ?>"
               data-appearance="<?= ba_e($appearanceMode) ?>">
            <div class="model-loading">Loading 3D…</div>
          </div>
          <div class="BaAppearanceToggle BaAppearanceToggle--stage" id="ba-appearance" data-mode="<?= ba_e($appearanceMode) ?>" <?= $hasTransmog ? '' : 'data-same="1"' ?>>
            <button type="button" class="BaAppearanceToggle-btn<?= $appearanceMode === 'transmog' ? ' is-active' : '' ?>" data-appearance="transmog" title="Show transmog appearance">Tmog</button>
            <button type="button" class="BaAppearanceToggle-btn<?= $appearanceMode === 'real' ? ' is-active' : '' ?>" data-appearance="real" title="Show real equipped gear">Gear</button>
          </div>
        <?php endif; ?>
      </div>

      <div class="CharacterProfile-gear CharacterProfile-gear--left">
        <?php foreach ($leftSlots as $slot): ba_profile_item($bySlot[$slot] ?? null, $slot, $emptyIcons, $renderHost); endforeach; ?>
      </div>
      <div class="CharacterProfile-gear CharacterProfile-gear--right">
        <?php foreach ($rightSlots as $slot): ba_profile_item($bySlot[$slot] ?? null, $slot, $emptyIcons, $renderHost); endforeach; ?>
      </div>
      <div class="CharacterProfile-gear CharacterProfile-gear--bottom CharacterProfile-gear--ranged">
        <?php foreach ($bottomSlots as $slot): ba_profile_item($bySlot[$slot] ?? null, $slot, $emptyIcons, $renderHost); endforeach; ?>
      </div>

      <div class="SummaryCharacter-qualityControl">
        <span data-quality-label="sd" title="2D portrait">SD</span>
        <button type="button" class="SummaryCharacter-qualityToggle is-selected" id="ba-quality" aria-label="Toggle SD portrait or HD 3D model" aria-pressed="true" title="SD = 2D portrait, HD = live 3D"></button>
        <span class="is-selected" data-quality-label="hd" title="Live 3D model">HD</span>
        <?php if ($enable3d): ?>
          <div class="BaAnimBar" id="ba-anims" hidden aria-label="Character animations">
            <button type="button" class="BaAnimBar-btn is-active" data-anim="Stand" title="Stand" aria-label="Stand">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="2.2"/><path d="M12 8.2v7.2M8.2 11.2 12 8.8l3.8 2.4M9 21l3-5.6L15 21"/></svg>
            </button>
            <button type="button" class="BaAnimBar-btn" data-anim="Walk" title="Walk" aria-label="Walk">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="13" cy="4.6" r="2"/><path d="M10.2 21 12.4 13l2.4 2.2 2.2 5.8M9 11.4l3.4 1.6 3.2-3.4 2.1 1.2M7.4 14.2 10.2 12"/></svg>
            </button>
            <button type="button" class="BaAnimBar-btn" data-anim="Run" title="Run" aria-label="Run">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="14.2" cy="4.5" r="2"/><path d="M8.2 21l3.2-7.2 3 2.2 3.4 5M6.5 12.5l4.2.7 3.6-3.8 2.6 1M5.5 10.8l2.8 1.1"/></svg>
            </button>
            <button type="button" class="BaAnimBar-btn" data-anim="EmoteDance" data-anim-fallbacks="Dance,EmoteDanceOnce" title="Dance" aria-label="Dance">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="2"/><path d="M9.2 21 12 13.2 14.8 21M8 10.5l4 2.2 4-2.2M7 8.2c1.4-1.6 2.7-2 5-2s3.6.4 5 2"/></svg>
            </button>
            <button type="button" class="BaAnimBar-btn" data-anim="EmoteFlex" data-anim-fallbacks="Flex" title="Muscle" aria-label="Muscle">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="2"/><path d="M9.5 21V12.5M14.5 21V12.5M7 12.2c-1.8.2-3 .1-3.6-1.1.8-1.7 2.5-2.2 4.1-1.6M17 12.2c1.8.2 3 .1 3.6-1.1-.8-1.7-2.5-2.2-4.1-1.6M9.5 12.5h5"/></svg>
            </button>
            <button type="button" class="BaAnimBar-btn" data-anim="EmoteCheer" data-anim-fallbacks="Cheer" title="Cheer" aria-label="Cheer">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="6.2" r="2"/><path d="M9.4 21V13h5.2v8M7.2 8.2 4.8 4.6M16.8 8.2l2.4-3.6M8.8 11.2H7.2L5.4 14M15.2 11.2h1.6L18.6 14"/></svg>
            </button>
            <button type="button" class="BaAnimBar-btn" data-anim="EmoteWave" data-anim-fallbacks="Wave" title="Wave" aria-label="Wave">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="5" r="2"/><path d="M8.2 21V12.4h4.2l.4 8.6M14.8 8.4c1.1-1.4 2.5-1.7 3.7-1.1M14.6 11c1.4-1.2 2.9-1.3 4.2-.5M14.8 13.6c1.3-.9 2.8-.9 4.1 0"/></svg>
            </button>
          </div>
        <?php endif; ?>
        <button type="button" class="export-character-image" id="ba-save-portrait" title="Save character image">
          <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">
            <circle cx="12" cy="8" r="3.2" fill="none" stroke="currentColor" stroke-width="1.6"/>
            <path fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" d="M5.5 19c1.2-3 3.5-4.5 6.5-4.5s5.3 1.5 6.5 4.5"/>
            <path fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" d="M4.2 9.2a8.2 8.2 0 0 1 3.2-4.4"/>
            <path fill="currentColor" d="M4.1 5.2 7.4 4.6 5.7 7.5z"/>
            <path fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" d="M19.8 14.8a8.2 8.2 0 0 1-3.2 4.4"/>
            <path fill="currentColor" d="M19.9 18.8 16.6 19.4 18.3 16.5z"/>
          </svg>
          <span>Save character image</span>
        </button>
      </div>
    </div>

    <div class="CharacterProfile-below contain-max gutter-large">
      <?php if (!empty($overview)): ?>
        <section class="CharacterStat-overview SummaryBlock" aria-label="Character statistics">
          <h2 class="SummaryBlock-title">Statistics</h2>
          <div class="Grid Grid--gutters CharacterStat-grid CharacterStat-grid--overview">
            <?php foreach ($overview as $stat): ?>
              <?php
                $enum = strtoupper((string) ($stat['enum'] ?? ''));
                $name = (string) ($stat['name'] ?? ucwords(strtolower(str_replace('_', ' ', $enum))));
                $val = ba_format_stat_value($stat['value'] ?? ($stat['display'] ?? '—'));
              ?>
              <div class="Grid-1of4">
                <div class="CharacterStat">
                  <div class="CharacterStat-media color-stat-<?= ba_e($enum) ?> Media Media--flex Media--large Media--flush">
                    <div class="Media-image">
                      <span class="Icon Media-icon Icon--large Icon--svg"><?= ba_stat_icon_svg($enum) ?></span>
                    </div>
                    <div class="Media-text">
                      <span class="CharacterStat-value"><?= ba_e($val) ?></span>
                      <div class="CharacterStat-name"><?= ba_e($name) ?></div>
                    </div>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endif; ?>

      <section class="SummaryTalents SummaryBlock">
        <h2 class="SummaryBlock-title">Specialization</h2>
        <?php
          // Forever / Classic Era / MoP use spider talent trees when we have a layout.
          // Retail uses loadout talent lists from the profile API.
          $wantsClassicTrees = in_array($gameId, ['forever', 'classic', 'mop', 'anniversary'], true);
          $talentLayout = $wantsClassicTrees
            ? ba_talent_tree_layout((string) ($c['class'] ?? 'Paladin'))
            : null;
          $talentSpent = ba_talent_spent_index($c['specializations'] ?? []);
          $specRows = is_array($c['specializations'] ?? null) ? $c['specializations'] : [];
          $useClassicTrees = $wantsClassicTrees && $talentLayout !== null;
        ?>
        <?php if ($useClassicTrees): ?>
          <div class="TalentSpider-board">
            <?php foreach ($talentLayout['trees'] as $treeDef): ?>
              <?php
                ba_render_talent_tree(
                    $treeDef,
                    $talentSpent,
                    $talentLayout['icons'] ?? [],
                    (int) $talentLayout['columns'],
                    (int) $talentLayout['rows'],
                    $talentLayout['tooltips'] ?? []
                );
              ?>
            <?php endforeach; ?>
          </div>
        <?php elseif ($specRows !== []): ?>
          <?php
            $activeRetail = null;
            foreach ($specRows as $spec) {
                if (!empty($spec['active'])) {
                    $activeRetail = $spec;
                    break;
                }
            }
            if ($activeRetail === null) {
                $activeRetail = $specRows[0];
            }
          ?>
          <?php
            $activeLoadoutCode = (string) ($activeRetail['loadout_code'] ?? '');
            $activeHeroName = (string) (($activeRetail['layout']['hero_name'] ?? '') ?: '');
            $specSlug = static function (string $name): string {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? '');
                return trim($slug, '-') ?: 'spec';
            };
          ?>
          <div class="RetailSpecs" data-retail-specs>
            <div class="RetailSpecs-linebar">
              <div class="RetailSpecs-tabs" role="tablist" aria-label="Specializations">
                <?php foreach ($specRows as $spec): ?>
                  <?php
                    $isActive = !empty($spec['active']);
                    $specKey = (string) ($spec['name'] ?? 'Spec');
                    $specCode = (string) ($spec['loadout_code'] ?? '');
                    $heroLabel = (string) (($spec['layout']['hero_name'] ?? '') ?: '');
                    $slug = $specSlug($specKey);
                  ?>
                  <button type="button"
                          class="RetailSpecs-tab RetailSpecs-tab--<?= ba_e($slug) ?><?= $isActive ? ' is-active' : '' ?>"
                          data-retail-spec="<?= ba_e($specKey) ?>"
                          data-loadout-code="<?= ba_e($specCode) ?>"
                          data-hero-name="<?= ba_e($heroLabel) ?>"
                          <?= $isActive ? 'aria-current="true"' : '' ?>>
                    <span class="RetailSpecs-tabName"><?= ba_e($specKey) ?></span>
                    <span class="RetailSpecs-tabMeta"><?= (int) ($spec['points'] ?? 0) ?></span>
                  </button>
                <?php endforeach; ?>
              </div>
              <button type="button"
                      class="RetailSpecs-copy"
                      data-retail-copy
                      data-loadout-code="<?= ba_e($activeLoadoutCode) ?>"
                      <?= $activeLoadoutCode === '' ? 'disabled' : '' ?>
                      title="<?= $activeLoadoutCode !== '' ? ba_e($activeLoadoutCode) : 'No loadout code' ?>">
                <svg class="RetailSpecs-copySvg" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true">
                  <path fill="currentColor" d="M9 3h9a2 2 0 0 1 2 2v11h-2V5H9V3zm-4 4h9a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2zm0 2v11h9V9H5z"/>
                </svg>
                <span class="RetailSpecs-copyLabel">Copy build</span>
              </button>
            </div>
            <p class="RetailSpecs-subline" data-retail-active-line>
              <?= ba_e((string) ($activeRetail['name'] ?? 'Specialization')) ?>
              <?php if ($activeHeroName !== ''): ?>
                <span class="RetailSpecs-activeSep">·</span>
                <span class="RetailSpecs-heroName"><?= ba_e($activeHeroName) ?></span>
              <?php endif; ?>
            </p>

            <?php
              $renderRetailPanel = static function (string $key, ?array $panel): void {
                  if ($panel === null || empty($panel['nodes']) || !is_array($panel['nodes'])) {
                      return;
                  }
                  $edges = is_array($panel['edges'] ?? null) ? $panel['edges'] : [];
                  echo '<section class="RetailTalentTree RetailTalentTree--' . ba_e($key) . '">';
                  echo '<div class="RetailTalentTree-stage">';
                  echo '<div class="RetailTalentTree-canvas">';
                  echo '<svg class="RetailTalentTree-edges" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">';
                  foreach ($edges as $edge) {
                      if (!is_array($edge)) {
                          continue;
                      }
                      echo '<line x1="' . (float) ($edge['x1'] ?? 0) . '" y1="' . (float) ($edge['y1'] ?? 0)
                        . '" x2="' . (float) ($edge['x2'] ?? 0) . '" y2="' . (float) ($edge['y2'] ?? 0)
                        . '" class="RetailTalentEdge' . (!empty($edge['active']) ? ' is-active' : '') . '" />';
                  }
                  echo '</svg>';
                  foreach ($panel['nodes'] as $node) {
                      if (!is_array($node)) {
                          continue;
                      }
                      $selected = !empty($node['selected']);
                      $rank = (int) ($node['rank'] ?? 0);
                      $maxRank = max(1, (int) ($node['max_rank'] ?? 1));
                      $left = (float) ($node['left'] ?? 0);
                      $top = (float) ($node['top'] ?? 0);
                      $shape = (string) ($node['shape'] ?? 'circle');
                      $icons = is_array($node['icons'] ?? null) ? $node['icons'] : [];
                      if ($icons === [] && !empty($node['icon'])) {
                          $icons = [(string) $node['icon']];
                      }
                      $tipPayload = [
                          'kind' => 'talent',
                          'name' => (string) ($node['name'] ?? 'Talent'),
                          'rank' => $rank,
                          'max_rank' => $maxRank,
                          'description' => (string) ($node['description'] ?? ''),
                      ];
                      if (!empty($node['choices']) && is_array($node['choices'])) {
                          $names = [];
                          foreach ($node['choices'] as $ch) {
                              $n = (string) ($ch['name'] ?? '');
                              if ($n !== '') {
                                  $names[] = $n;
                              }
                          }
                          if ($names !== []) {
                              $tipPayload['description'] = ($tipPayload['description'] !== '' ? $tipPayload['description'] . "\n\n" : '')
                                  . 'Choice: ' . implode(' / ', $names);
                          }
                      }
                      $tipJson = htmlspecialchars(json_encode($tipPayload, JSON_UNESCAPED_UNICODE) ?: '{}', ENT_QUOTES, 'UTF-8');
                      echo '<button type="button" class="RetailTalentNode shape-' . ba_e($shape)
                        . ($selected ? ' is-selected' : ' is-empty') . '" style="left:' . $left . '%;top:' . $top . '%;"'
                        . ' data-ba-tip="' . $tipJson . '" title="' . ba_e((string) ($node['name'] ?? ''))
                        . '" aria-label="' . ba_e((string) ($node['name'] ?? 'Talent')) . '">';
                      echo '<span class="RetailTalentNode-frame">';
                      if (count($icons) >= 2) {
                          echo '<span class="RetailTalentNode-split">'
                            . '<img src="' . ba_e((string) $icons[0]) . '" alt="" loading="lazy" decoding="async">'
                            . '<img src="' . ba_e((string) $icons[1]) . '" alt="" loading="lazy" decoding="async">'
                            . '</span>';
                      } elseif (!empty($icons[0])) {
                          echo '<img class="RetailTalentNode-icon" src="' . ba_e((string) $icons[0]) . '" alt="" loading="lazy" decoding="async">';
                      } else {
                          echo '<span class="RetailTalentNode-fallback">' . ba_e(mb_substr((string) ($node['name'] ?? '?'), 0, 1)) . '</span>';
                      }
                      echo '</span>';
                      if ($selected && $maxRank > 1) {
                          echo '<span class="RetailTalentNode-rank">' . $rank . '/' . $maxRank . '</span>';
                      }
                      echo '</button>';
                  }
                  echo '</div></div></section>';
              };
              $anyLayout = false;
              foreach ($specRows as $spec):
                $layout = is_array($spec['layout'] ?? null) ? $spec['layout'] : null;
                $isActive = !empty($spec['active']);
                $specKey = (string) ($spec['name'] ?? 'Spec');
                if ($layout === null || empty($layout['class']['nodes'])) {
                    continue;
                }
                $anyLayout = true;
            ?>
              <div class="RetailTalentBoardWrap<?= $isActive ? ' is-active' : '' ?>"
                   data-retail-board="<?= ba_e($specKey) ?>"
                   data-loadout-code="<?= ba_e((string) ($spec['loadout_code'] ?? '')) ?>"
                   <?= $isActive ? '' : 'hidden' ?>>
                <div class="RetailTalentBoard" aria-label="<?= ba_e($specKey) ?> talent trees">
                  <?php $renderRetailPanel('class', is_array($layout['class'] ?? null) ? $layout['class'] : null); ?>
                  <?php if (!empty($layout['hero']['nodes'])): ?>
                    <?php $renderRetailPanel('hero', is_array($layout['hero'] ?? null) ? $layout['hero'] : null); ?>
                  <?php endif; ?>
                  <?php $renderRetailPanel('spec', is_array($layout['spec'] ?? null) ? $layout['spec'] : null); ?>
                </div>
              </div>
            <?php endforeach; ?>

            <?php if (!$anyLayout): ?>
              <div class="RetailSpecs-fallback">
                <?php
                  $talents = is_array($activeRetail['talents'] ?? null) ? $activeRetail['talents'] : [];
                ?>
                <?php if ($talents === []): ?>
                  <p class="muted">No selected talents in the active loadout yet. Log out in-game to refresh Armory talent data.</p>
                <?php else: ?>
                  <ul class="RetailSpecs-list">
                    <?php foreach ($talents as $talent): ?>
                      <?php
                        $tName = (string) ($talent['name'] ?? '');
                        if ($tName === '') {
                            continue;
                        }
                      ?>
                      <li class="RetailSpecs-talent" title="<?= ba_e((string) ($talent['description'] ?? '')) ?>">
                        <span class="RetailSpecs-talentName"><?= ba_e($tName) ?></span>
                        <span class="RetailSpecs-talentGroup"><?= ba_e((string) ($talent['group'] ?? '')) ?></span>
                        <span class="RetailSpecs-talentRank">Rank <?= max(1, (int) ($talent['rank'] ?? 1)) ?></span>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>
        <?php elseif ($wantsClassicTrees): ?>
          <p class="muted">No talent tree layout for this class yet.</p>
        <?php else: ?>
          <p class="muted">No specializations reported for this character.</p>
        <?php endif; ?>
      </section>

      <section class="SummaryProfessions SummaryBlock">
        <h2 class="SummaryBlock-title">Professions</h2>
        <?php if (empty($c['professions'])): ?>
          <p class="muted">No professions learned.</p>
        <?php else: ?>
          <div class="SummaryProfessions-grid">
            <?php foreach ($c['professions'] as $prof): ?>
              <?php
                $skill = (int) ($prof['skill'] ?? 0);
                $max = max(1, (int) ($prof['max'] ?? 75));
                $pct = min(100, (int) round(($skill / $max) * 100));
                $tierName = (string) ($prof['tier'] ?? '');
                $profLabel = (string) ($prof['name'] ?? 'Profession');
                $tiers = is_array($prof['tiers'] ?? null) ? $prof['tiers'] : [];
              ?>
              <div class="Reputation SummaryProfessions-row SummaryProfessions-row--stack">
                <div class="Reputation-name">
                  <span class="SummaryProfessions-professionName">
                    <?php if (!empty($prof['icon'])): ?>
                      <span class="GameIcon GameIcon--small SummaryProfessions-icon">
                        <img class="Icon-image" src="<?= ba_e($prof['icon']) ?>" alt="" width="28" height="28">
                      </span>
                    <?php endif; ?>
                    <span class="SummaryProfessions-label">
                      <?= ba_e($profLabel) ?>
                      <?php if ($tierName !== '' && strcasecmp($tierName, $profLabel) !== 0): ?>
                        <span class="SummaryProfessions-tier"><?= ba_e($tierName) ?></span>
                      <?php endif; ?>
                    </span>
                  </span>
                </div>
                <div class="Reputation-progress">
                  <div class="Progressbar Progressbar--FRIENDLY">
                    <div class="Progressbar-border"></div>
                    <div class="Progressbar-progress" style="width:<?= $pct ?>%"></div>
                    <div class="Progressbar-content">
                      <div class="Progressbar-body"><?= $skill ?> / <?= $max ?></div>
                    </div>
                  </div>
                </div>
                <?php if (count($tiers) > 1): ?>
                  <div class="SummaryProfessions-tiers">
                    <?php foreach ($tiers as $tier): ?>
                      <?php
                        if (!is_array($tier)) {
                            continue;
                        }
                        $tSkill = (int) ($tier['skill'] ?? 0);
                        $tMax = max(1, (int) ($tier['max'] ?? 1));
                        $tPct = min(100, (int) round(($tSkill / $tMax) * 100));
                        $tName = (string) ($tier['name'] ?? '');
                        if ($tName === '' || strcasecmp($tName, $tierName) === 0) {
                            continue;
                        }
                      ?>
                      <div class="SummaryProfessions-tierRow">
                        <span class="SummaryProfessions-tierName"><?= ba_e($tName) ?></span>
                        <div class="Progressbar Progressbar--FRIENDLY Progressbar--thin">
                          <div class="Progressbar-border"></div>
                          <div class="Progressbar-progress" style="width:<?= $tPct ?>%"></div>
                          <div class="Progressbar-content">
                            <div class="Progressbar-body"><?= $tSkill ?> / <?= $tMax ?></div>
                          </div>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

      <?php
        $summaryHk = (int) ($c['pvp']['honorable_kills'] ?? 0);
        $summaryRank = (int) ($c['pvp']['rank'] ?? 0);
        $summaryHonor = (int) ($c['pvp']['honor_level'] ?? 0);
        $summaryRankLabel = (string) ($c['pvp']['rank_label'] ?? ($summaryHonor > 0 ? 'Honor Level' : 'Rank'));
      ?>
      <section class="SummaryPvp SummaryBlock">
        <h2 class="SummaryBlock-title">
          Player vs Player
          <button type="button" class="section-link" data-tab-jump="pvp">View More PvP Stats</button>
        </h2>
        <div class="SummaryPvp-stats">
          <div class="SummaryPvp-stat">
            <div class="SummaryPvp-icon SummaryPvp-icon--kills" aria-hidden="true"></div>
            <div class="SummaryPvp-label">Honorable Kills</div>
            <div class="SummaryPvp-value"><?= ba_e(number_format($summaryHk)) ?></div>
          </div>
          <div class="SummaryPvp-stat">
            <div class="SummaryPvp-icon SummaryPvp-icon--rank<?= $summaryRank > 0 ? ' is-ranked' : '' ?>" aria-hidden="true"></div>
            <div class="SummaryPvp-label"><?= ba_e($summaryRankLabel) ?></div>
            <div class="SummaryPvp-value"><?= ba_e(number_format($summaryRank)) ?></div>
          </div>
        </div>
      </section>
    </div>
  </section>

  <!-- COLLECTIONS -->
  <?php
    $petsList = is_array($c['pets'] ?? null) ? $c['pets'] : [];
    $mountsList = is_array($c['mounts'] ?? null) ? $c['mounts'] : [];
    $toysList = is_array($c['toys'] ?? null) ? $c['toys'] : [];
    $petsCount = (int) ($c['pets_collected'] ?? count($petsList));
    $mountsCount = (int) ($c['mounts_collected'] ?? count($mountsList));
    $toysCount = (int) ($c['toys_collected'] ?? count($toysList));
    $pawIcon = ba_asset('blizzard/icons/paw.svg');
    // First paint only embeds one page of cards; the rest hydrate from JSON (retail = thousands).
    $collectionsPageSize = 10;
    $petsVisible = array_slice($petsList, 0, $collectionsPageSize);
    $mountsVisible = array_slice($mountsList, 0, $collectionsPageSize);
    $toysVisible = array_slice($toysList, 0, $collectionsPageSize);
    $collectionsDataJson = json_encode([
        'pageSize' => $collectionsPageSize,
        'pawIcon' => $pawIcon,
        'pets' => $petsList,
        'mounts' => $mountsList,
        'toys' => $toysList,
    ], JSON_UNESCAPED_UNICODE) ?: '{}';
  ?>
  <script type="application/json" id="ba-collections-data"><?= $collectionsDataJson ?></script>
  <section class="wow-panel tab-panel CharacterProfile-below contain-max gutter-large Collections" id="tab-collections" hidden>
    <nav class="Collections-subnav" aria-label="Collections">
      <button type="button" class="Collections-subnav-item is-active" data-collections-panel="pets">Pet Journal</button>
      <button type="button" class="Collections-subnav-item" data-collections-panel="mounts">Mounts</button>
      <button type="button" class="Collections-subnav-item" data-collections-panel="toys">Toys</button>
    </nav>

    <div class="Collections-panel" id="collections-pets" data-collections-body="pets">
      <header class="Collections-header">
        <h2 class="Collections-title">
          Collection
          <span class="Collections-count"><?= $petsCount ?> limited companion<?= $petsCount === 1 ? '' : 's' ?></span>
        </h2>
        <label class="Collections-search">
          <span class="Collections-search-icon" aria-hidden="true"></span>
          <input type="search" id="collections-pet-search" placeholder="Pet name or nickname" autocomplete="off">
        </label>
      </header>

      <h3 class="Collections-section-title">Collected</h3>

      <?php if ($petsList === []): ?>
        <p class="muted">No companions collected yet.</p>
      <?php else: ?>
        <div class="Pet-grid" id="collections-pet-grid" data-infinite-root data-page-size="10" data-collection-key="pets">
          <?php foreach ($petsVisible as $pet): ?>
            <?php
              $renderUrl = (string) ($pet['image'] ?? $pet['icon'] ?? '');
              $quality = strtoupper((string) ($pet['quality'] ?? 'UNCOMMON'));
              $petLevel = max(1, (int) ($pet['level'] ?? 1));
              $search = mb_strtolower((string) ($pet['name'] ?? ''), 'UTF-8');
            ?>
            <article class="Pet Pet--hover Pet--<?= ba_e($quality) ?>" data-pet-name="<?= ba_e($search) ?>" data-infinite-item>
              <div class="Pet-render-container">
                <?php if ($renderUrl !== ''): ?>
                  <div class="Pet-render"
                       role="img"
                       aria-label="<?= ba_e($pet['name']) ?>"
                       style="background-image:url('<?= ba_e($renderUrl) ?>')"></div>
                <?php else: ?>
                  <div class="Pet-render Pet-render-none" aria-hidden="true"></div>
                <?php endif; ?>
              </div>
              <div class="Pet-info">
                <div class="Pet-info-basic">
                  <span class="Pet-name"><?= ba_e($pet['name']) ?></span>
                  <div class="Pet-level">
                    <img class="Pet-icon-stat" src="<?= ba_e($pawIcon) ?>" alt="" width="18" height="18">
                    <span>LEVEL <?= $petLevel ?></span>
                  </div>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
        <div class="InfiniteSentinel" data-infinite-sentinel hidden aria-hidden="true"></div>
        <p class="Collections-empty muted" id="collections-pet-empty" hidden>No companions match that name.</p>
      <?php endif; ?>
    </div>

    <div class="Collections-panel" id="collections-mounts" data-collections-body="mounts" hidden>
      <header class="Collections-header">
        <h2 class="Collections-title">
          Collection
          <span class="Collections-count"><?= $mountsCount ?> mount<?= $mountsCount === 1 ? '' : 's' ?></span>
        </h2>
        <label class="Collections-search">
          <span class="Collections-search-icon" aria-hidden="true"></span>
          <input type="search" id="collections-mount-search" placeholder="Mount name" autocomplete="off">
        </label>
      </header>

      <h3 class="Collections-section-title">Collected</h3>

      <?php if ($mountsList === []): ?>
        <p class="muted">No mounts collected yet.</p>
      <?php else: ?>
        <div class="Pet-grid Mount-grid" id="collections-mount-grid" data-infinite-root data-page-size="10" data-collection-key="mounts">
          <?php foreach ($mountsVisible as $mount): ?>
            <?php
              $renderUrl = (string) ($mount['image'] ?? $mount['icon'] ?? '');
              $quality = strtoupper((string) ($mount['quality'] ?? 'COMMON'));
              $search = mb_strtolower((string) ($mount['name'] ?? ''), 'UTF-8');
            ?>
            <article class="Pet Pet--hover Pet--<?= ba_e($quality) ?>" data-mount-name="<?= ba_e($search) ?>" data-infinite-item>
              <div class="Pet-render-container">
                <?php if ($renderUrl !== ''): ?>
                  <div class="Pet-render"
                       role="img"
                       aria-label="<?= ba_e($mount['name']) ?>"
                       style="background-image:url('<?= ba_e($renderUrl) ?>')"></div>
                <?php else: ?>
                  <div class="Pet-render Pet-render-none" aria-hidden="true"></div>
                <?php endif; ?>
              </div>
              <div class="Pet-info">
                <div class="Pet-info-basic">
                  <span class="Pet-name"><?= ba_e($mount['name']) ?></span>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
        <div class="InfiniteSentinel" data-infinite-sentinel hidden aria-hidden="true"></div>
        <p class="Collections-empty muted" id="collections-mount-empty" hidden>No mounts match that name.</p>
      <?php endif; ?>
    </div>

    <div class="Collections-panel" id="collections-toys" data-collections-body="toys" hidden>
      <header class="Collections-header">
        <h2 class="Collections-title">
          Toy Box
          <span class="Collections-count"><?= $toysCount ?> toy<?= $toysCount === 1 ? '' : 's' ?></span>
        </h2>
        <label class="Collections-search">
          <span class="Collections-search-icon" aria-hidden="true"></span>
          <input type="search" id="collections-toy-search" placeholder="Toy name or source" autocomplete="off">
        </label>
      </header>

      <h3 class="Collections-section-title">Collected</h3>

      <?php if ($toysList === []): ?>
        <p class="muted">No toys collected yet.</p>
      <?php else: ?>
        <?php /* Official Armory Toy page: dense item-icon tiles (icons/56), not pet creature cards */ ?>
        <div class="Toy-grid" id="collections-toy-grid" data-infinite-root data-page-size="10" data-collection-key="toys">
          <?php foreach ($toysVisible as $toy): ?>
            <?php
              $iconUrl = (string) ($toy['icon'] ?? $toy['image'] ?? '');
              $qClass = (string) ($toy['quality_class'] ?? ba_quality_class((string) ($toy['quality'] ?? 'COMMON')));
              $sourceLabel = trim((string) ($toy['source_description'] ?? $toy['source'] ?? ''));
              $search = mb_strtolower(
                trim((string) ($toy['name'] ?? '') . ' ' . $sourceLabel),
                'UTF-8'
              );
              $isFavorite = !empty($toy['favorite']);
            ?>
            <button
              type="button"
              class="Toy <?= ba_e($qClass) ?><?= $isFavorite ? ' Toy--favorite' : '' ?>"
              data-toy-name="<?= ba_e($search) ?>"
              data-ba-tip-toy="<?= (int) ($toy['id'] ?? 0) ?>"
              data-infinite-item
              aria-label="<?= ba_e((string) ($toy['name'] ?? 'Toy')) ?>"
            >
              <span class="Toy-icon GameIcon <?= ba_e($qClass) ?>">
                <?php if ($isFavorite): ?>
                  <span class="Toy-favorite" title="Favorite" aria-label="Favorite">★</span>
                <?php endif; ?>
                <?php if ($iconUrl !== ''): ?>
                  <img
                    class="Icon-image"
                    src="<?= ba_e($iconUrl) ?>"
                    alt=""
                    width="56"
                    height="56"
                    loading="lazy"
                    decoding="async"
                  >
                <?php else: ?>
                  <span class="Toy-icon-empty" aria-hidden="true"></span>
                <?php endif; ?>
              </span>
              <span class="Toy-name"><?= ba_e($toy['name']) ?></span>
              <?php if ($sourceLabel !== ''): ?>
                <span class="Toy-source"><?= ba_e($sourceLabel) ?></span>
              <?php endif; ?>
            </button>
          <?php endforeach; ?>
        </div>
        <div class="InfiniteSentinel" data-infinite-sentinel hidden aria-hidden="true"></div>
        <p class="Collections-empty muted" id="collections-toy-empty" hidden>No toys match that search.</p>
      <?php endif; ?>
    </div>
  </section>

  <!-- PVP -->
  <?php
    $pvp = $c['pvp'] ?? [];
    $pvpBrackets = $pvp['brackets'] ?? [];
    $tierIcon = ba_asset('blizzard/pvp/tier-unranked.png');
    $pvpHk = (int) ($pvp['honorable_kills'] ?? 0);
    $pvpRank = (int) ($pvp['rank'] ?? 0);
    $pvpHonor = (int) ($pvp['honor_level'] ?? 0);
    $pvpRankLabel = (string) ($pvp['rank_label'] ?? ($pvpHonor > 0 ? 'Honor Level' : 'Rank'));
    $bracketLabels = [
      '2v2' => 'Arena 2v2',
      '3v3' => 'Arena 3v3',
      'RBG' => 'Rated Battlegrounds',
      'battlegrounds' => 'Rated Battlegrounds',
      'shuffle' => 'Solo Shuffle',
      'blitz' => 'Battleground Blitz',
    ];
  ?>
  <section class="wow-panel tab-panel CharacterProfile-below contain-max gutter-large SummaryPvp" id="tab-pvp" hidden>
    <h2 class="font-semp-xLarge color-beige margin-bottom-small">Player vs Player</h2>

    <div class="SummaryPvp-stats">
      <div class="SummaryPvp-stat">
        <div class="SummaryPvp-icon SummaryPvp-icon--kills" aria-hidden="true"></div>
        <div class="SummaryPvp-label">Honorable Kills</div>
        <div class="SummaryPvp-value"><?= ba_e(number_format($pvpHk)) ?></div>
      </div>
      <div class="SummaryPvp-stat">
        <div class="SummaryPvp-icon SummaryPvp-icon--rank<?= $pvpRank > 0 ? ' is-ranked' : '' ?>" aria-hidden="true"></div>
        <div class="SummaryPvp-label"><?= ba_e($pvpRankLabel) ?></div>
        <div class="SummaryPvp-value"><?= ba_e(number_format($pvpRank)) ?></div>
      </div>
    </div>

    <?php if ($pvpBrackets !== []): ?>
      <?php
        $hasMaps = false;
        $hasRatings = false;
        foreach ($pvpBrackets as $brCheck) {
          if (($brCheck['kind'] ?? '') === 'map') {
            $hasMaps = true;
          } else {
            $hasRatings = true;
          }
        }
      ?>
      <h3 class="Collections-section-title"><?= $hasMaps && !$hasRatings ? 'Battlegrounds' : 'Ratings' ?></h3>
      <div class="SummaryPvp-ratings" data-infinite-root data-page-size="10">
        <?php foreach ($pvpBrackets as $br): ?>
          <?php
            $type = (string) ($br['type'] ?? '');
            $isMap = ($br['kind'] ?? '') === 'map';
            $label = $isMap ? $type : ($bracketLabels[$type] ?? $type);
            $won = (int) ($br['season_won'] ?? 0);
            $lost = (int) ($br['season_lost'] ?? 0);
            $played = (int) ($br['played'] ?? ($won + $lost));
            $rating = (int) ($br['rating'] ?? 0);
            $icon = (string) ($br['tier_icon'] ?? $tierIcon);
          ?>
          <article class="SummaryPvp-rating" data-infinite-item>
            <img class="SummaryPvp-rating-icon" src="<?= ba_e($icon) ?>" alt="" width="56" height="56">
            <div class="SummaryPvp-rating-body">
              <div class="SummaryPvp-rating-name"><?= ba_e($label) ?></div>
              <div class="SummaryPvp-rating-meta"><?= $won ?>W – <?= $lost ?>L<?= $isMap ? ' · ' . $played . ' played' : '' ?></div>
            </div>
            <?php if (!$isMap): ?>
              <div class="SummaryPvp-rating-value"><?= ba_e(number_format($rating)) ?></div>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
        <div class="InfiniteSentinel" data-infinite-sentinel hidden aria-hidden="true"></div>
      </div>
    <?php endif; ?>
  </section>

  <!-- REPUTATION -->
  <section class="wow-panel tab-panel CharacterProfile-below contain-max gutter-large" id="tab-reputation" hidden>
    <h2 class="font-semp-xLarge color-beige margin-bottom-small">Reputation</h2>
    <?php if (empty($c['reputations'])): ?>
      <p class="muted">No reputation data.</p>
    <?php else: ?>
      <div data-infinite-root data-page-size="10">
      <?php foreach ($c['reputations'] as $cat): ?>
        <div class="ReputationList">
          <?php if (!empty($cat['name'])): ?>
            <div class="Reputation-name Reputation-subsection"><?= ba_e($cat['name']) ?></div>
          <?php endif; ?>
          <?php foreach ($cat['factions'] ?? [] as $fac): ?>
            <?php
              $val = (int) ($fac['value'] ?? 0);
              $max = max(1, (int) ($fac['max'] ?? 3000));
              $pct = min(100, (int) round(($val / $max) * 100));
              $stand = (string) ($fac['standing'] ?? '');
              $standEnum = ba_reputation_standing_enum($stand);
            ?>
            <div class="Reputation Reputation--<?= ba_e($standEnum) ?>" data-infinite-item>
              <div class="Reputation-title">
                <div class="Reputation-name"><?= ba_e($fac['name'] ?? '') ?></div>
                <div class="Reputation-standing"><?= ba_e($stand) ?></div>
              </div>
              <div class="Reputation-progress">
                <div class="Progressbar Progressbar--<?= ba_e($standEnum) ?>">
                  <div class="Progressbar-border"></div>
                  <div class="Progressbar-progress" style="width:<?= $pct ?>%"></div>
                  <div class="Progressbar-content">
                    <div class="Progressbar-body"><?= $val ?> / <?= $max ?></div>
                  </div>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
        <div class="InfiniteSentinel" data-infinite-sentinel hidden aria-hidden="true"></div>
      </div>
    <?php endif; ?>
  </section>

  </div><!-- /.Pane-content -->
</div><!-- /.CharacterProfileApp -->

<script src="<?= ba_e(ba_asset('armory.js')) ?>" defer></script>
<?php if ($enable3d): ?>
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
<script src="<?= ba_e(ba_asset('vendor/jquery-3.6.0.min.js')) ?>" defer></script>
<script src="<?= ba_e(ba_asset('vendor/zam-viewer.min.js')) ?>" defer></script>
<script type="module" src="<?= ba_e(ba_asset('armory-3d.js')) ?>"></script>
<?php endif; ?>
<script type="application/json" id="ba-item-tips"><?= $itemTipsJson ?></script>
<script type="application/json" id="ba-toy-tips"><?= $toyTipsJson ?></script>
