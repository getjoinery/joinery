<?php
/** @joinery-test
 * name: joinery_ai_owner_scope
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 */
/**
 * Owner-scoped reads — member vs. admin containment in ModelQueryExecutor.
 *
 * Drives query_model through a member context (ownerScopedReads() = true) and
 * an admin context (false) against real data, asserting:
 *   - a member reading an owner-scoped model (users, scoped on its pk) sees
 *     only their own row, while an admin sees more than one;
 *   - a member reading a model with no owner (products) gets the rows the
 *     site shows a visitor (PublicRows), an admin every row;
 *   - a member reading a model with unresolvable ownership (conversations) is
 *     refused, while an admin reads it.
 *
 * Read-only: no rows are written. Run:
 *   php tests/integration/joinery_ai_owner_scope_test.php
 *
 * @version 1.1 - a member reads a model with no owner as the site shows it
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ToolContext.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ModelRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ModelQueryExecutor.php'));

/** Minimal ToolContext stub. ownerScopedReads() and actingUserId() are the only
 *  knobs the read fence consults; allowedModels() returns every readable model
 *  so the executor's own scope logic (not the allowlist) is what's under test. */
class StubReadContext implements ToolContext {
	use HoldsContent;
    private $uid; private $scoped;
    public function __construct(int $uid, bool $scoped) { $this->uid = $uid; $this->scoped = $scoped; }
    public function actingUserId(): int { return $this->uid; }
    public function ownerTimezone(): string { return 'UTC'; }
    public function untrustedNonce(): string { return 'testnonce'; }
    public function endpointTrust(): string { return 'local'; }
    public function setEndpointTrust(string $trust): void {}
    public function allowedModels(): array { return array_keys(ModelRegistry::all()); }
    public function allowedActions(): array { return []; }
    public function queuesWrites(): bool { return false; }
    public function executesInline(string $tool_name): bool { return true; }
    public function writeProvenance(): string { return 'test'; }
    public function enqueueProposedAction(array $tool_use): array {
        throw new LogicException('This fixture context does not queue writes.');
    }
    public function ownerScopedReads(?string $model_class = null): bool { return $this->scoped; }
    public function sealedReadsAllowed(): bool { return true; }   // this fixture tests owner-scoping, not the sealed-content confinement
    public function shouldContinue(): ?array { return null; }
    public function shouldAbort(): bool { return false; }
    public function beginToolCall(array $entry): void {}
    public function finishToolCall(array $entry): void {}
    public function appendToolCall(array $entry): void {}
    public function emitText(string $delta): void {}
    public function noteActivity(string $label): void {}
}

/** Find the registered model class whose table matches a prefix table name. */
function class_for_table(string $table): ?string {
    foreach (array_keys(ModelRegistry::all()) as $class) {
        if (isset($class::$tablename) && $class::$tablename === $table) return $class;
    }
    return null;
}

$db = DbConnector::get_instance()->get_db_link();

// Need two distinct users to tell "own row only" from "all rows" apart.
$uids = $db->query("SELECT usr_user_id FROM usr_users ORDER BY usr_user_id LIMIT 2")
           ->fetchAll(PDO::FETCH_COLUMN);
if (count($uids) < 2) {
    harness_skip('user scoping', 'need at least two users in usr_users to test scoping');
    harness_finish();
}
$member_uid = (int)$uids[0];
$other_uid  = (int)$uids[1];

$User = class_for_table('usr_users');
$Product = class_for_table('pro_products');
$Conversation = class_for_table('cnv_conversations');

echo "Owner-scoped reads — member vs admin\n";
echo "member_uid=$member_uid other_uid=$other_uid\n\n";

// --- 1. Owner-scoped model (users): member sees only their own row ----------
section('users (owner-scoped on the pk)');
$member = new StubReadContext($member_uid, true);
$admin  = new StubReadContext($member_uid, false);

$rows = ModelQueryExecutor::query($User, [], [], 50, ['usr_user_id'], $member);
$only_self = true;
foreach ($rows as $r) { if ((int)$r['usr_user_id'] !== $member_uid) $only_self = false; }
ok('member sees only their own user row', count($rows) === 1 && $only_self);

$admin_rows = ModelQueryExecutor::query($User, [], [], 50, ['usr_user_id'], $admin);
ok('admin sees more than one user', count($admin_rows) > 1);

// A member cannot read another user's row even by filtering for it explicitly.
$forced = ModelQueryExecutor::query($User, ['usr_user_id' => $other_uid], [], 50, ['usr_user_id'], $member);
ok('member cannot fetch another user by explicit filter', count($forced) === 0);

// --- 2. No owner (products): a member reads the site's public rows ----------
if ($Product !== null && PublicRows::areaOn($Product)) {
    section('products (no owner, $ai_owner_field = false)');
    $id = $Product::$prefix . '_product_id';
    $m = ModelQueryExecutor::query($Product, [], [], 200, [$id], new StubReadContext($member_uid, true));
    $a = ModelQueryExecutor::query($Product, [], [], 200, [$id], new StubReadContext($member_uid, false));
    $not_public = 0;
    foreach ($m as $row) {
        if (!(new $Product((int)$row[$id], TRUE))->is_public_row()) $not_public++;
    }
    ok('every row a member reads is one the site shows', $not_public === 0);
    ok('a member reads no more rows than an admin', count($m) <= count($a));
} else {
    echo "\n(skipping products — class not registered)\n";
}

// --- 3. Unresolvable ownership (conversations): hidden from members ---------
if ($Conversation !== null) {
    section('conversations (ownership via join — hidden from members)');
    $threw = false;
    try {
        ModelQueryExecutor::query($Conversation, [], [], 10, null, new StubReadContext($member_uid, true));
    } catch (InvalidArgumentException $e) { $threw = true; }
    ok('member read of a hidden model is refused', $threw);

    $admin_ok = true;
    try {
        ModelQueryExecutor::query($Conversation, [], [], 10, null, new StubReadContext($member_uid, false));
    } catch (Throwable $e) { $admin_ok = false; }
    ok('admin read of the same model succeeds', $admin_ok);
} else {
    echo "\n(skipping conversations — class not registered)\n";
}

harness_finish();
