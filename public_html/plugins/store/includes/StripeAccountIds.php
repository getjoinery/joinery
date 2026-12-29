<?php
/**
 * StripeAccountIds - keeps the Stripe ids this site uses with the account the
 * site's keys belong to.
 *
 * Checkout charges against ids Stripe gave us earlier: a product's, a price's,
 * a customer's, the billing portal's. Only the account that made them knows
 * them, so a site given another account's keys would have every checkout refused
 * ("No such product"). settle() is asked before a kept id is used. It knows
 * which account the ids in use belong to (setting store_stripe_account_live or
 * _test), and when the keys name another one it sets those ids aside under
 * their own account (StripeKeptId) and brings back any kept for the new one.
 * A product or customer with no id in the new account is made there at its next
 * checkout, as a new one is.
 *
 * With ids in use and no account on record, Stripe is asked about them with the
 * new key: when its account knows none of them they are set aside as another
 * account's (UNKNOWN_ACCOUNT), and otherwise they are that account's. Each new
 * account is asked about the ones set aside so: the one that knows them has them back.
 *
 * While Stripe does not answer whose keys they are, settle() throws what Stripe
 * said: an id made at Stripe then could not be filed under its account, so
 * nothing is made (StripeHelper).
 *
 * Stripe is asked whose keys they are once for each key: the setting holds the
 * account and a fingerprint of the key it was read with. A restricted key that
 * may not read its account leaves the ids as they are, and says so in the error
 * log once.
 *
 * @version 1.2.0 - ids in use with no account on record are asked about
 * @version 1.1.0 - the exchange is the server's own write, on a page view too
 * @version 1.0.0
 */
class StripeAccountIds {

	/** kind => table, its key, the column of the id in use (live; test adds _test). */
	const PLACES = array(
		'customer' => array('stc_stripe_customers', 'stc_stripe_customer_id', 'stc_customer_id'),
		'product'  => array('pro_products', 'pro_product_id', 'pro_stripe_product_id'),
		'price'    => array('prv_product_versions', 'prv_product_version_id', 'prv_stripe_price_id'),
	);

	/** What ids are kept under when the account that made them was never recorded. */
	const UNKNOWN_ACCOUNT = 'unknown';

	/** @var array<string,Throwable|null> key fingerprint => settled in this process (null), or why Stripe did not answer */
	private static $settled = array();

	/**
	 * Make the ids in use the ones of the account $secret_key belongs to.
	 *
	 * @param object $client     the Stripe client made with $secret_key
	 * @param string $secret_key the mode's secret key
	 * @param bool   $test_mode  which mode's ids
	 * @throws Throwable what Stripe said, when it does not say whose key it is.
	 *                   Asked once in a process, so an outage is not waited out
	 *                   again for every id.
	 */
	public static function settle($client, string $secret_key, bool $test_mode): void {
		if ($client === null || $secret_key === '') {
			return;
		}
		$print = substr(hash('sha256', $secret_key), 0, 16);
		if (array_key_exists($print, self::$settled)) {
			if (self::$settled[$print] !== null) {
				throw self::$settled[$print];
			}
			return;
		}
		list($was, $read_with) = self::recorded($test_mode);
		if ($read_with === $print) {
			self::$settled[$print] = null;
			return;
		}
		$anothers = $has_unknown = false;
		try {
			$account = (string)($client->accounts->retrieve()->id ?? '');
			$anothers = $account !== '' && $was === '' && self::knows_any($client, self::newest_in_use($test_mode)) === false;
			$has_unknown = $account !== '' && $account !== $was && self::knows_any($client, self::newest_unknown($test_mode)) === true;
		} catch (\Stripe\Exception\PermissionException $e) {
			$account = '';
			error_log('StripeAccountIds: the ' . ($test_mode ? 'test' : 'live') . ' secret key may not read its account, so a change '
				. 'of Stripe account cannot be noticed. If checkout answers "No such product", use a key that may read the account.');
		} catch (\Throwable $e) {
			self::$settled[$print] = $e;
			throw $e;
		}
		// Inside a caller's transaction it can still be undone, so the next id
		// reads the record again.
		// The local rows follow what Stripe just answered, on whatever request
		// noticed the new key: the server's own write, on a page view too.
		if (SystemBase::server_initiated_write(function () use ($account, $print, $test_mode, $anothers, $has_unknown): bool {
			return self::exchange($account, $print, $test_mode, $anothers, $has_unknown);
		})) {
			self::$settled[$print] = null;
		}
	}

	/** For a test that plays several requests in one process. */
	public static function forget(): void {
		self::$settled = array();
	}

	/** @return array{0:string,1:string} the account the ids in use belong to, and the fingerprint it was read with */
	private static function recorded(bool $test_mode): array {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
		$q->execute(array(self::setting($test_mode)));
		$parts = explode(' ', (string)$q->fetchColumn(), 2);
		return count($parts) === 2 ? $parts : array('', '');
	}

	private static function setting(bool $test_mode): string {
		return 'store_stripe_account_' . ($test_mode ? 'test' : 'live');
	}

	/** @return array<string,string> kind => the newest id in use of it */
	private static function newest_in_use(bool $test_mode): array {
		$db = DbConnector::get_instance()->get_db_link();
		$ids = array('portal' => trim((string)Globalvars::get_instance()->get_setting(self::portal_setting($test_mode), false, true)));
		foreach (self::PLACES as $kind => list($table, $key, $column)) {
			$column .= $test_mode ? '_test' : '';
			$ids[$kind] = (string)$db->query("SELECT $column FROM $table WHERE $column <> '' ORDER BY $key DESC LIMIT 1")->fetchColumn();
		}
		return $ids;
	}

	/** @return array<string,string> the same of the ids kept under UNKNOWN_ACCOUNT */
	private static function newest_unknown(bool $test_mode): array {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT DISTINCT ON (ski_kind) ski_kind, ski_stripe_id FROM ski_stripe_kept_ids
			WHERE ski_account_id = ? AND ski_is_test = ? ORDER BY ski_kind, ski_row_key DESC');
		self::run($q, array(self::UNKNOWN_ACCOUNT, $test_mode));
		return $q->fetchAll(PDO::FETCH_KEY_PAIR);
	}

	/**
	 * Whether $client's account knows any of $ids, asked until one is known: a
	 * product can have been deleted in the very account that made it, so one
	 * unknown id proves nothing. Null when there are none, or none the key may read.
	 *
	 * @param array<string,string> $ids kind => id
	 * @throws Throwable what Stripe said, when it does not answer
	 */
	private static function knows_any($client, array $ids): ?bool {
		$ask = array(
			'price'    => function ($id) use ($client) { $client->prices->retrieve($id); },
			'portal'   => function ($id) use ($client) { $client->billingPortal->configurations->retrieve($id); },
			'customer' => function ($id) use ($client) { $client->customers->retrieve($id); },
			'product'  => function ($id) use ($client) { $client->products->retrieve($id); },
		);
		$knows = null;
		foreach ($ask as $kind => $retrieve) {
			if (($ids[$kind] ?? '') === '') {
				continue;
			}
			try {
				$retrieve($ids[$kind]);
				return true;
			} catch (\Stripe\Exception\PermissionException $e) {
				continue;
			} catch (\Stripe\Exception\InvalidRequestException $e) {
				if ($e->getStripeCode() !== 'resource_missing') {
					throw $e;
				}
				$knows = false;
			}
		}
		return $knows;
	}

	/**
	 * Record $account ('' = unknown) as the keys' own, exchanging the ids in use
	 * when they are another's: the recorded account's, or, with none recorded,
	 * when $anothers says so. $has_unknown: the ids kept under UNKNOWN_ACCOUNT are
	 * $account's. True when it is committed.
	 */
	private static function exchange(string $account, string $print, bool $test_mode, bool $anothers, bool $has_unknown): bool {
		$db = DbConnector::get_instance()->get_db_link();
		$own = !$db->inTransaction();
		if ($own) {
			$db->beginTransaction();
		}
		try {
			// One request at a time, each reading what the one before it recorded.
			$db->query("SELECT pg_advisory_xact_lock(hashtext('store_stripe_account_ids'))");
			list($was) = self::recorded($test_mode);
			$changed = $account !== '' && ($was !== '' ? $was !== $account : $anothers);
			if ($changed) {
				if ($has_unknown) {
					// An id already kept for the account itself wins.
					self::run($db->prepare('UPDATE ski_stripe_kept_ids u SET ski_account_id = ? WHERE ski_account_id = ? AND ski_is_test = ?
						AND NOT EXISTS (SELECT 1 FROM ski_stripe_kept_ids k WHERE k.ski_account_id = ? AND k.ski_is_test = u.ski_is_test
							AND k.ski_kind = u.ski_kind AND k.ski_row_key = u.ski_row_key)'), array($account, self::UNKNOWN_ACCOUNT, $test_mode, $account));
				}
				self::set_aside($db, $was !== '' ? $was : self::UNKNOWN_ACCOUNT, $test_mode);
				self::bring_back($db, $account, $test_mode);
			}
			Setting::put(self::setting($test_mode), ($account !== '' ? $account : $was) . ' ' . $print);
			if ($own) {
				$db->commit();
			}
		} catch (\Throwable $e) {
			if ($own && $db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
		if ($changed) {
			error_log('StripeAccountIds: the ' . ($test_mode ? 'test' : 'live') . " keys now belong to $account; the ids of "
				. ($was !== '' ? $was : 'an account that was not on record') . ' are set aside.');
		}
		return $own;
	}

	/** Every id in use, filed under the account it belongs to, and cleared. */
	private static function set_aside(PDO $db, string $account, bool $test_mode): void {
		// An account being set aside has nothing kept already, unless someone
		// wrote the account's setting by hand: then the id in use wins.
		$keep = 'INSERT INTO ski_stripe_kept_ids (ski_account_id, ski_is_test, ski_kind, ski_row_key, ski_stripe_id) ';
		$over = ' ON CONFLICT (ski_row_key, ski_account_id, ski_is_test, ski_kind) DO UPDATE SET ski_stripe_id = EXCLUDED.ski_stripe_id';
		foreach (self::PLACES as $kind => list($table, $key, $column)) {
			$column .= $test_mode ? '_test' : '';
			$q = $db->prepare($keep . "SELECT ?, ?, ?, $key, $column FROM $table WHERE $column <> ''" . $over);
			self::run($q, array($account, $test_mode, $kind));
			$db->exec("UPDATE $table SET $column = NULL WHERE $column IS NOT NULL");
		}
		$portal = self::portal_setting($test_mode);
		$id = trim((string)Globalvars::get_instance()->get_setting($portal, false, true));
		if ($id !== '') {
			self::run($db->prepare($keep . "VALUES (?, ?, 'portal', 0, ?)" . $over), array($account, $test_mode, $id));
		}
		Setting::put($portal, '');
	}

	/** The ids kept for $account, put back in use. */
	private static function bring_back(PDO $db, string $account, bool $test_mode): void {
		foreach (self::PLACES as $kind => list($table, $key, $column)) {
			$column .= $test_mode ? '_test' : '';
			$q = $db->prepare("UPDATE $table SET $column = ski_stripe_id FROM ski_stripe_kept_ids
				WHERE ski_row_key = $key AND ski_account_id = ? AND ski_is_test = ? AND ski_kind = ?");
			self::run($q, array($account, $test_mode, $kind));
		}
		$q = $db->prepare("SELECT ski_stripe_id FROM ski_stripe_kept_ids WHERE ski_account_id = ? AND ski_is_test = ? AND ski_kind = 'portal'");
		self::run($q, array($account, $test_mode));
		$id = (string)$q->fetchColumn();
		if ($id !== '') {
			Setting::put(self::portal_setting($test_mode), $id);
		}
		self::run($db->prepare('DELETE FROM ski_stripe_kept_ids WHERE ski_account_id = ? AND ski_is_test = ?'), array($account, $test_mode));
	}

	private static function portal_setting(bool $test_mode): string {
		return 'store_stripe_portal_configuration_' . ($test_mode ? 'test' : 'live');
	}

	private static function run(PDOStatement $q, array $values): void {
		foreach (array_values($values) as $i => $value) {
			$q->bindValue($i + 1, $value, is_bool($value) ? PDO::PARAM_BOOL : PDO::PARAM_STR);
		}
		$q->execute();
	}
}
