<?php
/**
 * MarketConnections — a member's sign-in to a price source, kept usable.
 *
 * A connection row holds the tokens the brokerage issued. The access token is
 * short-lived and the refresh token behind it lasts a fixed number of days
 * (REFRESH_DAYS), after which the member signs in again. This class is the one
 * place that:
 *
 *   - says what state a member's connection is in (state())
 *   - hands a source driver an access token that is fresh (accessToken()),
 *     refreshing it when it has run out
 *   - records that a sign-in has lapsed (lapsed())
 *   - disconnects (disconnect())
 *
 * A refresh saves the row, so it only ever happens inside an API action (a
 * POST). The page view reads state() and never calls accessToken().
 *
 * Two tabs can reach an expired token together. The refresh runs under a
 * Postgres advisory lock for the row; whoever waits re-reads the row and finds
 * the token the first caller stored.
 *
 * @version 1.0.1
 */

class MarketConnections {

	const SOURCE = 'schwab';
	const PROVIDER = 'schwab';
	const PURPOSE = 'market_connection';
	const PAGE_URL = '/profile/joinery_markets';

	/** How long the brokerage's refresh token lasts, in days. */
	const REFRESH_DAYS = 7;

	const LOCK_CLASS = 42005; // pg advisory lock namespace for a connection's token refresh

	/** The member's row when it is one a source can be built from, else null. */
	public static function usable(int $user_id): ?MarketConnection {
		$row = MarketConnection::forUser($user_id, self::SOURCE);
		if ($row === null || $row->get('mkc_status') === MarketConnection::STATUS_DISCONNECTED) {
			return null;
		}
		return $row;
	}

	/**
	 * What the page shows about a member's connection.
	 *
	 *   status      none | active | reconnect
	 *   label       the source's name
	 *   available   can a member connect at all (has an admin registered the brokerage app)
	 *   days_left   whole days until the sign-in lapses, an estimate from when it was made
	 */
	public static function state(int $user_id): array {
		$available = SchwabOAuthProvider::isConfigured();
		$row = self::usable($user_id);
		if ($row === null) {
			return array('status' => 'none', 'label' => SampleMarketSource::label(), 'available' => $available, 'days_left' => null);
		}
		if ($row->get('mkc_status') !== MarketConnection::STATUS_ACTIVE || (string)$row->get('mkc_access_token') === '') {
			return array('status' => 'reconnect', 'label' => SchwabMarketSource::label(), 'available' => $available, 'days_left' => 0);
		}
		$days_left = null;
		$connected = (string)$row->get('mkc_connected_time');
		if ($connected !== '') {
			$lapses = strtotime(substr($connected, 0, 19) . ' UTC') + self::REFRESH_DAYS * 86400;
			$days_left = max(0, (int)ceil(($lapses - time()) / 86400));
		}
		return array('status' => 'active', 'label' => SchwabMarketSource::label(), 'available' => $available, 'days_left' => $days_left);
	}

	/**
	 * An access token that is good now, refreshed and stored if it had run out.
	 *
	 * @throws MarketSourceException 'reconnect' when the sign-in has lapsed,
	 *         'unavailable' when the brokerage could not be asked
	 */
	public static function accessToken(MarketConnection $row, ?OAuth2Client $client = null): string {
		if ($row->get('mkc_status') !== MarketConnection::STATUS_ACTIVE) {
			throw new MarketSourceException(MarketSourceException::RECONNECT);
		}
		$token = $row->getToken();
		if ($token === null) {
			self::lapsed($row, 'The stored sign-in could not be opened.');
			throw new MarketSourceException(MarketSourceException::RECONNECT);
		}
		if (!$token->isExpired()) {
			return $token->getAccessToken();
		}

		$db = DbConnector::get_instance()->get_db_link();
		$lock = $db->prepare('SELECT pg_advisory_lock(?, ?)');
		$lock->execute(array(self::LOCK_CLASS, (int)$row->key));
		try {
			// Someone else may have refreshed it while this request waited.
			$row = new MarketConnection($row->key, TRUE);
			$token = $row->getToken();
			if ($token === null || $row->get('mkc_status') !== MarketConnection::STATUS_ACTIVE) {
				throw new MarketSourceException(MarketSourceException::RECONNECT);
			}
			if (!$token->isExpired()) {
				return $token->getAccessToken();
			}
			try {
				$fresh = ($client ?: new OAuth2Client())->ensureFresh('SchwabOAuthProvider', $token);
			} catch (OAuth2Exception $e) {
				// 400 or 401: the brokerage refused the refresh token. Anything
				// else is a bad moment, and the next request tries again.
				if (in_array((int)$e->getCode(), array(400, 401), true) || $token->getRefreshToken() === null) {
					self::lapsed($row, $e->getMessage());
					throw new MarketSourceException(MarketSourceException::RECONNECT);
				}
				throw new MarketSourceException(MarketSourceException::UNAVAILABLE, 'The sign-in could not be renewed just now.');
			}
			$row->storeToken($fresh);
			$row->set('mkc_last_error', null);
			$row->save();
			return $fresh->getAccessToken();
		} finally {
			$unlock = $db->prepare('SELECT pg_advisory_unlock(?, ?)');
			$unlock->execute(array(self::LOCK_CLASS, (int)$row->key));
		}
	}

	/** Record that the sign-in no longer works. The tokens are dropped: they are of no further use. */
	public static function lapsed(MarketConnection $row, string $why): void {
		$row->eraseTokens();
		$row->set('mkc_status', MarketConnection::STATUS_RECONNECT);
		$row->set('mkc_last_error', mb_substr($why, 0, 255));
		$row->save();
	}

	/** Store a granted sign-in on the member's row, making the row if there is none. */
	public static function connected(int $user_id, OAuth2Token $token): MarketConnection {
		$row = MarketConnection::forUser($user_id, self::SOURCE);
		if ($row === null) {
			$row = new MarketConnection(NULL);
			$row->set('mkc_usr_user_id', $user_id);
			$row->set('mkc_source', self::SOURCE);
		}
		$row->storeToken($token);
		$row->set('mkc_status', MarketConnection::STATUS_ACTIVE);
		$row->set('mkc_connected_time', gmdate('Y-m-d H:i:s'));
		$row->set('mkc_last_error', null);
		$row->save();
		return $row;
	}

	/** Forget a member's sign-in. Their chart goes back to demo data. */
	public static function disconnect(int $user_id): bool {
		$row = MarketConnection::forUser($user_id, self::SOURCE);
		if ($row === null) {
			return false;
		}
		$row->eraseTokens();
		$row->set('mkc_status', MarketConnection::STATUS_DISCONNECTED);
		$row->set('mkc_last_error', null);
		$row->save();
		return true;
	}
}
