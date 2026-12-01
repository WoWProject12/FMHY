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
      <p class="PopEyebrow"><span class="PopLiveDot" aria-hidden="true"></span> Live realm activity</p>
      <h1 class="PopTitle">Population</h1>
      <p class="PopSub" id="ba-pop-sub">Active characters across realms — pick a region and client.</p>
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
            title="<?= ba_e((string) $meta['label']) ?>"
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

  <div class="PopDash" id="ba-pop-dash">
    <div class="PopSummary" id="ba-pop-summary" hidden>
      <div class="PopStat PopStat--total">
        <span class="PopStat-icon" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 12a4 4 0 1 0-4-4 4 4 0 0 0 4 4Zm0 2c-4.4 0-8 2.2-8 5v1h16v-1c0-2.8-3.6-5-8-5Z" fill="currentColor"/></svg>
        </span>
        <div class="PopStat-body">
          <span class="PopStat-label" id="ba-pop-total-label">Active</span>
          <strong class="PopStat-value" id="ba-pop-total">0</strong>
        </div>
      </div>
      <div class="PopStat PopStat--alliance">
        <span class="PopStat-icon" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 2 4 6v6c0 5 3.4 9.4 8 11 4.6-1.6 8-6 8-11V6l-8-4Zm0 2.2 6 3v4.7c0 3.7-2.4 7-6 8.5-3.6-1.5-6-4.8-6-8.5V7.2l6-3Z" fill="currentColor"/></svg>
        </span>
        <div class="PopStat-body">
          <span class="PopStat-label">Alliance</span>
          <strong class="PopStat-value" id="ba-pop-alliance">0</strong>
        </div>
      </div>
      <div class="PopStat PopStat--horde">
        <span class="PopStat-icon" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 3c-2.2 2.4-5.8 3-8 3 0 7.2 3.2 12.2 8 15 4.8-2.8 8-7.8 8-15-2.2 0-5.8-.6-8-3Zm0 3.2c1.3 1 3.2 1.6 5.1 1.9-.5 4.6-2.6 8-5.1 10.1-2.5-2.1-4.6-5.5-5.1-10.1 1.9-.3 3.8-.9 5.1-1.9Z" fill="currentColor"/></svg>
        </span>
        <div class="PopStat-body">
          <span class="PopStat-label">Horde</span>
          <strong class="PopStat-value" id="ba-pop-horde">0</strong>
        </div>
      </div>
      <div class="PopStat PopStat--meta">
        <span class="PopStat-icon" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M7 3h10v3H7V3Zm-2 5h14v13H5V8Zm3 3v2h8v-2H8Zm0 4v2h6v-2H8Z" fill="currentColor"/></svg>
        </span>
        <div class="PopStat-body">
          <span class="PopStat-label" id="ba-pop-week-label">Updated</span>
          <strong class="PopStat-value PopStat-value--sm" id="ba-pop-week">—</strong>
        </div>
      </div>
    </div>

    <div class="PopBalance" id="ba-pop-bar" hidden>
      <div class="PopBalance-labels">
        <span class="PopBalance-a">Alliance <em id="ba-pop-pct-a">—</em></span>
        <span class="PopBalance-h"><em id="ba-pop-pct-h">—</em> Horde</span>
      </div>
      <div class="PopBar" aria-hidden="true">
        <span class="PopBar-alliance" id="ba-pop-bar-a"></span>
        <span class="PopBar-horde" id="ba-pop-bar-h"></span>
      </div>
    </div>

    <p class="PopStatus" id="ba-pop-status" role="status">Loading…</p>
    <p class="PopNote" id="ba-pop-note" hidden></p>
  </div>

  <div class="PopList" id="ba-pop-list"></div>
</section>
<script src="<?= ba_e(ba_asset('pop.js')) ?>" defer></script>
