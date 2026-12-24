<?php
/**
 * FormWriter v2 HTML5 Implementation
 *
 * Pure HTML5 form generation with semantic markup and no CSS framework dependencies.
 * Provides accessible, standards-compliant forms that any theme can style.
 *
 * @version 2.14.2 - a text field shows its 'prepend' text before the box; a checkbox list draws its 'readonly' choices disabled and submits them
 * @version 2.14.1 - a time field's selects carry required, disabled and the error mark
 * @version 2.14.0 - textbox markdownmode option preview_doc (a help doc's preview opens its links to other docs)
 * @version 2.13.0 - one error block and one help line for every field type (buildErrorBlock, buildHelpText); autofocus and autocomplete reach every field type; the checkbox list, time and date-time controls point at their error; the image picker shows its errors and help
 * @version 2.12.0 - a submit button's 'busy' is data-jy-busy
 * @version 2.11.0 - a hidden field with 'browser_timezone' carries data-jy-browser-timezone
 * @version 2.10.0 - a radio choice named in 'disabled_values' is disabled
 * @version 2.9.0 - no inline handlers: the AJAX select carries data-jy-ajax-select, a submit button's confirm is data-jy-confirm, navigate_on_change is data-jy-navigate
 * @changelog 2.8.0 - textbox markdownmode options markdown_restricted (the toolbar and preview of the restricted profile, for text members write for each other) and mention_space (the @ mention picker)
 * @changelog 2.7.0 - A checkbox with `switch` draws as an on/off switch (role="switch", .jy-switch)
 * @changelog 2.6.0 - A stored credential (passwordinput 'stored') draws locked with a Reset button (assets/js/stored-secret.js); 'rows' draws a multi-line credential as a textarea
 * @changelog 2.5.0 - One editor for htmlmode and markdownmode (assets/js/joinery-editor.js): editor_view and editor_cleanup options, no jQuery
 * @changelog 2.4.1 - jQuery for the Trumbowyg editor is served from assets/vendor, not a CDN (CSP has no script CDN)
 * @changelog 2.4.0 - textbox markdownmode option: toolbar + server-rendered live preview (assets/js/markdown-editor.js)
 * @changelog 2.3.0 - renderTextInput emits the help_modal trigger/template (text, password and number fields)
 * @changelog 2.2.0 - Phase 2: shared AJAX script, visibility moved to base, buildCommonAttributes in renderTextInput
 * @changelog 2.1.0 - Refactored to prepare/render split: output*() in base, render*() here
 * @changelog 2.0.7 - outputCheckboxInput: support 'checked' boolean option as override (same as Bootstrap/Tailwind)
 * @changelog 2.0.6 - Added public textbox() method with Trumbowyg rich text editor support (htmlmode option)
 * @changelog 2.0.5 - Fixed placeholder to only show when field is empty (matches Bootstrap behavior)
 * @changelog 2.0.4 - Added inline flex layout for time and datetime inputs to display fields side-by-side
 * @changelog 2.0.3 - Changed fieldset/legend to div/label for radio and checkbox groups to match Bootstrap styling
 * @changelog 2.0.2 - Fixed outputRadioInput to iterate through options array and display all radio buttons
 */

require_once(PathHelper::getIncludePath('includes/FormWriterV2Base.php'));

class FormWriterV2HTML5 extends FormWriterV2Base {

    /**
     * The list of a field's errors, under the id its control points at
     * (buildErrorAttributes()). Every field type writes its errors with this.
     *
     * @param array $data has_errors, name, errors
     * @return string HTML, or '' when the field has no error
     */
    protected function buildErrorBlock($data) {
        if (empty($data['has_errors'])) return '';
        $html = '<div id="' . htmlspecialchars($data['name']) . '_error" class="form-error">';
        $html .= '<ul class="error-list">';
        foreach ($data['errors'] as $error) {
            $html .= '<li>' . htmlspecialchars($error) . '</li>';
        }
        $html .= '</ul>';
        $html .= '</div>';
        return $html;
    }

    /**
     * A field's help line. Every field type writes its help with this.
     *
     * @param array $data helptext
     * @return string HTML, or '' when the field has none
     */
    protected function buildHelpText($data) {
        if (empty($data['helptext'])) return '';
        return '<small class="form-help">' . htmlspecialchars($data['helptext']) . '</small>';
    }

    /**
     * Render a text input field with HTML5 markup
     *
     * @param array $data Prepared field data from prepareTextData()
     * @return string HTML output
     */
    protected function renderTextInput($data) {
        $class = $data['class'] ?: 'form-control';
        if ($data['has_errors']) {
            $class .= ' is-invalid';
        }

        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label for="' . htmlspecialchars($data['id']) . '" class="form-label">' . htmlspecialchars($data['label']);
            if ($data['required']) {
                $html .= ' <span aria-label="required">*</span>';
            }
            $html .= '</label>';
        }

        // Text that belongs before what is typed ('example.com/page/'), in one row with the box.
        $prepend = (string)($data['prepend'] ?? '');
        if ($prepend !== '') {
            $html .= '<div class="input-group"><span class="input-group-text">' . htmlspecialchars($prepend) . '</span>';
        }

        $html .= '<input type="' . htmlspecialchars($data['type']) . '"';
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        $html .= ' id="' . htmlspecialchars($data['id']) . '"';
        $html .= ' class="' . htmlspecialchars($class) . '"';
        $html .= ' value="' . htmlspecialchars($data['value']) . '"';

        if ($data['placeholder']) {
            $html .= ' placeholder="' . htmlspecialchars($data['placeholder']) . '"';
        }
        if ($data['pattern']) {
            $html .= ' pattern="' . htmlspecialchars($data['pattern']) . '"';
        }
        $html .= $this->buildCommonAttributes($data, [
            'min' => 'min', 'max' => 'max', 'step' => 'step',
            'minlength' => 'minlength', 'maxlength' => 'maxlength',
        ]);
        $html .= $this->buildErrorAttributes($data);
        $html .= $this->storedSecretAttributes($data);

        $html .= '>';
        if ($prepend !== '') {
            $html .= '</div>';
        }
        $html .= $data['after_control'] ?? '';

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        // "How do I get this?" — the trigger sits under the field with the help
        // text, because that is where someone looks when a field asks for
        // something they do not have.
        $html .= $this->buildHelpModal($data);

        $html .= '</div>';

        return $html;
    }

    /**
     * Render a password input field
     *
     * @param array $data Prepared field data from preparePasswordData()
     * @return string HTML output
     */
    protected function renderPasswordInput($data) {
        // Password is essentially text with type="password"; strength_meter not used in HTML5
        if (!empty($data['resettable'])) {
            $data['after_control'] = $this->storedSecretControls($data);
        }
        if (!empty($data['rows'])) {
            // A multi-line credential: a textarea, still with no value.
            $data['cols'] = 80;
            return $this->renderTextarea($data);
        }
        return $this->renderTextInput($data);
    }

    /**
     * The Reset button and the line that says what the field holds.
     *
     * assets/js/stored-secret.js binds by data attribute: Reset enables and
     * empties the field (restoring `required`), Undo locks it again. Nothing
     * here is inline script, so the page stays clean under the CSP.
     *
     * @param array $data Prepared field data from preparePasswordData()
     * @return string HTML
     */
    protected function storedSecretControls($data) {
        $locked_note = 'A value is saved. Reset to replace or remove it.';
        $open_note = 'Type a new value, or leave this blank to remove the saved one when you save.';
        $html = self::storedSecretScriptTag();
        $html .= '<div class="jy-stored-secret">';
        $html .= '<button type="button" class="btn btn-sm btn-secondary"'
            . ' data-stored-secret-for="' . htmlspecialchars($data['id']) . '"'
            . ' aria-controls="' . htmlspecialchars($data['id']) . '"'
            . ' data-reset-label="Reset" data-undo-label="Undo">Reset</button> ';
        $html .= '<small class="form-help" data-stored-secret-note'
            . ' data-locked-text="' . htmlspecialchars($locked_note) . '"'
            . ' data-open-text="' . htmlspecialchars($open_note) . '">'
            . htmlspecialchars($locked_note) . '</small>';
        $html .= '</div>';
        return $html;
    }

    /** The data attributes a locked stored-credential control carries. */
    protected function storedSecretAttributes($data) {
        if (empty($data['stored'])) return '';
        $attrs = ' data-stored-secret';
        if (!empty($data['stored_required'])) $attrs .= ' data-required';
        return $attrs;
    }

    /**
     * The stored-credential script, once per request however many fields a
     * page carries. Returned rather than echoed so a deferred-output form
     * places it with the field.
     */
    protected static function storedSecretScriptTag() {
        static $emitted = false;
        if ($emitted) return '';
        $emitted = true;
        $js = PathHelper::getIncludePath('assets/js/stored-secret.js');
        return '<script src="/assets/js/stored-secret.js?v='
            . (is_file($js) ? filemtime($js) : '1') . '" defer></script>';
    }

    /**
     * Render a number input field
     *
     * @param array $data Prepared field data from prepareNumberData()
     * @return string HTML output
     */
    protected function renderNumberInput($data) {
        return $this->renderTextInput($data);
    }

    /**
     * Render a dropdown select field
     *
     * @param array $data Prepared field data from prepareDropData()
     * @return string HTML output
     */
    protected function renderDropInput($data) {
        $class = $data['class'] ?: 'form-control';
        $id = $data['id'];

        if ($data['has_errors']) {
            $class .= ' is-invalid';
        }

        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label for="' . htmlspecialchars($id) . '" class="form-label">' . htmlspecialchars($data['label']);
            if ($data['required']) {
                $html .= ' <span aria-label="required">*</span>';
            }
            $html .= '</label>';
        }

        $html .= '<select';
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        $html .= ' id="' . htmlspecialchars($id) . '"';
        $html .= ' class="' . htmlspecialchars($class) . '"';

        if ($data['multiple']) {
            $html .= ' multiple';
        }
        if ($data['disabled']) {
            $html .= ' disabled';
        }
        if ($data['required']) {
            $html .= ' required';
        }
        if ($data['navigate_on_change']) {
            $html .= ' data-jy-navigate';
        }
        if ($data['ajaxendpoint']) {
            // assets/js/joinery-forms.js turns this select into a search box
            $html .= ' data-jy-ajax-select="' . htmlspecialchars($data['ajaxendpoint']) . '"';
        }

        $html .= $this->buildFocusAttributes($data);
        $html .= $this->buildErrorAttributes($data);

        $html .= '>';

        if ($data['empty_option'] !== null) {
            $html .= '<option value="">' . htmlspecialchars($data['empty_option']) . '</option>';
        }

        foreach ($data['options_list'] as $opt_value => $opt_label) {
            $html .= '<option value="' . htmlspecialchars($opt_value) . '"';
            if ((string)$data['value'] === (string)$opt_value) {
                $html .= ' selected';
            }
            $html .= '>' . htmlspecialchars($opt_label) . '</option>';
        }

        $html .= '</select>';

        // AJAX dropdown support
        if ($data['ajaxendpoint']) {
            $html .= $this->buildAjaxSelectScript($id, $data['ajaxendpoint']);
        }

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        return $html;
    }

    /**
     * Render a single checkbox input
     *
     * @param array $data Prepared field data from prepareCheckboxData()
     * @return string HTML output
     */
    protected function renderCheckboxInput($data) {
        $class = $data['class'];
        $id = $data['id'];

        $is_switch = !empty($data['switch']);
        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-check' . ($is_switch ? ' jy-switch' : '') . '">';

        $html .= '<input type="checkbox"';
        if ($is_switch) {
            $html .= ' role="switch"';
        }
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        $html .= ' id="' . htmlspecialchars($id) . '"';
        $html .= ' class="form-check-input' . ($class ? ' ' . htmlspecialchars($class) : '') . '"';
        $html .= ' value="' . htmlspecialchars($data['checked_value']) . '"';

        if ($data['is_checked']) {
            $html .= ' checked';
        }
        if ($data['disabled']) {
            $html .= ' disabled';
        }
        if ($data['required']) {
            $html .= ' required';
        }

        $html .= $this->buildFocusAttributes($data);
        $html .= $this->buildErrorAttributes($data);

        $html .= '>';

        if ($data['label']) {
            $html .= '<label for="' . htmlspecialchars($id) . '" class="form-check-label">' . htmlspecialchars($data['label']) . '</label>';
        }

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        return $html;
    }

    /**
     * Render radio button group
     *
     * @param array $data Prepared field data from prepareRadioData()
     * @return string HTML output
     */
    protected function renderRadioInput($data) {
        $class = $data['class'];

        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label class="form-label">' . htmlspecialchars($data['label']);
            if ($data['required']) {
                $html .= ' <span aria-label="required">*</span>';
            }
            $html .= '</label>';
        }

        $is_card = !empty($data['card']);
        $descriptions = $data['descriptions'] ?? [];
        if ($is_card) {
            $html .= '<div class="jy-radio-cards">';
        }

        $first_choice = true;
        foreach ($data['options_list'] as $opt_value => $opt_label) {
            $id = $data['name'] . '_' . $opt_value;

            // In card mode each card carries an addressable id ({name}_{value}_card)
            // so a field-visibility rule on another control can show/hide a single
            // option (e.g. hiding one level card where that level is not offered).
            $html .= '<div class="form-check' . ($is_card ? ' jy-radio-card' : '') . '"'
                . ($is_card ? ' id="' . htmlspecialchars($id . '_card') . '"' : '') . '>';
            $html .= '<input type="radio"';
            $html .= ' name="' . htmlspecialchars($data['name']) . '"';
            $html .= ' id="' . htmlspecialchars($id) . '"';
            $html .= ' class="form-check-input' . ($class ? ' ' . htmlspecialchars($class) : '') . '"';
            $html .= ' value="' . htmlspecialchars($opt_value) . '"';

            if ((string)$data['value'] === (string)$opt_value) {
                $html .= ' checked';
            }
            if ($data['disabled'] || in_array((string)$opt_value, $data['disabled_values'] ?? [], true)) {
                $html .= ' disabled';
            }
            if ($data['required']) {
                $html .= ' required';
            }

            if ($first_choice) {
                $html .= $this->buildFocusAttributes($data);
                $first_choice = false;
            }
            $html .= $this->buildErrorAttributes($data);

            $html .= '>';

            $html .= '<label for="' . htmlspecialchars($id) . '" class="form-check-label">' . htmlspecialchars($opt_label);

            if (isset($descriptions[$opt_value])) {
                $lines = is_array($descriptions[$opt_value]) ? $descriptions[$opt_value] : [$descriptions[$opt_value]];
                $html .= '<span class="jy-radio-card-desc">';
                foreach ($lines as $line) {
                    $html .= '<span>' . htmlspecialchars($line) . '</span>';
                }
                $html .= '</span>';
            }

            $html .= '</label>';

            $html .= '</div>';
        }

        if ($is_card) {
            $html .= '</div>';
        }

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        return $html;
    }

    /**
     * Output a list of checkboxes — HTML5 uses simple value-based checking
     * Overrides base to use original HTML5 logic (value key, not checked key)
     *
     * @param string $name Field name
     * @param string $label Group label
     * @param array $options Field options
     */
    /**
     * Render checkbox list with HTML5 styling
     *
     * @param array $data Prepared data from prepareCheckboxListData()
     * @return string HTML output
     */
    protected function renderCheckboxList($data) {
        $class = $data['class'] ?? '';

        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label class="form-label">' . htmlspecialchars($data['label']);
            $html .= '</label>';
        }

        $first_choice = true;
        foreach ($data['options_list'] as $opt_value => $opt_label) {
            $checkbox_id = $data['name'] . '_' . $opt_value;

            $html .= '<div class="form-check">';
            $html .= '<input type="' . htmlspecialchars($data['type']) . '"';
            $html .= ' name="' . htmlspecialchars($data['name']) . '[]"';
            $html .= ' id="' . htmlspecialchars($checkbox_id) . '"';
            $html .= ' class="form-check-input' . ($class ? ' ' . htmlspecialchars($class) : '') . '"';
            $html .= ' value="' . htmlspecialchars($opt_value) . '"';

            // A read-only choice is drawn disabled; a hidden input still submits it.
            $checked = in_array((string)$opt_value, array_map('strval', $data['checked']));
            $readonly = in_array((string)$opt_value, array_map('strval', $data['readonly']), true);
            if ($checked) {
                $html .= ' checked';
            }
            if ($readonly || in_array($opt_value, $data['disabled'])) {
                $html .= ' disabled';
            }
            if ($first_choice) {
                $html .= $this->buildFocusAttributes($data);
                $first_choice = false;
            }
            $html .= $this->buildErrorAttributes($data);

            $html .= '>';
            if ($readonly && $checked) {
                $html .= '<input type="hidden" name="' . htmlspecialchars($data['name']) . '[]" value="' . htmlspecialchars($opt_value) . '">';
            }
            $html .= '<label for="' . htmlspecialchars($checkbox_id) . '" class="form-check-label">' . htmlspecialchars((string)$opt_label) . '</label>';
            $html .= '</div>';
        }

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        return $html;
    }

    /**
     * Render a date input field
     *
     * @param array $data Prepared field data from prepareDateData()
     * @return string HTML output
     */
    protected function renderDateInput($data) {
        $class = $data['class'] ?: 'form-control';
        $id = $data['id'];

        if ($data['has_errors']) {
            $class .= ' is-invalid';
        }

        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label for="' . htmlspecialchars($id) . '" class="form-label">' . htmlspecialchars($data['label']);
            if ($data['required']) {
                $html .= ' <span aria-label="required">*</span>';
            }
            $html .= '</label>';
        }

        $html .= '<input type="date"';
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        $html .= ' id="' . htmlspecialchars($id) . '"';
        $html .= ' class="' . htmlspecialchars($class) . '"';
        $html .= ' value="' . htmlspecialchars($data['value']) . '"';

        if ($data['readonly']) {
            $html .= ' readonly';
        }
        if ($data['disabled']) {
            $html .= ' disabled';
        }
        if ($data['required']) {
            $html .= ' required';
        }
        if (isset($data['min'])) {
            $html .= ' min="' . htmlspecialchars($data['min']) . '"';
        }
        if (isset($data['max'])) {
            $html .= ' max="' . htmlspecialchars($data['max']) . '"';
        }

        $html .= $this->buildFocusAttributes($data);
        $html .= $this->buildErrorAttributes($data);

        $html .= '>';

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        return $html;
    }

    /**
     * Render time input with HTML5 styling
     *
     * @param array $data Prepared data from prepareTimeData()
     * @return string HTML output
     */
    protected function renderTimeInput($data) {
        $class = $data['class'] ?: 'form-control';
        if (!empty($data['has_errors'])) {
            $class .= ' is-invalid';
        }
        $id = $data['id'];
        $format = '12hour';  // HTML5 always uses 12-hour selects
        // The three selects are the controls a person uses, so they carry what
        // the field says of itself: required, read-only (a select takes no
        // readonly, so it is disabled), disabled, and the error mark.
        $state = '';
        if (!empty($data['disabled']) || !empty($data['readonly'])) $state .= ' disabled';
        if (!empty($data['required'])) $state .= ' required';

        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label for="' . htmlspecialchars($id) . '" class="form-label">' . htmlspecialchars($data['label']);
            $html .= '</label>';
        }

        $html .= '<input type="hidden" name="' . htmlspecialchars($data['name']) . '" id="' . htmlspecialchars($id) . '" value="' . htmlspecialchars($data['value']) . '">';

        // The data-time-* attributes wire this widget to the shared time
        // script (assets/js/joinery-forms.js), which keeps the hidden input
        // in sync with the three select dropdowns. Without these, the dropdowns
        // (which intentionally have no `name` attribute) would never propagate
        // their values to the form POST.
        $html .= '<div class="time-input-group" style="display: flex; align-items: center; gap: 8px;"'
              . ' data-time-hour="' . htmlspecialchars($id . '_hour') . '"'
              . ' data-time-minute="' . htmlspecialchars($id . '_minute') . '"'
              . ' data-time-ampm="' . htmlspecialchars($id . '_ampm') . '"'
              . ' data-time-hidden="' . htmlspecialchars($id) . '">';

        $html .= '<select id="' . htmlspecialchars($id) . '_hour" class="' . htmlspecialchars($class) . '" style="width: auto;"'
              . $state . $this->buildFocusAttributes($data) . $this->buildErrorAttributes($data) . '>';
        $html .= '<option value="">HH</option>';
        for ($i = 1; $i <= 12; $i++) {
            $selected = ($data['hour'] == $i) ? ' selected' : '';
            $html .= '<option value="' . $i . '"' . $selected . '>' . str_pad($i, 2, '0', STR_PAD_LEFT) . '</option>';
        }
        $html .= '</select>';

        $html .= '<span class="time-separator" style="font-weight: bold;">:</span>';

        $html .= '<select id="' . htmlspecialchars($id) . '_minute" class="' . htmlspecialchars($class) . '" style="width: auto;"'
              . $state . $this->buildErrorAttributes($data) . '>';
        $html .= '<option value="">MM</option>';
        for ($i = 0; $i < 60; $i++) {
            $selected = ($data['minute'] == $i) ? ' selected' : '';
            $html .= '<option value="' . $i . '"' . $selected . '>' . str_pad($i, 2, '0', STR_PAD_LEFT) . '</option>';
        }
        $html .= '</select>';

        $html .= '<select id="' . htmlspecialchars($id) . '_ampm" class="' . htmlspecialchars($class) . '" style="width: auto;"'
              . $state . $this->buildErrorAttributes($data) . '>';
        $html .= '<option value="AM"' . ($data['ampm'] === 'AM' ? ' selected' : '') . '>AM</option>';
        $html .= '<option value="PM"' . ($data['ampm'] === 'PM' ? ' selected' : '') . '>PM</option>';
        $html .= '</select>';

        $html .= '</div>';

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        // The shared time script, once per page
        $html .= $this->outputTimeInputJavaScript($id);

        return $html;
    }

    /**
     * Render a datetime input field
     *
     * @param array $data Prepared field data from prepareDateTimeData()
     * @return string HTML output
     */
    protected function renderDateTimeInput($data) {
        $class = $data['class'] ?: 'form-control';
        $date_name = $data['date_name'];
        $time_name = $data['time_name'];
        $date_id = $date_name;
        $time_id = $time_name;

        $html = '';
        $html .= '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label class="form-label">' . htmlspecialchars($data['label']);
            if ($data['readonly']) {
                // readonly has no required indicator
            }
            $html .= '</label>';
        }

        $html .= '<div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">';

        // One error block for the pair; each half points at it when its own
        // value is the one refused.
        $date_error = ['has_errors' => !empty($data['date_errors']), 'name' => $data['name']];
        $time_error = ['has_errors' => !empty($data['time_errors']), 'name' => $data['name']];
        $time_class = $class . (!empty($data['time_errors']) ? ' is-invalid' : '');
        $date_class = $class;
        if (!empty($data['date_errors'])) {
            $date_class .= ' is-invalid';
        }
        $html .= '<input type="date"';
        $html .= ' name="' . htmlspecialchars($date_name) . '"';
        $html .= ' id="' . htmlspecialchars($date_id) . '"';
        $html .= ' class="' . htmlspecialchars($date_class) . '"';
        $html .= ' value="' . htmlspecialchars($data['date_value']) . '"';
        $html .= ' style="width: auto;"';
        if ($data['readonly']) {
            $html .= ' readonly';
        }
        $html .= $this->buildFocusAttributes($data);
        $html .= $this->buildErrorAttributes($date_error);
        $html .= '>';

        $time_hour_id = $time_id . '_hour';
        $time_minute_id = $time_id . '_minute';
        $time_ampm_id = $time_id . '_ampm';

        $html .= '<input type="number"';
        $html .= ' id="' . htmlspecialchars($time_hour_id) . '"';
        $html .= ' name="' . htmlspecialchars($time_name . '_hour') . '"';
        $html .= ' class="' . htmlspecialchars($time_class) . '" style="width: 70px;"';
        $html .= ' min="1" max="12" placeholder="HH"';
        $html .= ' value="' . htmlspecialchars($data['hour']) . '"';
        if ($data['readonly']) $html .= ' readonly';
        $html .= $this->buildErrorAttributes($time_error);
        $html .= '>';

        $html .= '<strong style="line-height: 1;">:</strong>';

        $html .= '<input type="number"';
        $html .= ' id="' . htmlspecialchars($time_minute_id) . '"';
        $html .= ' name="' . htmlspecialchars($time_name . '_minute') . '"';
        $html .= ' class="' . htmlspecialchars($time_class) . '" style="width: 70px;"';
        $html .= ' min="0" max="59" placeholder="MM"';
        $html .= ' value="' . htmlspecialchars($data['minute']) . '"';
        if ($data['readonly']) $html .= ' readonly';
        $html .= $this->buildErrorAttributes($time_error);
        $html .= '>';

        $html .= '<select';
        $html .= ' id="' . htmlspecialchars($time_ampm_id) . '"';
        $html .= ' name="' . htmlspecialchars($time_name . '_ampm') . '"';
        $html .= ' class="' . htmlspecialchars($time_class) . '" style="width: auto;"';
        if ($data['readonly']) $html .= ' disabled';
        $html .= $this->buildErrorAttributes($time_error);
        $html .= '>';
        $html .= '<option value="AM"' . ($data['ampm'] === 'AM' ? ' selected' : '') . '>AM</option>';
        $html .= '<option value="PM"' . ($data['ampm'] === 'PM' ? ' selected' : '') . '>PM</option>';
        $html .= '</select>';

        $html .= '</div>';

        $pair_errors = array_merge($data['date_errors'] ?? [], $data['time_errors'] ?? []);
        $html .= $this->buildErrorBlock(['has_errors' => !empty($pair_errors), 'name' => $data['name'], 'errors' => $pair_errors]);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        return $html;
    }

    /**
     * Render a file input field
     *
     * @param array $data Prepared field data from prepareFileData()
     * @return string HTML output
     */
    protected function renderFileInput($data) {
        $class = $data['class'] ?: 'form-control';
        $id = $data['id'];

        if ($data['has_errors']) {
            $class .= ' is-invalid';
        }

        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label for="' . htmlspecialchars($id) . '" class="form-label">' . htmlspecialchars($data['label']);
            if ($data['required']) {
                $html .= ' <span aria-label="required">*</span>';
            }
            $html .= '</label>';
        }

        $html .= '<input type="file"';
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        $html .= ' id="' . htmlspecialchars($id) . '"';
        $html .= ' class="' . htmlspecialchars($class) . '"';

        if ($data['accept']) {
            $html .= ' accept="' . htmlspecialchars($data['accept']) . '"';
        }
        if ($data['multiple']) {
            $html .= ' multiple';
        }
        if ($data['disabled']) {
            $html .= ' disabled';
        }
        if ($data['required']) {
            $html .= ' required';
        }

        $html .= $this->buildFocusAttributes($data);
        $html .= $this->buildErrorAttributes($data);

        $html .= '>';

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        return $html;
    }

    /**
     * Render a hidden input field
     *
     * @param array $data Prepared field data from prepareHiddenData()
     * @return string HTML output
     */
    protected function renderHiddenInput($data) {
        $html = '<input type="hidden"';
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        $html .= ' id="' . htmlspecialchars($data['id']) . '"';
        $html .= ' value="' . htmlspecialchars($data['value']) . '"';
        if (!empty($data['browser_timezone'])) $html .= ' data-jy-browser-timezone';
        $html .= '>';

        return $html;
    }

    /**
     * Render a submit button
     *
     * @param array $data Prepared field data from prepareSubmitData()
     * @return string HTML output
     */
    protected function renderSubmitButton($data) {
        $class = $data['class'] ?: 'btn btn-primary';
        $id = $data['id'];

        // A button that asks first is type="button": it does nothing until
        // base.js has run and the person has said yes, so a press on a page
        // still loading (or one whose script failed) never posts unasked.
        // base.js then submits the form as this button (data-jy-submit-self).
        $asks = $data['confirm'] !== '';
        $html = '<button type="' . ($asks ? 'button' : 'submit') . '"';
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        if ($data['value'] !== null) {
            $html .= ' value="' . htmlspecialchars($data['value']) . '"';
        }
        $html .= ' id="' . htmlspecialchars($id) . '"';
        $html .= ' class="' . htmlspecialchars($class) . '"';

        if ($data['disabled']) {
            $html .= ' disabled';
        }
        if ($asks) {
            $html .= ' data-jy-confirm="' . htmlspecialchars($data['confirm']) . '" data-jy-submit="" data-jy-submit-self';
            if ($data['confirm_label'] !== '') {
                $html .= ' data-jy-confirm-label="' . htmlspecialchars($data['confirm_label']) . '"';
            }
            if ($data['confirm_style'] !== '') {
                $html .= ' data-jy-confirm-style="' . htmlspecialchars($data['confirm_style']) . '"';
            }
        }
        if (!empty($data['formnovalidate'])) {
            $html .= ' formnovalidate';
        }
        if (($data['busy'] ?? '') !== '') {
            $html .= ' data-jy-busy="' . htmlspecialchars($data['busy']) . '"';
        }

        $html .= '>';
        $html .= htmlspecialchars($data['label']);
        $html .= '</button>';

        return $html;
    }

    /**
     * Public textbox method - handles both plain and rich text
     *
     * @param string $name Field name
     * @param string $label Field label
     * @param array $options Field options: 'htmlmode' or 'markdownmode' picks the
     *                       editor dialect; 'editor_view' the opening view;
     *                       'editor_cleanup' (html only) button|always|none;
     *                       'markdown_restricted' (markdown only) offers only
     *                       what MarkdownRenderer's restricted profile keeps —
     *                       no headings, images or tables — and previews
     *                       through that profile; 'mention_space' (markdown
     *                       only) turns on the @ mention picker, naming the
     *                       space whose readers it searches ('type:id', e.g.
     *                       'forum_category:12', as the mention_search action
     *                       takes it); 'preview_doc' (markdown only) the key of
     *                       the help doc being edited, so its preview opens links
     *                       to other docs.
     */
    public function textbox($name, $label = '', $options = []) {
        // THIS OVERRIDE USED TO SKIP REGISTRATION ENTIRELY, and it was the only
        // field method that did. A textbox therefore never reached validation:
        // `'validation' => ['required' => true]` on a long-text survey answer was
        // accepted, stored nowhere, and enforced neither in the browser nor on the
        // server. Registering here also puts the field under the unknown-option
        // check, which is how the gap was found.
        $this->registerField($name, 'textbox', $label, $options);

        $rows = $options['rows'] ?? 5;
        $cols = $options['cols'] ?? 80;
        $value = $options['value'] ?? ($this->values[$name] ?? '');
        $placeholder = $options['placeholder'] ?? '';
        // Both spellings mean the same thing. The base class reads this option as
        // a boolean and this one compared it to a string, so `htmlmode => true`
        // gave a rich editor in one writer and a plain textarea in the other.
        $htmlmode = $options['htmlmode'] ?? 'no';
        $htmlmode = ($htmlmode === true || $htmlmode === 'yes') ? 'yes' : 'no';
        // Markdown editing surface: a toolbar and a server-rendered live
        // preview around this same textarea. The field's value stays markdown
        // source -- nothing is round-tripped through HTML -- so a save rewrites
        // only what the author changed. Mutually exclusive with htmlmode, which
        // edits HTML.
        $markdownmode = $options['markdownmode'] ?? 'no';
        $markdownmode = ($markdownmode === true || $markdownmode === 'yes') ? 'yes' : 'no';
        if ($markdownmode === 'yes' && $htmlmode === 'yes') {
            throw new Exception("FormWriter: field '{$name}' asks for both htmlmode and markdownmode; a textarea edits one language or the other.");
        }
        $class = $options['class'] ?? 'form-control';
        $id = $options['id'] ?? $name;

        // The editor dialect, or null for a plain textarea. editor_view and
        // editor_cleanup are checked against the dialect at definition time,
        // so a view from the wrong dialect is a thrown exception on the dev
        // box, not a field that quietly opens the wrong way.
        $dialect = $htmlmode === 'yes' ? 'html' : ($markdownmode === 'yes' ? 'markdown' : null);
        $editor = self::editorOptions($name, $dialect,
            $options['editor_view'] ?? null, $options['editor_cleanup'] ?? null);
        $restricted = !empty($options['markdown_restricted']);
        $mention_space = isset($options['mention_space']) ? (string)$options['mention_space'] : '';
        $preview_doc = isset($options['preview_doc']) ? (string)$options['preview_doc'] : '';
        if (($restricted || $mention_space !== '' || $preview_doc !== '') && $dialect !== 'markdown') {
            throw new Exception("FormWriter: field '{$name}' passes markdown_restricted, mention_space or preview_doc without markdownmode; they belong to the markdown editor.");
        }

        $has_errors = isset($this->errors[$name]);
        if ($has_errors) {
            $class .= ' is-invalid';
        }

        if ($dialect !== null) {
            self::emitEditorAssets($dialect);
        }

        // Output textarea
        $html = '<div id="' . htmlspecialchars($name) . '_container" class="form-group">';

        if ($label) {
            $html .= '<label for="' . htmlspecialchars($id) . '" class="form-label">' . htmlspecialchars($label);
            if (!empty($options['required'])) {
                $html .= ' <span aria-label="required">*</span>';
            }
            $html .= '</label>';
        }

        $chrome = null;
        if ($dialect !== null) {
            $chrome = self::editorChrome($dialect, [
                'view' => $editor['view'],
                'cleanup' => $editor['cleanup'],
                'label' => $label,
                'restricted' => $restricted,
                'mention_space' => $mention_space,
                'preview_doc' => $preview_doc,
            ]);
            $html .= $chrome['open'];
        }

        $html .= '<textarea';
        $html .= ' name="' . htmlspecialchars($name) . '"';
        $html .= ' id="' . htmlspecialchars($id) . '"';
        $html .= ' class="' . htmlspecialchars($class) . '"';
        $html .= ' rows="' . intval($rows) . '"';
        $html .= ' cols="' . intval($cols) . '"';

        if ($placeholder && !$value) {
            $html .= ' placeholder="' . htmlspecialchars($placeholder) . '"';
        }

        if (!empty($options['readonly'])) {
            $html .= ' readonly';
        }
        if (!empty($options['disabled'])) {
            $html .= ' disabled';
        }
        if (!empty($options['required'])) {
            $html .= ' required';
        }

        $html .= $this->buildFocusAttributes($options);
        $html .= $this->buildErrorAttributes(['has_errors' => $has_errors, 'name' => $name]);

        $html .= '>';
        $html .= htmlspecialchars($value);
        $html .= '</textarea>';

        if ($chrome !== null) {
            $html .= $chrome['close'];
        }

        $html .= $this->buildErrorBlock(['has_errors' => $has_errors, 'name' => $name, 'errors' => $this->errors[$name] ?? []]);
        $html .= $this->buildHelpText($options);

        $html .= '</div>';

        echo $html;
    }

    /**
     * Resolve and check the editor options for a textbox.
     *
     * editor_view is the opening view: 'visual' (default) or 'source' for the
     * html dialect; 'write' (default), 'split' or 'preview' for markdown.
     * editor_cleanup is html-only: 'button' (default; the Clean up button is
     * offered), 'always' (the field holds prose: pasted and saved content is
     * cleaned, though an untouched field is still saved untouched) or 'none'
     * (the field holds markup; no button).
     *
     * @param string      $name    Field name, for the message
     * @param string|null $dialect 'html', 'markdown' or null for a plain textarea
     * @param mixed       $view    The editor_view option as passed
     * @param mixed       $cleanup The editor_cleanup option as passed
     * @return array{view: ?string, cleanup: ?string}
     * @throws Exception when an option does not fit the dialect
     */
    private static function editorOptions($name, $dialect, $view, $cleanup) {
        $views = [
            'html' => ['visual', 'source'],
            'markdown' => ['write', 'split', 'preview'],
        ];
        if ($dialect === null) {
            if ($view !== null || $cleanup !== null) {
                throw new Exception("FormWriter: field '{$name}' passes editor_view or editor_cleanup without htmlmode or markdownmode; a plain textarea has no editor.");
            }
            return ['view' => null, 'cleanup' => null];
        }
        if ($view === null) {
            $view = $views[$dialect][0];
        }
        if (!in_array($view, $views[$dialect], true)) {
            throw new Exception("FormWriter: field '{$name}' asks for editor_view '{$view}', which is not a {$dialect} view; use one of "
                . implode(', ', $views[$dialect]) . '.');
        }
        if ($dialect === 'markdown') {
            if ($cleanup !== null) {
                throw new Exception("FormWriter: field '{$name}' passes editor_cleanup with markdownmode; cleanup applies to HTML only.");
            }
            return ['view' => $view, 'cleanup' => null];
        }
        if ($cleanup === null) {
            $cleanup = 'button';
        }
        if (!in_array($cleanup, ['button', 'always', 'none'], true)) {
            throw new Exception("FormWriter: field '{$name}' asks for editor_cleanup '{$cleanup}'; use button, always or none.");
        }
        return ['view' => $view, 'cleanup' => $cleanup];
    }

    /**
     * The editor's stylesheet and scripts, emitted once per request however
     * many editor fields a page carries. The markdown dialect also carries the
     * .markdown-content rules its preview pane renders with, once.
     *
     * The script self-initialises from the wrapper's data attributes, so a
     * page carrying an editor needs no inline script and stays clean under
     * the Content-Security-Policy.
     *
     * Public so a repeater can emit the assets before its <template> row: a
     * a link or script tag echoed inside a template never loads.
     *
     * @param string $dialect 'html' or 'markdown'
     */
    public static function emitEditorAssets($dialect) {
        static $emitted = false;
        static $markdown_css = false;

        if (!$emitted) {
            $emitted = true;
            $css = PathHelper::getIncludePath('assets/css/joinery-editor.css');
            $cleanup = PathHelper::getIncludePath('assets/js/html-cleanup.js');
            $js = PathHelper::getIncludePath('assets/js/joinery-editor.js');
            echo '<link rel="stylesheet" href="/assets/css/joinery-editor.css?v='
                . (is_file($css) ? filemtime($css) : '1') . '">';
            echo '<script src="/assets/js/html-cleanup.js?v='
                . (is_file($cleanup) ? filemtime($cleanup) : '1') . '" defer></script>';
            echo '<script src="/assets/js/joinery-editor.js?v='
                . (is_file($js) ? filemtime($js) : '1') . '" defer></script>';
        }

        if ($dialect === 'markdown' && !$markdown_css) {
            $markdown_css = true;
            // The preview pane renders what MarkdownRenderer produces, so it
            // needs the same .markdown-content rules the finished page uses.
            echo '<style>' . MarkdownRenderer::get_css() . '</style>';
        }
    }

    /**
     * The wrapper and toolbar that sit around an editor textarea.
     *
     * Returns the markup that goes before the textarea ('open') and after it
     * ('close'). The toolbar is a per-dialect button table; the script binds
     * by data-jy-ed-action and data-jy-ed-view, so nothing here is inline
     * script. A cloned repeater row carries this markup already.
     *
     * @param string $dialect 'html' or 'markdown'
     * @param array  $options view, cleanup (html only), label, restricted,
     *                        mention_space and preview_doc (markdown only)
     * @return array{open: string, close: string}
     */
    private static function editorChrome($dialect, $options) {
        $view = $options['view'];
        $cleanup = $options['cleanup'] ?? null;
        $restricted = !empty($options['restricted']);
        $mention_space = (string)($options['mention_space'] ?? '');
        $preview_doc = (string)($options['preview_doc'] ?? '');
        $sep = [null, null, null, null, null];

        if ($dialect === 'html') {
            // [action, face, aria-label, class, title]
            $buttons = [
                ['undo', '&#8630;', 'Undo', '', 'Undo (Ctrl+Z)'],
                ['redo', '&#8631;', 'Redo', '', 'Redo (Ctrl+Y)'],
                $sep,
                ['format', 'Format &#9662;', 'Block format', '', 'Paragraph, headings, quote, code block'],
                $sep,
                ['bold', 'B', 'Bold', 'jy-ed-bold', 'Bold (Ctrl+B)'],
                ['italic', 'I', 'Italic', 'jy-ed-italic', 'Italic (Ctrl+I)'],
                ['del', 'S', 'Strikethrough', 'jy-ed-strike', 'Strikethrough'],
                ['sup', 'x&sup2;', 'Superscript', '', 'Superscript'],
                ['sub', 'x&#8322;', 'Subscript', '', 'Subscript'],
                $sep,
                ['link', 'Link', 'Link', '', 'Link (Ctrl+K)'],
                ['image', 'Image', 'Image', '', 'Image'],
                $sep,
                ['ul', '&bull; List', 'Bulleted list', '', 'Bulleted list'],
                ['ol', '1. List', 'Numbered list', '', 'Numbered list'],
                $sep,
                ['align-left', 'Left', 'Align left', 'jy-ed-small', 'Align left'],
                ['align-center', 'Center', 'Align center', 'jy-ed-small', 'Align center'],
                ['align-right', 'Right', 'Align right', 'jy-ed-small', 'Align right'],
                ['align-justify', 'Justify', 'Justify', 'jy-ed-small', 'Justify'],
                $sep,
                ['hr', '&mdash;', 'Horizontal rule', '', 'Horizontal rule'],
                ['removeformat', 'Clear', 'Remove formatting', 'jy-ed-small', 'Remove formatting from the selection'],
            ];
            if ($cleanup !== 'none') {
                $buttons[] = ['cleanup', 'Clean up', 'Clean up markup', 'jy-ed-small',
                    'Tidy the whole field to plain prose markup (one undo step)'];
            }
            $views = ['visual' => 'Visual', 'source' => 'Source'];
            $toolbar_label = 'Formatting';
        } else {
            $buttons = [
                ['bold', 'B', 'Bold', 'jy-ed-bold', 'Bold (Ctrl+B)'],
                ['italic', 'I', 'Italic', 'jy-ed-italic', 'Italic (Ctrl+I)'],
                ['code', '&lt;&gt;', 'Inline code', 'jy-ed-mono', 'Inline code'],
                $sep,
                ['h1', 'H1', 'Heading 1', '', 'Heading 1'],
                ['h2', 'H2', 'Heading 2', '', 'Heading 2'],
                ['h3', 'H3', 'Heading 3', '', 'Heading 3'],
                $sep,
                ['ul', '&bull; List', 'Bulleted list', '', 'Bulleted list'],
                ['ol', '1. List', 'Numbered list', '', 'Numbered list'],
                ['quote', '&ldquo;', 'Quote', '', 'Block quote'],
                $sep,
                ['link', 'Link', 'Link', '', 'Link (Ctrl+K)'],
                ['image', 'Image', 'Image', '', 'Image'],
                ['codeblock', 'Code block', 'Code block', '', 'Code block'],
                ['table', 'Table', 'Table', '', 'Table'],
            ];
            if ($restricted) {
                // The restricted profile shrinks headings, drops images and is
                // for conversation, not documents: offer none of the three.
                $buttons = self::withoutButtons($buttons, ['h1', 'h2', 'h3', 'image', 'table']);
            }
            $views = ['write' => 'Write', 'split' => 'Split', 'preview' => 'Preview'];
            $toolbar_label = 'Markdown formatting';
        }

        $open = '<div class="jy-ed" data-jy-editor="' . $dialect . '"'
            . ' data-jy-ed-initial-view="' . htmlspecialchars($view) . '"'
            . ' data-mode="' . htmlspecialchars($view) . '"';
        if ($dialect === 'html') {
            $open .= ' data-jy-ed-cleanup="' . htmlspecialchars($cleanup) . '"';
        }
        if ($restricted) {
            $open .= ' data-jy-ed-restricted="1"';
        }
        if ($mention_space !== '') {
            $open .= ' data-jy-ed-mention-space="' . htmlspecialchars($mention_space) . '"';
        }
        if ($preview_doc !== '') {
            $open .= ' data-jy-ed-preview-doc="' . htmlspecialchars($preview_doc) . '"';
        }
        $open .= '>';
        $open .= '<div class="jy-ed-toolbar" role="toolbar" aria-label="' . htmlspecialchars($toolbar_label) . '">';

        foreach ($buttons as $button) {
            list($action, $face, $aria, $class, $title) = $button;
            if ($action === null) {
                $open .= '<span class="jy-ed-sep" aria-hidden="true"></span>';
                continue;
            }
            $open .= '<button type="button" class="' . htmlspecialchars($class) . '"'
                . ' data-jy-ed-action="' . htmlspecialchars($action) . '"'
                . ' title="' . htmlspecialchars($title) . '"'
                . ' aria-label="' . htmlspecialchars($aria) . '">' . $face . '</button>';
        }

        $open .= '<span class="jy-ed-views">';
        foreach ($views as $key => $face) {
            $open .= '<button type="button" data-jy-ed-view="' . $key . '"'
                . ' aria-pressed="' . ($key === $view ? 'true' : 'false') . '"'
                . ' title="' . $face . ' view">' . $face . '</button>';
        }
        $open .= '<button type="button" data-jy-ed-action="fullscreen" aria-pressed="false"'
            . ' title="Fullscreen (Esc to leave)" aria-label="Fullscreen">&#9974;</button>';
        $open .= '</span>';

        $open .= '</div><div class="jy-ed-panes">';

        if ($dialect === 'html') {
            $open .= '<div class="jy-ed-surface" role="textbox" aria-multiline="true"'
                . ' aria-label="' . htmlspecialchars($options['label'] !== '' ? $options['label'] : 'Rich text') . '"></div>';
            $close = '</div></div>';   // .jy-ed-panes, .jy-ed
        } else {
            $close = '<div class="jy-ed-preview markdown-content"></div>'
                . '</div></div>';   // .jy-ed-panes, .jy-ed
        }

        return ['open' => $open, 'close' => $close];
    }

    /**
     * A toolbar button table without the named actions, and without a separator
     * left leading, trailing or doubled by their removal.
     *
     * @param array    $buttons [action, face, aria, class, title] rows; separators have action null
     * @param string[] $drop    actions to remove
     * @return array
     */
    private static function withoutButtons(array $buttons, array $drop) {
        $kept = [];
        foreach ($buttons as $button) {
            if ($button[0] !== null && in_array($button[0], $drop, true)) {
                continue;
            }
            if ($button[0] === null && (empty($kept) || end($kept)[0] === null)) {
                continue;
            }
            $kept[] = $button;
        }
        while (!empty($kept) && end($kept)[0] === null) {
            array_pop($kept);
        }
        return $kept;
    }

    /**
     * Render a rich text editor (textbox) — delegates to public textbox()
     * Since HTML5 overrides the public textbox() method, this is only called
     * via outputTextbox() which itself is overridden by the public textbox().
     *
     * @param array $data Prepared data from prepareTextboxData()
     */
    protected function renderTextbox($data) {
        // Delegate to the public textbox() method, capturing its echoed output
        $options = [
            'value' => $data['value'],
            'class' => $data['class'],
            'rows' => $data['rows'],
            'htmlmode' => $data['htmlmode'] ? 'yes' : 'no',
            'readonly' => $data['readonly'],
            'disabled' => $data['disabled'],
        ];
        if ($data['editor_view'] !== null) {
            $options['editor_view'] = $data['editor_view'];
        }
        if ($data['editor_cleanup'] !== null) {
            $options['editor_cleanup'] = $data['editor_cleanup'];
        }
        ob_start();
        $this->textbox($data['name'], $data['label'], $options);
        return ob_get_clean();
    }

    /**
     * Render an image input field with preview
     *
     * @param array $data Prepared field data from prepareImageData()
     * @return string HTML output
     */
    protected function renderImageInput($data) {
        $optionvals = $data['images'];
        $value = $data['value'];
        $showdefault = true;
        $forcestrict = true;
        $id = $data['name'];

        $output = '';

        $output .= '
        <style>
        .image-dropdown {
            border:1px solid #ccc; width:100%; max-width:600px; height:80px; overflow:hidden;
            transition: height 0.1s;
        }
        .image-dropdown:hover {
            height:400px; overflow-y:scroll;
            transition: height 0.5s;
        }
        .image-dropdown input {
            position:absolute;top:0;left:0;opacity:0;
        }
        .image-dropdown label {
            display:none; margin:2px; height:80px; opacity:0.8; overflow:hidden;
        }
        .image-dropdown:hover label{
            display:block;
        }
        .image-dropdown input:checked + label {
            opacity:1 !important; font-weight: bold; display:block;
        }
        .dropimagewidth {
            display: inline-block;
            width: 80px;
            padding-right: 5px;
        }
        </style>
        ';

        $output .= '<div id="' . htmlspecialchars($id) . '_container" class="form-group">';
        $output .= '<label class="form-label">' . htmlspecialchars($data['label']) . '</label>';
        $output .= '<div class="image-dropdown">';

        if ($showdefault) {
            if (is_null($value) || $value === '') {
                $output .= '<input type="radio" id="default_id" name="' . htmlspecialchars($id) . '" value="" checked="checked" /><label for="default_id"><span class="dropimagewidth"><img loading="lazy" src="/assets/images/image_placeholder_thumbnail.png"></span> No Image</label>';
            } else {
                $output .= '<input type="radio" id="default_id" name="' . htmlspecialchars($id) . '" value="" /><label for="default_id"><span class="dropimagewidth"><img loading="lazy" src="/assets/images/image_placeholder_thumbnail.png"></span> No Image</label>';
            }
        }

        foreach ($optionvals as $optval => $optlabel) {
            if ($forcestrict && $value === $optval) {
                $output .= '<input type="radio" id="' . htmlspecialchars($optval) . '_id" name="' . htmlspecialchars($id) . '" value="' . htmlspecialchars($optval) . '" checked="checked" /><label for="' . htmlspecialchars($optval) . '_id"> ' . $optlabel . '</label>';
            } elseif ($value == $optval) {
                $output .= '<input type="radio" id="' . htmlspecialchars($optval) . '_id" name="' . htmlspecialchars($id) . '" value="' . htmlspecialchars($optval) . '" checked="checked" /><label for="' . htmlspecialchars($optval) . '_id"> ' . $optlabel . '</label>';
            } else {
                $output .= '<input type="radio" id="' . htmlspecialchars($optval) . '_id" name="' . htmlspecialchars($id) . '" value="' . htmlspecialchars($optval) . '" /><label for="' . htmlspecialchars($optval) . '_id"> ' . $optlabel . '</label>';
            }
        }

        $output .= '</div>';
        $output .= $this->buildErrorBlock($data);
        $output .= $this->buildHelpText($data);
        $output .= '</div>';

        return $output;
    }

    /**
     * Render a textarea field
     *
     * @param array $data Prepared field data from prepareTextareaData()
     * @return string HTML output
     */
    protected function renderTextarea($data) {
        $class = $data['class'] ?: 'form-control';
        $id = $data['id'];

        if ($data['has_errors']) {
            $class .= ' is-invalid';
        }

        $html = '<div id="' . htmlspecialchars($data['name']) . '_container" class="form-group">';

        if ($data['label']) {
            $html .= '<label for="' . htmlspecialchars($id) . '" class="form-label">' . htmlspecialchars($data['label']);
            if ($data['required']) {
                $html .= ' <span aria-label="required">*</span>';
            }
            $html .= '</label>';
        }

        $html .= '<textarea';
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        $html .= ' id="' . htmlspecialchars($id) . '"';
        $html .= ' class="' . htmlspecialchars($class) . '"';
        $html .= ' rows="' . intval($data['rows']) . '"';
        $html .= ' cols="' . intval($data['cols']) . '"';

        if ($data['readonly']) {
            $html .= ' readonly';
        }
        if ($data['disabled']) {
            $html .= ' disabled';
        }
        if ($data['required']) {
            $html .= ' required';
        }
        // Note: HTML5 original textarea used !empty($options['placeholder']) check (not conditional on value)
        if ($data['placeholder']) {
            $html .= ' placeholder="' . htmlspecialchars($data['placeholder']) . '"';
        }
        if (isset($data['minlength'])) {
            $html .= ' minlength="' . intval($data['minlength']) . '"';
        }
        if (isset($data['maxlength'])) {
            $html .= ' maxlength="' . intval($data['maxlength']) . '"';
        }

        $html .= $this->buildFocusAttributes($data);
        $html .= $this->buildErrorAttributes($data);
        $html .= $this->storedSecretAttributes($data);

        $html .= '>';
        $html .= htmlspecialchars($data['value']);
        $html .= '</textarea>';
        $html .= $data['after_control'] ?? '';

        $html .= $this->buildErrorBlock($data);

        $html .= $this->buildHelpText($data);

        $html .= '</div>';

        return $html;
    }
}
