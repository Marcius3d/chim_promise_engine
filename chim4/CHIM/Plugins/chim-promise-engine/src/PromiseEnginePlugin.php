<?php
/**
 * CHIM - Promise Engine for CHIM: the entry class. It only attaches handlers; PromiseEngine does the work.
 *
 * Where the CHIM (Legacy) hooks went:
 * - preprocessing.php "bored"            -> dialogue.unprompted.decide (kind idle): skip CHIM's idle line, start a short turn
 * - preprocessing.php location / death  -> game.event.recorded (location, npc.action / player.action killed or died)
 * - eventlog combat rows (quiet after combat) -> game.event.received (combat npc.action / player.action, as it arrives)
 * - postrequest.php after the follower  -> dialogue.reply.completed (the turn id of the initiative or reaction)
 * - (no CHIM (Legacy) hook)              -> plugin.turn.completed: a reaction turn that ended unspoken waits for the next quiet moment again
 * - postrequest.php after the player    -> game.event.recorded (dialogue, the player as speaker)
 * - preprocessing.php init / playerdied -> save.loaded
 * - index.php plugin page               -> manifest settings + web/index.php + web/npc.php (NPC editor tab)
 */
declare(strict_types=1);

namespace ChimPromiseEngine;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\GameEventPayload;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\Payload\TurnCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\UnpromptedDecisionPayload;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;

final class PromiseEnginePlugin implements PluginInterface
{
    public function register(PluginRegistrar $registrar): void
    {
        $engine = new PromiseEngine($registrar->context());
        $context = $registrar->context();

        $registrar->filter(Hooks::DIALOGUE_UNPROMPTED_DECIDE, fn (UnpromptedDecisionPayload $idle): UnpromptedDecisionPayload => $engine->onIdle($idle));
        $registrar->filter(Hooks::GAME_EVENT_RECEIVED, fn (GameEventPayload $received): GameEventPayload => $engine->onEventReceived($received));
        $registrar->on(Hooks::GAME_EVENT_RECORDED, fn (GameEventRecordedEvent $event) => $engine->onEvent($event));
        $registrar->on(Hooks::DIALOGUE_REPLY_COMPLETED, fn (DialogueReplyCompletedEvent $reply) => $engine->onReplyCompleted($reply));
        $registrar->on(Hooks::PLUGIN_TURN_COMPLETED, fn (TurnCompletedEvent $done) => $engine->onTurnCompleted($done));
        $registrar->on(Hooks::SAVE_LOADED, fn (SaveEvent $save) => $engine->onSaveLoaded($save));
        $registrar->on(Hooks::PLAYTHROUGH_DELETED, fn (PlaythroughDeletedEvent $deleted) => $engine->forgetPlaythrough($deleted->playthroughId));

        // GET /api/v1/plugin/chim-promise-engine/promises: the promises of the active playthrough.
        $registrar->route('GET', 'promises', static function (PluginRoute $route) use ($engine, $context): ApiResponse {
            $pt = (string)($context->core()->playthrough()['id'] ?? '');
            return new ApiResponse(200, ['playthrough_id' => $pt, 'promises' => $pt !== '' ? $engine->promises($pt) : []]);
        });
    }
}
