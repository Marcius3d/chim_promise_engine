<?php
/**
 * CHIM - Promise Engine for CHIM: initiatives, promises, deaths, saves and the agreement check.
 *
 * Port of lib/promise_engine.php of the CHIM (Legacy) version. The prompt texts, lenses, matching rules and
 * statuses are the same; game state comes from CHIM's plugin API instead of HerikaServer globals.
 */
declare(strict_types=1);

namespace ChimPromiseEngine;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\GameEventPayload;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\Payload\TurnCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\UnpromptedDecisionPayload;
use Chim\Managers\PluginManager\Api\PluginContext;
use Throwable;

final class PromiseEngine
{
    public const LENSES = ['aspiration', 'activity', 'grudge', 'relationship', 'curiosity'];
    /** Lenses that end with a proposal the player can agree to. */
    public const OFFER_LENSES = ['aspiration', 'activity', 'grudge'];
    public const KINDS = ['place', 'kill', 'free'];
    public const STATUSES = ['open' => 'Open', 'offered' => 'Waiting for your answer', 'kept' => 'Kept', 'declined' => 'Declined',
        'expired' => 'Not answered', 'cancelled' => 'Cancelled', 'impossible' => 'No longer possible', 'lapsed' => 'Forgotten (too old)'];
    /** CHIM game time: one game day is 10,000,000 units. */
    public const GAMETS_PER_DAY = 10000000;
    /** Most entries in the "do not propose" list sent with a proposal (keeps the prompt small). */
    public const AVOID_MAX = 8;
    public const LOG_KEEP = 2000;
    /** npc.action / player.action actions that count as combat for "quiet after combat". */
    private const COMBAT_ACTIONS = ['combat_start', 'combat_end', 'bleedout', 'killed', 'died'];
    private const STATS = ['initiatives', 'offers', 'agreed', 'declined', 'kept', 'moot'];

    public function __construct(private readonly PluginContext $context)
    {
    }

    // ---------------------------------------------------------------------------------------
    // Settings, state and log
    // ---------------------------------------------------------------------------------------

    public function int(string $name): int
    {
        return (int)$this->context->setting($name);
    }

    public function on(string $name): bool
    {
        return $this->context->setting($name) === true;
    }

    /**
     * Cooldown clock, last location and prompt sizes; kept for every playthrough like the CHIM (Legacy) settings rows.
     * Each value is its own store key, so requests that run at the same time (combat events, quiet moments,
     * recorded events) never overwrite each other's values.
     */
    public function state(): array
    {
        $state = ['last_initiative_ts' => 0, 'last_combat_ts' => 0, 'last_location_seen' => '', 'tokens_last_initiative' => 0, 'tokens_last_check' => 0];
        foreach ($state as $key => $default) {
            $state[$key] = $this->context->globalStore()->get('state.' . $key, $default);
        }
        return $state;
    }

    public function setState(array $changes): void
    {
        foreach ($changes as $key => $value) {
            $this->context->globalStore()->set('state.' . $key, $value);
        }
    }

    public function stats(): array
    {
        $stats = $this->context->globalStore()->get('stats', []);
        return (is_array($stats) ? $stats : []) + array_fill_keys(self::STATS, 0);
    }

    private function increment(string $stat): void
    {
        $stats = $this->stats();
        $stats[$stat] = (int)($stats[$stat] ?? 0) + 1;
        $this->context->globalStore()->set('stats', $stats);
    }

    public function log(string $level, string $message): void
    {
        if ($level === 'debug' && !$this->on('debug')) {
            return;
        }
        $levels = ['error' => Logger::ERROR, 'warn' => Logger::WARN, 'info' => Logger::INFO, 'debug' => Logger::DEBUG];
        $this->context->log($levels[$level] ?? Logger::INFO, $message);
        try {
            $db = $this->context->database();
            $db->execute('INSERT INTO ' . $db->table('log') . ' (level, message) VALUES (?, ?)', [substr($level, 0, 16), mb_substr($message, 0, 1000)]);
            if (random_int(1, 50) === 1) {
                $db->execute('DELETE FROM ' . $db->table('log') . ' WHERE id <= (SELECT COALESCE(MAX(id), 0) - ' . self::LOG_KEEP . ' FROM ' . $db->table('log') . ')');
            }
        } catch (Throwable $e) {
            // Logging must never break a game request.
        }
    }

    private function table(string $name): string
    {
        return $this->context->database()->table($name);
    }

    private function all(string $sql, array $params = []): array
    {
        return $this->context->database()->fetchAll($sql, $params);
    }

    private function one(string $sql, array $params = []): array
    {
        return $this->context->database()->fetchOne($sql, $params) ?? [];
    }

    private function exec(string $sql, array $params = []): int
    {
        return $this->context->database()->execute($sql, $params);
    }

    // ---------------------------------------------------------------------------------------
    // Game state helpers
    // ---------------------------------------------------------------------------------------

    /** Followers in the party now: [characterId => name]. */
    public function party(): array
    {
        $party = [];
        foreach ($this->context->core()->party() as $member) {
            $name = trim((string)($member['name'] ?? ''));
            if ($name !== '') {
                $party[(int)$member['characterId']] = $name;
            }
        }
        return $party;
    }

    public function playerName(): string
    {
        $name = trim((string)($this->context->core()->player()->summary()['name'] ?? ''));
        return $name !== '' ? $name : 'the player';
    }

    public static function normalizePlace(string $place): string
    {
        $place = mb_strtolower(trim($place));
        $place = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $place);
        $place = preg_replace('/\b(the|of|in|at)\b/u', ' ', $place);
        return trim(preg_replace('/\s+/u', ' ', $place));
    }

    /** Does the current location fulfil a promise made for $place? */
    public static function placeMatches(string $place, string $location): bool
    {
        $p = self::normalizePlace($place);
        $l = self::normalizePlace($location);
        if ($p === '' || $l === '') {
            return false;
        }
        if ($p === $l) {
            return true;
        }
        // "Bee and Barb" matches the location "The Bee and Barb"; a whole word sequence must match.
        return (bool)preg_match('/(^| )' . preg_quote($p, '/') . '( |$)/u', $l);
    }

    public static function placeMatchesAny(string $place, array $parts): bool
    {
        foreach ($parts as $part) {
            if (self::placeMatches($place, $part)) {
                return true;
            }
        }
        return false;
    }

    /** Every name of a place, e.g. ["Vilemyr Inn", "Ivarstead", "The Rift"], without "outdoors" / "interior". */
    public static function locationParts(array $names): array
    {
        $parts = [];
        foreach ($names as $name) {
            $part = trim(preg_replace('/\s+(outdoors|interior)\s*$/iu', '', trim((string)$name)));
            if ($part !== '' && mb_strlen($part) <= 80 && !in_array($part, $parts, true)) {
                $parts[] = $part;
            }
        }
        return $parts;
    }

    public static function nameIn(string $name, string $text): bool
    {
        $name = trim($name);
        return $name !== '' && (bool)preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $text);
    }

    /** ['victim' => ..., 'killer' => ...] of a death line ('' when unknown), as CHIM (Legacy) wrote them. */
    public static function deathParse(string $data): array
    {
        $t = trim(preg_replace('/^The Narrator:\s*/iu', '', trim(preg_replace('/\((?:Context|context)[^)]*\)/u', '', $data))));
        $d = ['victim' => '', 'killer' => ''];
        if (preg_match('/^(.+?)\s+(?:was killed by|was slain by)\s+(.+?)[.!]?$/iu', $t, $m)) {
            $d = ['victim' => trim($m[1]), 'killer' => trim($m[2])];
        } elseif (preg_match('/^(.+?)\s+(?:has defeated|defeated|has killed|killed|slew|has slain|slain)\s+(.+?)(?:\s+with\s+.+?)?(?:\s+in an awesome move)?[.!]?$/iu', $t, $m)) {
            $d = ['victim' => trim($m[2]), 'killer' => trim($m[1])];
        } elseif (preg_match('/^(.+?)\s+(?:was killed|was slain|has died|died|is dead)\b/iu', $t, $m)) {
            $d = ['victim' => trim($m[1]), 'killer' => ''];
        }
        // "Sinding(powerful enemy) using weapon Steel Sword" -> "Sinding"
        $clean = static fn(string $n): string => trim(preg_replace(['/\s*\([^)]*\)/u', '/\s+using\s+.*$/iu'], '', $n));
        return ['victim' => $clean($d['victim']), 'killer' => $clean($d['killer'])];
    }

    /** Key that identifies "the same promise": kind + normalised target/place/title. */
    public static function subject(string $kind, string $target, string $place, string $title): string
    {
        $what = $kind === 'kill' ? $target : ($kind === 'place' ? $place : $title);
        return $kind . ':' . self::normalizePlace($what);
    }

    public static function truthy($value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    // ---------------------------------------------------------------------------------------
    // Prompts (same texts as CHIM (Legacy), sent as the instruction of a short turn)
    // ---------------------------------------------------------------------------------------

    public static function lensText(string $lens): string
    {
        switch ($lens) {
            case 'aspiration':
                return '{NPC} brings up something {NPC} personally longs to do, see or achieve, true to {NPC}\'s own story and personality, '
                    . 'and asks {PLAYER} to do it together some day. It must happen at one real, named place in Skyrim; say the name.';
            case 'activity':
                return '{NPC} suggests something the two of them could do together soon, at a real, named place near here '
                    . '(an inn, town, landmark, shop or ruin in Skyrim); say the name.';
            case 'grudge':
                return '{NPC} names one specific living person in Skyrim (a real name, said in the first sentence) whom {NPC} truly wants dead, '
                    . 'true to {NPC}\'s own story, and asks {PLAYER} to help kill them some day. Exactly one name, not a list.';
            case 'relationship':
                return '{NPC} shares one honest, personal thought about {PLAYER} or about a companion in the group, '
                    . 'based on what they have been through together. No request.';
            default:
                return '{NPC} remarks on something specific here that catches {NPC}\'s interest and wonders about it aloud.';
        }
    }

    /** $avoid: earlier topics / promises; $dead: named people already dead (only sent with proposals). */
    public static function initiativeText(string $npc, string $player, string $lens, array $avoid, array $dead = []): string
    {
        $text = '(Nobody has spoken for a while. ' . self::lensText($lens)
            . ' 1 to 3 short sentences in {NPC}\'s own voice. Do not mention promises, quests, rewards or game mechanics.'
            . ' Anything proposed must be possible now, in Skyrim or Solstheim: a person or place that is there today, not in another province of Tamriel and not in the past.';
        $clip = static fn(array $list): array => array_values(array_unique(array_filter(array_map(static fn($t) => mb_substr(trim((string)$t), 0, 80), $list))));
        $avoid = $clip($avoid);
        if ($avoid) {
            $text .= ' Not these, already raised or done: ' . implode(' / ', array_map(static fn($t) => '"' . $t . '"', $avoid)) . '.';
        }
        $dead = $clip($dead);
        if ($dead) {
            $text .= ' Already dead: ' . implode(', ', $dead) . '.';
        }
        return strtr($text . ')', ['{NPC}' => $npc, '{PLAYER}' => $player]);
    }

    public static function keptText(string $npc, string $player, string $title, string $location): string
    {
        return strtr("({PLAYER} has brought {NPC} to {$location}, as {PLAYER} once promised: \"{$title}\". "
            . '{NPC} notices it and reacts to the promise being kept, in character, in 1 or 2 short sentences.)', ['{NPC}' => $npc, '{PLAYER}' => $player]);
    }

    public static function killedText(string $npc, string $player, string $title, string $target): string
    {
        return strtr("({$target} is dead. {PLAYER} kept a promise to {NPC}: \"{$title}\". "
            . '{NPC} reacts to it, in character, in 1 or 2 short sentences.)', ['{NPC}' => $npc, '{PLAYER}' => $player]);
    }

    public static function mootText(string $npc, string $player, string $title, string $target): string
    {
        return strtr("({$target} is dead, but not by {PLAYER}'s or the group's hand, so the promise to {NPC} \"{$title}\" can no longer be kept. "
            . '{NPC} reacts to that, in character, in 1 or 2 short sentences.)', ['{NPC}' => $npc, '{PLAYER}' => $player]);
    }

    /** Rough token count (about 4 characters per token). */
    public static function tokens(string $text): int
    {
        return (int)ceil(mb_strlen($text) / 4);
    }

    /** Weight of each lens (0 = never). Proposal lenses are left out when the follower has enough open promises. */
    public function lensWeights(bool $offersAllowed): array
    {
        $weights = [];
        foreach (self::LENSES as $lens) {
            $w = max(0, $this->int('weight_' . $lens));
            if ($w > 0 && ($offersAllowed || !in_array($lens, self::OFFER_LENSES, true))) {
                $weights[$lens] = $w;
            }
        }
        return $weights;
    }

    private function pickLens(bool $offersAllowed): ?string
    {
        $weights = $this->lensWeights($offersAllowed);
        $total = array_sum($weights);
        if ($total <= 0) {
            return null;
        }
        $roll = random_int(1, $total);
        foreach ($weights as $lens => $w) {
            $roll -= $w;
            if ($roll <= 0) {
                return $lens;
            }
        }
        return array_key_last($weights);
    }

    // ---------------------------------------------------------------------------------------
    // Quiet moments: a follower takes the initiative (dialogue.unprompted.decide, kind "idle")
    // ---------------------------------------------------------------------------------------

    /**
     * Called for every CHIM idle moment while the game waits. Returns the payload unchanged to leave it to CHIM,
     * or skipped when a follower speaks instead (a short plugin turn started with game()->startTurn()).
     */
    public function onIdle(UnpromptedDecisionPayload $idle): UnpromptedDecisionPayload
    {
        if ($idle->kind !== 'idle') {
            return $idle;
        }
        $pt = $idle->playthroughId;
        $party = $this->party();
        if (!$party) {
            $this->log('debug', 'Quiet moment: no followers in the party');
            return $idle;
        }
        $now = time();
        $state = $this->state();
        $sinceCombat = $now - (int)$state['last_combat_ts'];
        if ((int)$state['last_combat_ts'] > 0 && $sinceCombat < $this->int('quiet_after_combat_seconds')) {
            $this->log('debug', "Quiet moment: combat {$sinceCombat} s ago, staying quiet");
            return $idle;
        }
        $this->expireOffers($pt);
        $this->lapseOld($pt, $idle->gamets);

        // A follower who joined while the player was already at the promised place: like CHIM (Legacy)'s bored check.
        $here = $this->context->core()->world()->location();
        if ($here !== null && $this->checkArrival($pt, self::locationParts([$here['name'] ?? '', $here['parentName'] ?? '', $here['town'] ?? '',
            $here['hold'] ?? '', $here['holdName'] ?? '']), $idle->gamets) > 0) {
            return $idle->skip('promise_engine');
        }

        // 1) A kept promise whose reaction could not be started yet: the follower reacts now.
        if ($now - (int)$state['last_initiative_ts'] >= 60) {
            foreach ($this->all('SELECT id, npc, npc_id, title, place, target, kind, close_reason, resolved_gamets FROM ' . $this->table('promises')
                . " WHERE playthrough_id = ? AND status IN ('kept', 'impossible') AND close_reason IN ('react_pending', 'react_pending_moot') ORDER BY id", [$pt]) as $p) {
                $stale = $idle->gamets > 0 && (int)$p['resolved_gamets'] > 0 && $idle->gamets - (int)$p['resolved_gamets'] > self::GAMETS_PER_DAY;
                if ($stale) {
                    $this->exec('UPDATE ' . $this->table('promises') . " SET close_reason = '' WHERE id = ?", [(int)$p['id']]);
                    continue;
                }
                if (!isset($party[(int)$p['npc_id']])) {
                    continue; // reacts when back in the party (within a game day)
                }
                if ($this->react($p, $this->reactionText($p), $p['close_reason'] === 'react_pending_moot')) {
                    return $idle->skip('promise_engine');
                }
                return $idle;
            }
        }

        // 2) A new initiative?
        $left = (int)$state['last_initiative_ts'] + $this->int('global_cooldown_minutes') * 60 - $now;
        if ($left > 0) {
            $this->log('debug', "Quiet moment: global cooldown, {$left} s left");
            return $idle;
        }
        $roll = random_int(1, 100);
        if ($roll > $this->int('initiative_chance')) {
            $this->log('debug', "Quiet moment: left to CHIM (roll {$roll} > {$this->int('initiative_chance')}%)");
            return $idle;
        }

        // Followers off cooldown, the one who took the initiative longest ago first.
        $last = [];
        foreach ($this->all('SELECT npc_id, MAX(created_ts) AS t FROM ' . $this->table('initiatives') . ' WHERE playthrough_id = ? GROUP BY npc_id', [$pt]) as $row) {
            $last[(int)$row['npc_id']] = (int)$row['t'];
        }
        $candidates = [];
        foreach ($party as $npcId => $name) {
            $t = $last[$npcId] ?? 0;
            if ($now - $t >= $this->int('npc_cooldown_minutes') * 60) {
                $candidates[$npcId] = $t;
            }
        }
        if (!$candidates) {
            $this->log('debug', 'Quiet moment: every follower is on cooldown');
            return $idle;
        }
        asort($candidates);
        $oldest = reset($candidates);
        $tied = array_keys(array_filter($candidates, static fn($t) => $t === $oldest));
        $npcId = $tied[random_int(0, count($tied) - 1)];
        $npc = $party[$npcId];

        $openCount = (int)($this->one('SELECT COUNT(*) AS c FROM ' . $this->table('promises') . " WHERE playthrough_id = ? AND npc_id = ? AND status IN ('open', 'offered')",
            [$pt, $npcId])['c'] ?? 0);
        $lens = $this->pickLens($openCount < $this->int('max_open_per_npc'));
        if ($lens === null) {
            $this->log('debug', 'Quiet moment: no lens has a weight');
            return $idle;
        }
        [$avoid, $dead] = $this->avoidLists($pt, $npcId, in_array($lens, self::OFFER_LENSES, true));
        $text = self::initiativeText($npc, $this->playerName(), $lens, $avoid, $dead);
        try {
            $turnId = $this->context->game()->startTurn($npcId, $text, ['length' => 'short', 'max_words' => 60]);
        } catch (Throwable $e) {
            $this->log('warn', "Initiative for {$npc} could not start: " . $e->getMessage());
            return $idle;
        }
        $added = self::tokens($text);
        $this->exec('INSERT INTO ' . $this->table('initiatives') . ' (playthrough_id, npc, npc_id, lens, turn_id, created_ts, created_gamets) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$pt, $npc, $npcId, $lens, $turnId, $now, $idle->gamets]);
        $this->setState(['last_initiative_ts' => $now, 'tokens_last_initiative' => $added]);
        $this->increment('initiatives');
        $this->log('info', "Initiative: {$npc} ({$lens}, roll {$roll}, ~{$added} tokens)");
        return $idle->skip('promise_engine');
    }

    /**
     * What the follower should not bring up, capped at AVOID_MAX entries in total.
     * Talk-only lenses get only recent topics; proposals also get open/unique promises and recent deaths.
     */
    private function avoidLists(string $pt, int $npcId, bool $proposal): array
    {
        $avoid = [];
        foreach ($this->all('SELECT title FROM ' . $this->table('promises') . " WHERE playthrough_id = ? AND npc_id = ? AND status IN ('open', 'offered') AND title <> '' ORDER BY id DESC LIMIT 3",
            [$pt, $npcId]) as $p) {
            $avoid[] = $p['title'];
        }
        if ($proposal) {
            // Unique promises already made, and anything the player turned down or cancelled (any follower).
            foreach ($this->all('SELECT title FROM ' . $this->table('promises') . " WHERE playthrough_id = ? AND title <> '' AND "
                . "((is_unique AND status IN ('kept', 'impossible', 'open')) OR status IN ('declined', 'cancelled')) ORDER BY id DESC LIMIT 4", [$pt]) as $p) {
                $avoid[] = $p['title'];
            }
        }
        foreach ($this->all('SELECT spoken FROM ' . $this->table('initiatives') . " WHERE playthrough_id = ? AND npc_id = ? AND spoken <> '' AND NOT rolled_back ORDER BY id DESC LIMIT 2",
            [$pt, $npcId]) as $i) {
            $avoid[] = $i['spoken'];
        }
        $avoid = array_slice(array_values(array_unique($avoid)), 0, self::AVOID_MAX);
        $dead = [];
        $room = self::AVOID_MAX - count($avoid);
        if ($proposal && $room > 0) {
            foreach ($this->all('SELECT victim FROM ' . $this->table('deaths') . " WHERE playthrough_id = ? AND victim <> '' GROUP BY victim ORDER BY MAX(gamets) DESC LIMIT " . $room, [$pt]) as $row) {
                $dead[] = $row['victim'];
            }
        }
        return [$avoid, $dead];
    }

    /** Open promises older than the configured number of game days are quietly forgotten. */
    private function lapseOld(string $pt, int $gamets): void
    {
        $days = $this->int('promise_expiry_days');
        if ($days <= 0 || $gamets <= 0) {
            return;
        }
        $rows = $this->all('UPDATE ' . $this->table('promises') . " SET status = 'lapsed', close_reason = 'too old', resolved_at = CURRENT_TIMESTAMP, resolved_gamets = ? "
            . "WHERE playthrough_id = ? AND status = 'open' AND agreed_gamets > 0 AND agreed_gamets < ? RETURNING npc, title",
            [$gamets, $pt, $gamets - $days * self::GAMETS_PER_DAY]);
        foreach ($rows as $r) {
            $this->log('info', "Promise forgotten (older than {$days} game days): {$r['npc']} - {$r['title']}");
        }
    }

    private function expireOffers(string $pt): void
    {
        $this->exec('UPDATE ' . $this->table('promises') . " SET status = 'expired', resolved_at = CURRENT_TIMESTAMP WHERE playthrough_id = ? AND status = 'offered' AND created_ts < ?",
            [$pt, time() - max(1, $this->int('offer_expiry_minutes')) * 60]);
    }

    /** The instruction for the follower's reaction to a promise closed by arrival or a death. */
    private function reactionText(array $p): string
    {
        $player = $this->playerName();
        if ($p['kind'] !== 'kill') {
            return self::keptText($p['npc'], $player, $p['title'], $p['place']);
        }
        return $p['close_reason'] === 'react_pending_moot'
            ? self::mootText($p['npc'], $player, $p['title'], $p['target'])
            : self::killedText($p['npc'], $player, $p['title'], $p['target']);
    }

    /**
     * Makes the follower react to a closed promise in a short plugin turn. When no turn can start now
     * (no game, over the rate), or the started turn ends unspoken (onTurnCompleted), the promise waits for the
     * next quiet moment (close_reason react_pending). $moot: the kill target died by another hand.
     */
    private function react(array $p, string $text, bool $moot = false): bool
    {
        try {
            $turnId = $this->context->game()->startTurn((int)$p['npc_id'], $text, ['length' => 'short', 'max_words' => 40]);
        } catch (Throwable $e) {
            $this->exec('UPDATE ' . $this->table('promises') . ' SET close_reason = ? WHERE id = ?', [$moot ? 'react_pending_moot' : 'react_pending', (int)$p['id']]);
            $this->log('debug', "Reaction of {$p['npc']} waits for a quiet moment: " . $e->getMessage());
            return false;
        }
        $this->exec('UPDATE ' . $this->table('promises') . ' SET reaction_turn_id = ?, close_reason = ? WHERE id = ?', [$turnId, $moot ? 'died by another hand' : '', (int)$p['id']]);
        $this->setState(['last_initiative_ts' => time()]);
        $this->log('info', "Reaction started: {$p['npc']}");
        return true;
    }

    /**
     * A reaction turn the game cancelled, skipped or let expire (plugin.turn.completed): the promise waits for the
     * next quiet moment again, within one game day. An initiative that ends unspoken is simply not said.
     */
    public function onTurnCompleted(TurnCompletedEvent $done): void
    {
        if ($done->status === TurnCompletedEvent::SPOKEN || $done->turnId === '') {
            return;
        }
        foreach ($this->all('UPDATE ' . $this->table('promises') . " SET reaction_turn_id = '', "
            . "close_reason = CASE WHEN status = 'impossible' THEN 'react_pending_moot' ELSE 'react_pending' END "
            . "WHERE reaction_turn_id = ? AND reaction_text = '' AND status IN ('kept', 'impossible') RETURNING npc, title", [$done->turnId]) as $p) {
            $this->log('debug', "Reaction of {$p['npc']} ended unspoken ({$done->status}" . ($done->reason !== null ? ", {$done->reason}" : '')
                . "), waits for a quiet moment: {$p['title']}");
        }
    }

    private function notify(string $text): void
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) > 160) {
            $text = mb_substr($text, 0, 157) . '...';
        }
        if ($text === '' || !$this->context->game()->notify($text)) {
            $this->log('debug', 'Notification not sent: ' . $text);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Game events: combat as it arrives (game.event.received), then arrival, deaths and the player's
    // answer once stored (game.event.recorded, deferred)
    // ---------------------------------------------------------------------------------------

    /**
     * Starts the "quiet after combat" clock the moment the game sends a combat event. The deferred
     * game.event.recorded can run seconds to minutes later, which would start the clock late.
     */
    public function onEventReceived(GameEventPayload $received): GameEventPayload
    {
        $event = $received->event;
        $type = $event['event_type'] ?? null;
        if (($type === 'npc.action' || $type === 'player.action') && in_array($event['payload']['action'] ?? null, self::COMBAT_ACTIONS, true)) {
            try {
                $this->setState(['last_combat_ts' => time()]);
            } catch (Throwable $e) {
                // Never hold up or refuse a game event.
            }
        }
        return $received;
    }

    public function onEvent(GameEventRecordedEvent $event): void
    {
        $pt = $event->playthroughId;
        if ($event->eventType === 'location') {
            // place is {parent, town, hold}, each {locationId, name} or null (GameEventRecordedEvent).
            $name = static fn (string $key): string => is_array($event->place[$key] ?? null) ? (string)($event->place[$key]['name'] ?? '') : '';
            $this->checkArrival($pt, self::locationParts([(string)($event->payload['name'] ?? ''), $name('parent'), $name('town'),
                (string)($event->payload['hold'] ?? ''), $name('hold')]), $event->gamets);
            return;
        }
        if ($event->eventType === 'npc.action' || $event->eventType === 'player.action') {
            $action = (string)($event->payload['action'] ?? '');
            if ($action === 'killed' || $action === 'died') {
                $this->onDeath($event, $action);
            }
            return;
        }
        if ($event->eventType === 'dialogue' && $this->playerSpoke($event)) {
            $this->onPlayerLine($pt, $event->eventId, (string)($event->payload['text'] ?? ''), $event->gamets);
        }
    }

    private function playerSpoke(GameEventRecordedEvent $event): bool
    {
        foreach ($event->charactersPresent as $c) {
            if (is_array($c) && ($c['player'] ?? false) === true && ($c['role'] ?? null) === 'speaker') {
                return true;
            }
        }
        return false;
    }

    /** Name of the first NPC with one of $roles in an event, '' when none. */
    private function nameWithRole(GameEventRecordedEvent $event, string $role): string
    {
        foreach ($event->charactersPresent as $c) {
            if (is_array($c) && ($c['role'] ?? null) === $role && is_int($c['character_id'] ?? null) && ($c['player'] ?? false) !== true) {
                return (string)($this->context->core()->npcs()->get($c['character_id'])['name'] ?? '');
            }
        }
        return '';
    }

    private function playerHasRole(GameEventRecordedEvent $event, string $role): bool
    {
        foreach ($event->charactersPresent as $c) {
            if (is_array($c) && ($c['player'] ?? false) === true && ($c['role'] ?? null) === $role) {
                return true;
            }
        }
        return false;
    }

    /**
     * A place promise is kept the moment the player is there with that follower in the party.
     * $parts: every name of the current place. Returns how many reaction turns started; a kept promise whose
     * turn could not start waits as react_pending.
     */
    public function checkArrival(string $pt, array $parts, int $gamets): int
    {
        $open = $this->all('SELECT id, npc, npc_id, title, place FROM ' . $this->table('promises')
            . " WHERE playthrough_id = ? AND status = 'open' AND kind <> 'kill' AND place <> '' ORDER BY id", [$pt]);
        if (!$open || !$parts) {
            return 0;
        }
        $seen = implode(', ', $parts);
        if ($seen !== $this->state()['last_location_seen']) {
            $this->setState(['last_location_seen' => mb_substr($seen, 0, 300)]);
            $this->log('info', 'Location: ' . $seen . ' (waiting for: ' . implode(', ', array_unique(array_column($open, 'place'))) . ')');
        }
        $party = $this->party();
        $started = 0;
        foreach ($open as $p) {
            if (!isset($party[(int)$p['npc_id']]) || !self::placeMatchesAny($p['place'], $parts)) {
                continue;
            }
            $changed = $this->exec('UPDATE ' . $this->table('promises') . " SET status = 'kept', resolved_at = CURRENT_TIMESTAMP, resolved_gamets = ? WHERE id = ? AND status = 'open'",
                [$gamets, (int)$p['id']]);
            if ($changed === 0) {
                continue; // another request handled it at the same moment
            }
            $this->increment('kept');
            $this->log('info', "Promise kept: {$p['npc']} - {$p['title']} (at {$seen})");
            if ($this->on('notify_kept')) {
                $this->notify('Promise kept: ' . $p['title']);
            }
            if ($this->react($p, self::keptText($p['npc'], $this->playerName(), $p['title'], $p['place']))) {
                $started++;
            }
        }
        return $started;
    }

    /**
     * A death CHIM recorded: stored once (the event id), then
     * - the promise's follower died: their open promises can no longer be kept (silently);
     * - a "kill" target died by the party's hand: kept; by someone else: can no longer be kept.
     */
    private function onDeath(GameEventRecordedEvent $event, string $action): void
    {
        $pt = $event->playthroughId;
        $parsed = self::deathParse((string)($event->payload['text'] ?? $event->payload['description'] ?? ''));
        $byPlayer = false;
        if ($action === 'killed') {
            $victim = $this->nameWithRole($event, 'target');
            $victim = $victim !== '' ? $victim : trim((string)($event->payload['target_name'] ?? ''));
            $byPlayer = $this->playerHasRole($event, 'actor');
            $killer = $byPlayer ? $this->playerName() : $this->nameWithRole($event, 'actor');
            $killer = $killer !== '' ? $killer : $parsed['killer'];
        } else {
            $victim = $this->nameWithRole($event, 'actor');
            $killer = '';
        }
        $victim = $victim !== '' ? $victim : $parsed['victim'];
        if ($victim === '') {
            return;
        }
        $line = trim((string)($event->payload['text'] ?? '')) ?: ($killer !== '' ? "{$killer} killed {$victim}" : "{$victim} died");
        $party = $this->party();
        // The death row (the "already handled" marker), the promises it closes and the counters are written in one
        // transaction: when a statement fails, nothing is kept and the retried delivery does the whole job.
        $closed = $this->context->database()->transactional(function () use ($event, $pt, $victim, $killer, $byPlayer, $line, $party): ?array {
            $stored = $this->exec('INSERT INTO ' . $this->table('deaths') . ' (event_id, playthrough_id, gamets, victim, killer, by_player, line) VALUES (?, ?, ?, ?, ?, '
                . ($byPlayer ? 'TRUE' : 'FALSE') . ', ?) ON CONFLICT (event_id) DO NOTHING',
                [$event->eventId, $pt, $event->gamets, mb_substr($victim, 0, 200), mb_substr($killer, 0, 200), mb_substr($line, 0, 500)]);
            if ($stored === 0) {
                return null; // a second delivery of the same event
            }
            $closed = [];
            foreach ($this->all('SELECT id, npc, npc_id, title, kind, target, agreed_gamets, close_reason FROM ' . $this->table('promises')
                . " WHERE playthrough_id = ? AND status = 'open' AND agreed_gamets <= ? ORDER BY id", [$pt, $event->gamets]) as $p) {
                if (self::nameIn($p['npc'], $victim)) {
                    $this->exec('UPDATE ' . $this->table('promises') . " SET status = 'impossible', close_reason = 'follower died', resolved_at = CURRENT_TIMESTAMP, resolved_gamets = ? WHERE id = ?",
                        [$event->gamets, (int)$p['id']]);
                    $closed[] = [$p, null];
                    continue;
                }
                if ($p['kind'] !== 'kill' || trim($p['target']) === '' || !self::nameIn($p['target'], $victim)) {
                    continue;
                }
                $kept = $byPlayer || self::nameIn($p['npc'], $killer);
                foreach ($party as $member) {
                    $kept = $kept || self::nameIn($member, $killer);
                }
                $this->exec('UPDATE ' . $this->table('promises') . ' SET status = ?, close_reason = ?, resolved_at = CURRENT_TIMESTAMP, resolved_gamets = ? WHERE id = ?',
                    [$kept ? 'kept' : 'impossible', $kept ? '' : 'died by another hand', $event->gamets, (int)$p['id']]);
                $this->increment($kept ? 'kept' : 'moot');
                $closed[] = [$p, $kept];
            }
            return $closed;
        });
        // Log, notices and reactions only after the commit: they are not undone by a rollback.
        foreach ($closed ?? [] as [$p, $kept]) {
            if ($kept === null) {
                $this->log('info', "Promise closed, {$p['npc']} died: {$p['title']}");
                continue;
            }
            $this->log('info', ($kept ? 'Promise kept' : 'Promise can no longer be kept') . ": {$p['npc']} - {$p['title']} ({$line})");
            if ($this->on('notify_kept')) {
                $this->notify(($kept ? 'Promise kept: ' : 'Promise can no longer be kept: ') . $p['title']);
            }
            if (isset($party[(int)$p['npc_id']])) {
                $player = $this->playerName();
                $this->react($p, $kept ? self::killedText($p['npc'], $player, $p['title'], $p['target']) : self::mootText($p['npc'], $player, $p['title'], $p['target']), !$kept);
            }
        }
    }

    // ---------------------------------------------------------------------------------------
    // What was said (dialogue.reply.completed, deferred): an initiative becomes an offer, a reaction is stored
    // ---------------------------------------------------------------------------------------

    public function onReplyCompleted(DialogueReplyCompletedEvent $reply): void
    {
        if ($reply->turnId === null || $reply->turnId === '') {
            return;
        }
        $spoken = trim($reply->text);
        $this->exec('UPDATE ' . $this->table('promises') . " SET reaction_text = ? WHERE reaction_turn_id = ? AND reaction_text = ''",
            [mb_substr($spoken, 0, 2000), $reply->turnId]);
        if ($spoken === '') {
            return;
        }
        // The first delivery stores what was said; a second one finds it stored and stops.
        $initiative = $this->one('UPDATE ' . $this->table('initiatives') . " SET spoken = ? WHERE turn_id = ? AND spoken = '' RETURNING id, playthrough_id, npc, npc_id, lens, created_gamets",
            [mb_substr($spoken, 0, 2000), $reply->turnId]);
        if (!$initiative || !in_array($initiative['lens'], self::OFFER_LENSES, true)) {
            return;
        }
        $pt = (string)$initiative['playthrough_id'];
        // A newer proposal replaces an unanswered one.
        $this->exec('UPDATE ' . $this->table('promises') . " SET status = 'expired', resolved_at = CURRENT_TIMESTAMP WHERE playthrough_id = ? AND status = 'offered'", [$pt]);
        $this->exec('INSERT INTO ' . $this->table('promises') . ' (playthrough_id, npc, npc_id, initiative_id, status, lens, offer_text, created_ts, created_gamets) '
            . "VALUES (?, ?, ?, ?, 'offered', ?, ?, ?, ?)",
            [$pt, $initiative['npc'], (int)$initiative['npc_id'], (int)$initiative['id'], $initiative['lens'], mb_substr($spoken, 0, 2000), time(), (int)$initiative['created_gamets']]);
        $this->increment('offers');
        $this->log('info', "Offer waiting for the player's answer: {$initiative['npc']}: " . mb_substr($spoken, 0, 160));
    }

    // ---------------------------------------------------------------------------------------
    // The player's answer to a proposal (one short LLM call, keyword fallback)
    // ---------------------------------------------------------------------------------------

    /** After the player spoke: did they agree to the pending offer? */
    public function onPlayerLine(string $pt, int $eventId, string $text, int $gamets): ?string
    {
        $this->expireOffers($pt);
        $offer = $this->one('SELECT * FROM ' . $this->table('promises') . " WHERE playthrough_id = ? AND status = 'offered' ORDER BY id DESC LIMIT 1", [$pt]);
        $answer = trim(preg_replace('/\s+/u', ' ', preg_replace('/\((?:Context|Talking to|talking to)[^)]*\)/u', '', $text)));
        if (!$offer || $answer === '') {
            return null;
        }
        // Each player line is checked once, even when the event is delivered twice (answerOnce() writes the marker).
        if ((int)$offer['answer_event_id'] >= $eventId) {
            return null;
        }
        $result = $this->classify($offer['npc'], $this->playerName(), $offer['offer_text'], $answer);
        $decision = $result['decision'] ?? 'unclear';
        $source = $result['source'] ?? 'llm';

        if ($decision === 'agreed') {
            $title = trim((string)($result['title'] ?? ''));
            if ($title === '') {
                $title = self::fallbackTitle($offer['offer_text']);
            }
            $kind = in_array($result['kind'] ?? '', self::KINDS, true) ? $result['kind'] : 'free';
            $place = trim((string)($result['place'] ?? ''));
            $target = trim((string)($result['target'] ?? ''));
            if ($kind === 'kill' && $target === '') {
                $kind = 'free';
            }
            if ($kind === 'free' && $place !== '') {
                $kind = 'place';
            }
            if ($kind === 'place' && $place === '') {
                $kind = 'free';
            }
            $unique = $kind === 'kill' ? true : !empty($result['unique']);
            $subject = self::subject($kind, $target, $place, $title);
            $status = 'open';
            $reason = '';
            $targetNpc = $kind === 'kill' ? $this->context->core()->npcs()->byName($target) : null;
            if (($result['in_skyrim'] ?? true) === false) {
                $status = 'impossible';
                $reason = 'outside Skyrim';
            } elseif ($kind === 'kill' && ($this->isDead($pt, $target) || ($targetNpc['isDead'] ?? false) === true)) {
                $status = 'impossible';
                $reason = 'already dead';
            } else {
                $same = $unique
                    ? $this->one('SELECT id FROM ' . $this->table('promises') . " WHERE playthrough_id = ? AND subject = ? AND id <> ? AND status IN ('open', 'kept', 'impossible') LIMIT 1",
                        [$pt, $subject, (int)$offer['id']])
                    : $this->one('SELECT id FROM ' . $this->table('promises') . " WHERE playthrough_id = ? AND subject = ? AND id <> ? AND status = 'open' AND npc_id = ? LIMIT 1",
                        [$pt, $subject, (int)$offer['id'], (int)$offer['npc_id']]);
                if ($same) {
                    $status = 'cancelled';
                    $reason = 'duplicate of #' . $same['id'];
                }
            }
            if ($status === 'open' && ($targetNpc['isEssential'] ?? false) === true) {
                $reason = 'essential now (cannot die until the game allows it)';
            }
            $written = $this->answerOnce($offer, $eventId, function () use ($status, $title, $place, $target, $kind, $unique, $subject, $reason, $answer, $gamets, $offer): void {
                $this->exec('UPDATE ' . $this->table('promises') . ' SET status = ?, title = ?, place = ?, target = ?, kind = ?, is_unique = ' . ($unique ? 'TRUE' : 'FALSE')
                    . ', subject = ?, close_reason = ?, player_answer = ?, agreed_at = CURRENT_TIMESTAMP, agreed_gamets = ?, resolved_at = ' . ($status === 'open' ? 'NULL' : 'CURRENT_TIMESTAMP')
                    . ' WHERE id = ?',
                    [$status, mb_substr($title, 0, 200), mb_substr($place, 0, 200), mb_substr($target, 0, 200), $kind, mb_substr($subject, 0, 300),
                        $reason, mb_substr($answer, 0, 1000), $gamets, (int)$offer['id']]);
                if ($status === 'open') {
                    $this->increment('agreed');
                }
            });
            if (!$written) {
                return null;
            }
            if ($status !== 'open') {
                $this->log('info', "Agreed, but not stored as a promise ({$reason}): {$offer['npc']} - {$title}");
                return $status;
            }
            $this->log('info', "Promise made ({$source}, {$kind}" . ($unique ? ', unique' : '') . "): {$offer['npc']} - {$title}"
                . ($kind === 'kill' ? " (target {$target})" : ($place !== '' ? " @ {$place}" : '')));
            if ($this->on('notify_remember')) {
                $this->notify($offer['npc'] . ' will remember this.');
            }
            return 'agreed';
        }
        if ($decision === 'declined') {
            // Keep what was proposed, so it is not proposed again soon.
            $dKind = in_array($result['kind'] ?? '', self::KINDS, true) ? $result['kind'] : 'free';
            $dTitle = mb_substr(trim((string)($result['title'] ?? '')), 0, 200);
            $dTarget = mb_substr(trim((string)($result['target'] ?? '')), 0, 200);
            $dPlace = mb_substr(trim((string)($result['place'] ?? '')), 0, 200);
            $written = $this->answerOnce($offer, $eventId, function () use ($answer, $dTitle, $dKind, $dTarget, $dPlace, $offer): void {
                $this->exec('UPDATE ' . $this->table('promises') . " SET status = 'declined', player_answer = ?, title = ?, kind = ?, target = ?, place = ?, subject = ?, "
                    . 'resolved_at = CURRENT_TIMESTAMP WHERE id = ?',
                    [mb_substr($answer, 0, 1000), $dTitle, $dKind, $dTarget, $dPlace, $dTitle !== '' ? self::subject($dKind, $dTarget, $dPlace, $dTitle) : '', (int)$offer['id']]);
                $this->increment('declined');
            });
            if (!$written) {
                return null;
            }
            $this->log('info', "Offer declined ({$source}): {$offer['npc']}");
            return 'declined';
        }
        $tries = (int)$offer['tries'] + 1;
        $written = $this->answerOnce($offer, $eventId, function () use ($tries, $offer): void {
            $this->exec('UPDATE ' . $this->table('promises') . ' SET tries = ?' . ($tries >= 2 ? ", status = 'expired', resolved_at = CURRENT_TIMESTAMP" : '') . ' WHERE id = ?',
                [$tries, (int)$offer['id']]);
        });
        if (!$written) {
            return null;
        }
        $this->log('debug', "Answer unclear ({$source}, try {$tries}): " . mb_substr($answer, 0, 120));
        return 'unclear';
    }

    /**
     * Writes the player's line as answered ($eventId) together with $write, in one transaction: a run that fails
     * keeps nothing, so the retried delivery checks the line again. False when another delivery already did.
     */
    private function answerOnce(array $offer, int $eventId, callable $write): bool
    {
        return $this->context->database()->transactional(function () use ($offer, $eventId, $write): bool {
            if ($this->exec('UPDATE ' . $this->table('promises') . ' SET answer_event_id = ? WHERE id = ? AND answer_event_id < ?', [$eventId, (int)$offer['id'], $eventId]) === 0) {
                return false;
            }
            $write();
            return true;
        });
    }

    /** Did someone named $target die in this playthrough (a death CHIM recorded)? */
    private function isDead(string $pt, string $target): bool
    {
        if (trim($target) === '') {
            return false;
        }
        foreach ($this->all('SELECT victim FROM ' . $this->table('deaths') . " WHERE playthrough_id = ? AND victim <> '' ORDER BY gamets DESC LIMIT 500", [$pt]) as $row) {
            if (self::nameIn($target, $row['victim'])) {
                return true;
            }
        }
        return false;
    }

    public static function fallbackTitle(string $offer): string
    {
        // The first sentence that says something (skip "Hey, Martin." and the like).
        foreach (preg_split('/(?<=[.!?])\s+/u', trim($offer)) as $sentence) {
            $sentence = trim($sentence);
            if (count(preg_split('/\s+/u', $sentence)) >= 5) {
                return mb_strlen($sentence) > 80 ? mb_substr($sentence, 0, 77) . '...' : $sentence;
            }
        }
        return mb_substr(trim($offer) !== '' ? trim($offer) : 'Promise', 0, 80);
    }

    public static function classifierMessages(string $npc, string $player, string $offer, string $answer): array
    {
        $offer = mb_strlen($offer) > 500 ? mb_substr($offer, 0, 500) . '...' : $offer;
        $user = "{$npc} suggested: \"{$offer}\"\n{$player} answered: \"{$answer}\"\n"
            . "Did {$player} agree to do it later? Fill in title, kind, target and place even if {$player} declined.\n"
            . 'Return JSON only: {"decision":"agreed|declined|unclear","title":"...","kind":"place|kill|free","target":"...","place":"...","unique":true,"in_skyrim":true}' . "\n"
            . "title: what {$player} promised, at most 8 words, starting with a verb and naming who or where, e.g. \"Kill Ondolemar for {$npc}\" or \"Share a drink with {$npc} at the Bee and Barb\".\n"
            . "kind: kill = a named person or creature must die; place = something to do at one named Skyrim location; free = anything else.\n"
            . 'target: for kill, the exact name of who must die, else "". place: the named location as Skyrim names it, else "".' . "\n"
            . 'unique: true if it can only happen once (a killing, a first visit to a special place), false if it can be repeated (a drink, training).' . "\n"
            . 'in_skyrim: false if the person or place is outside Skyrim and Solstheim (another province of Tamriel) or no longer exists.';
        return [
            ['role' => 'system', 'content' => 'You read a short exchange from a Skyrim roleplay and decide whether a plan was agreed. Answer with JSON only.'],
            ['role' => 'user', 'content' => $user],
        ];
    }

    public static function parseClassification(string $raw): ?array
    {
        if (!preg_match('/\{.*\}/su', $raw, $m)) {
            return null;
        }
        $data = json_decode($m[0], true);
        if (!is_array($data)) {
            return null;
        }
        $decision = strtolower(trim((string)($data['decision'] ?? '')));
        if (!in_array($decision, ['agreed', 'declined', 'unclear'], true)) {
            return null;
        }
        return [
            'decision' => $decision,
            'title' => trim((string)($data['title'] ?? '')),
            'place' => trim((string)($data['place'] ?? '')),
            'kind' => strtolower(trim((string)($data['kind'] ?? 'free'))),
            'target' => trim((string)($data['target'] ?? '')),
            'unique' => filter_var($data['unique'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'in_skyrim' => filter_var($data['in_skyrim'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** Used when no LLM answer could be read. English keywords only. */
    public static function keywordDecision(string $answer): string
    {
        $a = ' ' . mb_strtolower($answer) . ' ';
        if (preg_match("/\b(no|nope|never|not now|not interested|maybe later|don't think so|i can't|i won't)\b/u", $a)) {
            return 'declined';
        }
        if (preg_match("/\b(yes|yeah|yep|sure|of course|okay|ok|deal|gladly|i promise|agreed|why not|let's|lets do|sounds good|count me in|i'd like that|i would like that)\b/u", $a)) {
            return 'agreed';
        }
        return 'unclear';
    }

    private function classify(string $npc, string $player, string $offer, string $answer): array
    {
        $messages = self::classifierMessages($npc, $player, $offer, $answer);
        $this->setState(['tokens_last_check' => self::tokens(implode("\n", array_column($messages, 'content')))]);
        $raw = '';
        try {
            $raw = $this->context->llm()->chat($messages, 'check_connector', ['max_tokens' => 300, 'json' => true]);
        } catch (Throwable $e) {
            $this->log('warn', 'Agreement check failed: ' . $e->getMessage());
        }
        $parsed = self::parseClassification($raw);
        if ($parsed) {
            return $parsed + ['source' => 'llm'];
        }
        if ($raw !== '') {
            $this->log('warn', 'Agreement check returned no JSON: ' . mb_substr($raw, 0, 200));
        }
        // Without an LLM answer only a clear "yes" counts; anything else waits for the next line.
        $decision = self::keywordDecision($answer) === 'agreed' ? 'agreed' : 'unclear';
        return ['decision' => $decision, 'title' => '', 'place' => '', 'kind' => 'free', 'target' => '', 'unique' => false, 'source' => 'keywords'];
    }

    // ---------------------------------------------------------------------------------------
    // Saves: CHIM forgets everything after the loaded moment, so do promises (save.loaded)
    // ---------------------------------------------------------------------------------------

    /**
     * Promises made after the loaded moment are deleted, promises kept after it are open again,
     * initiatives from then on are hidden and deaths from then on are forgotten.
     * "After" is gamets > the save's, as CHIM itself discards (core_context_event and the rest): what happened at
     * exactly the save's game time is in the save. CHIM (Legacy) used >= with its own rollback.
     */
    public function onSaveLoaded(SaveEvent $save): int
    {
        if ($save->gamets <= 0) {
            return 0;
        }
        $pt = $save->playthroughId;
        $g = $save->gamets;
        $changed = $this->exec('DELETE FROM ' . $this->table('promises') . ' WHERE playthrough_id = ? AND GREATEST(agreed_gamets, created_gamets) > ?', [$pt, $g]);
        $changed += $this->exec('UPDATE ' . $this->table('promises') . " SET status = 'open', reaction_text = '', reaction_turn_id = '', close_reason = '', resolved_at = NULL, resolved_gamets = 0 "
            . "WHERE playthrough_id = ? AND status IN ('kept', 'impossible', 'lapsed') AND resolved_gamets > ?", [$pt, $g]);
        // Hidden, not deleted: the follower forgot saying it, but turn-taking between followers stays fair.
        $changed += $this->exec('UPDATE ' . $this->table('initiatives') . ' SET rolled_back = TRUE WHERE playthrough_id = ? AND created_gamets > ? AND NOT rolled_back', [$pt, $g]);
        $this->exec('DELETE FROM ' . $this->table('deaths') . ' WHERE playthrough_id = ? AND gamets > ?', [$pt, $g]);
        if ($changed > 0) {
            $this->log('info', "Save loaded: forgot {$changed} promise/initiative row(s) from game time {$g} on");
        }
        return $changed;
    }

    /** A deleted playthrough takes its promises, initiatives and deaths with it. */
    public function forgetPlaythrough(string $pt): void
    {
        foreach (['promises', 'initiatives', 'deaths'] as $name) {
            $this->exec('DELETE FROM ' . $this->table($name) . ' WHERE playthrough_id = ?', [$pt]);
        }
        $this->log('info', 'Playthrough deleted: its promises were removed');
    }

    // ---------------------------------------------------------------------------------------
    // Plugin page helpers
    // ---------------------------------------------------------------------------------------

    /** Playthroughs that have rows, plus the active one: [id => ['id', 'active']]. */
    public function playthroughs(): array
    {
        $active = (string)($this->context->core()->playthrough()['id'] ?? '');
        $list = [];
        if ($active !== '') {
            $list[$active] = ['id' => $active, 'active' => true];
        }
        foreach ($this->all('SELECT playthrough_id FROM ' . $this->table('promises') . ' GROUP BY playthrough_id UNION SELECT playthrough_id FROM ' . $this->table('initiatives') . ' GROUP BY playthrough_id') as $row) {
            $id = (string)$row['playthrough_id'];
            $list[$id] = $list[$id] ?? ['id' => $id, 'active' => false];
        }
        return $list;
    }

    public function promises(string $pt, ?int $npcId = null): array
    {
        return $this->all('SELECT * FROM ' . $this->table('promises') . ' WHERE playthrough_id = ?' . ($npcId !== null ? ' AND npc_id = ' . $npcId : '') . ' ORDER BY '
            . "CASE status WHEN 'open' THEN 0 WHEN 'offered' THEN 1 WHEN 'kept' THEN 2 ELSE 3 END, id DESC LIMIT 300", [$pt]);
    }

    public function recentInitiatives(string $pt, int $limit = 30): array
    {
        return $this->all('SELECT * FROM ' . $this->table('initiatives') . ' WHERE playthrough_id = ? AND NOT rolled_back ORDER BY id DESC LIMIT ' . max(1, min($limit, 200)), [$pt]);
    }

    public function logRows(int $limit = 200): array
    {
        return $this->all('SELECT id, created_at, level, message FROM ' . $this->table('log') . ' ORDER BY id DESC LIMIT ' . max(1, min($limit, 1000)));
    }

    /** Changes one promise from the plugin page; returns the message to show. */
    public function editPromise(string $action, int $id, array $post): string
    {
        $row = $this->one('SELECT npc, title, kind, target FROM ' . $this->table('promises') . ' WHERE id = ?', [$id]);
        if (!$row) {
            return 'That promise no longer exists.';
        }
        $this->log('info', 'Plugin page: ' . str_replace('_', ' ', $action) . " #{$id} ({$row['npc']} - {$row['title']}), by hand");
        $t = $this->table('promises');
        switch ($action) {
            case 'mark_kept':
                $this->exec("UPDATE {$t} SET status = 'kept', resolved_at = CURRENT_TIMESTAMP WHERE id = ?", [$id]);
                return 'Promise marked as kept (no reaction in game).';
            case 'reopen':
                $this->exec("UPDATE {$t} SET status = 'open', resolved_at = NULL WHERE id = ?", [$id]);
                return 'Promise opened again.';
            case 'cancel':
                $this->exec("UPDATE {$t} SET status = 'cancelled', resolved_at = CURRENT_TIMESTAMP WHERE id = ?", [$id]);
                return 'Promise cancelled.';
            case 'delete':
                $this->exec("DELETE FROM {$t} WHERE id = ?", [$id]);
                return 'Promise deleted.';
            case 'edit':
                $title = mb_substr(trim((string)($post['title'] ?? '')), 0, 200);
                $place = mb_substr(trim((string)($post['place'] ?? '')), 0, 200);
                $target = $row['kind'] === 'kill' ? mb_substr(trim((string)($post['target'] ?? '')), 0, 200) : (string)$row['target'];
                $kind = $row['kind'] === 'kill' ? 'kill' : ($place !== '' ? 'place' : 'free');
                $this->exec("UPDATE {$t} SET title = ?, place = ?, target = ?, kind = ?, subject = ? WHERE id = ?",
                    [$title, $place, $target, $kind, self::subject($kind, $target, $place, $title), $id]);
                return 'Promise updated.';
        }
        return '';
    }

    public function resetCooldowns(): void
    {
        $this->setState(['last_initiative_ts' => 0]);
        $this->exec('UPDATE ' . $this->table('initiatives') . ' SET created_ts = 0');
    }

    public function clearLog(): void
    {
        $this->exec('DELETE FROM ' . $this->table('log'));
    }

    public function diagnosticReport(): string
    {
        $pt = (string)($this->context->core()->playthrough()['id'] ?? '');
        $out = [$this->context->id() . ' ' . $this->context->version() . ' diagnostics, ' . gmdate('Y-m-d H:i:s') . ' UTC', ''];
        $out[] = 'Current playthrough: ' . ($pt !== '' ? $pt : 'none (no save loaded)');
        $party = $this->party();
        $out[] = 'Party: ' . implode(', ', $party);
        $out[] = 'Turn order (last initiative per follower, real time):';
        foreach ($party as $npcId => $npc) {
            $t = (int)($this->one('SELECT MAX(created_ts) AS t FROM ' . $this->table('initiatives') . ' WHERE playthrough_id = ? AND npc_id = ?', [$pt, $npcId])['t'] ?? 0);
            $out[] = '  ' . $npc . ': ' . ($t > 0 ? gmdate('Y-m-d H:i:s', $t) . ' UTC' : 'never');
        }
        $out[] = '';
        $out[] = 'Settings:';
        foreach (['initiative_chance', 'global_cooldown_minutes', 'npc_cooldown_minutes', 'quiet_after_combat_seconds', 'weight_aspiration', 'weight_activity',
            'weight_grudge', 'weight_relationship', 'weight_curiosity', 'offer_expiry_minutes', 'promise_expiry_days', 'max_open_per_npc', 'check_connector',
            'notify_remember', 'notify_kept', 'debug'] as $key) {
            $out[] = "  {$key} = " . json_encode($this->context->setting($key));
        }
        foreach ($this->state() + $this->stats() as $key => $value) {
            $out[] = "  {$key} = {$value}";
        }
        $out[] = '';
        $out[] = 'Promises in this playthrough:';
        foreach ($pt !== '' ? $this->promises($pt) : [] as $p) {
            $out[] = "  #{$p['id']} {$p['status']} {$p['kind']}" . (self::truthy($p['is_unique']) ? ' unique' : '') . " {$p['npc']}: {$p['title']}"
                . ($p['target'] !== '' ? " [target {$p['target']}]" : '') . ($p['place'] !== '' ? " @ {$p['place']}" : '') . ($p['close_reason'] !== '' ? " ({$p['close_reason']})" : '');
        }
        $out[] = '';
        $out[] = 'Recent initiatives (what the follower said):';
        foreach ($pt !== '' ? $this->recentInitiatives($pt, 15) : [] as $i) {
            $out[] = "  {$i['created_at']} {$i['npc']} ({$i['lens']}): " . ($i['spoken'] !== '' ? mb_substr($i['spoken'], 0, 300) : '(no reply recorded)');
        }
        $out[] = '';
        $out[] = 'Log (newest first):';
        foreach ($this->logRows(300) as $row) {
            $out[] = "  {$row['created_at']} [{$row['level']}] {$row['message']}";
        }
        return implode("\n", $out) . "\n";
    }
}
