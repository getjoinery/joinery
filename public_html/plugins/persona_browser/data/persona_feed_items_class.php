<?php

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class PersonaFeedItemException extends SystemBaseException {}

/**
 * One captured post from a persona's social feed. Rows accumulate across the
 * hourly fetch (see FetchFeedTask); the (owner, persona, dedup_key) triple is
 * unique so re-seeing a post is a no-op. pfi_owner_user_id is 0 for the single
 * shared instance feed (the experiment reads one Facebook account).
 *
 * pfi_first_seen_time is the authoritative displayed date: Facebook obscures a
 * post's real timestamp, so "when our fetch first captured it" is the reliable,
 * correctly-ordered signal. pfi_media holds a JSON array of locally-cached
 * image filenames served via admin/admin_persona_media.php.
 */
class PersonaFeedItem extends SystemBase {

    /**
     * Where this plugin's downloaded feed images live.
     *
     * {site}/cache/persona_browser, not inside the plugin directory. These are
     * bytes fetched from a stranger's server at run time — data, not code — and
     * the tree the PHP pool executes is not the pool's to write
     * (specs/read_only_tree.md). A directory the web server can drop remote
     * files into, sitting inside the directory the web server runs, is the exact
     * shape that spec exists to remove.
     *
     * Files here are served by admin/admin_persona_media.php through readfile(), never
     * by Apache, so nothing under it is reachable as a URL.
     */
    public static function media_cache_dir() {
        $dir = PathHelper::getSiteRoot() . '/cache/persona_browser';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        return $dir;
    }

    public static $prefix = 'pfi';
    public static $tablename = 'pfi_persona_feed_items';
    public static $access_class = 'keys';   // the owner's own social account
    public static $pkey_column = 'pfi_persona_feed_item_id';

    const OWNER_INSTANCE = 0;

    public static $field_specifications = array(
        'pfi_persona_feed_item_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
        'pfi_owner_user_id' => array('type'=>'int4', 'is_nullable'=>false, 'default'=>'0', 'unique_with'=>array('pfi_persona', 'pfi_dedup_key')),
        'pfi_persona' => array('type'=>'varchar(32)', 'is_nullable'=>false, 'required'=>true),
        'pfi_dedup_key' => array('type'=>'varchar(255)', 'is_nullable'=>false, 'required'=>true),
        'pfi_author' => array('type'=>'varchar(255)'),
        'pfi_message' => array('type'=>'text'),
        'pfi_image_alt' => array('type'=>'text'),
        'pfi_link' => array('type'=>'text'),
        'pfi_media' => array('type'=>'text'),
        // Raw outerHTML of the captured post node (the most complete capture
        // seen), kept for troubleshooting the extractor against real markup.
        'pfi_raw_html' => array('type'=>'text'),
        // Capture metadata read from the post's header/footer markup at fetch
        // time (see FacebookFeedExtractor). Empty/NULL = captured before these
        // fields existed, or the marker was absent from the markup.
        // pfi_relation: how the post entered the feed — 'network' (friends and
        // followed pages), 'suggested' (algorithm-injected, had a Follow
        // button), 'group' (a group the account is in), 'group_suggested'
        // (group post with a Join button).
        'pfi_relation' => array('type'=>'varchar(20)'),
        // For group posts: the group's name (pfi_author is the person posting).
        'pfi_group_name' => array('type'=>'varchar(255)'),
        // Canonical profile/page URL of the author — identity that survives
        // display-name changes.
        'pfi_author_link' => array('type'=>'text'),
        'pfi_author_verified' => array('type'=>'bool', 'is_nullable'=>true),
        // 'text' | 'photo' | 'video' | 'reel'
        'pfi_post_type' => array('type'=>'varchar(12)'),
        // The "Shared with …" audience string ('Public', 'Friends', 'Public group').
        'pfi_audience' => array('type'=>'varchar(40)'),
        // Engagement at capture time. NULL = not shown in the markup (which
        // includes a true zero — Facebook omits the number entirely).
        'pfi_reactions' => array('type'=>'int4', 'is_nullable'=>true),
        'pfi_comment_count' => array('type'=>'int4', 'is_nullable'=>true),
        'pfi_share_count' => array('type'=>'int4', 'is_nullable'=>true),
        // Advertisement verdict from the MarkAdvertisementsJob AI recipe.
        // pfi_is_ad NULL = not yet judged; TRUE/FALSE = judged.
        'pfi_is_ad' => array('type'=>'bool', 'is_nullable'=>true),
        'pfi_ad_reason' => array('type'=>'text'),
        'pfi_ad_judged_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
        'pfi_ad_model' => array('type'=>'varchar(80)'),
        // The owner's own verdict, kept apart from the AI's so the two can be
        // compared. NULL = the owner has not reviewed the post; TRUE = marked
        // as an ad; FALSE = reviewed and left unmarked.
        'pfi_owner_is_ad' => array('type'=>'bool', 'is_nullable'=>true),
        'pfi_owner_reviewed_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
        'pfi_first_seen_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
        'pfi_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
        'pfi_update_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true, 'stamp_on_save'=>true),
        'pfi_delete_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
    );

    /**
     * Retention: delete a post (and its cached images) a set number of days
     * after it was first captured. Enforced by the shared RetentionSweep task,
     * which discovers this declaration — no per-plugin task. The method form is
     * used because expiry also reclaims files on disk. 0 in the setting = never.
     */
    public static $retention_policy = array(
        'label'          => 'Persona feed posts',
        'purge_method'   => 'purgeExpired',
        'window_setting' => 'persona_browser_post_retention_days',
    );

    /** Locally-cached media filenames for this post. */
    public function media_files(): array {
        return self::decode_media($this->get('pfi_media'));
    }

    /** Record the owner's verdict on this post, which also counts as reviewing it. */
    public function set_owner_verdict(bool $is_ad): void {
        $this->set('pfi_owner_is_ad', $is_ad);
        $this->set('pfi_owner_reviewed_time', gmdate('Y-m-d H:i:s'));
        $this->save();
    }

    /**
     * The owner looked at this post and did not mark it: it is not an ad.
     * A post the owner already gave a verdict keeps it.
     */
    public function mark_owner_reviewed(): void {
        if ($this->get('pfi_owner_is_ad') !== null) return;
        $this->set_owner_verdict(false);
    }

    /**
     * How many live posts the owner has not reviewed yet, counting only what
     * the feed would show: blocked authors are left out, and reels too when
     * the feed hides them. $blocked is PersonaBlockedSender::blocked_author_set().
     */
    public static function owner_unreviewed_count(string $persona, bool $exclude_reels, array $blocked): int {
        $sql = "SELECT lower(trim(coalesce(pfi_author, ''))) AS author_key, count(*) AS n
                  FROM pfi_persona_feed_items
                 WHERE pfi_owner_user_id = :owner AND pfi_persona = :persona
                   AND pfi_delete_time IS NULL AND pfi_owner_is_ad IS NULL"
             . ($exclude_reels ? " AND pfi_dedup_key NOT LIKE 'reel:%'" : '')
             . " GROUP BY 1";
        $q = DbConnector::get_instance()->get_db_link()->prepare($sql);
        $q->execute(array(':owner' => self::OWNER_INSTANCE, ':persona' => $persona));
        $total = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($blocked[$r['author_key']])) $total += (int)$r['n'];
        }
        return $total;
    }

    /** Decode a stored pfi_media JSON array into a list of filenames. */
    private static function decode_media($raw): array {
        if (!$raw) return array();
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * Permanently delete every post first captured more than $days ago, and
     * unlink each cached image no surviving post still references. A cached
     * image is shared by filename (same source URL → same sha1 name), so a file
     * is only removed once nothing live points at it. Returns the sweep result
     * contract RetentionSweep expects: array('removed' => int, 'message' => str).
     */
    public static function purgeExpired($days): array {
        $days = (int)$days;
        if ($days <= 0) {
            return array('removed' => 0, 'message' => 'retention off');
        }

        $db = DbConnector::get_instance()->get_db_link();
        $q = $db->prepare(
            "SELECT pfi_persona_feed_item_id AS id, pfi_media AS media
               FROM pfi_persona_feed_items
              WHERE pfi_first_seen_time < now() - (INTERVAL '1 day' * :days)");
        $q->execute(array(':days' => $days));
        $expiring = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$expiring) {
            return array('removed' => 0, 'message' => 'no posts past the window');
        }

        $expiring_ids = array();
        $media_candidates = array();
        foreach ($expiring as $r) {
            $expiring_ids[] = (int)$r['id'];
            foreach (self::decode_media($r['media']) as $f) {
                $media_candidates[basename($f)] = true;
            }
        }

        // Files any surviving post (not in the expiring set) still needs.
        $still_referenced = array();
        if ($media_candidates) {
            $survivors = $db->query(
                "SELECT pfi_media FROM pfi_persona_feed_items
                  WHERE pfi_persona_feed_item_id NOT IN (" . implode(',', $expiring_ids) . ")"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($survivors as $m) {
                foreach (self::decode_media($m) as $f) {
                    $still_referenced[basename($f)] = true;
                }
            }
        }

        $cache_dir = self::media_cache_dir();
        $files_removed = 0;
        foreach (array_keys($media_candidates) as $file) {
            if (isset($still_referenced[$file])) continue;
            $path = $cache_dir . '/' . $file;
            if (is_file($path) && @unlink($path)) {
                $files_removed++;
            }
        }

        $rows_removed = 0;
        foreach ($expiring_ids as $id) {
            $row = new self($id, true);
            if ($row->key) {
                $row->permanent_delete();
                $rows_removed++;
            }
        }

        return array(
            'removed' => $rows_removed,
            'message' => $rows_removed . ' post(s), ' . $files_removed . ' media file(s)',
        );
    }
}

class MultiPersonaFeedItem extends SystemMultiBase {
    protected static $model_class = 'PersonaFeedItem';

    protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        if (isset($this->options['owner_user_id'])) {
            $filters['pfi_owner_user_id'] = [$this->options['owner_user_id'], PDO::PARAM_INT];
        }
        if (isset($this->options['persona'])) {
            $filters['pfi_persona'] = [$this->options['persona'], PDO::PARAM_STR];
        }
        if (isset($this->options['dedup_key'])) {
            $filters['pfi_dedup_key'] = [$this->options['dedup_key'], PDO::PARAM_STR];
        }
        if (!empty($this->options['owner_unreviewed'])) {
            $filters['pfi_owner_is_ad'] = 'IS NULL';
        }
        if (!empty($this->options['exclude_reels'])) {
            $filters['(pfi_dedup_key'] = "NOT LIKE 'reel:%')";
        }
        return $this->_get_resultsv2('pfi_persona_feed_items', $filters, $this->order_by, $only_count, $debug);
    }
}
