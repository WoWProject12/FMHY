# HiddenArmory

PHP character armory with the **same paperdoll UI** for separated Blizzard games:

| Game | Route | Profile namespace | Lookup |
|------|-------|------------------|--------|
| Forever | `/forever/{region}/{slug}` | `profile-forever-{region}` | Realmless `firstname-surname` |
| Retail | `/retail/{region}/{realm}/{name}` | `profile-{region}` | Realm + name |
| Classic Era | `/classic/{region}/{realm}/{name}` | `profile-classic1x-{region}` | Realm + name |
| Classic | `/mop/{region}/{realm}/{name}` | `profile-classic-{region}` | Realm + name |
| Anniversary | `/anniversary/{region}/{realm}/{name}` | `profile-classicann-{region}` | Realm + name |

## Forever notes

- Regions: `eu`, `us`, `kr`, `tw`
- Characters generally appear from **level 10** after logging out of the game
- Auth: OAuth **client credentials** (`https://oauth.battle.net/oauth/token`)

Create an API client at [develop.battle.net](https://develop.battle.net/access/clients).

## Run locally

```bash
cd blizzardarmory
# optional:
# export BLIZZARD_CLIENT_ID=...
# export BLIZZARD_CLIENT_SECRET=...
php -S 127.0.0.1:3847 -t public public/router.php
```

Open http://127.0.0.1:3847/

## Live (chillflix.lol)

- https://www.chillflix.lol/blizzardarmory/

Files on the VPS: `/var/www/chillflix-blizzardarmory` · nginx snippet: `nginx/chillflix.lol-blizzardarmory.conf`

Without API credentials the Forever mode can still serve **mock** sample gear.

### Collections → Toys (retail)

Retail profiles load the Battle.net Toy Box (`/collections/toys`) into Collections alongside Pet Journal and Mounts — collected grid, search, favorite-first sort, item icons + source labels (same shape as the official Armory Toy page). Prefetch icons for a large box:

```bash
php scripts/warm-toys.php retail eu draenor endoraftw
```

Long lists (pets, mounts, toys, reputations, PvP maps, home search results) show **10** at a time with a **Show more** control (no auto-scroll dump).

### Navbar + character search

The top bar holds **Forever / Retail / Era / Classic / Anniv.** (mobile uses a bottom game dock). Character search stays in the home hero.

- **Forever**: uses the official Blizzard Forever armory HTML search (`/forever/{region}/armory/character?q=`). There is no Battle.net character-search API for Forever — results are real Forever characters (first + surname), not retail lookalikes. Exact `firstname-surname` slug probes remain a fallback.
- **Retail / Classic**: leave **Realm** blank for lookalike matches via the public Raider.IO search index.

## Environment

| Variable | Purpose |
|----------|---------|
| `BLIZZARD_CLIENT_ID` | Battle.net client id |
| `BLIZZARD_CLIENT_SECRET` | Battle.net client secret |
| `BLIZZARDARMORY_BASE` | URL prefix if mounted under a subpath (e.g. `/blizzardarmory`) |

## JSON API

- Forever: `GET /api/character/forever/{region}/{slug}`
- Realm games: `GET /api/character/{game}/{region}/{realm}/{name}`
