<?php
/**
 * PluginAddressMoves — the one-time rewrite of a site's stored links when the
 * store, event_manager, email_lists, bookings and mailbox pages moved into
 * their plugins' areas (specs/plugin_page_addresses.md §8.1 "Site data", R10),
 * and the blog's into Joinery Blog's (specs/blog_plugin.md §10).
 *
 * It runs at the end of a plugin sync, after the areas have their words, so
 * every new address is built from the word this site's area actually got
 * (PluginAreas::areaPath()), never assumed. It runs once per site: a done
 * stamp in the managed setting plugin_address_moves_done stops it repeating.
 * update_database's final sync runs it too, so a site updated from the admin
 * utilities gets it as an upgrade does.
 *
 * What it rewrites:
 *   - a column whose whole value is one link (LINK_COLUMNS: menu rows,
 *     notifications, redirects, external and download links, ...);
 *   - links (href, form action) to an old address, relative, on the site's
 *     own address or on an email template's *web_dir*,
 *     in the rich text people write (pages, posts, products, events, event
 *     sessions, locations, lists, videos, forum categories, email templates,
 *     unsent emails); plain text that mentions an address is left alone;
 *   - a page component's setting whose whole value is an old address, and
 *     the links inside a setting that holds HTML (a custom HTML block);
 *   - links in stored email templates that became variables their senders
 *     fill (the footers' *event_withdraw_url*, the subscription emails'
 *     *billing_url* and *subscriptions_url*).
 * Before any of that, a site that uses a feature which moved out of core
 * into a plugin (ADOPT: it has the feature's rows and its switch is on) has
 * that plugin installed and switched on, so its pages and links follow.
 * Then it forwards the old addresses FORWARDS names (URL redirect rows,
 * 301), takes the pages' SEO rows in at their new addresses and clears the
 * page cache, so a cached copy of an old address stops answering.
 *
 * This file names the old addresses and the plugins they moved to because it
 * is the record of that move, as a migration is; nothing else in core may
 * (the address checks in tests/unit/plugin_address_literals_test.php allow
 * this file by name).
 *
 * @version 1.8.0 - email_lists is adopted (stamp 7): a site with mailing lists that lacks the plugin gets it
 * @version 1.7.0 - links inside a block setting that holds HTML are rewritten too; stamp 6 runs every move over the blocks again
 * @version 1.6.1 - a row is installed when it has an install id, not an install time (the sync stamps one on every row)
 * @version 1.6.0 - pages moved into joinery_pages (ADOPT, stamp 5); each ADOPT entry names its area word, and absentPluginWord() lets the homepage tell a moved plugin's page that is not here
 * @version 1.5.2 - a row the sync registered but never installed is installed before activation (review B2)
 * @version 1.5.1 - an ADOPT plugin whose files are here is installed from them, never fetched again
 * @version 1.5.0 - a site that uses a feature that moved into a plugin has the plugin switched on first (ADOPT); the blog's moves run again at stamp 4
 * @version 1.4.0 - the blog's post and feed addresses move to its area and are forwarded; stamp 3
 * @version 1.3.0 - review F4: each move carries the stamp it arrived in, and a site runs only the moves newer than its stamp
 * @version 1.2.0 - /profile/change-tier moves to the store's account area; stamp 2
 * @version 1.1.1 - review: links only in attributes, an unquoted link stays unquoted, a template link becomes a variable only where it is supplied
 * @version 1.1.0 - review: every column holding one link, form actions and unquoted links, *web_dir* links, template links by pattern, empty JSON objects kept, SEO inventory synced
 * @version 1.0.0
 */
class PluginAddressMoves {

	/** The managed setting that records this site has had the rewrite. */
	const SETTING = 'plugin_address_moves_done';

	/** The newest stamp a move carries: a site holding it has had every move. */
	const STAMP = '7';

	/**
	 * The stamp the blocks' HTML settings were first read in. Before it only
	 * a setting whose whole value was one address was rewritten, so a link
	 * inside a custom HTML block kept its old address; a site holding an
	 * older stamp runs every move over the blocks once more.
	 */
	const BLOCK_HTML_STAMP = 6;

	/**
	 * Features that moved out of core into a plugin: plugin => [a table
	 * holding the feature's rows, the setting that switches it on, the stamp
	 * it arrived in, the word its public area answers at]. A site with a row there and the setting on, that holds
	 * an older stamp, has the plugin installed (fetched from its upgrade
	 * source when the files are not here) and activated before the rewrite.
	 * Blog sites upgraded to 0.8.723 without the plugin lost their blog pages.
	 */
	const ADOPT = array(
		'joinery_blog'  => array('pst_posts', 'blog_active', 4, 'blog'),
		'joinery_pages' => array('pag_pages', 'page_contents_active', 5, 'page'),
		'email_lists'   => array('mlt_mailing_lists', 'mailing_lists_active', 7, 'lists'),
	);

	/**
	 * The plugin that moved out of core whose area word is $segment, when
	 * that plugin's files are not on this site; null otherwise. The homepage
	 * asks: an address under such a word answers nothing here, so it shows
	 * the welcome page instead of forwarding to a 404. Every other address
	 * (a theme's own page, a redirect row) is left to the router.
	 *
	 * @param string|null $plugins_dir the plugins directory to look in; the site's own when null
	 */
	public static function absentPluginWord(string $segment, ?string $plugins_dir = null): ?string {
		if ($segment === '') {
			return null;
		}
		$plugins_dir = rtrim($plugins_dir ?? PathHelper::getIncludePath('plugins'), '/');
		foreach (self::ADOPT as $plugin => $rule) {
			if (($rule[3] ?? null) === $segment && !is_dir($plugins_dir . '/' . $plugin)) {
				return $plugin;
			}
		}
		return null;
	}

	/**
	 * Every old address and where it went: [old, plugin, area, sub-path,
	 * the stamp it arrived in]. A site runs only the rows newer than the
	 * stamp it holds, so a row is applied to a site's links once.
	 * An old address ending in / is a prefix: what follows it is appended
	 * under the new address. Any other old address matches itself, or itself
	 * followed by /, ? or #, and keeps what follows.
	 * A null area is a name page: the sub-path is the whole new address.
	 */
	const MOVES = array(
		array('/product/',                       'store', 'products', '', 1),
		array('/products',                       'store', 'products', '', 1),
		array('/cart',                           'store', 'cart', '', 1),
		array('/checkout',                       'store', 'cart', 'checkout', 1),
		array('/cart_charge',                    'store', 'cart', 'charge', 1),
		array('/cart_confirm',                   'store', 'cart', 'confirm', 1),
		array('/cart_clear',                     'store', 'cart', 'clear', 1),
		array('/profile/billing',                'store', 'account', '', 1),
		array('/profile/orders',                 'store', 'account', 'orders', 1),
		array('/profile/subscriptions',          'store', 'account', 'subscriptions', 1),
		array('/profile/orders_recurring_action', 'store', 'account', 'orders_recurring_action', 1),
		array('/profile/change-tier',            'store', 'account', 'change-tier', 2),
		array('/event/',                         'event_manager', 'events', '', 1),
		array('/events',                         'event_manager', 'events', '', 1),
		array('/location/',                      'event_manager', 'events', 'location', 1),
		array('/event_waiting_list',             'event_manager', 'events', 'waiting_list', 1),
		array('/profile/events',                 'event_manager', 'my_events', '', 1),
		array('/profile/event_sessions',         'event_manager', 'my_events', 'sessions', 1),
		array('/profile/event_sessions_course',  'event_manager', 'my_events', 'sessions_course', 1),
		array('/profile/event_withdraw',         'event_manager', 'my_events', 'withdraw', 1),
		array('/list/',                          'email_lists', 'lists', '', 1),
		array('/lists',                          'email_lists', 'lists', '', 1),
		array('/email_lists/confirm',            'email_lists', 'lists', 'confirm', 1),
		array('/book/',                          'bookings', 'book', '', 1),
		array('/booking/manage',                 'bookings', 'book', 'manage', 1),
		array('/mail/forward-confirm',           'mailbox', null, '/mailbox/forward-confirm', 1),
		array('/post/',                          'joinery_blog', 'blog', 'post', 4),
		array('/rss20_feed',                     'joinery_blog', 'blog', 'rss20_feed', 4),
	);

	/**
	 * Old addresses that stay answering, by a URL redirect row (301) to the
	 * new one, while the plugin is active: [old address, table, link column,
	 * plugin, area, sub-path, the stamp it arrived in]. With a table, one row
	 * per record: the old address followed by the record's link, to the
	 * sub-path followed by it. Without, one row for the address itself.
	 * Every record gets one, published or not, deleted or not: a link to it
	 * may already be out. An address that already has a row, an admin's own
	 * included, is left alone. Records made later are born at the new address.
	 */
	const FORWARDS = array(
		array('/post/',      'pst_posts', 'pst_link', 'joinery_blog', 'blog', 'post', 4),
		array('/rss20_feed', null,        null,       'joinery_blog', 'blog', 'rss20_feed', 4),
	);

	/** table => [primary key, rich-text columns, extra condition] */
	const RICH_TEXT = array(
		'pac_page_contents'    => array('pac_page_content_id', array('pac_body'), ''),
		'pst_posts'            => array('pst_post_id', array('pst_body', 'pst_short_description'), ''),
		'pro_products'         => array('pro_product_id', array('pro_description', 'pro_short_description'), ''),
		'evt_events'           => array('evt_event_id', array('evt_description', 'evt_short_description'), ''),
		'evs_event_sessions'   => array('evs_event_session_id', array('evs_content'), ''),
		'loc_locations'        => array('loc_location_id', array('loc_description', 'loc_short_description'), ''),
		'mlt_mailing_lists'    => array('mlt_mailing_list_id', array('mlt_description'), ''),
		'vid_videos'           => array('vid_video_id', array('vid_description'), ''),
		'fcg_forum_categories' => array('fcg_forum_category_id', array('fcg_description'), ''),
		'emt_email_templates'  => array('emt_email_template_id', array('emt_body'), ''),
		// A sent email is a record of what went out; only drafts and scheduled ones change.
		'eml_emails'           => array('eml_email_id', array('eml_message_html'), 'eml_sent_time IS NULL'),
	);

	/**
	 * Links in stored email templates that became variables the sender fills
	 * from the area: variable => [pattern on the whole href value, the
	 * templates it applies to]. Null templates: those EmailTemplateVars
	 * supplies the variable to (the store's subscription emails). A template
	 * nothing supplies the variable to keeps its link, rewritten to the
	 * area's word by rewriteLink(), so it never ships an empty variable.
	 */
	const TEMPLATE_LINKS = array(
		'*event_withdraw_url*' => array('#\*web_dir\*/profile/event_withdraw([?\#][^"\']*)?$#',
			array('default_footer', 'event_bulk_footer', 'mailing_list_footer')),
		'*subscriptions_url*'  => array('#\*web_dir\*/profile/subscriptions/?$#', null),
		'*billing_url*'        => array('#\*web_dir\*/profile/billing/?$#', null),
	);

	/**
	 * Columns whose whole value is one link: table => [primary key, columns].
	 * Found by scanning every text column named *_link, *_url, *_path on
	 * localdev and dev; a link to another site is left alone.
	 */
	const LINK_COLUMNS = array(
		'pmu_public_menus'       => array('pmu_public_menu_id', array('pmu_link')),
		'ntf_notifications'      => array('ntf_notification_id', array('ntf_link')),
		'url_urls'               => array('url_url_id', array('url_redirect_url')),
		'evt_events'             => array('evt_event_id', array('evt_external_register_link')),
		'pro_products'           => array('pro_product_id', array('pro_digital_link')),
		'bkn_bookings'           => array('bkn_booking_id', array('bkn_cancel_link', 'bkn_reschedule_link')),
		'cal_entries'            => array('cal_entry_id', array('cal_link')),
		'itm_items'              => array('itm_item_id', array('itm_link')),
		'prq_product_requirements' => array('prq_product_requirement_id', array('prq_link')),
		'pfi_persona_feed_items' => array('pfi_persona_feed_item_id', array('pfi_link', 'pfi_author_link')),
	);

	/** [old, new base, is prefix] for this site, longest old first; built by plan(). */
	private static $plan = null;

	/** The stamp this run starts after: rows (and template links) at or below it are left out. */
	private static $after = 0;

	/** The site's own host, for absolute links. */
	private static $host = null;

	/**
	 * Run the rewrite unless this site has had it.
	 *
	 * @return array|null what changed (table.column => rows), or null when it had already run
	 */
	public static function runOnce(): ?array {
		$settings = Globalvars::get_instance();
		$held = (int)$settings->get_setting(self::SETTING, true, true);
		if ($held >= (int)self::STAMP) {
			return null;
		}
		// A plugin that cannot be switched on throws, so the stamp stays and
		// the next sync tries again.
		$adopted = self::adoptAll($held);
		$changed = self::run($held);
		if (!empty($adopted)) {
			$changed['plugins.activated'] = implode(',', $adopted);
		}
		Setting::put(self::SETTING, self::STAMP);
		return $changed;
	}

	/**
	 * Install and activate each ADOPT plugin newer than $after that this site
	 * uses and does not have on.
	 *
	 * @return array the plugins switched on
	 */
	public static function adoptAll(int $after): array {
		$dblink = DbConnector::get_instance()->get_db_link();
		$globals = Globalvars::get_instance();
		$adopted = array();
		foreach (self::ADOPT as $plugin => list($table, $setting, $stamp)) {
			if ($stamp <= $after || PluginHelper::isPluginActive($plugin)) {
				continue;
			}
			$exists = $dblink->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?');
			$exists->execute(array($table));
			if (!$exists->fetchColumn() || !$dblink->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) {
				continue;
			}
			if (!$globals->get_setting($setting, true, true)) {
				continue;
			}
			// The files come with the upgrade (upgrade.php fetches an ADOPT
			// plugin a site uses, as root); this runs as the site's user, who
			// cannot write the plugins directory, so it fetches only where
			// they are missing (a sync run by hand as root). The row the sync
			// made for the files on disk was never installed, so it is
			// installed here too: its install id and time are set. The sync
			// stamps an install time on every row whose manifest it reads, so
			// "installed" is told by the install id, which only install()
			// gives.
			$manager = PluginManager::getInstance();
			$present = is_dir(PathHelper::getIncludePath('plugins/' . $plugin));
			$row = Plugin::get_by_plugin_name($plugin);
			if (!$row || $row->is_uninstalled() || PluginInstallIdentity::idOf($plugin) === null) {
				$manager->install($plugin, !$present);
			} elseif (!$present) {
				$manager->refreshFromUpstream($plugin);
			}
			$manager->activate($plugin);
			PluginHelper::forgetActiveSet();
			PluginAreas::forget();
			if (!PluginHelper::isPluginActive($plugin)) {
				throw new RuntimeException("$plugin is used here ($table has rows, $setting is on) and could not be switched on");
			}
			error_log("PluginAddressMoves: switched on $plugin, which this site uses ($table has rows)");
			$adopted[] = $plugin;
		}
		return $adopted;
	}

	/**
	 * Rewrite every stored link to an old address of a move newer than
	 * $after (0: every move), whatever the stamp says.
	 *
	 * @return array table.column => rows changed
	 */
	public static function run(int $after = 0): array {
		self::$after = $after;
		self::$plan = null;
		self::$host = null;
		try {
			return self::rewriteAll();
		} finally {
			self::$after = 0;
			self::$plan = null;
		}
	}

	private static function rewriteAll(): array {
		$dblink = DbConnector::get_instance()->get_db_link();
		$changed = array();

		foreach (self::LINK_COLUMNS as $table => list($pkey, $columns)) {
			foreach ($columns as $column) {
				if (!self::columnExists($dblink, $table, $column) || !self::columnExists($dblink, $table, $pkey)) {
					continue;
				}
				$rows = $dblink->query("SELECT $pkey, $column FROM $table WHERE $column IS NOT NULL AND $column <> ''")->fetchAll(PDO::FETCH_NUM);
				$update = $dblink->prepare("UPDATE $table SET $column = ? WHERE $pkey = ?");
				foreach ($rows as list($id, $link)) {
					$new = self::rewriteLink((string)$link);
					if ($new !== null) {
						$update->execute(array($new, $id));
						$changed["$table.$column"] = ($changed["$table.$column"] ?? 0) + 1;
					}
				}
			}
		}

		foreach (self::RICH_TEXT as $table => list($pkey, $columns, $condition)) {
			foreach ($columns as $column) {
				if (!self::columnExists($dblink, $table, $column)) {
					continue;
				}
				$where = "($column ILIKE '%href%' OR $column ILIKE '%action%')" . ($condition !== '' ? " AND $condition" : '');
				$name_column = $table === 'emt_email_templates' ? 'emt_name' : "''";
				$rows = $dblink->query("SELECT $pkey, $column, $name_column FROM $table WHERE $where")->fetchAll(PDO::FETCH_NUM);
				$update = $dblink->prepare("UPDATE $table SET $column = ? WHERE $pkey = ?");
				foreach ($rows as list($id, $text, $template)) {
					$new = self::rewriteHtml((string)$text, $table === 'emt_email_templates' ? self::templateVariables((string)$template) : array());
					if ($new !== (string)$text) {
						$update->execute(array($new, $id));
						$changed["$table.$column"] = ($changed["$table.$column"] ?? 0) + 1;
					}
				}
			}
		}

		if (self::columnExists($dblink, 'pac_page_contents', 'pac_config')) {
			// A site from before BLOCK_HTML_STAMP has every move run over its
			// blocks: the links inside their HTML were never read. A link
			// already at its new address is left as it is, so a setting
			// rewritten before is not changed again.
			$after = self::$after;
			if ($after > 0 && $after < self::BLOCK_HTML_STAMP) {
				self::$after = 0;
				self::$plan = null;
			}
			$rows = $dblink->query("SELECT pac_page_content_id, pac_config FROM pac_page_contents WHERE pac_config IS NOT NULL")->fetchAll(PDO::FETCH_NUM);
			$update = $dblink->prepare('UPDATE pac_page_contents SET pac_config = ? WHERE pac_page_content_id = ?');
			foreach ($rows as list($id, $json)) {
				// Objects stay objects: an empty {} must not come back [].
				$config = json_decode((string)$json);
				if (!is_object($config) && !is_array($config)) {
					continue;
				}
				$moved = false;
				$config = self::rewriteValues($config, $moved);
				if ($moved) {
					$update->execute(array(json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id));
					$changed['pac_page_contents.pac_config'] = ($changed['pac_page_contents.pac_config'] ?? 0) + 1;
				}
			}
			if (self::$after !== $after) {
				self::$after = $after;
				self::$plan = null;
			}
		}

		$forwarded = self::forwardAll($dblink);
		if ($forwarded > 0) {
			$changed['url_urls.forwards'] = $forwarded;
		}

		// SEO rows are keyed by address: take in the pages at their new ones.
		if (class_exists('SeoPageMetadata') && method_exists('SeoPageMetadata', 'sync_inventory')) {
			SeoPageMetadata::sync_inventory();
		}
		StaticPageCache::clearAll();
		return $changed;
	}

	/**
	 * Write the FORWARDS rows newer than this run's stamp, for each plugin
	 * that is active. The redirect table answers only while urls_active is
	 * on, so writing a row turns it on.
	 *
	 * @return int rows written
	 */
	private static function forwardAll(PDO $dblink): int {
		if (!self::columnExists($dblink, 'url_urls', 'url_incoming')) {
			return 0;
		}
		// The table holds an incoming address without its leading slash, as
		// the router asks it (RouteHelper::checkUrlRedirects()); a row written
		// either way counts as one already there.
		$exists = $dblink->prepare('SELECT 1 FROM url_urls WHERE url_incoming IN (?, ?) LIMIT 1');
		$insert = $dblink->prepare('INSERT INTO url_urls (url_incoming, url_redirect_url, url_type) VALUES (?, ?, 301)');
		$written = 0;
		foreach (self::FORWARDS as list($old, $table, $column, $plugin, $area, $sub, $stamp)) {
			if ($stamp <= self::$after || !PluginHelper::isPluginActive($plugin)) {
				continue;
			}
			try {
				$base = PluginAreas::areaPath($plugin, $area, $sub);
			} catch (InvalidArgumentException $e) {
				continue;
			}
			$pairs = array();
			if ($table === null) {
				$pairs[] = array($old, $base);
			} elseif (self::columnExists($dblink, $table, $column)) {
				$links = $dblink->query("SELECT DISTINCT $column FROM $table WHERE $column IS NOT NULL AND $column <> ''")->fetchAll(PDO::FETCH_COLUMN);
				foreach ($links as $link) {
					$pairs[] = array($old . $link, $base . '/' . $link);
				}
			}
			foreach ($pairs as list($from, $to)) {
				if ($from === $to || strlen($from) > 255 || strlen($to) > 255) {
					continue;
				}
				$incoming = ltrim($from, '/');
				$exists->execute(array($incoming, '/' . $incoming));
				if ($exists->fetchColumn()) {
					continue;
				}
				$insert->execute(array($incoming, $to));
				$written++;
			}
		}
		if ($written > 0 && !Globalvars::get_instance()->get_setting('urls_active')) {
			Setting::put('urls_active', '1');
		}
		return $written;
	}

	/**
	 * The link patterns that become variables in one stored template:
	 * pattern => variable, for each variable that template will be sent with.
	 */
	public static function templateVariables(string $template): array {
		$out = array();
		// Every template link arrived with stamp 1.
		if (self::$after >= 1) {
			return $out;
		}
		foreach (self::TEMPLATE_LINKS as $variable => list($pattern, $templates)) {
			$supplied = $templates === null
				? (string)(EmailTemplateVars::merge($template, array())[trim($variable, '*')] ?? '') !== ''
				: in_array($template, $templates, true);
			if ($supplied) {
				$out[$pattern] = $variable;
			}
		}
		return $out;
	}

	/** A decoded JSON value with each string that is a link to an old address, and each link inside one that holds HTML, rewritten. */
	private static function rewriteValues($value, bool &$moved) {
		if (is_string($value)) {
			$new = self::rewriteLink($value);
			if ($new !== null) {
				$moved = true;
				return $new;
			}
			// A setting that holds HTML (a custom HTML block) carries its
			// links inside it.
			if (strpos($value, '<') !== false) {
				$html = self::rewriteHtml($value);
				if ($html !== $value) {
					$moved = true;
					return $html;
				}
			}
			return $value;
		}
		if (is_array($value)) {
			foreach ($value as $k => $v) {
				$value[$k] = self::rewriteValues($v, $moved);
			}
		} elseif (is_object($value)) {
			foreach (get_object_vars($value) as $k => $v) {
				$value->$k = self::rewriteValues($v, $moved);
			}
		}
		return $value;
	}

	/**
	 * The new address for a link to an old one, or null when the link is not
	 * to an old address (or its new address is the same). A link on the
	 * site's own address stays absolute; a query string or fragment is kept.
	 */
	public static function rewriteLink(string $link): ?string {
		$prefix = '';
		$path = $link;
		// An email template's *web_dir* is the site's own address.
		if (strpos($link, '*web_dir*/') === 0) {
			$prefix = '*web_dir*';
			$path = substr($link, strlen('*web_dir*'));
		} elseif (preg_match('#^(https?://([^/?\#]+))(/.*)?$#i', $link, $m)) {
			if (strcasecmp($m[2], self::host()) !== 0 || !isset($m[3])) {
				return null;
			}
			$prefix = $m[1];
			$path = $m[3];
		}
		if ($path === '' || $path[0] !== '/') {
			return null;
		}
		foreach (self::plan() as list($old, $base, $is_prefix)) {
			if ($is_prefix) {
				if (strncmp($path, $old, strlen($old)) !== 0 || strlen($path) === strlen($old)) {
					continue;
				}
				$new = $base . '/' . substr($path, strlen($old));
			} else {
				if ($path !== $old && !(strncmp($path, $old, strlen($old)) === 0 && strpos('/?#', $path[strlen($old)]) !== false)) {
					continue;
				}
				$new = $base . substr($path, strlen($old));
			}
			return $new === $path ? null : $prefix . $new;
		}
		return null;
	}

	/**
	 * Rich text with each link (href or form action, quoted or not) to an old
	 * address rewritten; everything else untouched. $variables first turns a
	 * link matching a pattern into a template variable (TEMPLATE_LINKS).
	 */
	public static function rewriteHtml(string $html, array $variables = array()): string {
		// An attribute follows whitespace inside a tag: "?action=/x" in a query
		// string or in text is not one.
		return preg_replace_callback('/(?<=\s)((?:href|action)\s*=\s*)(?:(["\'])([^"\']*)\2|([^\s"\'>]+))/i', function ($m) use ($variables) {
			$quote = ($m[2] ?? '') !== '' ? $m[2] : '';
			$raw = $quote !== '' ? $m[3] : ($m[4] ?? '');
			$link = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			foreach ($variables as $pattern => $variable) {
				if (preg_match($pattern, $link)) {
					return $m[1] . $quote . $variable . $quote;
				}
			}
			$new = self::rewriteLink($link);
			if ($new === null) {
				return $m[0];
			}
			// An unquoted link stays unquoted: the new address has no space or quote.
			return $m[1] . $quote . htmlspecialchars($new, ENT_QUOTES | ENT_HTML5, 'UTF-8', false) . $quote;
		}, $html);
	}

	/**
	 * This site's moves: [old, new base, is prefix], longest old address
	 * first. A move whose plugin is not installed here, or no longer declares
	 * the area, is left out: links to it stay as they are.
	 */
	private static function plan(): array {
		if (self::$plan !== null) {
			return self::$plan;
		}
		$plan = array();
		foreach (self::MOVES as list($old, $plugin, $area, $sub, $stamp)) {
			if ($stamp <= self::$after) {
				continue;
			}
			if ($area === null) {
				$base = $sub;
			} else {
				try {
					$base = PluginAreas::areaPath($plugin, $area, $sub);
				} catch (InvalidArgumentException $e) {
					continue;
				}
			}
			$is_prefix = substr($old, -1) === '/';
			$plan[] = array($old, $base, $is_prefix);
		}
		usort($plan, function ($a, $b) {
			return strlen($b[0]) - strlen($a[0]);
		});
		return self::$plan = $plan;
	}

	private static function host(): string {
		if (self::$host === null) {
			$web_dir = (string)Globalvars::get_instance()->get_setting('webDir');
			self::$host = rtrim(preg_replace('#^https?://#i', '', $web_dir), '/');
			self::$host = explode('/', self::$host)[0];
		}
		return self::$host;
	}

	private static function columnExists(PDO $dblink, string $table, string $column): bool {
		$q = $dblink->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
		$q->execute(array($table, $column));
		return (bool)$q->fetchColumn();
	}
}
