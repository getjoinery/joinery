<?php
/**
 * CampaignOptOut — a person who asked for no more announcements: campaigns
 * sent to a group, an event's registrants or a waiting list, not to a mailing
 * list (leaving a list is MailingListRegistrant's). At most one row per
 * person; no row, or one with no opt-out time, means they get them.
 *
 * Written by the unsubscribe button of such a campaign (CampaignUnsubscribe)
 * and by the person's email preferences page (EmailListPreferences); read by
 * Email::is_refused_by(). A service notice goes out regardless.
 *
 * @version 1.0
 */
class CampaignOptOut extends SystemBase {
	public static $prefix = 'cpo';
	public static $tablename = 'cpo_campaign_opt_outs';
	public static $access_class = 'personal';
	public static $pkey_column = 'cpo_campaign_opt_out_id';

	protected static $foreign_key_actions = array(
		'cpo_usr_user_id' => array('action' => 'cascade'),
	);

	public static $field_specifications = array(
		'cpo_campaign_opt_out_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'cpo_usr_user_id' => array('type'=>'int4', 'required'=>true, 'unique'=>true),
		'cpo_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
		// When they opted out; empty once they turn announcements back on. The
		// row stays: a member may change their own, not delete it for good.
		'cpo_opt_out_time' => array('type'=>'timestamp(6)'),
	);

	/** The person's opt-out, or null while they get announcements. */
	public static function of(int $user_id): ?CampaignOptOut {
		$row = self::row($user_id);
		return $row && $row->get('cpo_opt_out_time') ? $row : null;
	}

	/** No more announcements for this person. Already so: nothing changes. */
	public static function opt_out(int $user_id): void {
		if (self::of($user_id)) {
			return;
		}
		$row = self::row($user_id);
		if (!$row) {
			$row = new CampaignOptOut(NULL);
			$row->set('cpo_usr_user_id', $user_id);
		}
		$row->set('cpo_opt_out_time', 'now()');
		try {
			$row->save();
		} catch (Throwable $e) {
			// A mail service may send its request twice at once: the other one
			// wrote the row, which is what was asked for.
			if (!self::of($user_id)) {
				throw $e;
			}
		}
	}

	/** Announcements again, at the person's own request. */
	public static function opt_in(int $user_id): void {
		$row = self::of($user_id);
		if ($row) {
			$row->set('cpo_opt_out_time', NULL);
			$row->save();
		}
	}

	private static function row(int $user_id): ?CampaignOptOut {
		return $user_id > 0 ? (new MultiCampaignOptOut(array('cpo_usr_user_id' => $user_id)))->first() : null;
	}
}

class MultiCampaignOptOut extends SystemMultiBase {
	protected static $model_class = 'CampaignOptOut';
}
