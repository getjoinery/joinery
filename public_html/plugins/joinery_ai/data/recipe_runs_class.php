<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class RecipeRunException extends SystemBaseException {}

class RecipeRun extends SystemBase {

    public static $prefix = 'rcr';
    public static $tablename = 'rcr_recipe_runs';
    public static $access_class = 'config';
    public static $write_permission = 10;   // written by the runner; a manual edit is 10
    public static $pkey_column = 'rcr_recipe_run_id';

    protected static $foreign_key_actions = array(
        // 'rcp' prefix collides: convention would resolve to RelayCloudProvision, not Recipe
        'rcr_rcp_recipe_id' => array('action' => 'permanent_delete', 'source_class' => 'Recipe'),
        // The run holds what it read of this person's mail and records.
        'rcr_owner_user_id' => array('action' => 'permanent_delete', 'source_table' => 'usr_users'),
    );

    const STATUS_PENDING    = 'pending';
    const STATUS_RUNNING    = 'running';
    const STATUS_SUCCESS    = 'success';
    const STATUS_FAILED     = 'failed';
    const STATUS_TIMEOUT    = 'timeout';
    const STATUS_SKIPPED    = 'skipped';
    const STATUS_INCOMPLETE = 'incomplete';
    const STATUS_CANCELLED  = 'cancelled';

    const TRIGGER_SCHEDULE = 'schedule';
    const TRIGGER_MANUAL   = 'manual';
    // A slice run inside the owner's open vault window, because the recipe's
    // job reads sealed content and so can never run from cron
    // (specs/in_window_deferred_work.md).
    const TRIGGER_WINDOW   = 'window';

    public static $field_specifications = array(
        'rcr_recipe_run_id'            => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
        'rcr_rcp_recipe_id'     => array('type'=>'int8', 'required'=>true),
        // Whom it ran as: set when the run starts, and kept when the recipe is
        // given another owner. Empty on a run that has not started, and on one
        // whose recipe has had one owner throughout.
        'rcr_owner_user_id'     => array('type'=>'int4'),
        'rcr_started_time'      => array('type'=>'timestamp(6)', 'default'=>'now()'),
        'rcr_completed_time'    => array('type'=>'timestamp(6)'),
        'rcr_status'            => array('type'=>'varchar(20)', 'default'=>'pending'),
        'rcr_trigger'           => array('type'=>'varchar(20)', 'default'=>'schedule'),
        'rcr_input_tokens'      => array('type'=>'int4', 'default'=>0),
        'rcr_output_tokens'     => array('type'=>'int4', 'default'=>0),
        // Served from and written to the provider's prompt cache, apart from
        // rcr_input_tokens (the uncached input).
        'rcr_cache_read_tokens'  => array('type'=>'int4', 'default'=>0),
        'rcr_cache_write_tokens' => array('type'=>'int4', 'default'=>0),
        'rcr_cost_estimate'     => array('type'=>'numeric(10,4)', 'default'=>0),
        // What actually ran this. Before a resolver picked the model, the model
        // was typed on the recipe and sat there in front of you; now the choice
        // is a consequence of a grading in a shipped file, so "which model ran
        // this?" has to be answerable from history. Cost is derived from
        // rcr_model rather than from the recipe's (usually empty) pin — which is
        // also what stops an unpinned recipe on a paid endpoint recording $0.
        // See specs/joinery_ai_model_capability_resolution.md §8.
        'rcr_model'             => array('type'=>'varchar(100)'),
        'rcr_endpoint'          => array('type'=>'varchar(50)'),
        'rcr_output'            => array('type'=>'text'),
        'rcr_error'             => array('type'=>'text'),
        // 'text', not jsonb: on a sealed run this holds an AEAD blob, which is
        // not valid JSON. writeContent() json_encodes before sealing and
        // toolCalls() json_decodes after opening, so every reader sees an array
        // either way.
        'rcr_tool_calls'        => array('type'=>'text'),
        'rcr_workspace_before'  => array('type'=>'text'),
        'rcr_workspace_after'   => array('type'=>'text'),
        'rcr_kill_requested'    => array('type'=>'bool', 'default'=>false),
        // What the PLATFORM says happened, as opposed to what the model or the
        // content said — a reaper verdict, an admin cancellation. Never sealed:
        // it is written by cron and by other people's admin sessions, neither of
        // which holds the owner's key, and it never quotes what the run read.
        'rcr_status_note'       => array('type'=>'varchar(120)'),
        // Sealed Vault columns (docs/sealed_vault.md). A run that read protected
        // material is protected material; see $sealed_fields below.
        'rcr_content_sealed'       => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
        'rcr_sealed_key'           => array('access_class' => 'keys', 'type'=>'text', 'is_nullable'=>true),
        'rcr_sealed_owner_user_id' => array('type'=>'int8', 'is_nullable'=>true),
        'rcr_key_generation'       => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0),
        'rcr_create_time'       => array('type'=>'timestamp(6)', 'default'=>'now()'),
        'rcr_delete_time'       => array('type'=>'timestamp(6)'),
    );

    // rcr_tool_calls is plain 'text' so a sealed run can hold ciphertext; the
    // encode/decode happens either side of the seal instead.
    public static $json_vars = array();

    /**
     * Every column that can carry what the run READ, as opposed to what it did
     * (specs/implemented/sealed_content_egress.md § Layer 1).
     *
     * A run against a standard mailbox holds nothing protected here and stays
     * plaintext and fully searchable. A run against a sealed one holds subjects
     * lifted out of encrypted mail, model summaries of encrypted bodies, and —
     * in agent mode — whole tool outputs. Same model, same columns, different
     * answer per row, which is why the flag is on the row.
     *
     * The counts, timings, tokens, cost and status are NOT here: those describe
     * the run, not its source, and history has to render from them with the
     * vault locked.
     */
    public static $sealed_fields = array(
        'rcr_output', 'rcr_tool_calls', 'rcr_error',
        'rcr_workspace_before', 'rcr_workspace_after',
    );

    // A run seals at start (sealToOwner() mints the DEK before there is any
    // output) and re-seals each column under that same key as the run produces
    // it, so the sealing path is the run's, not save()'s.
    public static $seal_on_save = false;

    /**
     * A run and what it read belong to the person it ran as. One that names
     * nobody (rcr_owner_user_id) is its recipe's owner's, read through the
     * stored recipe id.
     */
    public function access_owner_is($user_id): bool {
        if ((int)$user_id <= 0) return false;
        $ran_as = (int)$this->access_stored('rcr_owner_user_id');
        if ($ran_as > 0) return $ran_as === (int)$user_id;
        $stmt = DbConnector::get_instance()->get_db_link()->prepare(
            'SELECT rcp_owner_user_id FROM rcp_recipes WHERE rcp_recipe_id = ?');
        $stmt->execute(array((int)$this->access_stored('rcr_rcp_recipe_id')));
        return (int)$stmt->fetchColumn() === (int)$user_id;
    }

    /**
     * The recipe is being given another owner: every run that has started stays
     * with $owner_id, whom it ran as. One still waiting will run as the new one.
     */
    public static function keepWithOwner(int $recipe_id, int $owner_id): void {
        DbConnector::get_instance()->get_db_link()->prepare(
            'UPDATE rcr_recipe_runs SET rcr_owner_user_id = ?
              WHERE rcr_rcp_recipe_id = ? AND rcr_owner_user_id IS NULL AND rcr_status <> ?')
            ->execute(array($owner_id, $recipe_id, self::STATUS_PENDING));
    }

    /** The row DEK for this run, held for the run's duration. Never persisted. */
    private $content_dek = null;

    /**
     * Plaintext of the content columns this instance has written, so the runner
     * can read back what it just wrote without a decrypt round-trip — and
     * without keeping plaintext in $this->data, where a later get() would find
     * it sitting in a column the database has as ciphertext.
     */
    private $content_plain = array();

    /**
     * Mark this run protected and mint its key, before a single byte of what it
     * reads is written anywhere. Called at run start when the recipe's source is
     * sealed — sealing needs only the owner's public key, so this cannot fail
     * for want of an unlock window, and the run stays writable even if the
     * window lapses halfway through.
     */
    public function sealToOwner(UserEncryptionVault $vault): void {
        $this->content_dek = static::sealColumns(intval($this->key), $vault, array());
        $this->set_as_stored('rcr_content_sealed', true);
    }

    /**
     * The DEK for an already-sealed run, unwrapped in-window on first use and
     * cached. Returns null when the window is closed — the caller then declines
     * to write content rather than writing it in the clear.
     */
    private function contentDek(): ?string {
        if ($this->content_dek !== null) {
            return $this->content_dek;
        }
        require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
        require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
        $owner = (int)($this->data->rcr_sealed_owner_user_id ?? 0);
        $key   = (string)($this->data->rcr_sealed_key ?? '');
        if ($owner <= 0 || $key === '') {
            return null;
        }
        $vault_key = VaultUnlock::secretKey($owner);
        if ($vault_key === null) {
            return null;
        }
        $crypto = new VaultCrypto();
        $this->content_dek = $crypto->openItemDek($key, $vault_key);
        return $this->content_dek;
    }

    /**
     * Persist content columns, sealing them when this run is sealed.
     *
     * The ONLY correct way to write rcr_output / rcr_tool_calls / rcr_error /
     * the workspace pair. A plain save() cannot do it: on a sealed row it skips
     * those columns by design (docs/sealed_vault.md § Writing), so a value set
     * and saved would be silently dropped.
     *
     * On an unsealed run this is a plain UPDATE and nothing changes. On a sealed
     * one with no key available — the window lapsed, or something out-of-band
     * is writing — the content is DROPPED rather than stored in the clear. That
     * is the correct direction to fail: a run log missing a line is recoverable,
     * a decrypted subject sitting in a plaintext column is not.
     *
     * @param array $columns column name => plaintext value
     */
    public function writeContent(array $columns): void {
        if (intval($this->key) <= 0 || empty($columns)) {
            return;
        }
        $sealed = array();
        $plain  = array();
        foreach ($columns as $col => $value) {
            if (in_array($col, static::$sealed_fields, true)) {
                $sealed[$col] = $value;
            } else {
                $plain[$col] = $value;
            }
        }
        if (!empty($sealed)) {
            if ($this->rowIsSealed()) {
                $dek = $this->contentDek();
                if ($dek !== null) {
                    static::sealColumns(intval($this->key), null, $sealed, $dek);
                }
            } else {
                $plain = array_merge($plain, $sealed);
            }
        }
        if (!empty($plain)) {
            static::updateColumns(intval($this->key), $plain);
        }
        // On a sealed run the database now holds ciphertext, so $this->data must
        // NOT keep the plaintext — a later get() would find a plaintext value in
        // a sealed column and rightly call it corruption. The plaintext lives in
        // the read-back cache instead.
        $sealed_row = $this->rowIsSealed();
        foreach ($columns as $col => $value) {
            $this->content_plain[$col] = $value;
            $this->data->$col = ($sealed_row && isset($sealed[$col])) ? null : $value;
        }
    }

    /**
     * save() for the non-content columns, then writeContent() for whatever
     * content the caller set — so an existing `set(); save()` call site stays
     * correct on a sealed run instead of quietly losing its content.
     */
    public function saveContent() {
        // Only what the caller set: after a save the copy holds the row's
        // ciphertext, which must not be sealed again as though it were content.
        $content = array();
        $changed = $this->changed_columns();
        foreach (static::$sealed_fields as $col) {
            if (in_array($col, $changed, true) && $this->data->$col !== null) {
                $content[$col] = $this->data->$col;
            }
        }
        $result = $this->save();
        if (!empty($content)) {
            $this->writeContent($content);
        }
        return $result;
    }

    // Targeted UPDATE of exactly these columns — SystemBase::updateColumns().

    /**
     * The tool-call trace as an array, whatever the storage shape. Returns []
     * for an empty column and for a sealed run the caller cannot open, so a
     * history page renders outside an unlock window instead of throwing.
     */
    public function toolCalls(): array {
        $raw = $this->contentOrNull('rcr_tool_calls');
        if (is_array($raw)) return $raw;
        if (!is_string($raw) || trim($raw) === '') return array();
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * One content column, or null when this run is sealed and the vault is
     * locked. Every display surface reads through this: run history has to
     * render out of window, showing what the run DID (counts, timings, status)
     * even when what it READ is unreadable.
     */
    public function contentOrNull(string $field) {
        if (array_key_exists($field, $this->content_plain)) {
            return $this->content_plain[$field];
        }
        try {
            return $this->get($field);
        } catch (Throwable $e) {
            return null;
        }
    }

}

class MultiRecipeRun extends SystemMultiBase {
    protected static $model_class = 'RecipeRun';

    protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['recipe_id'])) {
            $filters['rcr_rcp_recipe_id'] = [$this->options['recipe_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['status'])) {
            $filters['rcr_status'] = [$this->options['status'], PDO::PARAM_STR];
        }

        if (isset($this->options['ran_as'])) {
            // The runs of a recipe this person owns that are theirs: not those
            // that ran for an owner before them (RecipeRun::access_owner_is()).
            $filters['(rcr_owner_user_id'] = SqlCondition::bind('= ? OR rcr_owner_user_id IS NULL)', (int)$this->options['ran_as']);
        }

        if (isset($this->options['active'])) {
            // Convenience: rows currently in flight
            $filters['rcr_status'] = "IN ('pending','running')";
        }

        if (isset($this->options['deleted'])) {
            $filters['rcr_delete_time'] = $this->options['deleted'] ? "IS NOT NULL" : "IS NULL";
        } else {
            $filters['rcr_delete_time'] = "IS NULL";
        }

        return $this->_get_resultsv2('rcr_recipe_runs', $filters, $this->order_by, $only_count, $debug);
    }

}
