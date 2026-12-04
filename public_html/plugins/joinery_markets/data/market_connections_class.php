<?php
/**
 * MarketConnection — one member's sign-in to one price source.
 *
 * One row per member and source, for good: disconnecting erases the tokens and
 * sets the status on the same row, so there is never a second row to choose
 * between. The tokens are sealed with SecretBox and never leave the server.
 *
 * mkc_status:
 *   active            the tokens work (or can be refreshed)
 *   reconnect_needed  the source refused the refresh token; the member signs in again
 *   disconnected      the member removed the connection; no tokens are held
 *
 * @version 1.0.0
 */

class MarketConnection extends SystemBase {

	const STATUS_ACTIVE       = 'active';
	const STATUS_RECONNECT    = 'reconnect_needed';
	const STATUS_DISCONNECTED = 'disconnected';

	public static $prefix = 'mkc';
	public static $tablename = 'mkc_market_connections';
	public static $access_class = 'personal';
	public static $pkey_column = 'mkc_market_connection_id';

	public static $field_specifications = array(
		'mkc_market_connection_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		'mkc_usr_user_id'    => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true,
			'unique_with' => array('mkc_source')),
		'mkc_source'         => array('type' => 'varchar(32)', 'is_nullable' => false, 'required' => true),
		'mkc_access_token'   => array('access_class' => 'keys', 'type' => 'text', 'is_nullable' => true),
		'mkc_refresh_token'  => array('access_class' => 'keys', 'type' => 'text', 'is_nullable' => true),
		'mkc_token_expires'  => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'mkc_scopes'         => array('type' => 'varchar(255)', 'is_nullable' => true),
		'mkc_status'         => array('type' => 'varchar(20)', 'is_nullable' => false, 'default' => 'active'),
		'mkc_connected_time' => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'mkc_last_error'     => array('type' => 'varchar(255)', 'is_nullable' => true),
		'mkc_create_time'    => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'mkc_update_time'    => array('type' => 'timestamp(6)', 'stamp_on_save' => true),
	);

	protected static $foreign_key_actions = array(
		'mkc_usr_user_id' => array('action' => 'cascade'),
	);

	/** Seal a granted token set onto this row (the caller saves). */
	public function storeToken(OAuth2Token $token): void {
		$box = new SecretBox();
		$this->set('mkc_access_token', $box->seal('mkc_market_connections.mkc_access_token', $token->getAccessToken()));
		$refresh = $token->getRefreshToken();
		$this->set('mkc_refresh_token', $refresh !== null ? $box->seal('mkc_market_connections.mkc_refresh_token', $refresh) : null);
		$this->set('mkc_token_expires', $token->getExpiresAt());
		$this->set('mkc_scopes', $token->getScope());
	}

	/** The stored token set, or null when none is held or it can no longer be opened. */
	public function getToken(): ?OAuth2Token {
		$access_stored = (string)$this->get('mkc_access_token');
		if ($access_stored === '') {
			return null;
		}
		$box = new SecretBox();
		$access = $box->open($access_stored)['value'];
		if ($access === null) {
			return null;
		}
		$refresh_stored = (string)$this->get('mkc_refresh_token');
		return new OAuth2Token(
			$access,
			$refresh_stored !== '' ? $box->open($refresh_stored)['value'] : null,
			$this->get('mkc_token_expires') ?: null,
			(string)$this->get('mkc_scopes')
		);
	}

	/** Forget both tokens (the caller sets the status and saves). */
	public function eraseTokens(): void {
		$this->set('mkc_access_token', null);
		$this->set('mkc_refresh_token', null);
		$this->set('mkc_token_expires', null);
	}

	/** A member's row for a source, or null. */
	public static function forUser(int $user_id, string $source): ?MarketConnection {
		$rows = new MultiMarketConnection(array('mkc_usr_user_id' => $user_id, 'mkc_source' => $source));
		foreach ($rows as $row) {
			return $row;
		}
		return null;
	}
}

class MultiMarketConnection extends SystemMultiBase {
	protected static $model_class = 'MarketConnection';
}
