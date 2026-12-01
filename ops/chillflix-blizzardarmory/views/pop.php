<?php
declare(strict_types=1);
/** @var string $default_game */
/** @var string $default_region */
$defaultGame = ArmoryGames::normalize((string) ($default_game ?? 'classic'));
$defaultRegion = strtoupper(ba_region((string) ($default_region ?? 'eu')));
if ($defaultRegion === 'ALL') {
    $defaultRegion = 'EU';
}
$popGames = array_filter(
    ArmoryGames::all(),
    static fn (array $g): bool => PopulationService::supports((string) ($g['id'] ?? ''))
);
if (!isset($popGames[$defaultGame])) {
    $defaultGame = array_key_first($popGames) ?: 'classic';
}
?>
<section
  class="PopPage"
  id="ba-pop"
  data-game="<?= ba_e($defaultGame) ?>"
  data-api="<?= ba_e(ba_url('/api/pop')) ?>"
>
  <header class="PopHead">
    <div>
      <h1 class="PopTitle">Realm Population</h1>
      <p class="PopSub" id="ba-pop-sub">Active characters from Warcraft Logs + PvP leaderboards (Ironforge methodology).</p>
    </div>
    <div class="PopControls">
      <label class="PopField">
        <span>Region</span>
        <select id="ba-pop-region" aria-label="Region">
          <option value="EU" <?= $defaultRegion === 'EU' ? 'selected' : '' ?>>EU</option>
          <option value="US" <?= $defaultRegion === 'US' ? 'selected' : '' ?>>US</option>
          <option value="ALL">All</option>
        </select>
      </label>
      <label class="PopField">
        <span>Client</span>
        <select id="ba-pop-game" aria-label="Game client">
          <?php foreach ($popGames as $id => $meta): ?>
            <option value="<?= ba_e($id) ?>" <?= $defaultGame === $id ? 'selected' : '' ?>><?= ba_e((string) $meta['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
  </header>

  <div class="PopSummary" id="ba-pop-summary" hidden>
    <div class="PopStat">
      <span class="PopStat-label">Active chars</span>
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
      <span class="PopStat-label">Week</span>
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
