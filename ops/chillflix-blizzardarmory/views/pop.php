<?php
declare(strict_types=1);
/** @var string $default_game */
/** @var string $default_region */
$defaultGame = ArmoryGames::normalize((string) ($default_game ?? 'classic'));
$defaultRegion = strtoupper(ba_region((string) ($default_region ?? 'eu')));
if ($defaultRegion === 'ALL') {
    $defaultRegion = 'EU';
}
$popGames = ArmoryGames::all();
if (!isset($popGames[$defaultGame])) {
    $defaultGame = 'classic';
}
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
      <h1 class="PopTitle">Realm Population</h1>
      <p class="PopSub" id="ba-pop-sub">Active characters from Warcraft Logs + PvP leaderboards (Ironforge methodology).</p>
    </div>
  </header>

  <div class="PopSwitchers" role="group" aria-label="Population filters">
    <div class="PopSwitch">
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

    <div class="PopSwitch PopSwitch--client">
      <span class="PopSwitch-label" id="ba-pop-game-label">Client</span>
      <div
        class="PopSeg PopSeg--wrap"
        role="radiogroup"
        aria-labelledby="ba-pop-game-label"
        data-pop-seg="game"
      >
        <?php foreach ($popGames as $id => $meta): ?>
          <?php $live = PopulationService::hasLiveCounts($id); ?>
          <button
            type="button"
            class="PopSeg-btn<?= $defaultGame === $id ? ' is-on' : '' ?><?= $live ? '' : ' is-soft' ?>"
            role="radio"
            aria-checked="<?= $defaultGame === $id ? 'true' : 'false' ?>"
            data-value="<?= ba_e($id) ?>"
            title="<?= ba_e($live ? (string) $meta['label'] : ((string) $meta['label'] . ' — limited / no live feed')) ?>"
          ><?= ba_e((string) $meta['short']) ?></button>
        <?php endforeach; ?>
      </div>
      <select id="ba-pop-game" class="PopSeg-native" aria-hidden="true" tabindex="-1">
        <?php foreach ($popGames as $id => $meta): ?>
          <option value="<?= ba_e($id) ?>" <?= $defaultGame === $id ? 'selected' : '' ?>><?= ba_e((string) $meta['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <div class="PopSummary" id="ba-pop-summary" hidden>
    <div class="PopStat">
      <span class="PopStat-label" id="ba-pop-total-label">Sampled chars</span>
      <strong class="PopStat-value" id="ba-pop-total">0</strong>
    </div>
    <div class="PopStat PopStat--alliance">
      <span class="PopStat-label">Alliance</span>
      <strong class="PopStat-value" id="ba-pop-alliance">0</strong>
    </div>
    <div class="PopStat PopStat--horde">
      <span class="PopStat-label">Horde</span>
      <strong class="PopStat-value" id="ba-pop-horde">0</strong>
    </div>
    <div class="PopStat">
      <span class="PopStat-label" id="ba-pop-week-label">Week</span>
      <strong class="PopStat-value" id="ba-pop-week">—</strong>
    </div>
  </div>

  <div class="PopBar" id="ba-pop-bar" hidden aria-hidden="true">
    <span class="PopBar-alliance" id="ba-pop-bar-a"></span>
    <span class="PopBar-horde" id="ba-pop-bar-h"></span>
  </div>

  <p class="PopStatus" id="ba-pop-status" role="status">Loading population…</p>
  <p class="PopNote" id="ba-pop-note" hidden></p>

  <div class="PopList" id="ba-pop-list"></div>
</section>
<script src="<?= ba_e(ba_asset('pop.js')) ?>" defer></script>
