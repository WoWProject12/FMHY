<?php
declare(strict_types=1);
/** @var string $default_game */
/** @var string $default_region */
$defaultGame = ArmoryGames::normalize((string) ($default_game ?? 'classic'));
$defaultRegion = strtoupper(ba_region((string) ($default_region ?? 'all')));
// Keep ALL as a first-class Pop filter so totals match worldwide views.
if (!in_array($defaultRegion, ['EU', 'US', 'ALL'], true)) {
    $defaultRegion = 'ALL';
}
$popGames = ArmoryGames::all();
if (!isset($popGames[$defaultGame]) || !PopulationService::hasLiveCounts($defaultGame)) {
    $defaultGame = 'mop';
}
$activeLabel = (string) ($popGames[$defaultGame]['label'] ?? $defaultGame);
$regions = [
    'EU' => 'EU',
    'US' => 'US',
    'ALL' => 'All',
];
$bg = ba_url('/assets/renders/bg-pop-battlefield.jpg');
$crestA = ba_url('/assets/blizzard/dab2428aa2f51e140c9a.png');
$crestH = ba_url('/assets/blizzard/3edbc547ab318bd385b2.png');
?>
<section
  class="PopPage"
  id="ba-pop"
  data-game="<?= ba_e($defaultGame) ?>"
  data-api="<?= ba_e(ba_url('/api/pop')) ?>"
  data-crest-a="<?= ba_e($crestA) ?>"
  data-crest-h="<?= ba_e($crestH) ?>"
>
  <div class="PopStage" aria-hidden="true" style="--pop-bg:url('<?= ba_e($bg) ?>')">
    <div class="PopStage-bg"></div>
    <div class="PopStage-faction PopStage-faction--a"></div>
    <div class="PopStage-faction PopStage-faction--h"></div>
    <div class="PopStage-shade"></div>
    <div class="PopStage-fog PopStage-fog--a"></div>
    <div class="PopStage-fog PopStage-fog--b"></div>
    <div class="PopStage-embers">
      <?php for ($i = 0; $i < 18; $i++): ?>
        <span style="--i:<?= $i ?>"></span>
      <?php endfor; ?>
    </div>
    <div class="PopStage-veil"></div>
  </div>

  <div class="PopShell">
    <header class="PopHead">
      <div class="PopHead-copy">
        <p class="PopEyebrow"><span class="PopLiveDot" aria-hidden="true"></span> Live activity</p>
        <h1 class="PopTitle">Population</h1>
        <p class="PopSub" id="ba-pop-sub">
          <span id="ba-pop-game-name"><?= ba_e($activeLabel) ?></span>
          · Alliance vs Horde by realm
        </p>
      </div>

      <div class="PopSwitch PopSwitch--region">
        <span class="PopSwitch-label" id="ba-pop-region-label">Region</span>
        <div
          class="PopSeg"
          role="radiogroup"
          aria-labelledby="ba-pop-region-label"
          data-pop-seg="region"
        >
          <?php foreach ($regions as $rid => $rlabel): ?>
            <button
              type="button"
              class="PopSeg-btn<?= $defaultRegion === $rid ? ' is-on' : '' ?>"
              role="radio"
              aria-checked="<?= $defaultRegion === $rid ? 'true' : 'false' ?>"
              data-value="<?= ba_e($rid) ?>"
            ><?= ba_e($rlabel) ?></button>
          <?php endforeach; ?>
        </div>
        <select id="ba-pop-region" class="PopSeg-native" aria-hidden="true" tabindex="-1">
          <?php foreach ($regions as $rid => $rlabel): ?>
            <option value="<?= ba_e($rid) ?>" <?= $defaultRegion === $rid ? 'selected' : '' ?>><?= ba_e($rlabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </header>

    <!-- Hidden game select kept for JS / header pill sync -->
  <select id="ba-pop-game" class="PopSeg-native" aria-hidden="true" tabindex="-1">
    <?php foreach ($popGames as $id => $meta): ?>
      <?php if (!PopulationService::hasLiveCounts($id)) { continue; } ?>
      <option
        value="<?= ba_e($id) ?>"
        data-label="<?= ba_e((string) $meta['label']) ?>"
        <?= $defaultGame === $id ? 'selected' : '' ?>
      ><?= ba_e((string) $meta['label']) ?></option>
    <?php endforeach; ?>
  </select>

    <div class="PopDash" id="ba-pop-dash">
      <div class="PopHero" id="ba-pop-summary" hidden>
        <div class="PopHero-main">
          <span class="PopHero-label" id="ba-pop-total-label">Active characters</span>
          <strong class="PopHero-total" id="ba-pop-total">—</strong>
          <span class="PopHero-meta" id="ba-pop-week">—</span>
        </div>

        <div class="PopHero-factions" id="ba-pop-bar">
          <div class="PopFactionCard PopFactionCard--a">
            <img class="PopFactionCard-crest" src="<?= ba_e($crestA) ?>" alt="" width="72" height="93" decoding="async">
            <div class="PopFactionCard-copy">
              <span class="PopFactionCard-name">Alliance</span>
              <strong class="PopFactionCard-count" id="ba-pop-alliance">—</strong>
              <em class="PopFactionCard-pct" id="ba-pop-pct-a">—</em>
            </div>
          </div>

          <div class="PopFactionCard PopFactionCard--h">
            <div class="PopFactionCard-copy">
              <span class="PopFactionCard-name">Horde</span>
              <strong class="PopFactionCard-count" id="ba-pop-horde">—</strong>
              <em class="PopFactionCard-pct" id="ba-pop-pct-h">—</em>
            </div>
            <img class="PopFactionCard-crest" src="<?= ba_e($crestH) ?>" alt="" width="72" height="93" decoding="async">
          </div>
        </div>

        <div class="PopBar" aria-hidden="true">
          <span class="PopBar-alliance" id="ba-pop-bar-a"></span>
          <span class="PopBar-horde" id="ba-pop-bar-h"></span>
        </div>
      </div>

      <p class="PopStatus" id="ba-pop-status" role="status">Loading…</p>
      <p class="PopNote" id="ba-pop-note" hidden></p>
      <div class="PopEmpty" id="ba-pop-empty" hidden>
        <div class="PopEmpty-crests" aria-hidden="true">
          <img src="<?= ba_e($crestA) ?>" alt="" width="56" height="72" decoding="async">
          <img src="<?= ba_e($crestH) ?>" alt="" width="56" height="72" decoding="async">
        </div>
        <p class="PopEmpty-title" id="ba-pop-empty-title">No population data</p>
        <p class="PopEmpty-copy" id="ba-pop-empty-copy">Try another client or region.</p>
      </div>
    </div>

    <div class="PopList" id="ba-pop-list"></div>
  </div>
</section>
<script src="<?= ba_e(ba_asset('pop.js')) ?>" defer></script>
