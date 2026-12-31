<?php
/** @joinery-admin class=config */
/**
 * Joinery AI - Run Detail
 * URL: /admin/joinery_ai/run?rcr_recipe_run_id=N
 *
 * What the run did (status, times, tokens, cost) is for every admin who opens
 * the page. What it read and wrote is for the person it ran for alone, whatever
 * the level, and stays theirs when the recipe is given another owner: a
 * recipe reads its owner's mail, and another person's mail is opened only
 * deliberately, by a level 10 admin with a second factor, in the mail reader.
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipes_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipe_runs_class.php'));

$session = SessionControl::get_instance();
$session->set_return();

$run_id = (int)LibraryFunctions::fetch_variable_local($_GET, 'rcr_recipe_run_id', 0);
if ($run_id <= 0) {
    header('Location: /admin/joinery_ai');
    exit;
}

$run = new RecipeRun($run_id, true);
if (!$run->key) {
    header('Location: /admin/joinery_ai');
    exit;
}

$recipe = new Recipe($run->get('rcr_rcp_recipe_id'), true);
$is_owner = $run->access_owner_is($session->get_user_id());

// Auto-refresh while the run is still in flight, so manual triggers from
// the previous page transition smoothly to the final state.
$is_in_flight = in_array($run->get('rcr_status'), ['pending', 'running'], true);
if ($is_in_flight) {
    header('Refresh: 5');
}

$page = new AdminPage();
$page->admin_header([
    'menu-id' => 'joinery-ai-runs',
    'page_title' => 'Run #' . (int)$run->key,
    'readable_title' => 'Run #' . (int)$run->key,
    'breadcrumbs' => [
        'Joinery AI' => '/admin/joinery_ai',
        ($recipe->key ? $recipe->get('rcp_name') : 'Unknown') => '/admin/joinery_ai/edit?rcp_recipe_id=' . (int)$recipe->key,
        'Run #' . (int)$run->key => '',
    ],
    'session' => $session,
]);

// A pending row on a recipe no CLI worker can ever claim is not queued behind
// anything — it is waiting for its owner. Saying "in progress, refreshing" there
// promises a queue position that will never advance: the run starts when the
// owner is signed in with their vault open, and the in-window drain adopts this
// very row (specs/recipe_run_scheduling.md § 2.6).
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeVaultScope.php'));
$waiting_for_window = $run->get('rcr_status') === 'pending'
    && $recipe->key && !RecipeVaultScope::cronRunnable($recipe);

if ($waiting_for_window && !$is_owner) {
    echo '<div class="alert alert-info">'
       . '<strong>Waiting for its owner.</strong> This recipe reads mail only its owner can unlock, '
       . 'so the run starts while they are signed in with their vault unlocked.'
       . '</div>';
} elseif ($waiting_for_window) {
    echo '<div class="alert alert-info">'
       . '<strong>Waiting for you.</strong> This recipe reads mail only you can unlock, so the '
       . 'run starts while you are signed in with your vault unlocked. This page refreshes every '
       . '5 seconds.'
       . '</div>';
} elseif ($is_in_flight) {
    echo '<div class="alert alert-info">'
       . 'Run is in progress — this page will refresh every 5 seconds until it completes.'
       . '</div>';
}

$status = $run->get('rcr_status');
$badge = 'secondary';
if ($status === 'success')      $badge = 'success';
elseif ($status === 'running')  $badge = 'info';
elseif ($status === 'pending')  $badge = 'warning';
elseif (in_array($status, ['failed', 'timeout', 'skipped'])) $badge = 'danger';

$started = $run->get_local('rcr_started_time', 'M j, Y g:i:s A T');
$completed = $run->get('rcr_completed_time')
    ? $run->get_local('rcr_completed_time', 'M j, Y g:i:s A T')
    : '—';

$duration = '';
if ($run->get('rcr_completed_time') && $run->get('rcr_started_time')) {
    $a = strtotime($run->get('rcr_started_time'));
    $b = strtotime($run->get('rcr_completed_time'));
    if ($a && $b && $b >= $a) {
        $duration = ($b - $a) . 's';
    }
}

$cost = (float)$run->get('rcr_cost_estimate');

$page->begin_box(['title' => 'Run summary']);
?>
<dl class="row mb-0">
    <dt class="col-sm-3">Recipe</dt>
    <dd class="col-sm-9">
        <?php if ($recipe->key): ?>
            <a href="/admin/joinery_ai/edit?rcp_recipe_id=<?php echo (int)$recipe->key; ?>">
                <?php echo htmlspecialchars($recipe->get('rcp_name')); ?>
            </a>
        <?php else: ?>
            <em>(deleted)</em>
        <?php endif; ?>
    </dd>

    <dt class="col-sm-3">Status</dt>
    <dd class="col-sm-9">
        <span class="badge bg-<?php echo $badge; ?>"><?php echo htmlspecialchars($status); ?></span>
        <?php if ($run->get('rcr_trigger') === 'manual'): ?>
            <span class="badge bg-light text-dark">manual</span>
        <?php endif; ?>
    </dd>

    <dt class="col-sm-3">Started</dt>
    <dd class="col-sm-9"><?php echo htmlspecialchars($started); ?></dd>

    <dt class="col-sm-3">Completed</dt>
    <dd class="col-sm-9"><?php echo htmlspecialchars($completed); ?></dd>

    <?php if ($duration): ?>
        <dt class="col-sm-3">Duration</dt>
        <dd class="col-sm-9"><?php echo htmlspecialchars($duration); ?></dd>
    <?php endif; ?>

    <dt class="col-sm-3">Tokens (in / out)</dt>
    <dd class="col-sm-9">
        <?php echo (int)$run->get('rcr_input_tokens'); ?> in /
        <?php echo (int)$run->get('rcr_output_tokens'); ?> out
    </dd>

    <dt class="col-sm-3">Estimated cost</dt>
    <dd class="col-sm-9">$<?php echo number_format($cost, 4); ?></dd>
</dl>
<?php
$page->end_box();

// The columns above say what the run DID. What it READ is for its owner, and on
// a protected run only while their vault is open. Every content read below goes
// through contentOrNull()/toolCalls(), which return empty rather than throwing,
// so this page always renders.
$run_error  = $is_owner ? $run->contentOrNull('rcr_error') : null;
$run_output = $is_owner ? $run->contentOrNull('rcr_output') : null;
$tool_calls = $is_owner ? $run->toolCalls() : array();
$content_locked = $is_owner && $run->rowIsSealed() && $run_output === null && $run_error === null && !count($tool_calls);

if ((string)$run->get('rcr_status_note') !== '') {
    $page->begin_box(['title' => 'Status']);
    echo '<p class="mb-0">' . htmlspecialchars((string)$run->get('rcr_status_note')) . '</p>';
    $page->end_box();
}

if (!$is_owner) {
    $page->begin_box(['title' => 'Results']);
    echo '<p class="mb-0">What this run read and wrote is shown only to the person it ran for.</p>';
    $page->end_box();
}

if ($content_locked) {
    $page->begin_box(['title' => 'Results']);
    echo '<p class="mb-0">This recipe reads protected content, so its results are '
       . 'encrypted to you. Unlock your vault to read them.</p>';
    $page->end_box();
}

if ($run_error) {
    $page->begin_box(['title' => 'Error']);
    echo '<pre class="mb-0 joai-pre-wrap">'
       . htmlspecialchars((string)$run_error) . '</pre>';
    $page->end_box();
}

if ($run_output) {
    $page->begin_box(['title' => 'Output']);
    echo '<div class="joai-pre-wrap">'
       . htmlspecialchars((string)$run_output) . '</div>';
    $page->end_box();
}

$is_pipeline = (string)$recipe->get('rcp_mode') === Recipe::MODE_PIPELINE;

if ($is_pipeline && is_array($tool_calls) && count($tool_calls)) {
    // Pipeline mode: rcr_tool_calls holds one record per judged item
    // (item_key, label, status, verdict|error) rather than a tool-call trace.
    $page->begin_box(['title' => 'Items processed (' . count($tool_calls) . ')']);
    foreach ($tool_calls as $i => $item) {
        $err = ($item['status'] ?? '') === 'error';
        echo '<div class="border-start ps-3 mb-3 joai-toolcall' . ($err ? ' is-error' : '') . '">';
        echo '<strong>' . ($i + 1) . '. ' . htmlspecialchars($item['label'] ?? $item['item_key'] ?? '(unknown)') . '</strong>';
        echo $err ? ' <span class="badge bg-danger">error</span>' : ' <span class="badge bg-success">done</span>';
        if (isset($item['item_key'])) {
            echo ' <span class="text-muted small">' . htmlspecialchars((string)$item['item_key']) . '</span>';
        }
        if ($err) {
            echo '<pre class="mb-0 mt-1 joai-trace-wrap">' . htmlspecialchars((string)($item['error'] ?? '')) . '</pre>';
        } elseif (isset($item['verdict'])) {
            echo '<pre class="mb-0 mt-1 joai-trace">'
               . htmlspecialchars(json_encode($item['verdict'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))
               . '</pre>';
        }
        echo '</div>';
    }
    $page->end_box();
} elseif (is_array($tool_calls) && count($tool_calls)) {
    $page->begin_box(['title' => 'Tool call trace (' . count($tool_calls) . ')']);
    foreach ($tool_calls as $i => $call) {
        $err = !empty($call['is_error']);
        echo '<div class="border-start ps-3 mb-3 joai-toolcall' . ($err ? ' is-error' : '') . '">';
        echo '<strong>' . ($i + 1) . '. ' . htmlspecialchars($call['name'] ?? '(unknown)') . '</strong>';
        if ($err) echo ' <span class="badge bg-danger">error</span>';
        if (isset($call['duration_ms'])) {
            echo ' <span class="text-muted">' . (int)$call['duration_ms'] . 'ms</span>';
        }
        if (isset($call['input'])) {
            echo '<pre class="mb-1 mt-1 joai-trace">'
               . htmlspecialchars(json_encode($call['input'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))
               . '</pre>';
        }
        if (isset($call['output'])) {
            $out = (string)$call['output'];
            if (mb_strlen($out) > 2000) $out = mb_substr($out, 0, 2000) . "\n…(truncated)";
            echo '<pre class="mb-0 joai-trace-wrap">'
               . htmlspecialchars($out) . '</pre>';
        }
        echo '</div>';
    }
    $page->end_box();
}

$page->admin_footer();
