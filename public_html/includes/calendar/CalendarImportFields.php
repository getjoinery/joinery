<?php

/**
 * The fields of an .ics import, the same on the calendar page and in the setup
 * wizard. What they send is read by IcsImporter::importUpload().
 *
 * @version 1.0
 */
class CalendarImportFields {

	/**
	 * @param FormWriterV2Base $form
	 * @param array $calendars the member's own, id => name (CalendarList::options())
	 */
	public static function render($form, array $calendars): void {
		$form->fileinput('ics_file', 'Calendar file (.ics)', array('accept' => '.ics,text/calendar', 'required' => true));
		// Nothing is chosen at first, also for a member with one calendar: an
		// import is hard to take apart once it is mixed with what was there.
		$form->dropinput('import_into', 'Import into', array(
			'options'  => array('' => 'Choose a calendar') + $calendars + array(IcsImporter::NEW_CALENDAR => 'New calendar'),
			'value'    => '',
			'required' => true,
			'visibility_rules' => array(
				IcsImporter::NEW_CALENDAR => array('show' => array('new_calendar_name')),
				'default'                 => array('hide' => array('new_calendar_name')),
			),
		));
		$form->textinput('new_calendar_name', 'Name of the new calendar', array(
			'maxlength' => Calendar::NAME_MAX_LENGTH,
			'helptext'  => 'Leave empty to use the name in the file.',
		));
		$form->checkboxinput('move_existing', 'Move entries I already have into this calendar', array(
			'value'    => false,
			'helptext' => 'Entries in the file that are already on another of your calendars move to this one. Changes you made to them are kept.',
		));
	}
}
