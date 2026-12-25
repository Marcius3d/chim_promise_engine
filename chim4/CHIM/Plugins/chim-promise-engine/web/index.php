<?php
/**
 * CHIM - Promise Engine for CHIM: the plugin page (Server Plugins -> CHIM - Promise Engine -> Open).
 *
 * Port of the CHIM (Legacy) index.php without its settings form: CHIM draws the manifest settings on Server Plugins
 * and in the in-game Plugins window. chim runs this file with $web (PluginWebRequest) and $context, inside its page
 * shell. ?download=1 answers the diagnostic file as plain text instead. The page's forms are sent as JSON with
 * X-Chim-Request: chim-promise-engine, and the page checks that marker and the browser's Origin (or Referer) against
 * the address the request came to. So they work from any machine that reaches the server, and no other web site
 * can send them. The check is the page's own: CHIM's plugin API has no helper for it.
 */
declare(strict_types=1);

use ChimPromiseEngine\PromiseEngine;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

$engine = new PromiseEngine($context);
$h = static fn ($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$query = $web->request->getQueryParams();

if (($query['download'] ?? '') === '1') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="promise-engine-diagnostics-' . gmdate('Ymd-His') . '.txt"');
    echo $engine->diagnosticReport();
    return;
}

/**
 * True when a POST carries this page's X-Chim-Request marker and a JSON body, and its Origin (or else Referer) is the
 * scheme, host and port the request came to. Works from any LAN address; it only stops other web sites.
 */
$sameOrigin = static function (array $server): bool {
    if (($server['HTTP_X_CHIM_REQUEST'] ?? null) !== 'chim-promise-engine'
        || strtolower(trim(explode(';', (string)($server['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
        return false;
    }
    $site = $server['HTTP_SEC_FETCH_SITE'] ?? null;
    if ($site !== null && $site !== 'same-origin') {
        return false;
    }
    $originOf = static function (string $url): ?string {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        return $scheme . '://' . $host . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    };
    $host = $server['HTTP_HOST'] ?? null;
    if (!is_string($host) || $host === '' || preg_match('/[\s\/\\\\?#@]/', $host) === 1) {
        return false;
    }
    $https = strtolower((string)($server['HTTPS'] ?? ''));
    $expected = $originOf(($https !== '' && $https !== 'off' ? 'https' : 'http') . '://' . $host);
    $from = $server['HTTP_ORIGIN'] ?? $server['HTTP_REFERER'] ?? null;
    return $expected !== null && is_string($from) && $originOf($from) === $expected;
};

if ($web->method() === 'POST') {
    // A form of this page only (the script at the end sends it): JSON answer {message} or {error}, never framed.
    $post = json_decode((string)$web->request->getBody(), true);
    header('Content-Type: application/json; charset=utf-8');
    if (!is_array($post) || !$sameOrigin($web->request->getServerParams())) {
        http_response_code(403);
        echo json_encode(['error' => 'This form can only be sent from this page.']);
        return;
    }
    $action = (string)($post['action'] ?? '');
    $message = '';
    if ($action === 'reset_cooldown') {
        $engine->resetCooldowns();
        $message = 'Cooldowns reset. The next quiet moment can be used right away.';
    } elseif ($action === 'clear_log') {
        $engine->clearLog();
        $message = 'Diagnostics log cleared.';
    } elseif (in_array($action, ['mark_kept', 'reopen', 'cancel', 'delete', 'edit'], true)) {
        $message = $engine->editPromise($action, (int)($post['id'] ?? 0), $post);
    }
    echo json_encode(['message' => $message]);
    return;
}

$playthroughs = $engine->playthroughs();
$current = (string)($context->core()->playthrough()['id'] ?? '');
$selected = (string)($query['pt'] ?? '');
if (!isset($playthroughs[$selected])) {
    $selected = $current !== '' ? $current : (string)(array_key_first($playthroughs) ?? '');
}
$showCompleted = ($query['completed'] ?? '') === '1';
$showFailed = ($query['failed'] ?? '') === '1';
// Server Plugins -> Open frames the page with chim_embed=1; links of the page keep it, so no second set of menus appears.
$embed = ($query['chim_embed'] ?? '') === '1';
$allPromises = $selected !== '' ? $engine->promises($selected) : [];
$promises = array_values(array_filter($allPromises, static function ($p) use ($showCompleted, $showFailed) {
    if (in_array($p['status'], ['open', 'offered'], true)) {
        return true;
    }
    return $p['status'] === 'kept' ? $showCompleted : $showFailed;
}));
$hiddenCount = count($allPromises) - count($promises);
/** Query string that keeps the selected tab and filters. */
$qs = '?pt=' . rawurlencode($selected) . ($showCompleted ? '&completed=1' : '') . ($showFailed ? '&failed=1' : '') . ($embed ? '&chim_embed=1' : '');
$initiatives = $selected !== '' ? $engine->recentInitiatives($selected, 20) : [];
$party = $current !== '' ? $engine->party() : [];
$state = $engine->state();
$stats = $engine->stats();
$lastTs = (int)$state['last_initiative_ts'];
$cooldownLeft = max(0, $lastTs + $engine->int('global_cooldown_minutes') * 60 - time());
$logRows = $engine->logRows(150);
$weights = $engine->lensWeights(true);
$weightTotal = array_sum($weights);
$tabName = static fn (string $id, bool $active): string => ($active ? 'Active Playthrough' : 'Playthrough ' . substr($id, 0, 8));
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<div class="cpe">
  <p class="cpe-sub">Followers take the initiative, make plans with you and remember your promises. v<?= $h($context->version()) ?>.
    Settings are on Server Plugins (and in game under CHIM menu &gt; Plugins).</p>

  <div id="cpe-answer" class="cpe-msg" hidden></div>

  <section>
    <h2>Status</h2>
    <table class="cpe-kv">
      <tr><td>Followers in the party now</td><td><?= $party ? $h(implode(', ', $party)) : '<span class="cpe-muted">none' . ($current === '' ? ' (no save loaded)' : '') . '</span>' ?></td></tr>
      <tr><td>Initiatives / proposals / agreed / declined / kept</td><td><?= (int)$stats['initiatives'] ?> / <?= (int)$stats['offers'] ?> / <?= (int)$stats['agreed'] ?> / <?= (int)$stats['declined'] ?> / <?= (int)$stats['kept'] ?></td></tr>
      <tr><td>Text sent: last initiative / last agreement check</td><td>~<?= (int)$state['tokens_last_initiative'] ?> / ~<?= (int)$state['tokens_last_check'] ?> tokens <span class="cpe-muted">(rough estimate; the initiative replaces CHIM's own idle line, the check is a separate small request)</span></td></tr>
      <tr><td>Last initiative / cooldown left</td><td><?= $lastTs > 0 ? $h(date('Y-m-d H:i:s', $lastTs)) : 'never' ?> / <?= $cooldownLeft > 0 ? $h(ceil($cooldownLeft / 60) . ' min') : 'none' ?></td></tr>
      <tr><td>What followers bring up (share)</td><td><?php foreach (PromiseEngine::LENSES as $lens): ?><?= $h(ucfirst($lens)) ?> <?= $weightTotal > 0 ? round(100 * ($weights[$lens] ?? 0) / $weightTotal) : 0 ?> % &nbsp; <?php endforeach; ?></td></tr>
    </table>
    <form method="post" action="<?= $h($qs) ?>" class="cpe-inline"><button type="submit" name="action" value="reset_cooldown" class="cpe-secondary">Reset Cooldowns</button></form>
  </section>

  <section>
    <h2>Promises</h2>
    <p class="cpe-hint">One tab per CHIM playthrough. New promises go to the active one.</p>
    <div class="cpe-tabs">
      <?php foreach ($playthroughs as $pt): ?>
        <a class="cpe-tab <?= $pt['id'] === $selected ? 'cpe-sel' : '' ?>" href="?pt=<?= $h(rawurlencode($pt['id'])) ?><?= $showCompleted ? '&amp;completed=1' : '' ?><?= $showFailed ? '&amp;failed=1' : '' ?><?= $embed ? '&amp;chim_embed=1' : '' ?>"><?= $h($tabName($pt['id'], $pt['active'])) ?></a>
      <?php endforeach; ?>
    </div>
    <form method="get" class="cpe-inline">
      <input type="hidden" name="pt" value="<?= $h($selected) ?>">
      <?php if ($embed): ?><input type="hidden" name="chim_embed" value="1"><?php endif; ?>
      <label><input type="checkbox" name="completed" value="1" <?= $showCompleted ? 'checked' : '' ?> onchange="this.form.submit()"> Show Completed</label>
      <label><input type="checkbox" name="failed" value="1" <?= $showFailed ? 'checked' : '' ?> onchange="this.form.submit()"> Show Failed</label>
      <?php if ($hiddenCount > 0): ?><span class="cpe-muted"><?= (int)$hiddenCount ?> hidden</span><?php endif; ?>
    </form>
    <p class="cpe-hint">Open promises and proposals waiting for your answer are always shown. Completed = kept. Failed = no longer possible, forgotten, declined, not answered or cancelled.</p>

    <?php if (!$promises): ?>
      <p class="cpe-muted"><?= $allPromises ? 'Nothing to show with these filters.' : 'No promises in this playthrough yet. When a follower suggests something and you agree, it appears here.' ?></p>
    <?php else: ?>
    <table>
      <tr><th>Status</th><th>Follower</th><th>Promise</th><th>Place / Target</th><th>Made</th><th></th></tr>
      <?php foreach ($promises as $p): ?>
      <tr>
        <td class="cpe-st-<?= $h($p['status']) ?>"><?= $h(PromiseEngine::STATUSES[$p['status']] ?? $p['status']) ?></td>
        <td><?= $h($p['npc']) ?></td>
        <td><?= $p['title'] !== '' ? $h($p['title']) : '<span class="cpe-muted">–</span>' ?>
          <?php if ($p['offer_text'] !== ''): ?><div class="cpe-quote">“<?= $h(mb_substr($p['offer_text'], 0, 240)) ?>”</div><?php endif; ?>
          <?php if ($p['player_answer'] !== ''): ?><div class="cpe-quote">You: “<?= $h(mb_substr($p['player_answer'], 0, 200)) ?>”</div><?php endif; ?>
          <?php if ($p['reaction_text'] !== ''): ?><div class="cpe-quote">Reaction: “<?= $h(mb_substr($p['reaction_text'], 0, 240)) ?>”</div><?php endif; ?>
          <?php if (in_array($p['status'], ['open', 'kept'], true)): ?>
          <details><summary>Edit</summary>
            <form method="post" action="<?= $h($qs) ?>"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
              <label>Promise<input name="title" value="<?= $h($p['title']) ?>"></label>
              <?php if ($p['kind'] === 'kill'): ?>
              <label>Target (kept when they die by your or your group's hand)<input name="target" value="<?= $h($p['target']) ?>"></label>
              <input type="hidden" name="place" value="<?= $h($p['place']) ?>">
              <?php else: ?>
              <label>Place (kept when you arrive there with the follower)<input name="place" value="<?= $h($p['place']) ?>"></label>
              <?php endif; ?>
              <button class="cpe-small" name="action" value="edit">Save</button>
            </form>
          </details>
          <?php endif; ?>
        </td>
        <td><?php if ($p['kind'] === 'kill'): ?>Target: <?= $h($p['target']) ?><?php elseif ($p['place'] !== ''): ?><?= $h($p['place']) ?><?php else: ?><span class="cpe-muted">none</span><?php endif; ?>
          <?php if (PromiseEngine::truthy($p['is_unique'])): ?><span class="cpe-badge">unique</span><?php endif; ?>
          <?php if ($p['close_reason'] !== ''): ?><div class="cpe-quote"><?= $h(str_starts_with($p['close_reason'], 'react_pending') ? 'the follower reacts at the next quiet moment' : $p['close_reason']) ?></div><?php endif; ?></td>
        <td><?= $h(substr((string)$p['created_at'], 0, 16)) ?></td>
        <td class="cpe-nowrap">
          <form method="post" action="<?= $h($qs) ?>"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
            <?php if ($p['status'] === 'open'): ?>
              <button class="cpe-secondary cpe-small" name="action" value="mark_kept">Kept</button>
              <button class="cpe-secondary cpe-small" name="action" value="cancel">Cancel</button>
            <?php elseif (in_array($p['status'], ['kept', 'cancelled'], true)): ?>
              <button class="cpe-secondary cpe-small" name="action" value="reopen">Reopen</button>
            <?php endif; ?>
            <button class="cpe-secondary cpe-small" name="action" value="delete" onclick="return confirm('Delete this promise?');">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
    <p class="cpe-hint">A promise with a place is kept when you arrive there with that follower in the party. A promise to kill someone is kept when they die by your or your group's hand; if someone else kills them first, it can no longer be kept. Promises without a place can be closed here by hand. Like CHIM, Promise Engine forgets what happened after the moment you load.</p>
  </section>

  <section>
    <h2>Recent Initiatives (This Tab)</h2>
    <?php if (!$initiatives): ?><p class="cpe-muted">None yet.</p><?php else: ?>
    <table>
      <tr><th>When</th><th>Follower</th><th>Lens</th><th>What they said</th></tr>
      <?php foreach ($initiatives as $i): ?>
      <tr><td class="cpe-nowrap"><?= $h(substr((string)$i['created_at'], 0, 16)) ?></td><td><?= $h($i['npc']) ?></td><td><?= $h($i['lens']) ?></td>
        <td><?= $i['spoken'] !== '' ? $h($i['spoken']) : '<span class="cpe-muted">(no reply recorded)</span>' ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </section>

  <section>
    <h2>Diagnostics</h2>
    <p class="cpe-hint">If something does not work, create a diagnostic file and send it with your report. It contains the version, settings, promises of the current playthrough and the log (no API keys). Turn on Debug Log in the settings first for more detail.</p>
    <div class="cpe-inline">
      <a class="cpe-button" href="?download=1">Create Diagnostic File</a>
      <form method="post" action="<?= $h($qs) ?>"><button type="submit" name="action" value="clear_log" class="cpe-secondary">Clear Log</button></form>
    </div>
    <div class="cpe-log"><?php if (!$logRows): ?><span class="cpe-muted">No log entries yet.</span><?php endif; ?><?php foreach ($logRows as $row): ?><div class="cpe-<?= $h($row['level']) ?>"><?= $h(substr((string)$row['created_at'], 0, 19) . ' ' . $row['message']) ?></div><?php endforeach; ?></div>
  </section>
</div>
<script>
// Sends the page's forms as JSON with CHIM's X-Chim-Request marker, then reloads the page and shows the answer.
(function () {
  var shown = document.getElementById('cpe-answer');
  try {
    var last = JSON.parse(sessionStorage.getItem('cpe-answer') || 'null');
    sessionStorage.removeItem('cpe-answer');
    if (last && (last.message || last.error)) {
      shown.textContent = last.error || last.message;
      shown.className = 'cpe-msg ' + (last.error ? 'cpe-err' : 'cpe-ok');
      shown.hidden = false;
    }
  } catch (e) {}
  document.querySelectorAll('.cpe form[method="post"]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var data = {};
      new FormData(form).forEach(function (value, key) { data[key] = value; });
      if (event.submitter && event.submitter.name) {
        data[event.submitter.name] = event.submitter.value;
      }
      fetch(form.action, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Chim-Request': 'chim-promise-engine'},
        body: JSON.stringify(data)
      }).then(function (answer) {
        return answer.json();
      }).then(function (answer) {
        try { sessionStorage.setItem('cpe-answer', JSON.stringify(answer)); } catch (e) {}
        location.href = form.action;
      }).catch(function () {
        shown.textContent = 'The change could not be sent. Reload the page and try again.';
        shown.className = 'cpe-msg cpe-err';
        shown.hidden = false;
      });
    });
  });
})();
</script>
