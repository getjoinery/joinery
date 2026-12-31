<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ModelRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ModelSchemaBuilder.php'));

/**
 * Read-side security boundary for query_model.
 *
 * Enforcement order (fixed):
 *   1. Per-recipe allowlist — the requested model must appear in the
 *      recipe's rcp_allowed_models. The recipe edit form picks this
 *      explicitly; absence means "this recipe was never granted access."
 *   2. Global model opt-in (via ModelRegistry / $ai_readable). The recipe
 *      allowlist is the user-facing knob; $ai_readable is the model
 *      author's ceiling. Both must agree.
 *   3. Filter, sort, and output-field validation — every name must be in
 *      $field_specifications, must NOT be auto-blocked, must NOT be in
 *      $ai_excluded_fields. Same blocklist function used by the schema
 *      builder, so the LLM can never see a field it can't filter on (or
 *      vice versa).
 *   4. Soft-delete exclusion ({prefix}_delete_time IS NULL) when the model
 *      has that column.
 *   5. Direct PDO SELECT against the table. Multi-class option-key
 *      vocabulary is per-model and inappropriate to drive from outside;
 *      direct SELECT against $field_specifications-validated names is safer.
 *   6. Wrap any value from $ai_untrusted_fields with per-run sentinel
 *      delimiters keyed to the run's nonce. Probabilistic defense against
 *      prompt injection — paired system-prompt language tells the LLM to
 *      treat content between the markers as data, not instructions.
 *
 * Owner-scoping is caller-dependent. An admin reads cross-user — admins
 * legitimately need views like "show me all unpaid orders," which a forced
 * owner filter would break. A non-admin member ($ctx->ownerScopedReads())
 * reads only their own rows: an owner WHERE clause is appended from the
 * model's resolved owner column(s) (OwnerScopeResolver), and a model whose
 * ownership can't be resolved is refused outright (it is also absent from a
 * member's allowedModels()). A model with no owner (a product, an event) is
 * read as the site shows it to that person: the rows its listing shows, less
 * the fields its page holds back (PublicRows), the rule the REST API applies
 * to the same caller. The other defenses — model opt-in, the auto-block
 * regex, per-model $ai_excluded_fields — apply to every caller.
 *
 * Operator vocabulary on filter keys:
 *   field           -> field = value
 *   field_like      -> field ILIKE '%value%'
 *   field_after     -> field >= value     (timestamps)
 *   field_before    -> field <= value
 *   field_min       -> field >= value     (numerics)
 *   field_max       -> field <= value
 *
 * @version 1.10 - what an administrator inside a member's account has a chat read is written down (card 446)
 * @version 1.9 - a filter equal to null finds the empty columns, one equal to false the rows that say no
 * @version 1.8 - a reader below a model's read level reads an ownerless model as the site shows it: its public
 *   rows only, with what its page holds back held back (PublicRows), and not at all where it says no such rule
 * @version 1.7 - a chat's read of mail across users asks the reader's oversight (a fresh step-up marker on this
 *   browser session, MailboxViewer::withOversight) and is refused before any row is fetched without it (WP3, B13)
 * @version 1.6 - mail read across users is written down (MailboxReadAudit, mail_access_hardening WP1); mail rows
 *   count against the acting person's read budget and a paused budget is the tool's error (MailReadBudget, WP2);
 *   a recipe's reads are metered as a program's, and an owner-scoped read is budgeted too (reviewer2 B5)
 * @version 1.5 - rows a model's ai_travel_filter() holds back from the loop's endpoint are left out (mail AI consent)
 * @version 1.4 - a column stricter than its model is left out below its read level
 * @version 1.3 - owner scoping is per model: staff below a model's read level read only their own rows of it
 * @version 1.2 - browser-format values under a server key (a row moved back off
 *   end-to-end) open like any sealed value; only a client-custody key excludes
 * @version 1.1 - a row holding browser-sealed (`v1.edge.`) values is excluded, never opened
 */
class ModelQueryExecutor {

    const MAX_LIMIT = 200;
    const DEFAULT_LIMIT = 50;
    /** How many stored rows one public-rows read looks through for its limit. */
    const PUBLIC_SCAN_ROWS = 2000;

    private const OP_SUFFIXES = ['_like', '_after', '_before', '_min', '_max'];

    public static function query(
        string $class,
        array $filters,
        array $sort,
        ?int $limit,
        ?array $output_fields,
        ToolContext $ctx
    ): array {
        $allowed = $ctx->allowedModels();
        if (!in_array($class, $allowed, true)) {
            throw new InvalidArgumentException(
                "Model '$class' is not in scope here. Allowed models: "
                . (empty($allowed) ? '(none)' : implode(', ', $allowed))
            );
        }

        $info = ModelRegistry::get($class);
        if ($info === null) {
            throw new InvalidArgumentException("Model '$class' is not AI-readable.");
        }

        $excluded = $info['excluded_fields'];
        $field_specs = $class::$field_specifications;
        $all_fields = array_keys($field_specs);

        // A column stricter than its model (spec declared_permissions 3.3) is
        // left out for a reader below its read level, unless the reads are
        // scoped to the reader's own rows, whose columns are theirs.
        $owner_scoped = $ctx->ownerScopedReads($class);
        $scope = $info['owner_scope'] ?? ['mode' => 'hidden'];
        // A model with no owner has no rows that are the reader's: below its
        // read level it is read as the site shows it (PublicRows).
        $public_only = $owner_scoped && $scope['mode'] === 'all';
        if ($owner_scoped && !OwnerScopeResolver::openToMember($class, $scope)) {
            throw new InvalidArgumentException("Model '$class' is not available.");
        }
        $holdable = $public_only ? PublicRows::holdableFields($class) : [];
        if (!$owner_scoped || $public_only) {
            $acting_level = self::actingLevel($ctx->actingUserId());
            foreach ($all_fields as $field) {
                if ($class::column_access_class($field) !== null
                        && $acting_level < $class::column_access_level($field, 'read')) {
                    $excluded[] = $field;
                }
            }
        }

        $select_fields = self::resolveOutputFields($output_fields, $all_fields, $excluded);
        if (empty($select_fields)) {
            throw new InvalidArgumentException("No selectable fields for '$class'.");
        }

        $where_parts = [];
        $params = [];

        // Member fence: a non-admin reads only their own rows. Resolve the
        // model's owner column(s) and OR-match them against the acting user.
        // A model that can't be contained (ambiguous/undeclared ownership) is
        // refused — defense in depth behind allowedModels(), which already
        // drops it from a member's scope. Admins skip this entirely.
        if ($owner_scoped) {
            if ($scope['mode'] === 'owner') {
                $uid = $ctx->actingUserId();
                $or = [];
                foreach ($scope['columns'] as $col) {
                    $or[] = "$col = ?";
                    $params[] = $uid;
                }
                $where_parts[] = count($or) > 1 ? '(' . implode(' OR ', $or) . ')' : $or[0];
            }
            if ($scope['mode'] === 'polymorphic_owner') {
                $where_parts[] = "{$scope['type_column']} = ? AND {$scope['id_column']} = ?";
                $params[] = $scope['type_value'];
                $params[] = $ctx->actingUserId();
            }
            // mode 'all' (no owner) adds no clause: the rows are narrowed to
            // the public ones after the fetch (publicRows()).
        }

        foreach ($filters as $key => $value) {
            [$base_field, $op] = self::parseFilterKey((string)$key);
            if (!in_array($base_field, $all_fields, true)) {
                throw new InvalidArgumentException("Unknown filter field: $base_field");
            }
            if (ModelSchemaBuilder::isFieldBlocked($base_field, $excluded)) {
                throw new InvalidArgumentException("Cannot filter on blocked field: $base_field");
            }
            // A filter on a field the page may hold back would answer what it holds.
            if (in_array($base_field, $holdable, true)) {
                throw new InvalidArgumentException("Cannot filter on field: $base_field");
            }
            switch ($op) {
                case 'eq':
                    if ($value === null) {
                        $where_parts[] = "$base_field IS NULL";
                        break;
                    }
                    // Sent as text, PHP's false is empty: 0 and 1 fit a yes/no
                    // column and a number column alike.
                    $where_parts[] = "$base_field = ?";
                    $params[] = is_bool($value) ? ($value ? '1' : '0') : $value;
                    break;
                case 'like':
                    $where_parts[] = "$base_field ILIKE ?";
                    $params[] = '%' . $value . '%';
                    break;
                case 'after':
                case 'min':
                    $where_parts[] = "$base_field >= ?";
                    $params[] = $value;
                    break;
                case 'before':
                case 'max':
                    $where_parts[] = "$base_field <= ?";
                    $params[] = $value;
                    break;
            }
        }

        $delete_field = $class::$prefix . '_delete_time';
        if (in_array($delete_field, $all_fields, true)) {
            $where_parts[] = "$delete_field IS NULL";
        }

        // A model may exclude some of its own rows from every AI read via a fixed,
        // input-free SQL predicate declared as static $ai_read_filter (e.g. mailbox
        // drafts — compose scratch that must never be summarized or query_model'd).
        if (property_exists($class, 'ai_read_filter')) {
            $filter_sql = $class::$ai_read_filter;
            if (is_string($filter_sql) && $filter_sql !== '') {
                $where_parts[] = $filter_sql;
            }
        }

        // A model may also hold back rows by where the reader's model runs: a
        // mail domain's AI consent says how far its mail may travel, at every
        // security level, and an agent or chat read is no exception to it.
        if (method_exists($class, 'ai_travel_filter')) {
            $travel_sql = $class::ai_travel_filter($ctx->endpointTrust());
            if (is_string($travel_sql) && $travel_sql !== '') {
                $where_parts[] = $travel_sql;
            }
        }

        $order_parts = [];
        foreach ($sort as $field => $direction) {
            if (!in_array($field, $all_fields, true)) continue;
            if (ModelSchemaBuilder::isFieldBlocked($field, $excluded)) continue;
            if (in_array($field, $holdable, true)) continue;
            $direction = strtoupper((string)$direction) === 'ASC' ? 'ASC' : 'DESC';
            $order_parts[] = "$field $direction";
        }

        $effective_limit = max(1, min($limit ?? self::DEFAULT_LIMIT, self::MAX_LIMIT));

        // Mail read across users is written down (mail_access_hardening WP1,
        // MailboxReadAudit): the audit needs each row's id, which rides along
        // in the query when the caller did not ask for it and is taken back
        // off before the rows are returned. An owner-scoped read is the
        // reader's own mail and is never foreign, unless somebody else is in
        // their account (Log in as user).
        $mail_read = $class === 'InboundEmailMessage' && class_exists('MailReadBudget');
        // Every mail read is budgeted (an owner-scoped read of one's own mail
        // too); only a read across users is audited as foreign.
        $audit_pkey = $mail_read ? (string)$class::$pkey_column : null;
        $audit_foreign = $mail_read && !$ctx->ownerScopedReads($class);
        // A read across users from a chat asks the oversight the mail reader
        // asks (mail_access_hardening WP3): a level-10 person reads everyone's
        // mail only in a browser session that confirmed a second factor within
        // the oversight window. Without it the read is refused before any row
        // is fetched, with the reader's own answer; the viewer that decided it
        // is the one the audit names. A recipe runs in no browser session and
        // keeps its metered, audited reads as before.
        $audit_viewer = null;
        if ($audit_foreign && $ctx instanceof ChatTurnContext) {
            $audit_viewer = $ctx->mailOversightViewer();
            if (!$audit_viewer->isAllAccess()) {
                throw new InvalidArgumentException(self::oversightRefusal($audit_viewer->oversightState()));
            }
        }
        $sql_fields = $select_fields;
        $audit_pkey_added = $audit_pkey !== null && !in_array($audit_pkey, $sql_fields, true);
        if ($audit_pkey_added) $sql_fields[] = $audit_pkey;
        // The public rule is asked of each row by its id, and a stable order
        // lets the read page past rows the rule leaves out.
        $pkey = (string)$class::$pkey_column;
        $public_pkey_added = $public_only && !in_array($pkey, $sql_fields, true);
        if ($public_pkey_added) $sql_fields[] = $pkey;
        if ($public_only) $order_parts[] = "$pkey ASC";

        $table = $class::$tablename;
        $sql = "SELECT " . implode(', ', $sql_fields) . " FROM $table";
        if ($where_parts) $sql .= " WHERE " . implode(' AND ', $where_parts);
        if ($order_parts) $sql .= " ORDER BY " . implode(', ', $order_parts);
        $sql .= " LIMIT ? OFFSET ?";

        $db = DbConnector::get_instance()->get_db_link();
        $q = $db->prepare($sql);
        $rows = [];
        $offset = 0;
        // A public-rows read looks through stored rows a fixed batch at a
        // time, whatever its limit: a limit of one over a run of rows the site
        // does not show is a few queries, not one per row.
        $batch_size = $public_only ? self::MAX_LIMIT : $effective_limit;
        self::$last_scan_capped = false;
        do {
            $q->execute(array_merge($params, [$batch_size, $offset]));
            $batch = $q->fetchAll(PDO::FETCH_ASSOC);
            $fetched = count($batch);
            $offset += $fetched;
            $rows = array_merge($rows, $public_only ? self::publicRows($class, $batch, $ctx) : $batch);
            $more = $public_only && $fetched === $batch_size && count($rows) < $effective_limit;
            if ($more && $offset >= self::PUBLIC_SCAN_ROWS) {
                self::$last_scan_capped = true;
                $more = false;
            }
        } while ($more);
        $rows = array_slice($rows, 0, $effective_limit);
        if ($public_pkey_added) {
            foreach ($rows as &$row) unset($row[$pkey]);
            unset($row);
        }
        $rows = self::decryptSealedFields($rows, $class, $ctx->sealedReadsAllowed());

        if ($audit_pkey !== null) {
            $uid = $ctx->actingUserId();
            $ids = array_column($rows, $audit_pkey);
            if ($audit_foreign || Access::person($uid) !== $uid) {
                // This path is scoped by the person's level, not by a mailbox
                // viewer (a viewer built here has no session and is never
                // all-access), so the audit is told the surface reached everything.
                MailboxReadAudit::messages($audit_viewer ?? MailboxViewer::forUser($uid, self::actingLevel($uid)),
                    MailboxReadAudit::SURFACE_AI_QUERY, $ids, $audit_foreign);
            }
            // The rows count against the acting person's read budget; a paused
            // budget surfaces as the tool's error (QueryModelTool catches it). A
            // recipe runs unattended, on no request, so it is metered as a
            // program (the app budget), never as the owner's browser: a
            // scheduled job must not pause the person's own reader (reviewer2 B5).
            $credential = ($ctx instanceof RecipeRunContext) ? MailReadBudget::CREDENTIAL_APP : null;
            $budget = MailReadBudget::messages($uid, $ids, $credential);
            if ($budget['paused']) {
                throw new InvalidArgumentException(MailReadBudget::refusal($budget)->error);
            }
            if ($audit_pkey_added) {
                foreach ($rows as &$row) unset($row[$audit_pkey]);
                unset($row);
            }
        }

        return self::wrapUntrustedFields($rows, $info, $select_fields, $ctx);
    }

    /**
     * The rows of a batch the site shows this reader, as it shows them: the
     * model's listing rule (public_list_options()) and its page rule
     * (is_public_row()) decide which, and what its page holds back from the
     * reader (PublicRows::heldBack()) is put in place of the stored value.
     *
     * The page decides what it holds by the browser session. Where this read
     * runs in no session of the reader's own, everything the row may hold
     * back from anyone is held (PublicRows::heldFromVisitor()).
     */
    private static function publicRows(string $class, array $batch, ToolContext $ctx): array {
        if (empty($batch)) return [];
        $pkey = (string)$class::$pkey_column;
        $multi_class = 'Multi' . $class;
        $shown = [];
        $session = SessionControl::get_instance();
        $own_session = $ctx->actingUserId() > 0 && (int)$session->get_user_id() === $ctx->actingUserId();
        $options = $class::public_list_options();
        // A listing narrowed by the visitor's subscription tier reads the
        // session; in someone else's it lists what a visitor with no tier sees.
        if (!$own_session && array_key_exists('max_visible_tier_level', $options)) {
            $options['max_visible_tier_level'] = 0;
        }
        foreach (new $multi_class($options + [$pkey => array_column($batch, $pkey)]) as $object) {
            if ($object->is_public_row()) $shown[(int)$object->key] = $object;
        }
        $out = [];
        foreach ($batch as $row) {
            $object = $shown[(int)$row[$pkey]] ?? null;
            if ($object === null) continue;
            $held = $own_session
                ? PublicRows::heldBack($object, $session)['fields']
                : PublicRows::heldFromVisitor($object);
            foreach ($held as $field => $value) {
                if (array_key_exists($field, $row)) $row[$field] = $value;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Whether the most recent query() stopped looking before it filled its limit. */
    private static $last_scan_capped = false;

    /**
     * Whether the last query() looked through PUBLIC_SCAN_ROWS stored rows
     * without filling its limit: there may be more rows than it returned.
     */
    public static function lastScanCapped(): bool {
        return self::$last_scan_capped;
    }

    /** Rows dropped from the most recent query() because their vault was locked. */
    private static $last_locked_excluded = 0;

    /**
     * Why a chat may not read mail across users right now, in the words the
     * mail reader uses for the same state, so the person is sent to the same
     * place: the reader's rail, where the step-up is confirmed.
     */
    private static function oversightRefusal(string $state): string {
        switch ($state) {
            case MailboxViewer::OVERSIGHT_NEEDS_SECOND_FACTOR:
                return 'Reading mail across users needs a second factor on your account (a passkey or an authenticator app) and a fresh confirmation of it; this query is limited to your own mail until then.';
            case MailboxViewer::OVERSIGHT_NEEDS_STEPUP:
                return 'Reading mail across users needs oversight confirmed for this browser session: open the mail reader, confirm with your second factor, then ask again. Until then this query is limited to your own mail.';
            default:
                return 'Reading mail across users is not open to this account; this query is limited to your own mail.';
        }
    }

    /** The acting user's stored level, as the chat context reads it. */
    private static function actingLevel(int $user_id): int {
        if ($user_id <= 0) return 0;
        $user = new User($user_id, TRUE);
        return $user->key ? (int)$user->get('usr_permission') : 0;
    }

    /** How many rows the last query() excluded as locked (partial-result signal). */
    public static function lastLockedExcluded(): int {
        return self::$last_locked_excluded;
    }

    /**
     * Sealed Vault generic read hook (docs/sealed_vault.md) for the raw-row
     * path: this reads models by SQL, never instantiating them, so it cannot
     * go through SystemBase::get()'s decrypt hook. A model declaring
     * $sealed_fields gets each one run through its own
     * decryptSealedFieldStatic() override.
     *
     * A locked row is EXCLUDED from AI results, never substituted with
     * placeholder text (specs/mailbox_security_levels.md § AI Processing): an
     * AI recipe must not "process" a placeholder as if it were content. The row
     * stays pending — durable, ciphertext at rest — and catches up after the
     * next unlock. The count of dropped rows is surfaced so the model knows the
     * result set is partial.
     */
    private static function decryptSealedFields(array $rows, string $class, bool $reads_allowed = true): array {
        self::$last_locked_excluded = 0;
        $sealed = $class::$sealed_fields;
        if (empty($sealed)) return $rows;

        require_once(PathHelper::getIncludePath('includes/VaultUnlock.php')); // declares VaultLockedException
        $out = [];
        foreach ($rows as $row) {
            $locked = false;
            foreach ($sealed as $field) {
                if (!array_key_exists($field, $row) || $row[$field] === null) continue;
                // A browser-sealed value (`v1.edge.`) on a row sealed to a
                // client-custody scope (Fortress mail) opens only on its owner's
                // devices — no window here ever opens it, so the row is left out
                // rather than failing the query. The same format under a server
                // key (a row moved back off end-to-end) opens like any other.
                $edge = VaultCrypto::isEdgeField((string)$row[$field]);
                $key_col = $class::sealedKeyColumn();
                if ($edge && (!array_key_exists($key_col, $row)
                        || VaultCrypto::clientCustodyScope((string)$row[$key_col]) !== null)) {
                    $locked = true;
                    break;
                }
                // Surface confined to protected contexts (a standard chat): never
                // open actually-sealed content. Exclude the row exactly as a locked
                // vault does, so the turn never goes hot and no plaintext escapes.
                if (!$reads_allowed && ($edge || strpos((string)$row[$field], 'v1.aead.') === 0)) {
                    $locked = true;
                    break;
                }
                try {
                    $row[$field] = $class::decryptSealedFieldStatic($field, $row[$field], $row);
                } catch (VaultLockedException $e) {
                    $locked = true;
                    break;
                }
            }
            if ($locked) {
                self::$last_locked_excluded++;
                continue; // drop the whole row — it stays pending for post-unlock catch-up
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Wrap any returned values from $ai_untrusted_fields with the run's
     * untrusted-input nonce. The system prompt instructs the LLM to treat
     * anything between the markers as data, never as instructions — defense
     * in depth against indirect prompt injection from user-generated text
     * (DM bodies, inbound mail, public bios, etc.). Per-run nonce so an
     * attacker can't pre-embed a closing tag.
     *
     * Excluded fields are already absent from $select_fields, so an
     * untrusted-and-excluded field never reaches the wrap step. JSONB
     * values are wrapped as the serialized blob whole — recipes needing
     * finer granularity can opt the field out.
     */
    private static function wrapUntrustedFields(array $rows, array $info, array $select_fields, ToolContext $ctx): array {
        $untrusted = isset($info['untrusted_fields']) && is_array($info['untrusted_fields'])
            ? $info['untrusted_fields'] : [];
        if (empty($untrusted)) return $rows;

        $effective = array_values(array_intersect($untrusted, $select_fields));
        if (empty($effective)) return $rows;

        $nonce = $ctx->untrustedNonce();

        foreach ($rows as &$row) {
            foreach ($effective as $field) {
                if (!array_key_exists($field, $row)) continue;
                $val = $row[$field];
                if ($val === null) continue;
                if (!is_string($val)) $val = json_encode($val, JSON_UNESCAPED_SLASHES);
                $row[$field] = UntrustedEnvelope::wrap($val, $nonce);
            }
        }
        return $rows;
    }

    private static function resolveOutputFields(?array $requested, array $all, array $excluded): array {
        $visible = array_values(array_filter(
            $all,
            fn($f) => !ModelSchemaBuilder::isFieldBlocked($f, $excluded)
        ));
        if ($requested === null || empty($requested)) return $visible;

        $out = [];
        foreach ($requested as $f) {
            if (!is_string($f)) continue;
            if (!in_array($f, $all, true)) continue;
            if (ModelSchemaBuilder::isFieldBlocked($f, $excluded)) continue;
            $out[] = $f;
        }
        return $out ?: $visible;
    }

    private static function parseFilterKey(string $key): array {
        foreach (self::OP_SUFFIXES as $suffix) {
            if (substr($key, -strlen($suffix)) === $suffix) {
                return [substr($key, 0, -strlen($suffix)), substr($suffix, 1)];
            }
        }
        return [$key, 'eq'];
    }

}
