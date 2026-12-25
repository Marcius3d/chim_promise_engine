<?php
/**
 * CHIM - Promise Engine for CHIM: the Promises tab in CHIM's NPC editor. Lists this NPC's promises in the active
 * playthrough; changes are made on the plugin page. chim passes the NPC as ?character_id=<id>.
 */
declare(strict_types=1);

use ChimPromiseEngine\PromiseEngine;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

$h = static fn ($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$id = (int)($web->request->getQueryParams()['character_id'] ?? 0);
$npc = $id > 0 ? $context->core()->npcs()->get($id) : null;
$pt = (string)($context->core()->playthrough()['id'] ?? '');
if ($npc === null) {
    echo '<p class="cpe-muted">No such NPC.</p>';
    return;
}
$promises = $pt !== '' ? (new PromiseEngine($context))->promises($pt, $id) : [];
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<div class="cpe">
  <?php if ($pt === ''): ?>
    <p class="cpe-muted">Load a save to see <?= $h($npc['name']) ?>'s promises.</p>
  <?php elseif (!$promises): ?>
    <p class="cpe-muted"><?= $h($npc['name']) ?> has no promises in this playthrough yet.</p>
  <?php else: ?>
  <table>
    <tr><th>Status</th><th>Promise</th><th>Place / Target</th><th>Made</th></tr>
    <?php foreach ($promises as $p): ?>
    <tr>
      <td class="cpe-st-<?= $h($p['status']) ?>"><?= $h(PromiseEngine::STATUSES[$p['status']] ?? $p['status']) ?></td>
      <td><?= $p['title'] !== '' ? $h($p['title']) : '<span class="cpe-muted">–</span>' ?>
        <?php if ($p['reaction_text'] !== ''): ?><div class="cpe-quote">“<?= $h(mb_substr($p['reaction_text'], 0, 240)) ?>”</div><?php endif; ?></td>
      <td><?= $p['kind'] === 'kill' ? 'Target: ' . $h($p['target']) : ($p['place'] !== '' ? $h($p['place']) : '<span class="cpe-muted">none</span>') ?></td>
      <td><?= $h(substr((string)$p['created_at'], 0, 16)) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
  <p class="cpe-hint">Change or close promises on the Promise Engine page (Server Plugins).</p>
</div>
