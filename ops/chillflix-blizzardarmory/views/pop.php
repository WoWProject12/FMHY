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
if (!isset($popGames[$defaultGame])) {
    $defaultGame = 'classic';
}
$activeLabel = (string) ($popGames[$defaultGame]['label'] ?? $defaultGame);
$regions = [
    'EU' => 'EU',
    'US' => 'US',
    'ALL' => 'All',
];
?>
<section
  class="PopPage"
  id="ba-pop"
  data-game="<?= ba_e($defaultGame) ?>"
  data-api="<?= ba_e(ba_url('/api/pop')) ?>"
>
  <header class="PopHead">
    <div class="PopHead-copy">
      <p class="PopEyebrow"><span class="PopLiveDot" aria-hidden="true"></span> Live activity</p>
      <h1 class="PopTitle">Population</h1>
      <p class="PopSub" id="ba-pop-sub">
        <span id="ba-pop-game-name"><?= ba_e($activeLabel) ?></span>
        · active characters by realm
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
        <strong class="PopHero-total" id="ba-pop-total">0</strong>
        <span class="PopHero-meta" id="ba-pop-week">—</span>
      </div>
      <div class="PopHero-factions" id="ba-pop-bar">
        <div class="PopHero-split">
          <span class="PopHero-a">
            <i>Alliance</i>
            <strong id="ba-pop-alliance">0</strong>
            <em id="ba-pop-pct-a">—</em>
          </span>
          <span class="PopHero-h">
            <i>Horde</i>
            <strong id="ba-pop-horde">0</strong>
            <em id="ba-pop-pct-h">—</em>
          </span>
        </div>
        <div class="PopBar" aria-hidden="true">
          <span class="PopBar-alliance" id="ba-pop-bar-a"></span>
          <span class="PopBar-horde" id="ba-pop-bar-h"></span>
        </div>
      </div>
    </div>

    <p class="PopStatus" id="ba-pop-status" role="status">Loading…</p>
    <p class="PopNote" id="ba-pop-note" hidden></p>
  </div>

  <div class="PopList" id="ba-pop-list"></div>
</section>
<script src="<?= ba_e(ba_asset('pop.js')) ?>" defer></script>
