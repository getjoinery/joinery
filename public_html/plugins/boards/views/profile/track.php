<?php
/**
 * Boards - Make a card for something another feature handed over
 * (/profile/boards/track).
 *
 * The target of a Make a card button on another feature's page. A plain form:
 * pick the list the card goes on and check the title, or name a card that
 * already exists.
 *
 * @version 1.0.0
 */

require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/boards/logic/boards_track_logic.php'));

$page_vars = process_logic(boards_track_logic(array_merge($_GET, $_POST, $params ?? [])));
extract($page_vars);

$page = new PublicPage();
$hoptions = array(
	'title' => 'Make a card',
	'breadcrumbs' => array('Boards' => '/profile/boards', 'Make a card' => ''),
);
$page->public_header($hoptions, NULL);
echo PublicPage::BeginPage('Make a card', $hoptions);
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?>
<div class="jy-ui jy-boards-frompage">
<?php if (!empty($ticket)) { ?>
	<p class="jy-boards-muted">
		<?php echo $h($kind); ?><br>
		<strong><?php echo $h($ticket['title'] !== '' ? $ticket['title'] : '(no title)'); ?></strong>
		<?php if ($ticket['url'] !== '') { ?> · <a href="<?php echo $h($ticket['url']); ?>">Open it</a><?php } ?>
	</p>
<?php } ?>
<?php if (!empty($error)) { ?>
	<div class="jy-callout" role="alert"><p><?php echo $h($error); ?>
		<?php if (!empty($ticket) && empty($targets)) { ?><a href="/profile/boards">Go to Boards</a><?php } ?></p></div>
<?php } ?>
<?php if (!empty($info)) { ?>
	<div class="jy-callout"><p><?php echo $h($info); ?>
		<?php if (!empty($existing_url)) { ?><a href="<?php echo $h($existing_url); ?>">Open the card</a><?php } ?></p></div>
<?php } ?>
<?php if (!empty($made_url)) { ?>
	<div class="jy-callout"><p><?php echo $h($made_words); ?>
		<a href="<?php echo $h($made_url); ?>">Open the card</a><?php if ($back !== '') { ?> · <a href="<?php echo $h($back); ?>">Back to where you were</a><?php } ?></p></div>
<?php } elseif (!empty($targets) && empty($info)) {
	$options = array();
	foreach ($targets as $t) {
		foreach ($t['lists'] as $l) {
			$options[(int)$l['id']] = $t['name'] . ' — ' . $l['name'];
		}
	}
	$formwriter = $page->getFormWriter('boards_track_form', array('action' => $self_url, 'method' => 'POST'));
	$formwriter->begin_form();
	$formwriter->hiddeninput('boards_track', array('value' => '1'));
	$formwriter->dropinput('list_id', 'Put a new card on', array('options' => $options, 'value' => $chosen_list ?: array_key_first($options)));
	$formwriter->textinput('title', 'Card title', array('value' => $default_title, 'maxlength' => 255));
	$formwriter->textinput('card_number', 'Or add it to a card that exists (its number)', array('value' => $chosen_card, 'maxlength' => 12));
	$formwriter->submitbutton('make', 'Make the card');
	$formwriter->end_form();
?>
	<p class="jy-boards-muted">The card gets this item's text, and shows the item itself to people who are allowed to open it. Finishing the card tells the item it is dealt with.</p>
<?php } ?>
<?php if ($back !== '' && empty($made_url)) { ?>
	<p><a href="<?php echo $h($back); ?>">Back</a></p>
<?php } ?>
</div>
<?php
echo PublicPage::EndPage($hoptions);
$page->public_footer(['track' => TRUE]);
