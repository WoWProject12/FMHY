<?php
declare(strict_types=1);
/** @var string $default_game */
/** @var string $default_region */
require_once dirname(__DIR__) . '/lib/AuctionCategories.php';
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
$client = AuctionService::clientProfile($defaultGame);
$clientJson = json_encode(
    array_map(
        static fn (string $id): array => AuctionService::clientProfile($id),
        array_keys($ahGames)
    ),
    JSON_UNESCAPED_UNICODE
);
$categories = AuctionCategories::tree();
$ahBg = ba_asset('renders/bg-auction-house-v2.svg');
$af = static fn (string $file): string => ba_asset('blizzard/auctionframe/' . $file);
?>
<section
  class="AhPage AhPage--<?= ba_e((string) $client['skin']) ?>"
  id="ba-ah"
  data-game="<?= ba_e($defaultGame) ?>"
  data-api-realms="<?= ba_e(ba_url('/api/ah/realms')) ?>"
  data-api-houses="<?= ba_e(ba_url('/api/ah/houses')) ?>"
  data-api-search="<?= ba_e(ba_url('/api/ah/search')) ?>"
  data-clients="<?= ba_e((string) $clientJson) ?>"
  style="
    --ah-hall:url('<?= ba_e($ahBg) ?>');
    --ah-tile-tl:url('<?= ba_e($af('ui-auctionframe-browse-topleft.png')) ?>');
    --ah-tile-t:url('<?= ba_e($af('ui-auctionframe-browse-top.png')) ?>');
    --ah-tile-tr:url('<?= ba_e($af('ui-auctionframe-browse-topright.png')) ?>');
    --ah-tile-bl:url('<?= ba_e($af('ui-auctionframe-browse-botleft.png')) ?>');
    --ah-tile-b:url('<?= ba_e($af('ui-auctionframe-browse-bot.png')) ?>');
    --ah-tile-br:url('<?= ba_e($af('ui-auctionframe-browse-botright.png')) ?>');
    --ah-filter-bg:url('<?= ba_e($af('ui-auctionframe-filterbg.png')) ?>');
    --ah-filter-lines:url('<?= ba_e($af('ui-auctionframe-filterlines.png')) ?>');
  "
>
  <div class="AhStage" aria-hidden="true">
    <div class="AhStage-art"></div>
    <div class="AhStage-shade"></div>
  </div>
  <div class="AhFrame" id="ba-ah-frame">
    <div class="AhFrame-skin" aria-hidden="true">
      <span class="AhFrame-tile AhFrame-tile--tl"></span>
      <span class="AhFrame-tile AhFrame-tile--t"></span>
      <span class="AhFrame-tile AhFrame-tile--tr"></span>
      <span class="AhFrame-tile AhFrame-tile--bl"></span>
      <span class="AhFrame-tile AhFrame-tile--b"></span>
      <span class="AhFrame-tile AhFrame-tile--br"></span>
    </div>

    <div class="AhFrame-titlebar">
      <span class="AhFrame-orb" aria-hidden="true"></span>
      <div class="AhFrame-titles">
        <h1 class="AhFrame-title" id="ba-ah-title">Browse Auctions</h1>
        <p class="AhFrame-sub" id="ba-ah-sub"><?= ba_e((string) $client['subtitle']) ?></p>
      </div>
      <div class="AhTitleControls">
        <label class="AhMiniField AhMiniField--region AhMiniField--titlebar">
          <span>Region</span>
          <select id="ba-ah-region" name="region" aria-label="Region">
            <?php foreach (['eu' => 'EU', 'us' => 'US', 'kr' => 'KR', 'tw' => 'TW'] as $val => $label): ?>
              <option value="<?= ba_e($val) ?>" <?= $defaultRegion === $val ? 'selected' : '' ?>><?= ba_e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="AhMiniField AhMiniField--titlebar" id="ba-ah-realm-wrap">
          <span id="ba-ah-realm-label">Realm</span>
          <select name="cr" id="ba-ah-realm" disabled aria-label="Connected realm">
            <option value="">Loading…</option>
          </select>
        </label>
      </div>
    </div>

    <div class="AhFaction" id="ba-ah-faction" hidden role="tablist" aria-label="Auction house">
      <!-- filled by ah.js for Era / Anniversary -->
    </div>

    <form class="AhBody" id="ba-ah-form" autocomplete="off" data-no-loader="1">
      <aside class="AhSidebar" aria-label="Auction categories">
        <div class="AhCatTree" id="ba-ah-cats" role="tree">
          <?php foreach ($categories as $cat): ?>
            <div
              class="AhCat"
              data-cat-id="<?= ba_e((string) $cat['id']) ?>"
              data-item-class="<?= ba_e((string) $cat['class']) ?>"
            >
              <button
                type="button"
                class="AhCat-plate"
                role="treeitem"
                aria-expanded="false"
                data-cat="<?= ba_e((string) $cat['id']) ?>"
                data-item-class="<?= ba_e((string) $cat['class']) ?>"
                data-item-subclass=""
              >
                <span class="AhCat-chev" aria-hidden="true"></span>
                <span class="AhCat-label"><?= ba_e((string) $cat['label']) ?></span>
              </button>
              <div class="AhCat-subs" hidden role="group" aria-label="<?= ba_e((string) $cat['label']) ?> subclasses">
                <?php foreach ($cat['subs'] as $sub): ?>
                  <button
                    type="button"
                    class="AhCat-sub"
                    role="treeitem"
                    data-cat="<?= ba_e((string) $cat['id']) ?>"
                    data-item-class="<?= ba_e((string) $cat['class']) ?>"
                    data-item-subclass="<?= ba_e((string) $sub['subclass']) ?>"
                    data-sub-id="<?= ba_e((string) $sub['id']) ?>"
                  ><?= ba_e((string) $sub['label']) ?></button>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="AhSidebar-foot">
          <label class="AhField" id="ba-ah-house-wrap" hidden>
            <span>House</span>
            <select name="house" id="ba-ah-house">
              <option value="">—</option>
            </select>
          </label>
          <div class="AhField" id="ba-ah-mode-wrap" <?= !empty($client['has_commodities']) ? '' : 'hidden' ?>>
            <span>Catalog</span>
            <div class="AhMode" role="group" aria-label="Auction catalog">
              <button type="button" class="AhMode-btn is-on" data-mode="auctions">Equipment</button>
              <button type="button" class="AhMode-btn" data-mode="commodities">Commodities</button>
            </div>
            <input type="hidden" name="mode" id="ba-ah-mode" value="auctions">
          </div>
          <p class="AhHint" id="ba-ah-client-hint">
            <?= !empty($client['has_faction_houses'])
              ? 'Classic-style faction houses. Alliance, Horde, and Blackwater each have their own book.'
              : (!empty($client['has_commodities'])
                ? 'Retail splits gear auctions per connected realm from region-wide commodities.'
                : 'MoP Classic uses one shared auction house per connected realm.') ?>
          </p>
        </div>
      </aside>

      <div class="AhMain">
        <div class="AhFilterBar">
          <label class="AhFilter AhFilter--name">
            <span>Name</span>
            <input type="search" name="q" id="ba-ah-q" placeholder="" enterkeyhint="search">
          </label>
          <button type="button" class="AhGhost AhGhost--reset" id="ba-ah-reset">Reset</button>
          <label class="AhFilter AhFilter--rarity">
            <span>Rarity</span>
            <select name="quality" id="ba-ah-quality">
              <option value="">All</option>
              <option value="POOR">Poor</option>
              <option value="COMMON">Common</option>
              <option value="UNCOMMON">Uncommon</option>
              <option value="RARE">Rare</option>
              <option value="EPIC">Epic</option>
              <option value="LEGENDARY">Legendary</option>
            </select>
          </label>
          <button type="submit" class="AhSubmit" id="ba-ah-submit">Search</button>
          <input type="hidden" id="ba-ah-item-class" name="item_class" value="">
          <input type="hidden" id="ba-ah-item-subclass" name="item_subclass" value="">
          <input type="hidden" id="ba-ah-game" name="game" value="<?= ba_e($defaultGame) ?>">
        </div>

        <div class="AhStatusBar">
          <p class="AhStatus" id="ba-ah-status" role="status" aria-live="polite">Select a realm to open the auction book.</p>
          <div class="AhStatusMeta" id="ba-ah-meta" hidden></div>
        </div>

        <div class="AhBrowse" id="ba-ah-browse">
          <div class="AhListHead" aria-hidden="true">
            <span class="AhCol AhCol--item">Auction Item</span>
            <span class="AhCol AhCol--lvl">iLvl</span>
            <span class="AhCol AhCol--qty">Qty</span>
            <span class="AhCol AhCol--time">Left</span>
            <span class="AhCol AhCol--unit">Unit</span>
            <span class="AhCol AhCol--buy">Price</span>
          </div>
          <div class="AhList" id="ba-ah-list" role="listbox" aria-label="Auction results"></div>
          <div class="AhEmpty" id="ba-ah-empty">
            <div class="AhEmpty-frame">
              <strong id="ba-ah-empty-title">No auctions loaded</strong>
              <p id="ba-ah-empty-body">Choose a realm, then open a category plate or search by name.</p>
            </div>
          </div>
        </div>

        <div class="AhDetail" id="ba-ah-detail" hidden>
          <div class="AhDetail-head">
            <img class="AhDetail-icon" id="ba-ah-detail-icon" alt="" width="56" height="56" hidden>
            <div>
              <h3 class="AhDetail-name q1" id="ba-ah-detail-name">Item</h3>
              <p class="AhDetail-sub" id="ba-ah-detail-sub"></p>
            </div>
          </div>
          <div class="AhDetail-stats" id="ba-ah-detail-stats"></div>
          <h4 class="AhDetail-section">Cheapest listings</h4>
          <div class="AhDetail-samples" id="ba-ah-detail-samples"></div>
        </div>

        <div class="AhFrame-tabs" role="tablist" aria-label="Auction House tabs">
          <button type="button" class="AhTab is-on" role="tab" aria-selected="true" data-panel="browse" id="ba-ah-tab-browse">Browse</button>
          <button type="button" class="AhTab" role="tab" aria-selected="false" data-panel="bids" id="ba-ah-tab-bids" disabled title="Bids require a logged-in character">Bids</button>
          <button type="button" class="AhTab" role="tab" aria-selected="false" data-panel="auctions" id="ba-ah-tab-auctions" disabled title="Auctions require a logged-in character">Auctions</button>
          <button type="button" class="AhTab" role="tab" aria-selected="false" data-panel="commodities" id="ba-ah-tab-commodities" <?= !empty($client['has_commodities']) ? '' : 'hidden' ?>>Commodities</button>
        </div>
      </div>
    </form>
  </div>
</section>
<script src="<?= ba_e(ba_asset('ah.js')) ?>" defer></script>
