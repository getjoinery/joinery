<?php
/** @joinery-test
 * name: core_api_mechanical
 * tier: db
 * env: dev-only
 * needs: [site-data]
 */
/**
 * The core-API rules that stopped being gotchas.
 *
 * Each section here pins one thing a developer previously had to remember and
 * now does not: that a collection loads itself, that a filter named after a
 * column filters by it, that a class resolves without being required first,
 * that a link which changes data has to prove where it came from. The point of
 * pinning them is that every one of these fails silently when it regresses —
 * an unloaded collection is an empty loop, a dropped filter is more rows than
 * you asked for, a missing token is a working delete link.
 *
 * Run: php tests/unit/core_api_mechanical_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

if (session_id() === '') { @session_start(); }

function cam_threw(callable $fn, $class = 'Throwable') {
	try { $fn(); return false; } catch (Throwable $e) { return $e instanceof $class; }
}

// ---------------------------------------------------------------- autoloader

section('Classes resolve by name');

$map = ClassAutoloader::rebuild();
check(count($map) > 500, 'The class map covers the tree', count($map) . ' names');

// Every name in the map must resolve through the autoloader alone. Loading all
// of them in one process is what a full-map assertion means, and it also proves
// no two mapped files fight over a name.
$unresolved = array();
foreach (array_keys($map) as $name) {
	if (class_exists($name) || interface_exists($name) || trait_exists($name)) {
		continue;
	}
	$unresolved[] = $name;
}
check(count($unresolved) === 0,
	'Every mapped name resolves through the autoloader alone',
	$unresolved ? implode(', ', array_slice($unresolved, 0, 8)) : 'all ' . count($map));

// A model class is the case the 1:1 filename rule cannot answer: class Product
// lives in products_class.php.
check(isset($map['Product']) && strpos($map['Product'], 'products_class.php') !== false,
	'A model class maps to its plural _class.php file');

// A theme replaces PublicPage by shipping its own includes/PublicPage.php, so
// the autoloader has to go through the theme chain rather than straight to core.
$ref = new ReflectionClass('PublicPage');
check($ref->getFileName() !== '', 'PublicPage resolved from somewhere', $ref->getFileName());

// ------------------------------------------------------- constructor default

section('Constructing a model');

$implied = new Question();
check($implied->key === NULL, 'new Question() means a new, unsaved record');
check($implied instanceof Question, 'and it is a usable instance, not an error');

$explicit = new Question(NULL);
check($explicit->key === NULL, 'new Question(NULL) means the same thing');

// ------------------------------------------------------------- collections

section('Collections load themselves');

$lazy = new MultiUser(array('permission' => 10));
check($lazy->count() > 0, 'count() runs the query without an explicit load()');

$iterated = 0;
foreach (new MultiUser(array('permission' => 10)) as $u) { $iterated++; }
check($iterated === $lazy->count(), 'iterating runs it too, and agrees');

// A hand-built collection is already answered; the query must not replace it.
$built = new MultiUser(array('permission' => 10));
$built->add(new User(NULL));
check(count($built) === 1, 'add() marks a collection built by hand as loaded');

$explicit_load = new MultiUser(array('permission' => 10));
$explicit_load->load();
$before = count($explicit_load);
$explicit_load->load();
check(count($explicit_load) === $before, 'an explicit load() is still valid and idempotent');

section('Reading a property a collection does not have');

$multi = new MultiUser(array('permission' => 10));
check(cam_threw(function () use ($multi) { $x = $multi->results; }, 'SystemBaseException'),
	'->results throws rather than answering with nothing');

$message = '';
try { $x = $multi->nonsense; } catch (Throwable $e) { $message = $e->getMessage(); }
check(strpos($message, 'foreach') !== false, 'and the message names the fix', $message);

// Single models still carry dynamic properties on purpose — conversations and
// users both attach computed fields — so the same refusal must NOT be on
// SystemBase.
$user = new User(NULL);
$user->some_computed_thing = 'x';
check($user->some_computed_thing === 'x', 'a single model still accepts a dynamic property');

// -------------------------------------------------------- the deleted filter

section('Core answers the deleted filter');

// A model whose class no longer writes the filter out.
$live = new MultiProduct(array('deleted' => false));
$gone = new MultiProduct(array('deleted' => true));
check($live->count_all() >= 0 && $gone->count_all() >= 0, 'both directions run');
$all_products = new MultiProduct(array());
check($all_products->count_all() === $live->count_all() + $gone->count_all(),
	'live + deleted accounts for every row',
	$live->count_all() . ' + ' . $gone->count_all() . ' = ' . $all_products->count_all());

// Models that never had the filter at all now have it.
foreach (array('MultiEmailTemplate', 'MultiSubscriptionTier', 'MultiContentVersion', 'MultiDirectSpool') as $cls) {
	$ok = true;
	try { $m = new $cls(array('deleted' => false)); $m->count_all(); }
	catch (Throwable $e) { $ok = false; }
	check($ok, "$cls accepts the deleted filter");
}

// Omitting it changes nothing — the flip is deliberately not part of this.
$omitted = new MultiProduct(array());
check($omitted->count_all() === $all_products->count_all(),
	'omitting deleted still selects every row');

// --------------------------------------------------------- column filter keys

section('Filter keys that name a column');

$by_column = new MultiUser(array('usr_permission' => 10));
$by_suffix = new MultiUser(array('permission' => 10));
check($by_column->count_all() === $by_suffix->count_all(),
	'the full column name and the prefix-less form agree',
	$by_column->count_all() . ' both ways');

$everyone = new MultiUser(array());
check($by_column->count_all() < $everyone->count_all(),
	'and the filter actually narrows the result',
	$by_column->count_all() . ' of ' . $everyone->count_all());

check(cam_threw(function () { (new MultiUser(array('not_a_column_at_all' => 1)))->count_all(); },
	'UnknownMultiOptionException'),
	'a key that is neither implemented nor a column still throws');

// A collection over a join or a view is exempt: its model's columns are not the
// authority on what the query selects.
$join_ok = true;
try { $c = new MultiConversation(array('participant_user_id' => 1)); $c->count_all(); }
catch (UnknownMultiOptionException $e) { $join_ok = false; }
check($join_ok, 'a join collection still answers its own option vocabulary');

// ------------------------------------------------------- session assert pair

section('assert_can_write / assert_can_read');

$session = SessionControl::get_instance();
$staff = make_user('CoreApiStaff', 10);
$owner = make_user('CoreApiOwner', 0);

$_SESSION['loggedin']    = TRUE;
$_SESSION['usr_user_id'] = $staff->key;
$_SESSION['permission']  = 10;

$subject = new Question(NULL);
$subject->set('qst_question', 'core_api_mechanical ' . uniqid());
$subject->prepare();
$subject->save();

$allowed = true;
try { $subject->assert_can_write($session); } catch (Throwable $e) { $allowed = false; }
check($allowed, 'staff may write');

$_SESSION['usr_user_id'] = $owner->key;
$_SESSION['permission']  = 0;
check(cam_threw(function () use ($subject, $session) { $subject->assert_can_write($session); },
	'SystemAuthenticationError'),
	'a non-owner without staff permission may not');

$_SESSION['usr_user_id'] = $staff->key;
$_SESSION['permission']  = 10;
$subject->permanent_delete();

// --------------------------------------------------------------- GET actions

section('Actions a user triggers are POSTs, not links');

// An altlinks entry describing a `post` renders as a submit button in its own
// form. A link would be a GET, and a GET is something any other site can make
// the browser perform.
$page = new AdminPage();
$reflect = new ReflectionMethod('PublicPageBase', 'renderActionEntry');

$button = $reflect->invoke($page, 'Soft Delete', array(
	'post'   => '/admin/admin_video',
	'hidden' => array('action' => 'delete', 'vid_video_id' => 7),
), 'dropdown-item');

check(strpos($button, '<form method="POST" action="/admin/admin_video"') !== false,
	'an action entry renders as a POST form');
check(strpos($button, 'name="action" value="delete"') !== false
	&& strpos($button, 'name="vid_video_id" value="7"') !== false,
	'carrying its parameters as hidden fields');
check(strpos($button, '<button type="submit"') !== false && strpos($button, '<a href') === false,
	'and as a button, never a link');

$plain = $reflect->invoke($page, 'Edit', '/admin/admin_video_edit?vid_video_id=7', 'dropdown-item');
check(strpos($plain, '<a href="/admin/admin_video_edit?vid_video_id=7"') !== false,
	'a plain string entry is still a link — going somewhere is a GET');

$confirmed = $reflect->invoke($page, 'Permanent Delete', array(
	'post'    => '/admin/admin_video',
	'hidden'  => array('action' => 'permanent_delete'),
	'confirm' => 'Delete permanently?',
), 'dropdown-item');
check(strpos($confirmed, 'data-jy-confirm="Delete permanently?"') !== false && stripos($confirmed, 'onclick=') === false,
	'and a destructive one can demand confirmation first');

section('Only the server may write during a page view');

// The escape hatch from "a page view must not persist what a user asked for".
// Every caller is named here, and a new one fails this check — which is the
// point: reaching for it is nearly always the wrong fix for a refused save, and
// the right fix is to make the thing doing the saving a POST.
//
// Adding a name below is a deliberate act. Before doing it, the write has to be
// one the server initiated on its own: observation, reconciliation, a
// third-party redirect landing back here, or work a scheduled task would
// otherwise have done. A user clicking something is none of those.
$permitted = array(
	'data/api_keys_class.php'                                 => 'API key last-used tracking, on read requests',
	'data/backup_targets_class.php'                            => 'a Backblaze credential completed with the region and endpoint Backblaze itself reports, written back once on the read that found them missing',
	'data/general_errors_class.php'                           => 'error rows, recorded on whatever request failed',
	'data/mail_send_outcomes_class.php'                       => 'a send counted per From-domain (signed, unsigned, handed on), on whatever request sent it: observation of the platform\'s own mail',
	'data/problem_reports_class.php'                          => 'an automatic problem report started or counted, on whatever request recorded an unexpected error',
	'data/logins_class.php'                                   => 'the login row and usr_lastlogin_time stamp, written when a remembered cookie resumes a session on a read request',
	'includes/Access.php'                                     => 'the access_refused / access_granted audit row decide() writes, on the request it decides',
	'includes/PageProbe.php'                                  => 'a page_probe grant consumed and its render report written, by the probe request itself from this machine',
	'includes/RequestLogger.php'                              => 'request log rows, including for reads',
	'includes/DnsRecovery.php'                                => 'the DNS account recovery waits of other accounts stopped as a top administrator\'s session opens, which a remembered browser does on a page view',
	'includes/SessionControl.php'                             => 'a visitor event and its A/B counters, recorded on the page view they describe; and logout\'s cleanup (this device\'s remember-me token, its push destination), on whichever request ended the session',
	'includes/LibraryFunctions.php'                           => 'the scheme a request arrived on, recorded once when it changes, on whatever request saw it',
	'data/app_bridge_tokens_class.php'                        => 'an app bridge token claimed when the app opens the bridge page: the token is the authority',
	'logic/conversation_logic.php'                            => 'a conversation marked read, on the page view that read it',
	'logic/conversation_thread_logic.php'                     => 'a conversation marked read, on the thread view that read it',
	'data/sync_devices_class.php'                             => 'a sync device\'s last check-in and cursor, on whatever request the device made',
	'data/file_share_links_class.php'                         => 'a share link\'s access count, on the page view that opened it',
	'logic/services_connected_logic.php'                  => 'getjoinery redirecting back after Connect: storing the keys IS the request, and its one-time state is checked first',
	'includes/joinery_direct/DirectCapability.php'            => 'a domain\'s Direct capability, cached from the DNS answer just read, on whatever request looked it up',
	'includes/setup_steps/mail_send.php'                      => 'receiving-domain row reconciled from the stored From address on a wizard view — the Direct records cannot be listed without it',
	'includes/VaultAudit.php'                                 => 'vault window opened/closed, observed on whatever request noticed',
	'plugins/mailbox/includes/MailboxReadAudit.php'           => 'an all-access viewer\'s read of mail they hold no grant on, written down by the read that authorized it (a GET-shaped action)',
	'plugins/mailbox/includes/MailReadBudget.php'             => 'the read budget\'s ledger row and its threshold events, counted by the read that handed the content over (a GET-shaped action)',
	'includes/ContentPack.php'                                => 'a plugin\'s own content pack applied at its install (apply_defaults): the plugin\'s files carry the pack, not whoever activated it',
	'includes/PluginContentPacks.php'                         => 'the apply record of a plugin\'s content pack, written as the pack is applied at the plugin\'s install',
	'includes/SecretReconciler.php'                           => 'sealed-secret reconciliation: dead secrets healed/flagged and the cached verdict written, on whatever cold request runs the reconciler',
	'data/file_blobs_class.php'                               => 'a refused on-demand variant is recorded so the next view does not decode the same photo again, and the record cleared by the view that made it',
	'logic/oauth_callback_logic.php'                          => 'OAuth provider redirect — persisting the grant IS the request',
	'plugins/joinery_sso/includes/JoinerySso.php'             => 'single sign-on: another site sending the browser back with a code it redeems (the arriving person\'s account and link ARE the request), and the one-time code issued when the person approved that site before',
	'plugins/office_editor/includes/OfficeEditorWopi.php'     => 'the document editor loading a file (WOPI GetFile) starts its editing span: the editor\'s signed request and token are the authority, not a page view',
	'plugins/mailbox/includes/InboundEmailRouter.php'         => 'deferred report filing at unlock — lazy processing only the owner\'s in-window secret makes possible',
	'plugins/mailbox/includes/InboundEmailSetupCheck.php'     => 'relay status folded into the row on a setup view',
	'plugins/mailbox/includes/relay_admin.php'                => 'relay/shard reconciliation from node facts',
	'plugins/mail_apps/includes/MailAppGateway.php'           => 'the mail apps switch held to what the host\'s gateway does (settle()), when root carried a change out after the page that asked stopped waiting',
	'plugins/mailbox/includes/listener_admin.php'             => 'the local mail listener\'s recorded state, written from the outcome of the root request that changed it when root answered after the page stopped waiting',
	'plugins/server_manager/includes/JobResultProcessor.php'  => 'job results processed lazily on first view',
	'plugins/server_manager/views/admin/publish_upgrade.php'  => 'the page-load tick moves a rollout a person started, as the AdvanceStagedRollouts task would',
	'plugins/server_manager/views/admin/job_detail.php'       => 'the page-load tick starts the rollout a deploy-all publish asked for, as the AdvanceStagedRollouts task would',
	'plugins/server_manager/views/admin/fleet_security.php'   => 'the page-load tick moves a security run a person started, as the AdvanceFleetSecurityRuns task would',
	'adm/logic/admin_plugins_logic.php'                      => 'the note on an uninstalled plugin\'s row that root finished removing its files, written on the first view of the Plugins page after it did, as the next sync would',
	'adm/logic/admin_themes_logic.php'                       => 'the row of a theme an admin deleted, removed on the first view of the Themes page after root removed its files, as the next sync would',
	'adm/logic/admin_management_node_logic.php'              => 'the page-load step moves a management node rollout the admin started, as the Advance server rollouts task would',
	'plugins/store/logic/cart_charge_logic.php'               => 'a payment gateway\'s return (Stripe Checkout, PayPal), verified with the gateway first — persisting its result IS the request',
	'plugins/store/includes/StripeHelper.php'                 => 'a subscription row or an order\'s refund total reconciled with what Stripe just returned, on a page that shows or checks it, and the member\'s tier when it says the plan is over; and the version\'s own Stripe price (found or created at prv_version_price, never an amount from the request) stored on it, and the product\'s Stripe product id in the current mode minted and stored on it, whoever\'s request first needed them; and a buyer\'s Stripe customer id as Stripe just answered it',
	'plugins/joinery_ai/includes/ChatAsync.php'               => 'a chat turn whose worker died marked failed, on whatever poll noticed it',
	'plugins/store/includes/AppStoreHelper.php'               => 'a subscription row reconciled with the status the App Store just returned, on a page that checks it, and the member\'s tier when it says the plan is over',
	'plugins/store/includes/GooglePlayHelper.php'             => 'a subscription row reconciled with the status Google Play just returned, on a page that checks it, and the member\'s tier when it says the plan is over',
	// No person behind the request: a credential, signature or token is the
	// authority, so the model write-path check (declared_permissions 3.2) does
	// not apply either. Each is a POST.
	'data/users_class.php'                                    => 'a password hash upgraded by check_password(), before anyone is signed in: the credential just proved is the authority',
	'includes/ApiAuthEndpoint.php'                            => 'auth/login and device_link: the issued key and the ceremony\'s state, before anyone is signed in; the proved credential is the authority',
	'includes/ApiLogicEndpoint.php'                           => 'the idempotency claim and outcome: the API layer\'s own bookkeeping',
	'data/calendars_class.php' => 'an owner\'s first calendar, with the entries that name none put on it, and a default where a list lost its own: made by whatever asks for a calendar first, the calendar page included',
	'data/drive_usage_class.php'                              => 'a user\'s Drive total recomputed from the files it counts, whoever\'s request moved them',
	'includes/ConsentHelper.php'                              => 'a visitor\'s cookie choice recorded as a visitor event, an observation like any other',
	'ajax/joinery_direct.php'                                 => 'a Direct delivery from another instance: its signature and nonce are the authority',
	'plugins/server_manager/includes/AgentChannelEndpoint.php' => 'the agent channel: a node\'s signature (or a join request for an admin to approve) is the authority',
	'plugins/server_manager/includes/services/BrokerEndpoint.php' => 'the backup broker: the run\'s token is the authority',
	'includes/server_rollout/ServerRolloutEndpoint.php'       => 'the server rollout channel: the run\'s one-time token, and the server\'s own address, are the authority',
	'plugins/mailbox/ajax/inbound_email_webhook.php'          => 'inbound mail a provider delivered, after its signature is verified',
	'plugins/server_manager/ajax/smtp2go_webhook.php'         => 'SMTP2GO delivery events, after the webhook secret is checked',
	'plugins/store/ajax/stripe_webhook.php'                   => 'Stripe events, after the signature is verified',
	'plugins/store/ajax/paypal_subscription_webhook.php'      => 'PayPal subscription events, after the signature is verified',
	'plugins/store/ajax/app_store_webhook.php'                => 'App Store notifications, after Apple\'s signature is verified',
	'plugins/store/ajax/play_rtdn_webhook.php'                => 'Google Play notifications, after Google\'s bearer token is verified',
	'data/change_tracking_class.php' => 'the change log records a change the caller\'s own write was allowed to make: observation',
	'includes/EmailSender.php' => 'the refused-send event: the platform bookkeeping, no owner',
	'data/queued_emails_class.php' => 'the outbox: the platform\'s record of its own mail, written during the page view that sends it, no owner',
	'includes/PasskeyService.php' => 'ceremony challenge, step-up marker, sign counter and what an authenticator just showed it can do: keyed by the browser session or the passkey that answered, written before or without a session owner',
	'includes/VaultDeferredWork.php' => 'a vault drain finishes work that waited for the vault: the platform\'s, not the open page\'s person',
	'plugins/mailbox/includes/DeferredIngest.php' => 'parsing relay-sealed mail that arrived while the owner was away: delivery, not the viewer\'s act',
	'plugins/mailbox/logic/check_mail_logic.php' => 'Refresh runs the scheduled relay pull and IMAP feed fetch early: delivery no person authored',
	'includes/calendar/IcsImporter.php' => 'an .ics import writes its run record (EventLog), which no person asked for',
	'includes/joinery_direct/DirectSettings.php' => 'the site\'s own decoy secret, minted the first time anything needs it',
	'includes/joinery_direct/DirectIdentity.php' => 'the site\'s own signing key, minted the first time anything needs it and moved when its domain\'s custody changes',
	'data/content_versions_class.php' => 'the oldest content versions pruned to the cap, after whoever\'s save added the newest',
	'plugins/event_manager/data/event_sessions_class.php' => 'a course session visit counted as the page is shown: the view\'s bookkeeping, not the viewer\'s change',
	'includes/SandboxHost.php' => 'a sandboxed plugin call\'s log row, written for a page the plugin draws on a GET too: the platform\'s record of the call',
	'plugins/mailbox/includes/ImapIngestor.php' => 'what a mail account\'s server or provider just answered, on the page that asked it (an attachment opened, an account being connected): where the message is now or that it is gone, the server\'s capabilities, a fresh access token',
	'plugins/mailbox/data/inbound_imap_accounts_class.php' => 'the provider refused the stored sign-in, on whatever request asked it: the account needs reconnecting',
	'plugins/mailbox/data/inbound_imap_folders_class.php' => 'a source folder\'s row as the server just listed it, and the label of a folder just tracked, as the next sync would',
	'plugins/mailbox/data/inbound_email_messages_class.php' => 'a stopped lowering\'s row put right by whoever reads the message, as the lowering\'s next pass would',
	'plugins/store/includes/StripeAccountIds.php' => 'the Stripe ids in use exchanged for the ones of the account Stripe just said the keys belong to, on whatever request noticed new keys',
	'plugins/dns_filtering/data/scheduled_blocks_class.php' => 'a device\'s always-on block, made by the page that first lists a device without one',
	'plugins/support_desk/includes/SupportWidget.php' => 'a support answer marked read, on the page view that shows it',
	'plugins/mailbox/includes/RelayMapSync.php' => 'the relay\'s address map as it was just sent, and how the sending went, on whatever request sent it',
	'plugins/mailbox/includes/FleetClient.php' => 'where the fleet just said this site\'s relay is, on whatever request asked it',
	'plugins/mailbox/data/mailbox_relays_class.php' => 'the relay\'s ping answer cached as the Setup page checks it, and its transport key minted the first time the address list needs it',
);

$found = array();
$scan = tree_walk(PathHelper::getBasePath());
foreach ($scan as $file) {
	if ($file->getExtension() !== 'php') continue;
	$rel = ltrim(str_replace(PathHelper::getBasePath(), '', $file->getPathname()), '/');
	if (strpos($rel, 'specs/') === 0 || strpos($rel, 'docs/') === 0) continue;
	if (strpos($rel, 'tests/') === 0 || strpos($rel, '/tests/') !== false) continue;
	if ($rel === 'includes/SystemBase.php') continue;   // where it is defined

	$src = file_get_contents($file->getPathname());
	// A writer calls server_initiated_write() or SETS the flag by hand. Reading
	// the flag (GuardedPdo lets the server's own writes through with it) grants
	// nothing, so it is not a caller.
	if (strpos($src, 'server_initiated_write(') !== false
		|| preg_match('/\$allow_get_mutation\s*=(?!=)/', $src)) {
		$found[] = $rel;
	}
}
sort($found);

$unlisted = array_diff($found, array_keys($permitted));
check(count($unlisted) === 0,
	'no file writes during a page view without being listed here',
	$unlisted ? implode(', ', $unlisted) : count($found) . ' listed callers');

$stale = array_diff(array_keys($permitted), $found);
check(count($stale) === 0,
	'and every listed caller still needs to be',
	$stale ? 'no longer writes: ' . implode(', ', $stale) : 'all still in use');

section('Only a program that goes on with a request\'s work says who is there');

// Access::setPerson() decides whose name the audit writes down.
$said_by = array();
foreach (tree_walk(PathHelper::getBasePath()) as $file) {
	$rel = ltrim(str_replace(PathHelper::getBasePath(), '', $file->getPathname()), '/');
	if ($file->getExtension() !== 'php' || preg_match('#(^|/)(tests|specs|docs)/#', $rel) || $rel === 'includes/Access.php') continue;
	if (strpos((string)file_get_contents($file->getPathname()), 'Access::setPerson(') !== false) $said_by[] = $rel;
}
check($said_by === array('plugins/joinery_ai/cli/run_chat_turn.php'), 'Access::setPerson() is called by the chat worker alone', implode(', ', $said_by));

section('Writes past the model check are a rule that already decided');

// rule_checked_write() runs writes a rule of the caller's own has already
// admitted, past the model write-path check (spec declared_permissions 3.2).
// Every caller is named here, and a new one fails, for the same reason as the
// list above: it is a decision, not a way to quiet a [WRITE_AUTH] line.
$rule_permitted = array(
	'data/conversations_class.php' => 'the messenger: the sender\'s place in the room was checked; the message, the conversation\'s update time and the other participants\' resurfacing are its writes',
	'data/messages_class.php' => 'the photos and files of a message deleted for everyone, or brought back, and the words its notifications quoted, after the message\'s own rule admitted the caller',
	'data/notifications_class.php' => 'a notification to another person, which the platform writes whoever\'s request caused it',
	'includes/joinery_direct/DirectSpoolDrain.php' => 'the file a re-sealed Joinery Direct part no longer names, in the key rotation of the member it waits for',
	'data/file_blobs_class.php'    => 'a stored blob and its variant key: the store\'s bookkeeping under bytes the caller\'s Drive access admitted',
	'data/file_changes_class.php'  => 'the change feed recording a mutation its caller already made; the row is the file owner\'s',
	'data/file_key_grants_class.php' => 'a file\'s key grants to each recipient, once the caller may share the file',
	'data/files_class.php'         => 'an uploaded file\'s row, owned by the folder\'s owner, once the caller\'s Drive access admits the upload',
	'data/users_class.php'         => 'the password nobody knows that lets a person in (let_in), once a staff member, a paid order or a home site decided it',
	'includes/AppUnlock.php' => 'a phone\'s own way into its owner\'s vault, removed with the sign-in, passkey, passphrase or account it stood on, which the caller was already allowed to remove',
	'logic/register_logic.php'     => 'sign-up: the new account, created before anyone is signed in, once the sign-up rules admit it',
	'plugins/joinery_sso/includes/JoinerySso.php' => 'single sign-on: the arriving person\'s account, its link and its name and email, before anyone is signed in; the code their home site redeemed is the authority',
	'logic/password_reset_2_logic.php' => 'a password reset, before anyone is signed in: the reset code proved is the authority',
	'logic/recovery_verify_logic.php' => 'a recovery address confirmed, signed in or not: the code mailed to it is the authority',
	'logic/email_change_logic.php' => 'an email change, signed in or not: the code mailed to the new address is the authority',
	'includes/Activation.php' => 'an email verified by the Verify button (verify_email), a password reset or an admin, signed in or not: the mailed code is the authority',
	'logic/contact_preferences_logic.php' => 'an email footer\'s preferences link, signed out: the link\'s hash names the person, whose own preference rows are saved',
	'plugins/email_lists/admin/admin_email_recipients_modify.php' => 'a recipient group is removed as part of its email, once the email\'s write rule passed',
	'adm/admin_tier_edit.php' => 'a user\'s tier changed by staff at money\'s write level: the membership and its change record',
	'plugins/email_lists/admin/logic/admin_email_logic.php' => 'a recipient group is removed as part of its email, once the email\'s write rule passed',
	'plugins/joinery_blog/data/comments_class.php' => 'visitor blog comment, admitted by the comments settings, honeypot, anti-spam and CAPTCHA',
	'data/file_uploads_class.php' => 'discarding the uploader\'s own scratch upload row',
	'includes/RefusedAddresses.php' => 'an address that bounced is tried again: an admin who may write personal details, or the person themselves for their own address, a week or more after the bounce',
	'includes/Tracking.php' => 'a link between a ticket and where it is followed: the tracker checked its own viewer (a board editor) and the source described the ticket to them',
	'includes/PushSender.php' => 'a push endpoint is re-pointed to whoever registers it from that browser now',
	'logic/conversation_send_logic.php' => 'a signed-in member opening a 1:1 conversation',
	'logic/drive_delete_forever_logic.php' => 'the owner\'s own purge (owns): owners do not permanently delete by the owner rule',
	'logic/drive_folder_create_logic.php' => 'a folder in the owner\'s tree behind can_write',
	'logic/drive_move_logic.php' => 'an editor moving the owner\'s item behind can_write',
	'logic/drive_rename_logic.php' => 'an editor renaming the owner\'s item behind can_write',
	'logic/drive_share_sync_logic.php' => 'the grantees\' grant rows behind owns or can_write',
	'logic/drive_trash_logic.php' => 'the owner trashing a whole folder subtree (owns)',
	'logic/drive_upload_complete_logic.php' => 'a collaborator\'s version of the owner\'s file behind can_write',
	'logic/drive_upload_init_logic.php' => 'a collaborator\'s dedup upload or version into the owner\'s tree behind can_write',
	'logic/drive_version_restore_logic.php' => 'an editor restoring a version behind can_write',
	'logic/drive_version_delete_logic.php' => 'the owner deleting their own file\'s old versions (owns): owners do not permanently delete by the owner rule',
	'plugins/email_lists/includes/CampaignUnsubscribe.php' => 'the unsubscribe button of a campaign, signed out: the signed link names the person and what to stop, and only that subscription is ended, or that person\'s own opt-out written',
	'plugins/email_lists/includes/EmailListSubscriptions.php' => 'mailing list consent: a pending request (admitted by the signup form\'s honeypot, anti-spam and CAPTCHA), the subscription and account its confirmation link creates (the link\'s token is the authority), and a registration\'s request confirmed by the account\'s verified address',
	'plugins/event_manager/logic/event_waiting_list_logic.php' => 'a visitor joins a waiting list (new account, its list subscription, its waiting-list row), admitted by honeypot, anti-spam and CAPTCHA',
	'plugins/boards/includes/Boards.php' => 'deleteFile behind its callers\' board role',
	'plugins/boards/includes/BoardsCards.php' => 'card, card member and label, checklist, comment and attachment deletes behind the board role',
	'plugins/boards/includes/BoardsEmail.php' => 'an editor\'s own board email address',
	'plugins/boards/includes/BoardsImporter.php' => 'the importer\'s first admin row',
	'plugins/boards/includes/BoardsManager.php' => 'the creator\'s first admin row, joining an open board, watcher, member and label removal behind the board role',
	'plugins/boards/logic/boards_board_save_logic.php' => 'a board admin\'s delete',
	'plugins/bookings/logic/book_logic.php' => 'a visitor or member booking an open slot of an active booking type creates the invitee, the host\'s booking and the intake answers',
	'plugins/bookings/logic/booking_manage_logic.php' => 'an invitee holding the booking\'s action token cancels or reschedules it within the notice window',
	'plugins/bug_reports/includes/BugReportIntake.php' => 'report and image from a sessionless site, admitted by the rate buckets and bundle checks',
	'plugins/dns_filtering/logic/block_filter_set_logic.php' => 'the owner clearing a toggle',
	'plugins/dns_filtering/logic/block_rule_delete_logic.php' => 'the owner deleting their rule',
	'plugins/dns_filtering/logic/device_delete_logic.php' => 'the owner deleting their device',
	'plugins/dns_filtering/logic/purge_querylog_logic.php' => 'the event-log row of a device\'s query log emptied: who and whose, behind assert_can_write',
	'plugins/dns_filtering/logic/scheduled_block_edit_logic.php' => 'the owner\'s block delete and toggle removals behind assert_can_write',
	'plugins/forum/includes/ForumPosting.php' => 'topic, counter and change-log writes behind mayPost and the author or moderator checks',
	'plugins/joinery_ai/includes/ChatAttachmentIngest.php' => 'dropping a broken upload in the member\'s own chat',
	'plugins/office_editor/includes/OfficeEditorWopi.php' => 'the document editor saving a member\'s edit (PutFile): the signed token, the proof and can_write() admit it; the file, its versions and the change feed are the owner\'s',
	'plugins/mailbox/data/inbound_email_filters_class.php' => 'a device-run rule\'s match log and forward bookkeeping (confirmation request and its queued email, attempt record), the mailbox\'s own records, for a message its callers checked the caller holds',
	'plugins/mailbox/data/inbound_email_messages_class.php' => 'a raise: the attachment\'s file in the clear goes with the sealed copy that takes its place, once the pass admitted its caller at the messages\' write level',
	'plugins/mailbox/includes/protection_ceremony.php' => 'a raise\'s sealing pass over a holder\'s mail, its attachment files and lists: seal_batch asks the messages\' write level, the domain and mailbox editors\' pages ask config and keys',
	'plugins/mailbox/includes/ForwardConfirmation.php' => 'the person at a forwarding destination agrees to it, signed out: the mailed token is the authority',
	'plugins/mailbox/includes/MailboxDrafts.php' => 'a draft\'s own purges after the grant and authorship checks (loadDraftInScope, canAccess)',
	'plugins/mailbox/includes/MailboxFortressParse.php' => 'a refused device parse removes the part Files it made; standing() checked the sealed owner',
	'plugins/mailbox/includes/MailboxAccessChanges.php' => 'the event-log row of a mailbox given to someone, taken away or forwarded somewhere new, in the transaction of the change its model just admitted',
	'plugins/mailbox/includes/DeliverabilityReportDownload.php' => 'the event-log row a report original\'s download writes, once Access::decide(personal:write) admitted the download',
	'plugins/mailbox/includes/MailboxRelayPin.php' => 'storing a mailbox\'s relay pin after grantedAlias checked the caller\'s grant',
	'plugins/mailbox/includes/MailboxSender.php' => 'deleting a sent Fortress draft after loadDraftInScope checked grant and author',
	'plugins/mailbox/includes/MailboxService.php' => 'Delete forever in Trash, limited to the viewer\'s mailboxes by trashMutationScopeSql',
	'plugins/mailbox/logic/mail_export_delete_logic.php' => 'a member deletes their own mail download after the run is checked as theirs',
	'plugins/mailbox/logic/mail_import_discard_logic.php' => 'discarding an import archive after maySteer checked the caller started the run, or may change it',
	'plugins/mailbox/logic/mail_import_select_logic.php' => 'writing an import selection after maySteer checked the caller started the run, or may change it',
	'plugins/sign/data/sign_requests_class.php' => 'a request\'s permanent delete removes its two stored documents, after the request\'s own permanent-delete rule admitted the caller',
	'plugins/sign/includes/SignAction.php' => 'a signer with no account opens, consents, signs, declines or downloads: the link\'s token was looked up and checked first (SignSigning::resolve)',
	'plugins/sign/includes/SignAlone.php' => 'an admin signs a draft whose only signer they are: the session\'s level was checked, the signature is the caller\'s own, and the finished PDF is made from it',
	'plugins/mailbox/logic/mail_import_undo_logic.php' => 'reversing an import after maySteer checked the caller started the run, or may change it',
	'plugins/joinery_calls/includes/Calls.php' => 'a call\'s rooms, participants and handshake messages, after the link\'s code, the tab\'s token or the room\'s starter was checked; a guest has no identity for the model check to read',
	'plugins/messenger/includes/MessengerUploads.php' => 'a member\'s own upload that no message carries, deleted as they take it out of the composer (owner, source and use checked)',
	'plugins/messenger/logic/messenger_action_logic.php' => 'opening a conversation; a member\'s reaction toggle; the sender\'s delete-for-everyone',
	'plugins/messenger/logic/messenger_group_logic.php' => 'creating a group; a group admin\'s picture',
	'plugins/messenger/logic/messenger_send_logic.php' => 'opening a 1:1 after requireMember and the recipient check; the sender\'s federated delivery state',
	'plugins/server_manager/includes/HostedTrialSignals.php' => 'a hosted site\'s plan row follows what the store announced of the line that pays for it, from whoever\'s request it was announced (a buyer cancelling their own line): the line decides it, never the request',
	'plugins/server_manager/includes/fulfillment_providers/JoineryServicesFulfillment.php' => 'the paid date of a site\'s service rows, once the store announced that the line paying for them is over and its period refunded: the line decides it, never who made the refund',
	'plugins/server_manager/logic/profile_services_logic.php' => 'a member disconnecting their own site (its rows are looked up by their account): its key, its service rows, their storage spaces and the paying line',
	'plugins/server_manager/logic/services_enroll_logic.php' => 'a site enrolling in a service makes or finds its own tenant and space',
	'plugins/server_manager/logic/services_release_logic.php' => 'a site releasing its own service (the tenant is its own key\'s) ends it',
	'plugins/server_manager/logic/shelf_begin_run_logic.php' => 'a site opening a backup run on its own tenant (tenantFor()): the broker\'s run records',
	'plugins/server_manager/logic/shelf_finish_run_logic.php' => 'a site finishing a backup run on its own tenant: the broker\'s run records',
	'plugins/server_manager/logic/shelf_sign_logic.php' => 'a site signing uploads into its own tenant\'s space: the broker\'s object records',
	'plugins/server_manager/logic/shelf_status_logic.php' => 'a site reading its own tenant refreshes the tenant\'s usage figure',
	'plugins/server_manager/logic/shelf_verified_run_logic.php' => 'a site marking its own run verified: the broker\'s run records',
	'plugins/store/admin/logic/admin_coupon_code_edit_logic.php' => 'a coupon\'s product links are replaced as part of the coupon\'s own save',
	'plugins/store/includes/MobileBilling.php' => 'a member claiming an App Store or Google Play purchase the store verified is granted its tier',
	'plugins/store/logic/cart_charge_logic.php' => 'the buyer\'s checkout POST: a guest has no identity, a gift\'s rows are the recipient\'s, and what a purchase grants is the payment\'s, so the checkout\'s rules (the session\'s cart; coupons, ownership, availability checked) and the charge are the authority',
	'plugins/store/logic/checkout_record_paypal_logic.php' => 'the buyer\'s PayPal button recording its own session\'s cart for the payment it is starting, after the checkout\'s checks (ShoppingCart::payment_start_refusal()); a guest has no identity to own the record',
	'plugins/store/logic/change_tier_logic.php' => 'a member changing their own subscription is granted its tier group membership and change log once the processor accepted the change',
	'plugins/store/includes/TierBilling.php' => 'the tier of a member whose plan line ended or moved to another plan: what they pay for decides it, never the request, and whoever ended or moved the line (its member, or the provider) had the right to',
	'plugins/support_desk/includes/SupportIntake.php' => 'a sessionless asker\'s writes behind the origin callback or thread token',
	'plugins/support_desk/logic/desk_cancel_logic.php' => 'the cancel flag behind the thread token',
	'plugins/support_desk/logic/desk_close_logic.php' => 'the asker closing their own thread behind the thread token',
	'plugins/support_desk/logic/desk_escalate_logic.php' => 'escalation behind the thread token',
	'plugins/support_desk/logic/desk_feedback_logic.php' => 'feedback behind the thread token',
	'plugins/support_desk/logic/desk_threads_logic.php' => 'the unread flag behind the thread token',
	'plugins/support_desk/includes/SupportWidget.php' => 'a member\'s own thread: escalating it, taking a browser-held thread they asked as a guest, clearing its reply mark',
	'includes/DriveSealed.php' => 'a sealed file\'s own blob re-typed as ciphertext, under the level change the owner made',
	'logic/drive_device_link_deny_logic.php' => 'a member answering a device code actionable_by() proved is theirs',
	'logic/drive_device_link_approve_logic.php' => 'a member approving a device code actionable_by() proved is theirs: the save binds the link to them',
	'plugins/joinery_ai/includes/RecipeSeeder.php' => 'a member\'s own copy of a shipped recipe, made when they switch its card on: the words are the release\'s and the owner is the caller',
	'plugins/joinery_ai/logic/ai_host_link_approve_logic.php' => 'an admin who may change keys approving a computer\'s pairing code: the save binds the link to them and parks its credential for one collection',
	'plugins/mailbox/logic/device_ai_host_logic.php' => 'a member clearing their own device AI address removes their own row',
	'data/content_versions_class.php' => 'a version of a row being saved, after that save\'s own write rule decided',
	'data/entity_photos_class.php' => 'the photo links of a record deleted for good, after that delete\'s own rule decided',
	'plugins/mailbox/logic/fleet_claim_domain_logic.php' => 'a domain claim on the caller\'s own fleet slot (callerSlot: the key\'s site or the buyer\'s tier slot)',
	'plugins/mailbox/logic/fleet_verify_domain_logic.php' => 'verifying a claim verifyClaim checked belongs to the caller\'s own slot',
	'plugins/mailbox/logic/fleet_release_logic.php' => 'releasing the caller\'s own fleet slot (callerSlot)',
	'plugins/mailbox/logic/fleet_enroll_logic.php' => 'enrolling the caller\'s own site or tier slot, once enroll checked the site is theirs and entitled',
	'plugins/server_manager/includes/services/ServicesConnect.php' => 'a site collecting its key: the one-time code its owner\'s approval issued is checked and spent first, and nobody is signed in',
	'plugins/server_manager/logic/profile_sites_logic.php' => 'the DNS write receipts for a buyer\'s own-domain site, found in their own list, written with their own DNS credential',
	'includes/oauth/consumers/DnsPublishConsumer.php' => 'the DNS write receipts when the page that started the flow set its own floor (the visitor\'s own domain)',
	'includes/SandboxRelay.php' => 'a sandboxed plugin renaming or trashing a file in its reach, whoever is viewing: one with its own tag (sbx_{plugin}), its data as its own rows are, or any file under an approved File records grant, as its key reaches every row of a model',
);
$rule_found = array();
foreach ($scan as $file) {
	if ($file->getExtension() !== 'php') continue;
	$rel = ltrim(str_replace(PathHelper::getBasePath(), '', $file->getPathname()), '/');
	if (strpos($rel, 'specs/') === 0 || strpos($rel, 'docs/') === 0 || strpos($rel, 'vendor/') !== false) continue;
	if (strpos($rel, 'tests/') === 0 || strpos($rel, '/tests/') !== false) continue;
	if ($rel === 'includes/SystemBase.php') continue;
	if (strpos(file_get_contents($file->getPathname()), 'rule_checked_write(') !== false) {
		$rule_found[] = $rel;
	}
}
sort($rule_found);
$rule_unlisted = array_diff($rule_found, array_keys($rule_permitted));
check(count($rule_unlisted) === 0, 'no file writes past the model check without being listed here',
	$rule_unlisted ? implode(', ', $rule_unlisted) : count($rule_found) . ' listed callers');
$rule_stale = array_diff(array_keys($rule_permitted), $rule_found);
check(count($rule_stale) === 0, 'and every listed caller still needs to be',
	$rule_stale ? 'no longer calls it: ' . implode(', ', $rule_stale) : 'all still in use');

section('Images are decoded only by ImageDecoder');

// A decoded image costs 4 bytes a pixel outside memory_limit. ImageDecoder is
// where that cost is estimated, bounded and shrunk (specs/image_decode_memory.md);
// a GD reader anywhere else is a decode nothing bounds.
$readers = array();
foreach ($scan as $file) {
	if ($file->getExtension() !== 'php') continue;
	$rel = ltrim(str_replace(PathHelper::getBasePath(), '', $file->getPathname()), '/');
	if (strpos($rel, 'specs/') === 0 || strpos($rel, 'docs/') === 0 || strpos($rel, 'vendor/') !== false) continue;
	if (strpos($rel, 'tests/') === 0 || strpos($rel, '/tests/') !== false) continue;
	if ($rel === 'includes/ImageDecoder.php') continue;
	if (preg_match('/\bimagecreatefrom(jpeg|png|gif|webp|avif|bmp|string)\s*\(/', file_get_contents($file->getPathname()))) {
		$readers[] = $rel;
	}
}
sort($readers);
check(count($readers) === 0, 'no file outside ImageDecoder calls an imagecreatefrom* reader',
	$readers ? implode(', ', $readers) : 'none');

section('Writes the server makes during a page view');

$side_effect_ran = false;
$flag_inside = null;
$result = SystemBase::server_initiated_write(function () use (&$side_effect_ran, &$flag_inside) {
	$side_effect_ran = true;
	$flag_inside = SystemBase::$allow_get_mutation;
	return 'returned';
});
check($side_effect_ran, 'server_initiated_write() runs the write');
check($flag_inside === true, 'with the GET-write tripwire lifted');
check($result === 'returned', 'and hands back what the write returned');
check(SystemBase::$allow_get_mutation === false, 'then puts the tripwire back');

try {
	SystemBase::server_initiated_write(function () { throw new RuntimeException('boom'); });
} catch (RuntimeException $e) { /* expected */ }
check(SystemBase::$allow_get_mutation === false, 'and restores it when the write throws');

// ------------------------------------------- the undelete bug that started it

section('Undeleting undeletes');

// The delete and undelete branches of the admin question handler were
// copy-paste twins, and the undelete one still called soft_delete(). Nothing
// failed: the record stayed deleted and the page redirected as though it had
// worked. Driving the real handler is the only way to catch that again.
$regression = new Question(NULL);
$regression->set('qst_question', 'core_api_mechanical undelete ' . uniqid());
$regression->prepare();
$regression->save();

$_SESSION['loggedin']    = TRUE;
$_SESSION['usr_user_id'] = $staff->key;
$_SESSION['permission']  = 10;

require_once(PathHelper::getIncludePath('adm/logic/admin_question_logic.php'));

$saved_method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : null;
$_SERVER['REQUEST_METHOD'] = 'POST';

admin_question_logic(array('action' => 'delete', 'qst_question_id' => $regression->key));
$after_delete = new Question($regression->key, TRUE);
check($after_delete->get('qst_delete_time') !== NULL, 'the delete branch deletes');

admin_question_logic(array('action' => 'undelete', 'qst_question_id' => $regression->key));
$after_undelete = new Question($regression->key, TRUE);
check($after_undelete->get('qst_delete_time') === NULL,
	'and the undelete branch UNDELETES — it does not delete again',
	var_export($after_undelete->get('qst_delete_time'), true));

if ($saved_method === null) { unset($_SERVER['REQUEST_METHOD']); }
else { $_SERVER['REQUEST_METHOD'] = $saved_method; }
$regression->permanent_delete();

// --------------------------------------------- an unexposed action says so

section('An action without a descriptor fails loud');

// A logic function with no descriptor is not exposed. Answering "Unknown
// action" sends the caller hunting for a typo that is not there, so the error
// names the actual fix.
require_once(PathHelper::getIncludePath('includes/ApiLogicEndpoint.php'));

$resolve = new ReflectionMethod('ApiLogicEndpoint', 'resolveMeta');
check($resolve->invoke(null, 'no_such_action_at_all_zz') === null,
	'an action with no descriptor resolves to no metadata');

// Every exposed action must actually carry one — the codemod left no file
// declaring only the legacy companion, so a null here means a real gap.
$descriptorless = array();
foreach (glob(PathHelper::getIncludePath('logic') . '/*_logic.php') as $file) {
	$base = basename($file, '.php');
	$action = substr($base, 0, -6);
	$src = file_get_contents($file);
	// Only actions that declare a form builder are required to be exposed;
	// the rest are page logic and are deliberately not API actions.
	if (strpos($src, 'function ' . $base . '_form(') === false) continue;
	if (strpos($src, 'function ' . $base . '_descriptor(') === false) {
		$descriptorless[] = $action;
	}
}
check(count($descriptorless) === 0,
	'every action with a form builder carries a descriptor',
	$descriptorless ? implode(', ', $descriptorless) : 'all exposed');

// ------------------------------------------------- messages are spent on show

section('A message is spent when it is shown, not when it is read');

$_SESSION['saved_messages'] = array();
$_SERVER['REQUEST_URI'] = '/profile/account_edit';
$msg_page = new PublicPage();

$session->save_message(new DisplayMessage('Saved.', 'Done', NULL,
	DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'userbox'));

// Reading is free. This is the whole point: a page that will not display a
// message must be able to ask what is pending without destroying it.
$read = $session->get_messages('/profile/account_edit');
check(count($read) === 1, 'a pending message is readable');
$session->clear_clearable_messages();
check(count($session->get_messages('/profile/account_edit')) === 1,
	'and reading it did NOT consume it');

// The regression the old design could not express: a page that renders some
// OTHER slot must leave this message alone.
$other = $msg_page->render_messages('addressbox');
check($other === '', 'rendering a different slot emits nothing');
$session->clear_clearable_messages();
check(count($session->get_messages('/profile/account_edit')) === 1,
	'and leaves the message pending for the page that does show it');

// Rendering its own slot shows it...
$html = $msg_page->render_messages('userbox');
check(strpos($html, 'Saved.') !== false, 'rendering its own slot emits the message', $html);

// ...and spends it.
$session->clear_clearable_messages();
check(count($session->get_messages('/profile/account_edit')) === 0,
	'and showing it is what clears it');

// A sticky message survives being shown.
$_SESSION['saved_messages'] = array();
$session->save_message(new DisplayMessage('Stays.', 'Notice', NULL,
	DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'userbox', FALSE));
$msg_page->render_messages('userbox');
$session->clear_clearable_messages();
check(count($session->get_messages('/profile/account_edit')) === 1,
	'a message declared not clearable survives being shown');

// No view still hand-rolls the loop the helper replaced.
$handrolled = array();
foreach (array('views', 'theme', 'plugins') as $dir) {
	$walk = tree_walk(PathHelper::getIncludePath($dir));
	foreach ($walk as $file) {
		if ($file->getExtension() !== 'php') continue;
		if (strpos($file->getPathname(), '/views/') === false) continue;
		$src = file_get_contents($file->getPathname());
		if (preg_match('/foreach[^)]*display_messages[^)]*\)\s*\{\s*\R\s*if\s*\([^)]*->identifier/i', $src)) {
			$handrolled[] = basename($file->getPathname());
		}
	}
}
check(count($handrolled) === 0,
	'no view still filters display_messages by hand',
	$handrolled ? implode(', ', $handrolled) : 'all render through render_messages()');

$_SESSION['saved_messages'] = array();
unset($_SERVER['REQUEST_URI']);

// ----------------------------------------------------------------- get_local

section('Times render in the viewer timezone');

$_SESSION['timezone'] = 'America/Chicago';
$row = new Question(NULL);
$row->set('qst_question', 'core_api_mechanical time ' . uniqid());
$row->prepare();
$row->save();
$row = new Question($row->key, TRUE);

$utc = $row->get('qst_create_time');
check(!empty($utc), 'the saved row has a create time', (string)$utc);

$long  = $row->get_local('qst_create_time');
$short = $row->get_local('qst_create_time', 'Y-m-d');
check(is_string($long) && $long !== '', 'get_local() renders the field', $long);
check($short === substr($long_expected = LibraryFunctions::convert_time($utc, 'UTC', 'America/Chicago', 'Y-m-d'), 0, 10),
	'and honors the format argument', $short);
check($long === LibraryFunctions::convert_time($utc, 'UTC', 'America/Chicago', 'M j, Y g:i A T'),
	'and matches the conversion it replaces');

check($row->get_local('qst_delete_time') === FALSE,
	'an empty field renders as nothing, not as now');

// A column of type 'date' is a day, not a moment: west of UTC it is still that day.
$dated = new User(NULL);
$dated->set('usr_signup_date', '2026-12-27');
foreach (array('America/Chicago', 'Pacific/Auckland') as $zone) {
	$_SESSION['timezone'] = $zone;
	check($dated->get_local('usr_signup_date', 'M j, Y') === 'Dec 27, 2026',
		'a date column shows the day it holds to a viewer in ' . $zone, $dated->get_local('usr_signup_date', 'M j, Y'));
}

$_SESSION['timezone'] = 'UTC';
check($row->get_local('qst_create_time', 'Y-m-d H:i') === LibraryFunctions::convert_time($utc, 'UTC', 'UTC', 'Y-m-d H:i'),
	'and follows the session timezone when it changes');

$row->permanent_delete();

// A zone is renamed now and then, PHP knows only the current names, and an
// account, an event or the site setting keeps the name it was saved with: a
// zone built from one by hand throws, and one looked up in PHP's list is taken
// for no zone at all. LibraryFunctions::time_zone() and time_zone_name() read both.
$own_zones = array(
	'includes/LibraryFunctions.php' => 'time_zone() and time_zone_name() themselves',
	'data/users_addrs_class.php'    => 'the list people choose from',
	'includes/IcsHelper.php'        => 'the clock changes of a zone its callers have already read',
	'includes/SandboxRelay.php'     => 'a zone PHP itself named, read back from the sandbox',
);
$zone_builders = array();
foreach ($scan as $file) {
	if ($file->getExtension() !== 'php') continue;
	$rel = ltrim(str_replace(PathHelper::getBasePath(), '', $file->getPathname()), '/');
	if (preg_match('#^(specs|docs|cache|tests)/|(^|/)(vendor|tests)/#', $rel)) continue;
	if (preg_match('/new\s+\\\\?DateTimeZone\s*\(\s*[^\s\'")]|\b(timezone_open|date_default_timezone_set)\s*\(\s*[^\s\'")]|\btimezone_identifiers_list\s*\(|DateTimeZone::listIdentifiers\s*\(/',
		file_get_contents($file->getPathname()))) {
		$zone_builders[] = $rel;
	}
}
$unlisted = array_diff($zone_builders, array_keys($own_zones));
check(count($unlisted) === 0, 'a stored or sent zone name is read by LibraryFunctions::time_zone() or time_zone_name()',
	$unlisted ? implode(', ', $unlisted) : 'no other file builds one');
check(array_diff(array_keys($own_zones), $zone_builders) === array(), 'and every file listed here still builds one',
	implode(', ', array_diff(array_keys($own_zones), $zone_builders)));

// Refused where it is written: every column that holds a zone declares the rule.
$zone_columns = array();
$unruled = array();
foreach ($scan as $file) {
	if (substr($file->getFilename(), -10) !== '_class.php' || !preg_match('#/data/[^/]+$#', $file->getPathname())) continue;
	preg_match_all('/^\s*\'([a-z]{3}_\w*time_?zone)\'\s*=>\s*array\(.*$/m', file_get_contents($file->getPathname()), $m, PREG_SET_ORDER);
	foreach ($m as $line) {
		$zone_columns[] = $line[1];
		if (!preg_match('/\'time_zone\'\s*=>\s*true/', $line[0])) $unruled[] = $line[1];
	}
}
check(count($zone_columns) >= 9 && $unruled === array(), 'every time zone column declares the time_zone rule',
	$unruled ? 'without it: ' . implode(', ', $unruled) : implode(', ', $zone_columns));

// ------------------------------------------------------------ Setting::put()

section('Writing a setting programmatically');

check(cam_threw(function () { Setting::put('core_api_mechanical_undeclared_name', '1'); },
	'InvalidArgumentException'),
	'put() refuses a name no declaration mentions');

check(cam_threw(function () { Setting::put('', '1'); }, 'InvalidArgumentException'),
	'and refuses an empty name');

$settings = Globalvars::get_instance();
$declared = 'protocol_observed_scheme';
$before = $settings->get_setting($declared);
Setting::put($declared, $before === 'https' ? 'https' : (string)$before);
check(true, 'put() accepts a declared name');

// --------------------------------------------------- descriptors, one spelling

section('One metadata companion');

$stray = array();
$it = tree_walk(PathHelper::getIncludePath('logic'));
foreach ($it as $file) {
	if ($file->getExtension() !== 'php') continue;
	if (strpos(file_get_contents($file->getPathname()), '_logic_api(') !== false) {
		$stray[] = $file->getFilename();
	}
}
check(count($stray) === 0, 'no logic file still declares the legacy companion',
	$stray ? implode(', ', $stray) : 'none');

// ------------------------------------------------ edit forms know their record

section('An edit form knows which record it edits');

$edited = new Question(NULL);
$edited->set('qst_question', 'core_api_mechanical form ' . uniqid());
$edited->prepare();
$edited->save();

/** The markup one form emits, however the writer chooses to deliver it. */
function cam_form_html($form_id, array $options) {
	ob_start();
	$fw = new FormWriterV2HTML5($form_id, $options);
	$out = (string)$fw->begin_form();
	$fw->textinput('qst_question', 'Question');
	$out .= (string)$fw->end_form();
	return ob_get_clean() . $out;
}

$html = cam_form_html('cam_edit_form', array('model' => $edited));
check(strpos($html, 'name="edit_primary_key_value" value="' . $edited->key . '"') !== false,
	'a form handed a saved record emits its key');

$fresh_html = cam_form_html('cam_new_form', array('model' => new Question(NULL)));
check(strpos($fresh_html, 'edit_primary_key_value') === false,
	'a form handed a new record emits none');

$optout_html = cam_form_html('cam_dup_form',
	array('model' => $edited, 'edit_primary_key_value' => null));
check(strpos($optout_html, 'edit_primary_key_value') === false,
	'and an explicit null opts a duplicate-record form out');

$edited->permanent_delete();

harness_finish();
