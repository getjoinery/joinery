<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('data/groups_class.php'));
require_once(PathHelper::getIncludePath('data/group_members_class.php'));
require_once(PathHelper::getIncludePath('data/change_tracking_class.php'));

class SubscriptionTierException extends SystemBaseException {}

class SubscriptionTier extends SystemBase {
    public static $prefix = 'sbt';
    public static $tablename = 'sbt_subscription_tiers';
    public static $access_class = 'money';
    public static $pkey_column = 'sbt_subscription_tier_id';

    protected static $foreign_key_actions = [
        'sbt_grp_group_id' => ['action' => 'prevent', 'message' => 'subscription tiers grant membership of this group - repoint them first'],
    ];

    // REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
    // writable, and world-readable; writes inherit the deny-by-default scope.
    public static $api_readable = true;
    public static $api_writable = true;
    public static $api_public_read = true;

	/** The row its page shows a visitor (PublicRows). */
	public function is_public_row(): bool {
		return (bool)$this->get('sbt_is_active') && !$this->get('sbt_delete_time');
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('sbt_is_active' => TRUE, 'sbt_delete_time' => 'IS NULL');
	}

    // AI auto-discovery (read)
    public static $ai_readable        = true;
    public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
    public static $ai_description     = 'Membership tier definitions (free, paid tiers, etc.).';
    public static $ai_excluded_fields = [];

    // save() mints the group a new tier points at, so the caller never supplies
    // sbt_grp_group_id — creating that group is what this model is for. The
    // model suite asserts the filling-in rather than demanding the value.
    public static $test_fixture = array(
        'self_filled' => array('sbt_grp_group_id'),
    );

    public static $field_specifications = array(
        'sbt_subscription_tier_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
        'sbt_grp_group_id' => array('type'=>'int4', 'required'=>true, 'unique'=>true),
        'sbt_tier_level' => array('type'=>'int4', 'required'=>true),
        'sbt_name' => array('type'=>'varchar(100)', 'required'=>true),
        'sbt_display_name' => array('type'=>'varchar(100)', 'required'=>true),
        'sbt_description' => array('type'=>'text'),
        'sbt_features' => array('type'=>'jsonb', 'default'=>'{}'),
        'sbt_is_active' => array('type'=>'bool', 'default'=>true),
        'sbt_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
        'sbt_update_time' => array('type'=>'timestamp(6)', 'default'=>'now()', 'stamp_on_save'=>true),
        'sbt_delete_time' => array('type'=>'timestamp(6)')
    );

    // Cache for user tiers to avoid repeated lookups
    protected static $user_tier_cache = array();

    /**
     * Create the associated group when creating a new tier
     */
    public function save($debug = false) {
        // If new tier, create the group first
        if (!$this->key && !$this->get('sbt_grp_group_id')) {
            // Check if a group with this name already exists in the subscription_tier category
            $existing_groups = new MultiGroup([
                'group_name' => $this->get('sbt_name'),
                'category' => 'subscription_tier'
            ]);

            $count = $existing_groups->count_all();

            if ($count > 0) {
                throw new SystemDisplayableError('A subscription tier with the name "' . $this->get('sbt_name') . '" already exists');
            }

            $group = new Group(NULL);
            $group->set('grp_name', $this->get('sbt_name'));
            $group->set('grp_category', 'subscription_tier');
            $group->save();
            $this->set('sbt_grp_group_id', $group->key);
        } elseif ($this->key && $this->get('sbt_grp_group_id')) {
            // If updating existing tier, check if name changed and update group
            $original = new SubscriptionTier($this->key, TRUE);
            if ($original->get('sbt_name') != $this->get('sbt_name')) {
                // Name changed, update the group name too
                $group = new Group($this->get('sbt_grp_group_id'), TRUE);
                $group->set('grp_name', $this->get('sbt_name'));
                $group->save();
            }
        }

        return parent::save($debug);
    }

    /**
     * Add user to this subscription tier
     *
     * @param bool|null $given_by_hand true: an admin gives them this tier, which is remembered
     *                  (GetGivenTier()); false: nothing is given to them by hand any more; null: what was
     *                  given stays remembered beside this tier
     */
    public function addUser($user_id, $reason = 'manual', $reference_type = null,
                            $reference_id = null, $changed_by_user_id = null, ?bool $given_by_hand = null) {
        // Get current tier before change
        $current_tier = self::GetUserTier($user_id);
        $old_tier_level = $current_tier ? $current_tier->get('sbt_tier_level') : null;

        // For purchases, only allow upgrades (not downgrades)
        if ($reason === 'purchase' && $current_tier) {
            if ($this->get('sbt_tier_level') <= $current_tier->get('sbt_tier_level')) {
                // User already has this tier or higher - skip the change
                return false;
            }
        }

        // The membership that remembers a tier given by hand is replaced below.
        $given = $given_by_hand === null ? self::GetGivenTier($user_id) : ($given_by_hand ? $this : null);

        // Get all subscription tier groups
        $tier_groups = new MultiGroup(['category' => 'subscription_tier']);
        $tier_groups->load();

        // Remove user from all subscription tier groups
        foreach ($tier_groups as $group) {
            $existing_members = new MultiGroupMember([
                'group_id' => $group->key,
                'foreign_key_id' => $user_id
            ]);
            $existing_members->load();

            foreach ($existing_members as $member) {
                $member->remove();  // Uses the remove() method from GroupMember class
            }
        }

        // Add user to this tier's group
        $group_member = new GroupMember(NULL);
        $group_member->set('grm_grp_group_id', $this->get('sbt_grp_group_id'));
        $group_member->set('grm_foreign_key_id', $user_id);
        $group_member->set('grm_sbt_subscription_tier_id_given', $given ? $given->key : null);
        $group_member->save();
        self::clearUserCache($user_id);

        // Log the change
        ChangeTracking::logChange(
            'subscription_tier',
            $this->key,
            $user_id,
            'tier_level',
            $old_tier_level,
            $this->get('sbt_tier_level'),
            $reason,
            $reference_type,
            $reference_id,
            $changed_by_user_id
        );

        return true;
    }

    /**
     * An admin chooses this tier for the user: it is given by hand, and they
     * keep it when a plan they pay for ends. The tier they pay for is theirs
     * without a gift, so choosing that one takes a given one away.
     */
    public function giveByHand($user_id, $admin_user_id) {
        $paid = TierOfferRegistry::paidTier((int)$user_id);
        return $this->addUser($user_id, 'manual', 'admin', null, $admin_user_id,
            !$paid || (int)$paid->key !== (int)$this->key);
    }

    /**
     * Get current subscription tier for a user
     *
     * Returns the user's tier based on group membership. Does NOT automatically
     * remove tiers - that should be handled by Stripe webhooks when subscriptions
     * are cancelled. This allows for manual tier assignments without subscriptions.
     */
    public static function GetUserTier($user_id) {
        // Get all subscription tier groups the user belongs to
        $user_groups = new MultiGroupMember(['foreign_key_id' => $user_id]);
        $user_groups->load();

        $current_tier = null;
        foreach ($user_groups as $group_member) {
            // Get the group
            $group = new Group($group_member->get('grm_grp_group_id'), TRUE);

            // Check if it's a subscription tier group
            if ($group->get('grp_category') === 'subscription_tier' && !$group->get('grp_delete_time')) {
                // Find the tier for this group
                $tier = self::GetByColumn('sbt_grp_group_id', $group->key);
                if ($tier && !$tier->get('sbt_delete_time')) {
                    $current_tier = $tier;
                    break;
                }
            }
        }

        return $current_tier;
    }

    /**
     * The tier an admin gave this user by hand, or null. They keep it when a
     * plan they pay for ends (the store asks here), so it can be lower than the
     * tier they are in (GetUserTier()), and is never higher.
     */
    public static function GetGivenTier($user_id): ?SubscriptionTier {
        foreach (new MultiGroupMember(['foreign_key_id' => (int)$user_id]) as $member) {
            $given_id = (int)$member->get('grm_sbt_subscription_tier_id_given');
            if ($given_id && ($tier = self::GetByColumn('sbt_subscription_tier_id', $given_id))) {
                return $tier;
            }
        }
        return null;
    }

    /**
     * Check if user meets minimum tier level
     */
    public static function UserHasMinimumTier($user_id, $minimum_tier_level) {
        $user_tier = self::GetUserTier($user_id);
        if (!$user_tier) return false;
        return $user_tier->get('sbt_tier_level') >= $minimum_tier_level;
    }


    /**
     * Check if user has minimum tier level and redirect if not
     */
    public static function requireMinimumTier($user_id, $minimum_tier_level, $redirect_url = '/change-subscription') {
        if (!self::UserHasMinimumTier($user_id, $minimum_tier_level)) {
            header('Location: ' . $redirect_url);
            exit;
        }
    }

    /**
     * Get tier display name for user
     */
    public static function getUserTierDisplay($user_id) {
        $tier = self::GetUserTier($user_id);

        if (!$tier) {
            return 'Free';
        }

        return htmlspecialchars($tier->get('sbt_display_name'));
    }


    /**
     * Get a specific feature value for this tier
     * @param string $key Feature key to retrieve
     * @param mixed $default Default value if feature not found
     * @return mixed Feature value or default
     */
    public function getFeature($key, $default = null) {
        $features = json_decode($this->get('sbt_features'), true) ?? [];
        return isset($features[$key]) ? $features[$key] : $default;
    }

    /**
     * Set all features for this tier
     * @param array $features_array Associative array of feature key => value
     */
    public function setFeatures($features_array) {
        $this->set('sbt_features', json_encode($features_array));
    }

    /**
     * Get all features for this tier
     * @return array Associative array of all features
     */
    public function getAllFeatures() {
        return json_decode((string)$this->get('sbt_features'), true) ?? [];
    }

    /**
     * Get a user's feature value based on their tier
     * @param int $user_id User ID
     * @param string $feature_key Feature key to check
     * @param mixed $default Default value if user has no tier or feature not found
     * @return mixed Feature value or default
     */
    public static function getUserFeature($user_id, $feature_key, $default = null) {
        // Check cache first. A tierless member is cached too (null), so their
        // every feature read does not reload their group memberships.
        if (!array_key_exists($user_id, self::$user_tier_cache)) {
            self::$user_tier_cache[$user_id] = self::GetUserTier($user_id);
        }
        $tier = self::$user_tier_cache[$user_id];

        if (!$tier) {
            return $default;
        }

        return $tier->getFeature($feature_key, $default);
    }

    /**
     * Clear tier cache for a specific user
     * @param int $user_id User ID to clear from cache
     */
    public static function clearUserCache($user_id) {
        unset(self::$user_tier_cache[$user_id]);
    }

    /**
     * Get all available features from core and plugins
     * @return array Array of feature definitions
     */
    public static function getAllAvailableFeatures() {
        $features = [];

        // Load core features
        $core_file = PathHelper::getIncludePath('includes/core_tier_features.json');
        if (file_exists($core_file)) {
            $core_features = json_decode(file_get_contents($core_file), true);
            if ($core_features) {
                $features = $core_features;
            }
        }

        // Load plugin features
        $plugins_dir = PathHelper::getRootDir() . '/plugins/';
        if (is_dir($plugins_dir)) {
            $plugins = scandir($plugins_dir);
            foreach ($plugins as $plugin) {
                if ($plugin == '.' || $plugin == '..') continue;

                $feature_file = $plugins_dir . $plugin . '/tier_features.json';
                if (file_exists($feature_file)) {
                    $plugin_features = json_decode(file_get_contents($feature_file), true);
                    if ($plugin_features) {
                        // Prefix plugin features to avoid conflicts
                        foreach ($plugin_features as $key => $definition) {
                            // Ensure plugin features are prefixed with plugin name
                            if (strpos($key, $plugin . '_') !== 0) {
                                $features[$plugin . '_' . $key] = $definition;
                            } else {
                                $features[$key] = $definition;
                            }
                        }
                    }
                }
            }
        }

        return $features;
    }

    /**
     * Remove user from all subscription tier groups
     * @param int $user_id User ID to remove from all tiers
     */
    public static function removeUserFromAllTiers($user_id) {
        // Get all subscription tier groups
        $tier_groups = new MultiGroup(['category' => 'subscription_tier']);
        $tier_groups->load();

        // Remove user from all subscription tier groups
        foreach ($tier_groups as $group) {
            $existing_members = new MultiGroupMember([
                'group_id' => $group->key,
                'foreign_key_id' => $user_id
            ]);
            $existing_members->load();

            foreach ($existing_members as $member) {
                $member->remove();
            }
        }

        // Clear cache for this user
        self::clearUserCache($user_id);
    }
}

class MultiSubscriptionTier extends SystemMultiBase {
    protected static $model_class = 'SubscriptionTier';

    protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['sbt_grp_group_id'])) {
            $filters['sbt_grp_group_id'] = [$this->options['sbt_grp_group_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['sbt_tier_level'])) {
            $filters['sbt_tier_level'] = [$this->options['sbt_tier_level'], PDO::PARAM_INT];
        }

        if (isset($this->options['sbt_name'])) {
            $filters['sbt_name'] = [$this->options['sbt_name'], PDO::PARAM_STR];
        }

        if (isset($this->options['sbt_is_active'])) {
            if ($this->options['sbt_is_active'] === true) {
                $filters['sbt_is_active'] = '= TRUE';
            } elseif ($this->options['sbt_is_active'] === false) {
                $filters['sbt_is_active'] = '= FALSE';
            }
        }

        if (isset($this->options['sbt_delete_time'])) {
            if ($this->options['sbt_delete_time'] === 'IS NULL') {
                $filters['sbt_delete_time'] = 'IS NULL';
            } elseif ($this->options['sbt_delete_time'] === 'IS NOT NULL') {
                $filters['sbt_delete_time'] = 'IS NOT NULL';
            }
        }

        // Handle any standard filters from parent class
        $sorts = [];
        if (!empty($this->order_by)) {
            $sorts = $this->order_by;
        }

        return $this->_get_resultsv2('sbt_subscription_tiers', $filters, $sorts, $only_count, $debug);
    }

    /**
     * Get all active tiers ordered by level
     */
    public static function GetAllActive() {
        $tiers = new MultiSubscriptionTier(
            ['sbt_is_active' => true, 'sbt_delete_time' => 'IS NULL'],
            ['sbt_tier_level' => 'ASC', 'sbt_subscription_tier_id' => 'ASC']
        );
        $tiers->load();
        return $tiers;
    }
}