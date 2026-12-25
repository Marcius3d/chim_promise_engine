# CHIM - Promise Engine for CHIM

Followers take the initiative, propose plans and remember the promises you make them. This folder is the
version for [CHIM](https://github.com/Dwemer-Dynamics/CHIM) (plugin API 1.0). The CHIM (Legacy) version
(HerikaServer `ext/chim_promise_engine/`) is the repository root and is unchanged.

Server half only: no ESP, no SKSE plugin, no Papyrus.

## How it maps

| CHIM (Legacy) | CHIM |
|---|---|
| `preprocessing.php` on `bored`: the request becomes a follower suggestion | `dialogue.unprompted.decide` (kind `idle`): CHIM's idle line is skipped and the follower speaks in a short plugin turn (`game()->startTurn()`) |
| Arrival checked on location updates and in quiet moments | `game.event.recorded` `location` events (place name, town and hold), and `core()->world()->location()` in each quiet moment |
| "Quiet after combat" from `eventlog` combat rows | `game.event.received`: `npc.action` / `player.action` `combat_start`, `combat_end`, `bleedout`, `killed`, `died`, timed as they arrive |
| Kill promises from `eventlog` death lines | `game.event.recorded`, `npc.action` / `player.action` `killed` or `died`; stored once in the `deaths` table |
| `postrequest.php`: what the follower said | `dialogue.reply.completed` with the turn id of the initiative or reaction |
| `postrequest.php`: the player's answer, one `fast_request` | `game.event.recorded` `dialogue` lines of the player; one `llm()->chat()` call in the deferred event, keyword fallback |
| `init` / `playerdied` rollback (at or after the loaded game time) | `save.loaded` (dying and loading a save is a load too), after the loaded game time, as CHIM discards its own data |
| `responselog` notifications and `Suggestion` commands | `game()->notify()` and `game()->startTurn()` |
| `plugins.chim_promise_*` tables | `migrations/0001_initial_schema.sql` in the plugin's own schema `plugin_chim_promise_engine` |
| Settings form on the plugin page | Manifest `settings` (Server Plugins and CHIM menu > Plugins in game) |
| Plugin page: promises, initiatives, diagnostics | `web/index.php` (page **Promise Engine**) and `web/npc.php` (tab **Promises** in the NPC editor) |
| Per-playthrough tabs from `chim_meta.playthrough_profiles` | CHIM's own playthrough id on every row; one tab per playthrough |

Read-only route: `GET /api/v1/plugin/chim-promise-engine/promises` (promises of the active playthrough).

## Differences

- **No "Promise Engine enabled" switch.** Turn the plugin off on Server Plugins instead.
- **No playthrough override.** CHIM gives every event its playthrough, so promises always go to the active one.
- **Agreement check model.** The CHIM (Legacy) version tried the NPC's connector, then the medium-term and scene
  classifier connectors. Here one setting, **Agreement Check Model**, picks the connector (Global by default), with
  CHIM's own fallback order.
- **The answer is read without the follower's reply.** The check reads the proposal and the player's line, not the
  line the follower answered with.
- **"Already dead" hints** come from deaths CHIM recorded while the plugin was on, plus the NPC's `isDead` flag for
  the target of a new kill promise.
- **Kill promises react at once.** When the plugin handles CHIM's death event (deferred, usually seconds later),
  "Promise kept" (or "can no longer be kept") shows right away and the follower's reaction starts as a plugin turn,
  for every promise the death closes. The game
  plays it when nobody else is speaking. The CHIM (Legacy) version did this for one promise per death and closed
  the rest in later quiet moments, where the notice came after the reaction line.
- **Saved data does not move over.** Promises made with the CHIM (Legacy) version stay on that server.

## Install

Copy the `chim4` folder's contents into one MO2 or Vortex mod, so the game sees `Data/CHIM/Plugins/chim-promise-engine/`.
CHIM uploads and enables it when the game connects. Settings: CHIM menu > Plugins, or Server Plugins in CHIM's web UI.
