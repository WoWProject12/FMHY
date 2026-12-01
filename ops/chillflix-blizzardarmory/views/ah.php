<?php
declare(strict_types=1);
/** @var string $default_game */
/** @var string $default_region */
$defaultGame = ArmoryGames::normalize((string) ($default_game ?? 'retail'));
$defaultRegion = ba_region((string) ($default_region ?? 'eu'));
if ($defaultRegion === 'all') {
    $defaultRegion = 'eu';
}
$games = ArmoryGames::all();
$ahGames = array_filter(
    $games,
    static fn (array $g): bool => ArmoryGames::supportsAuctionHouse((string) ($g['id'] ?? ''))
);
if (!isset($ahGames[$defaultGame])) {
    $defaultGame = 'retail';
}
?>
<section class="AhPage" id="ba-ah"
  data-api-realms="<?= ba_e(ba_url('/api/ah/realms')) ?>"
  data-api-houses="<?= ba_e(ba_url('/api/ah/houses')) ?>"
  data-api-search="<?= ba_e(ba_url('/api/ah/search')) ?>"
  data-supports-commodities="<?= ArmoryGames::hasCommodities($defaultGame) ? '1' : '0' ?>"
>
  <header class="AhHero">
    <p class="AhHero-kicker">Hidden Armory</p>
    <h1 class="AhHero-title">Auction House</h1>
    <p class="AhHero-lead">Live Blizzard AH snapshots — pick a game, realm, then search by item name or ID.</p>
  </header>

  <form class="AhFilters" id="ba-ah-form" autocomplete="off" data-no-loader="1">
    <label class="AhField">
      <span>Game</span>
      <select name="game" id="ba-ah-game">
        <?php foreach ($ahGames as $id => $meta): ?>
          <option value="<?= ba_e($id) ?>" <?= $defaultGame === $id ? 'selected' : '' ?>><?= ba_e((string) $meta['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="AhField">
      <span>Region</span>
      <select name="region" id="ba-ah-region">
        <?php foreach (['eu' => 'EU', 'us' => 'US', 'kr' => 'KR', 'tw' => 'TW'] as $val => $label): ?>
          <option value="<?= ba_e($val) ?>" <?= $defaultRegion === $val ? 'selected' : '' ?>><?= ba_e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="AhField AhField--grow">
      <span>Connected realm</span>
      <select name="cr" id="ba-ah-realm" disabled>
        <option value="">Loading realms…</option>
      </select>
    </label>
    <label class="AhField" id="ba-ah-house-wrap" hidden>
      <span>House</span>
      <select name="house" id="ba-ah-house">
        <option value="">—</option>
      </select>
    </label>
    <label class="AhField AhField--grow">
      <span>Item</span>
      <input type="search" name="q" id="ba-ah-q" placeholder="Name or item ID" enterkeyhint="search">
    </label>
    <div class="AhField AhField--mode" id="ba-ah-mode-wrap" <?= ArmoryGames::hasCommodities($defaultGame) ? '' : 'hidden' ?>>
      <span>Source</span>
      <div class="AhMode" role="group" aria-label="Auction source">
        <button type="button" class="AhMode-btn is-on" data-mode="auctions">Realm AH</button>
        <button type="button" class="AhMode-btn" data-mode="commodities">Commodities</button>
      </div>
      <input type="hidden" name="mode" id="ba-ah-mode" value="auctions">
    </div>
    <button type="submit" class="AhSubmit" id="ba-ah-submit">Search</button>
  </form>

  <p class="AhStatus" id="ba-ah-status" role="status" aria-live="polite">Pick a realm to load auctions.</p>

  <div class="AhTableWrap">
    <table class="AhTable" id="ba-ah-table" hidden>
      <thead>
        <tr>
          <th scope="col">Item</th>
          <th scope="col">Qty</th>
          <th scope="col">Listings</th>
          <th scope="col">Min buyout</th>
          <th scope="col">Min / unit</th>
        </tr>
      </thead>
      <tbody id="ba-ah-body"></tbody>
    </table>
  </div>
</section>
<script src="<?= ba_e(ba_asset('ah.js')) ?>" defer></script>
