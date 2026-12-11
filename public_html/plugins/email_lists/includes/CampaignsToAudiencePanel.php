<?php
/**
 * CampaignsToAudiencePanel — on a group's or an event's admin page, the
 * campaigns aimed at that audience (AdminEntityPanelRegistry, spec
 * email_lists_plugin G4). Core's own box on those pages lists the direct
 * messages; a past direct message copied into that history is left out here,
 * so nothing shows twice.
 *
 * One class per audience, each made with no arguments and declared in
 * plugin.json under contracts.admin_entity_panel: CampaignsToGroupPanel,
 * CampaignsToRegistrantsPanel and CampaignsToWaitingListPanel (this file).
 *
 * @version 1.2 - table cells that are HTML are built with Markup; text cells are handed over plain
 * @version 1.1 - one class per audience, declared in plugin.json
 * @version 1.0
 */
class CampaignsToAudiencePanel implements AdminEntityPanel {

	private $provider;
	private $title;

	public function __construct(string $provider, string $title) {
		$this->provider = $provider;
		$this->title = $title;
	}

	public function id(): string {
		return 'campaigns_to_' . $this->provider;
	}

	public function actions(): array {
		return array();
	}

	public function handle(string $action, $entity, array $input): LogicResult {
		return LogicResult::error('Nothing to do.');
	}

	public function render($entity, AdminPage $page, array $context = array()): string {
		$session = SessionControl::get_instance();
		$emails = new MultiEmail(
			array('recipient_group' => array('provider' => $this->provider, 'reference_id' => (int)$entity->key), 'deleted' => false),
			array('email_id' => 'DESC'), 20, 0);

		$rows = array();
		foreach ($emails as $email) {
			if (MailingListsUserPanel::copied_to_direct_messages((int)$email->key)) {
				continue;
			}
			$sent = count(new MultiEmailRecipient(array('email_id' => $email->key, 'sent' => true)));
			$total = count(new MultiEmailRecipient(array('email_id' => $email->key)));
			$when = $email->get('eml_sent_time') ?: $email->get('eml_scheduled_time');
			$rows[] = array(
				Markup::format('<a href="/plugins/email_lists/admin/admin_email?eml_email_id=%d">%s</a>', (int)$email->key, (string)$email->get('eml_subject')),
				(string)$email->get_status_text(),
				$sent . ' of ' . $total . ' sent',
				$when ? LibraryFunctions::convert_time($when, 'UTC', $session->get_timezone()) : '',
			);
		}
		if (!$rows) {
			return '';
		}

		ob_start();
		$page->tableheader(array('Subject', 'Status', 'Recipients', 'Time'), array('title' => $this->title, 'card' => true));
		foreach ($rows as $row) {
			$page->disprow($row);
		}
		$page->endtable();
		return ob_get_clean();
	}
}

/** The campaigns aimed at a group, on the group's admin page. */
class CampaignsToGroupPanel extends CampaignsToAudiencePanel {
	public function __construct() {
		parent::__construct('group', 'Campaigns to this group');
	}
}

/** The campaigns aimed at an event's registrants, on the event's admin page. */
class CampaignsToRegistrantsPanel extends CampaignsToAudiencePanel {
	public function __construct() {
		parent::__construct('event', 'Campaigns to registrants');
	}
}

/** The campaigns aimed at an event's waiting list, on the event's admin page. */
class CampaignsToWaitingListPanel extends CampaignsToAudiencePanel {
	public function __construct() {
		parent::__construct('event_waiting_list', 'Campaigns to the waiting list');
	}
}
