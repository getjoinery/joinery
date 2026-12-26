<?php
require_once(__DIR__ . '/PathHelper.php');
require_once(__DIR__ . '/Globalvars.php');
require_once(__DIR__ . '/LibraryFunctions.php');
require_once(__DIR__ . '/EmailMessage.php');
require_once(__DIR__ . '/EmailSender.php');

require_once(PathHelper::getIncludePath('data/email_templates_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

class EmailTemplateError extends Exception {}

/**
 * EmailTemplateRenderer - fills a stored email template (inner, outer and
 * footer) with values.
 *
 * Inside a sandboxed plugin's fence (EmailSender::$remote set) the templates
 * are not in this process: the constructor keeps the names, and
 * fill_template() has the site fill them with this same class, so every
 * getter answers as it would on the site.
 *
 * @version 1.8 - braces and brackets that hold no condition or operation (a CSS rule, [if mso]) are text; fault_in()
 *                says what in a template would stop every email made of it; [name-=1] takes away
 * @version 1.7 - a template prints no column of its recipient that needs more than reading a person does
 * @version 1.6 - what a loop wrote is not read as template again: a {word} or *word* in a buyer's answer or an entry's
 *                title is text
 * @version 1.5 - the text version reads as text (no &amp;) and keeps the address of every link
 * @version 1.4 - a time zone by an old name is read by its current one
 * @version 1.3 - fill_template() merges the variables a plugin supplies to the template (EmailTemplateVars)
 * @version 1.2 - the unused aliases (getEmailHtml, getEmailText, getEmailSubject, is_sendable) and reset() are gone
 * @version 1.1 - filled on the site when EmailSender::$remote is set (specs/sandboxed_plugin_email.md)
 */
class EmailTemplateRenderer {
    /** Text in braces, and what makes it a directive: a name, a comparison, a loop (pieces()). */
    const IN_BRACES = '/(?<!\\\\){([^\}]+)}/';
    const CONDITION_NAME = '/^(~)?(\S+)$/';
    const CONDITION_COMPARES = '/^(\S+?)([\+-][0-9]+)? (==|<>|!=|>|>=|<|<=|%%|&|includes) (.+)$/';
    const LOOP = '/^loop\s+(\S+)\s+as\s+(\S+)$/';
    const COMMENT = '/\/\*\*.*?\*\*\//ms';

    /** @var array|null the template names, inside the fence only */
    private $remote_names = null;

    // Properties for template storage
    protected $inner_template;
    protected $outer_template;
    protected $footer;
    protected $inner_html;
    
    // Template metadata
    protected $template_name;
    protected $utm_source = 'email';
    protected $utm_medium = 'email';
    protected $utm_content = 'email';
    protected $utm_campaign = '';
    
    // The template's subject before substitution
    protected $subject_template;

    // Processed content (access via getter methods)
    private $email_subject;
    private $email_html; 
    private $email_text;
    private $email_has_content = false;
    
    // Template values
    private $template_values = [];
    
    // Settings
    private $settings;
    
    // Legacy properties (no longer used)
    private $email_from;
    private $email_from_name;
    private $email_recipients = [];
    
    /**
     * Constructor for template processing
     * 
     * @param string $inner_template Template name
     * @param string $outer_template Outer template name (null for default)
     * @param string|array $footer Footer template name (null for default), or
     *   ['body' => string] for a footer given as text
     */
    public function __construct($inner_template, $outer_template = null, $footer = null) {
        // Explicit check to prevent old usage pattern
        if ($outer_template instanceof User || is_object($outer_template)) {
            throw new EmailTemplateError(
                'EmailTemplateRenderer constructor no longer accepts User objects as second parameter. ' .
                'Use EmailMessage::fromTemplate() for proper template processing.'
            );
        }
        if (trim((string)$inner_template) === '') {
            // Asked with no name, the search below would answer with whichever
            // template comes first, and mail somebody its text.
            throw new EmailTemplateError('An email template was asked for without its name.');
        }
        $this->settings = Globalvars::get_instance();
        if (EmailSender::remote() !== null) {
            // The site loads and fills them (fill_template()).
            $this->remote_names = array('inner' => (string)$inner_template,
                'outer' => $outer_template === null ? null : (string)$outer_template, 'footer' => $footer);
            return;
        }
        
        // Load outer template
        if (!$outer_template) {
            $this_template = (new MultiEmailTemplate(array('email_template_name' => 'default_outer_template', 'deleted' => false)))->first();
            if ($this_template) {
                $this->outer_template = $this_template->get('emt_body');
            } else {
                throw new EmailTemplateError('We could not find the default template.');
            }
        }
        
        // A footer given as text
        if (is_array($footer)) {
            $this->footer = (string)($footer['body'] ?? '');
        }

        // Load footer template
        if (!$footer) {
            $this_template = (new MultiEmailTemplate(array('email_template_name' => 'default_footer', 'deleted' => false)))->first();
            if ($this_template) {
                $this->footer = $this_template->get('emt_body');
            } else {
                throw new EmailTemplateError('We could not find the default template.');
            }
        }
        
        // Load inner template
        if (!$this->inner_template) {
            $this_template = (new MultiEmailTemplate(array('email_template_name' => $inner_template, 'deleted' => false)))->first();
            if ($this_template) {
                $this->inner_template = $this_template->get('emt_body');
                $this->subject_template = $this_template->get('emt_subject');
                $this->email_subject = $this->subject_template;
            } else {
                throw new EmailTemplateError('We could not find the template ' . $inner_template);
            }
        }
        
        // Load outer template if string provided
        if (!$this->outer_template && $outer_template) {
            $this_template = (new MultiEmailTemplate(array('email_template_name' => $outer_template, 'deleted' => false)))->first();
            if ($this_template) {
                $this->outer_template = $this_template->get('emt_body');
            } else {
                throw new EmailTemplateError('We could not find the template ' . $outer_template);
            }
        }
        
        // Load footer if string provided
        if (!$this->footer && $footer && !is_array($footer)) {
            $this_template = (new MultiEmailTemplate(array('email_template_name' => $footer, 'deleted' => false)))->first();
            if ($this_template) {
                $this->footer = $this_template->get('emt_body');
            } else {
                $this->footer = '';
            }
        }
        
        
        // Extract template name
        $tmp_template_name = preg_split('/[\/\.]/', $inner_template);
        if (count($tmp_template_name) <= 1) {
            $this->template_name = $inner_template;
        } else {
            $this->template_name = $tmp_template_name[count($tmp_template_name) - 2];
        }
        
        // Initialize template values
        $settings = Globalvars::get_instance();
        $web_dir = LibraryFunctions::get_absolute_url('');
        // A new site has no name until its admin finishes setup; its emails
        // name the site by its address until then, never by a blank.
        $site_name = trim((string)$settings->get_setting('site_name'));
        if ($site_name === '') {
            $site_name = (string)parse_url($web_dir, PHP_URL_HOST);
        }
        $this->template_values = array(
            'template_name' => $this->template_name,
            'web_dir' => $web_dir,
            'email_vars' => $this->_generate_email_vars(),
            'site_name' => $site_name,
        );
        
        $this->inner_html = null;
        $this->email_has_content = false;
    }
    
    /**
     * Process template with values (main template processing method)
     */
    public function fill_template($values) {
        if ($this->remote_names !== null) {
            $n = $this->remote_names;
            $filled = EmailSender::$remote->render($n['inner'], $n['outer'], $n['footer'], (array)$values);
            $this->email_subject = $filled['subject'];
            $this->email_html = $filled['html'];
            $this->email_text = $filled['text'];
            $this->email_has_content = (bool)$filled['has_content'];
            return $filled['set_values'];
        }
        // Variables a plugin supplies to every send of this template
        // (EmailTemplateVars). Here, on the site, never inside a fence: a
        // sandboxed plugin's fill is the branch above, merged by the site.
        $values = EmailTemplateVars::merge((string)$this->template_name, is_array($values) ? $values : array());
        if (isset($values['recipient']) && is_array($values['recipient'])) {
            $values['recipient'] = User::for_template($values['recipient']);
        }
        // Override tracking values if provided
        if (isset($values['utm_source'])) {
            $this->utm_source = $values['utm_source'];
        }
        if (isset($values['utm_medium'])) {
            $this->utm_medium = $values['utm_medium'];
        }
        if (isset($values['utm_campaign'])) {
            $this->utm_campaign = $values['utm_campaign'];
        }
        if (isset($values['utm_content'])) {
            $this->utm_content = $values['utm_content'];
        }
        $this->template_values['email_vars'] = $this->_generate_email_vars();

        // Merge values
        $values = array_merge($values, $this->template_values);
        $set_values = array();

        // Inner template: expand loops, then process conditionals. What a loop
        // wrote is finished text, and is set aside until the passes are done.
        $written = array();
        $inner_after_loops = $this->_expand_loops($this->inner_template, $values, $written);
        list($email_body, $set_values) = $this->_process_conditionals($values, $inner_after_loops);
        $values = array_merge($values, $set_values);

        // Footer: expand loops, then process conditionals (with inner's set_values in scope)
        if ($this->footer) {
            $footer_after_loops = $this->_expand_loops($this->footer, $values, $written);
            list($footer_string, $footer_set_values) = $this->_process_conditionals($values, $footer_after_loops);
            $email_body .= $footer_string;
            $set_values = array_merge($set_values, $footer_set_values);
        }

        // The subject takes the same placeholders as the body
        $all_values = array_merge($values, $set_values);
        $this->email_subject = trim((string)$this->_substitute_variables((string)$this->subject_template, $all_values));

        // Check for content
        if (!trim($email_body)) {
            return;
        }

        // Substitute variables on combined inner+footer body
        $html = trim(strtr($this->_substitute_variables($email_body, $all_values), $written));

        // Merge with outer template, whose own placeholders (such as *site_name*
        // in its title) are substituted on either side of the body marker
        $outer_parts = explode('*!**mail_body**!*', (string)$this->outer_template);
        foreach ($outer_parts as $k => $outer_part) {
            $outer_parts[$k] = $this->_substitute_variables($outer_part, $all_values);
        }
        $html = implode($html, $outer_parts);

        // A link written for a page ('/profile/...') goes nowhere from a mail
        // client: it is made absolute on this site's address.
        $html = self::absolute_links($html, (string)$this->template_values['web_dir']);
        
        // Add tracking to links if needed
        if (isset($values['utm_source'])) {
            $this->utm_source = $values['utm_source'];
            $html = $this->_add_tracking_to_links($html);
        }
        
        // Set final processed content
        $this->email_html = $html;
        $this->email_text = LibraryFunctions::htmlToText($html);
        $this->email_has_content = true;
        
        return $set_values;
    }
    
    /**
     * Get processed HTML
     */
    public function getHtml() {
        return $this->email_html;
    }
    
    /**
     * Get processed text
     */
    public function getText() {
        return $this->email_text;
    }
    
    /**
     * Get extracted subject
     */
    public function getSubject() {
        return $this->email_subject;
    }
    
    /**
     * Check if template has processable content
     */
    public function hasContent() {
        return $this->email_has_content;
    }
    
    /**
     * Create an EmailMessage from this template
     */
    public function createMessage($values = []) {
        if (!empty($values)) {
            $this->fill_template($values);
        }
        
        $message = new EmailMessage();
        if ($this->email_subject) {
            $message->subject($this->email_subject);
        }
        if ($this->email_html) {
            $message->html($this->email_html);
        }
        if ($this->email_text) {
            $message->text($this->email_text);
        }
        
        return $message;
    }
    
    // ===== INTERNAL HELPER METHODS =====
    
    protected function _generate_email_vars() {
        return 'utm_source=' . $this->utm_source . '&amp;utm_medium=' . $this->utm_medium . 
               '&amp;utm_content=' . $this->utm_content . '&amp;utm_campaign=' . $this->utm_campaign;
    }
    
    protected function _add_tracking_to_links($email_body) {
        $dom = new DOMDocument;
        @$dom->loadHTML($email_body);
        
        $links = $dom->getElementsByTagName('a');
        
        $tracking_text = $this->_generate_email_vars();
        foreach ($links as $link) {
            $start_text = $link->getAttribute('href');
            if (strpos($link->getAttribute('href'), '?')) {
                $replace_text = 'href="' . $link->getAttribute('href') . '&' . $tracking_text . '"';
            } else {
                $replace_text = 'href="' . $link->getAttribute('href') . '?' . $tracking_text . '"';
            }
            
            $search_text = 'href="' . $start_text . '"';
            $email_body = str_replace($search_text, $replace_text, $email_body);
        }
        
        return $email_body;
    }
    
    /**
     * Root-relative href and src attributes ('/path', not '//host') made
     * absolute on $base, the site's own address. Everything else is untouched.
     */
    public static function absolute_links(string $html, string $base): string {
        $base = rtrim($base, '/');
        if ($base === '') {
            return $html;
        }
        return (string)preg_replace('~(?<![\w:-])(href|src)=(["\'])/(?!/)~i', '$1=$2' . $base . '/', $html);
    }

    private function _value_exists($value, $values) {
        $value_levels = explode('->', $value);
        $current_array_level = $values;
        
        foreach ($value_levels as $array_key) {
            if (!is_array($current_array_level) || !array_key_exists($array_key, $current_array_level)) {
                return false;
            }
            $current_array_level = $current_array_level[$array_key];
        }
        
        return true;
    }
    
    /**
     * Whether a comparison reads a column of its recipient that no template is
     * given. It is false, and the log names it: a mail is not lost over it.
     * ({recipient->x} alone asks whether there is a value, and finds none.)
     */
    private function _asks_a_withheld_column(string $conditional): bool {
        if (strpos(trim($conditional), ' ') === false
                || !preg_match_all('/(?:^|\s)recipient->([A-Za-z0-9_]+)/', $conditional, $m)) {
            return false;
        }
        foreach ($m[1] as $field) {
            if (User::withheld_from_templates($field)) {
                error_log('[EMAIL_TEMPLATE] ' . (string)$this->template_name . ' compares recipient->' . $field
                    . ', which no template is given: the comparison counts as false.');
                return true;
            }
        }
        return false;
    }

    private function _process_value($value, $values) {
        $value_levels = explode('->', $value);
        $current_array_level = $values;
        
        foreach ($value_levels as $array_key) {
            if (!is_array($current_array_level) || !array_key_exists($array_key, $current_array_level)) {
                return null;
            }
            $current_array_level = $current_array_level[$array_key];
        }
        
        return $current_array_level;
    }
    
    /**
     * Render a template string through the full pipeline:
     * loop expansion -> conditional processing -> variable substitution.
     *
     * Used by _expand_loops() to render each loop iteration body. Each call
     * is self-contained: set_values produced by inner conditionals are visible
     * to the inner variable substitution but do not leak back to the caller.
     */
    protected function _render_string($template_string, $values) {
        $written = array();
        $template_string = $this->_expand_loops($template_string, $values, $written);
        list($template_string, $set_values) = $this->_process_conditionals($values, $template_string);
        $values = array_merge($values, $set_values);
        return strtr($this->_substitute_variables($template_string, $values), $written);
    }

    /**
     * Substitute *var* placeholders in a string from $values.
     *
     * Pipe modifiers ('nl2br', date format strings, timezone) are applied
     * after value resolution. Missing keys substitute null.
     */
    protected function _substitute_variables($string, $values) {
        $split_template = preg_split(
            '/\*([^\*\| ]+(?:\|[^\*]+)?)\*/', $string, -1,
            PREG_SPLIT_DELIM_CAPTURE
        );

        $split_template_size = count($split_template);
        for ($i = 0; $i < $split_template_size; $i++) {
            if ($i % 2) {
                $pipe_search = explode('|', $split_template[$i]);

                $pipe_values = null;
                if (count($pipe_search) >= 2) {
                    $pipe_values = array_slice($pipe_search, 1);
                }

                $template_placeholder = $pipe_search[0];
                $value = $this->_process_value($template_placeholder, $values);

                if ($value instanceof DateTime) {
                    if ($pipe_values) {
                        if (count($pipe_values) == 1) {
                            $split_template[$i] = $value->format($pipe_values[0]);
                        } else if (count($pipe_values) == 2) {
                            $value->setTimeZone(LibraryFunctions::time_zone($this->_process_value($pipe_values[1], $values)));
                            $split_template[$i] = $value->format($pipe_values[0]);
                        }
                    } else {
                        $split_template[$i] = $value->format(DATE_ATOM);
                    }
                } elseif (is_string($value)) {
                    if ($pipe_values) {
                        foreach ($pipe_values as $pipe_value) {
                            switch ($pipe_value) {
                                case 'nl2br':
                                    $value = nl2br($value);
                                    break;
                                default:
                                    break;
                            }
                        }
                    }
                    $split_template[$i] = $value;
                } else {
                    $split_template[$i] = $value;
                }
            }
        }

        return implode('', $split_template);
    }

    /**
     * Expand {loop array_path as item_name}...{end} blocks.
     *
     * Pre-pass that runs before _process_conditionals. Only acts on
     * outer-level loop blocks; nested loops and inner conditionals are
     * rendered via recursive _render_string calls per iteration. No-op for
     * templates without any "{loop " marker.
     *
     * What a block wrote holds people's own words, so the later passes never
     * see it: a mark stands for it in the answer, and $written says what to put
     * back for each mark once they are done.
     *
     * Lenient on bad input: missing array key, non-array value, and empty
     * array all render to empty string (matching engine-wide leniency).
     */
    protected function _expand_loops($template_string, $values, array &$written = array()) {
        if (strpos($template_string, '{loop ') === false) {
            return $template_string;
        }

        $parts = self::pieces((string)$template_string);
        $n = count($parts);

        // Pair each opening directive with its matching {end} so we can find
        // the close of any outer-level loop block. Loops and conditionals share
        // the same {end} closer and stack-based pairing rule.
        $pairs = array();
        $stack = array();
        for ($i = 0; $i < $n; $i++) {
            if ($i % 2 === 0) {
                continue;
            }
            if (strpos($parts[$i], 'end') === 0) {
                if (!$stack) {
                    throw new EmailTemplateError(
                        'Unmatched {end} when expanding loops in template');
                }
                $open_idx = array_pop($stack);
                $pairs[$open_idx] = $i;
            } else {
                $stack[] = $i;
            }
        }
        if ($stack) {
            throw new EmailTemplateError(
                'Unclosed {loop ...} or conditional when expanding loops in template');
        }

        $output = '';
        $i = 0;
        while ($i < $n) {
            if ($i % 2 === 0) {
                $output .= $parts[$i];
                $i++;
                continue;
            }

            $directive = $parts[$i];
            if (preg_match(self::LOOP, $directive, $m)) {
                $array_path = $m[1];
                $var_name = $m[2];
                $end_idx = $pairs[$i];

                // Reconstruct the body verbatim from parts between the loop
                // directive and its {end}, preserving inner directives.
                $body = '';
                for ($k = $i + 1; $k < $end_idx; $k++) {
                    if ($k % 2 === 0) {
                        $body .= $parts[$k];
                    } else {
                        $body .= '{' . $parts[$k] . '}';
                    }
                }

                $array_value = $this->_process_value($array_path, $values);
                $rendered = '';
                if (is_array($array_value)) {
                    foreach ($array_value as $element) {
                        $iter_values = array_merge($values, array($var_name => $element));
                        $rendered .= $this->_render_string($body, $iter_values);
                    }
                }

                if (trim($rendered) === '') {
                    $output .= $rendered;
                } else {
                    $mark = 'written-by-loop-' . bin2hex(random_bytes(8)) . ';';
                    $written[$mark] = $rendered;
                    $output .= $mark;
                }
                $i = $end_idx + 1; // skip past the {end}
            } else {
                // Not a loop -- preserve the directive verbatim for later passes.
                $output .= '{' . $parts[$i] . '}';
                $i++;
            }
        }

        return $output;
    }

    /**
     * $text cut at its directives: text at the even places, a directive at
     * the odd ones. Braces that hold neither a name, a comparison, a loop nor
     * an end are text (a CSS rule in a pasted email).
     */
    private static function pieces(string $text): array {
        $pieces = array('');
        foreach (preg_split(self::IN_BRACES, $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $piece) {
            $is_text = $i % 2 === 0;
            if ($is_text || (strpos($piece, 'end') !== 0 && !preg_match(self::LOOP, $piece)
                    && !(preg_match(self::CONDITION_NAME, $piece) && strpbrk($piece, ':;{') === false)
                    && !(preg_match(self::CONDITION_COMPARES, $piece) && strpos($piece, '{') === false))) {
                $pieces[count($pieces) - 1] .= $is_text ? $piece : '{' . $piece . '}';
            } else {
                array_push($pieces, $piece, '');
            }
        }
        return $pieces;
    }

    /**
     * What in this text, an inner template's or a footer's, would stop every
     * email made of it: a sentence for the person writing it, or null. An
     * outer template has no conditions, and its braces are all text.
     */
    public static function fault_in(string $text): ?string {
        // A loop is expanded before the comments are taken out.
        if (strpos($text, '{loop ') === false) {
            $text = (string)preg_replace(self::COMMENT, '', $text);
        }
        $open = array();
        foreach (self::pieces($text) as $i => $piece) {
            if ($i % 2 === 0) {
                continue;
            }
            if (strpos($piece, 'end') !== 0) {
                $open[] = $piece;
            } elseif (array_pop($open) === null) {
                return 'There is an {end} with no condition or loop before it to close.';
            }
        }
        return !$open ? null : '{' . mb_strimwidth(end($open), 0, 60, '...') . '} has no {end} after it. A name in braces is a condition, '
            . 'and shows what follows up to its {end}. To print a value write *name*; for a brace that is only text write &#123;.';
    }

    protected function _process_conditionals($values, $template_string) {
        $set_values = array();

        // First remove all comments
        $template_string = preg_replace(self::COMMENT, '', $template_string);

        $split_template = self::pieces((string)$template_string);

        $template_pairs = array();
        $parser_stack = array();
        $split_template_size = count($split_template);
        for($i=0;$i<$split_template_size;$i++) {
            if ($i % 2) {
                if (strpos($split_template[$i], 'end') === 0) {
                    // It an end conditional, check the stack
                    if (!$parser_stack) {
                        throw new EmailTemplateError(
                            'This template doesn\'t compile.  Please check the conditionals: Cannot find {end} at ' . $split_template[$i]);
                    } else {
                        // Otherwise its a pair, put it here
                        $initial_spot = array_pop($parser_stack);
                        $template_pairs[$initial_spot] = array($split_template[$initial_spot], $i);
                    }
                } else {
                    array_push($parser_stack, $i);
                }
            }
        }

        if ($parser_stack) {
            throw new EmailTemplateError(
                'This template doesn\'t compile.  There is an unmatched conditional somewhere.<br>');
                
        }

        $valid_values = array();
        $last_line = NULL;

        // First go through and handle all the conditionals
        $split_template_size = count($split_template);
        for($i=0;$i<$split_template_size;$i++) {
            if ($i % 2) {
                if (!array_key_exists($i, $template_pairs)) {
                    // Here we know its an end point, skip it!
                    continue;
                }

                // Pull out the conditional and test it to see if its true!
                list($conditional, $end_point) = $template_pairs[$i];

                $matches = array();

                if ($this->_asks_a_withheld_column($conditional)) {
                    $i = $end_point;
                    continue;
                }
                if (preg_match(self::CONDITION_NAME, $conditional, $matches)) {
                    list($unused, $negative, $item) = $matches;
                    $item_value = $this->_process_value($item, $values);
                    if (($negative && $item_value) || (!$negative && !$item_value)) {
                        $i = $end_point;
                        continue;
                    }
                } else if (preg_match(self::CONDITION_COMPARES, $conditional, $matches)) {
                    list($unused, $first_item,
                        $first_item_qualifier, $operator, $second_item) = $matches;

                    if ($this->_value_exists($first_item, $values)) {
                        // The value could be processed from the array
                        $first_value = $this->_process_value($first_item, $values);
                    } else if (array_key_exists($first_item, $set_values)) {
                        $first_value = $set_values[$first_item];
                    } else {
                        throw new EmailTemplateError(
                            'The first element of the follow conditional doesn\'t exist: ' . $conditional);
                    }
                    if (is_numeric($first_value)) {
                        $first_value = intval($first_value);
                        if ($first_item_qualifier) {
                            $first_value += intval($first_item_qualifier);
                        }
                    } else if (is_string($first_value)) {
                        $first_value = '"' . $first_value . '"';
                    }

                    $temp_matches = array();
                    if (is_numeric($second_item)) {
                        $second_value = intval($second_item);
                    } else if (strtolower($second_item) == 'true') {
                        $second_value = TRUE;
                    } else if (strtolower($second_item) == 'false') {
                        $second_value = FALSE;
                    } else if (preg_match('/^(".+")$/', $second_item, $temp_matches)) {
                        $second_value = $temp_matches[1];
                    } else if ($this->_value_exists($second_item, $values)) {
                        $second_value = $this->_process_value($second_item, $values);
                        if (is_numeric($second_value)) {
                            $second_value = intval($second_value);
                        } else if (is_string($second_value)) {
                            $second_value = '"' . $second_value . '"';
                        }
                    } else {
                        throw new EmailTemplateError(
                            'Could not process the second element of this conditional: ' . $conditional);
                    }

                    if ($first_value === NULL) {
                        throw new EmailTemplateError(
                            'Could not process the first element of this conditional: ' . $conditional);
                    }

                    $statement_positive = FALSE;
                    switch ($operator) {
                        case '%%':
                            $statement_positive = (($first_value % $second_value) == 0);
                            break;
                        case '==':
                            $statement_positive = ($first_value == $second_value);
                            break;
                        case '<>':
                        case '!=':
                            $statement_positive = ($first_value != $second_value);
                            break;
                        case '<':
                            $statement_positive = ($first_value < $second_value);
                            break;
                        case '<=':
                            $statement_positive = ($first_value <= $second_value);
                            break;
                        case '>':
                            $statement_positive = ($first_value > $second_value);
                            break;
                        case '>=':
                            $statement_positive = ($first_value >= $second_value);
                            break;
                        case '&':
                        case 'includes':
                            $statement_positive = (($first_value & $second_value) != 0);
                            break;
                        default:
                            throw new EmailTemplateError('Invalid Operator - Programming Error');
                    }
                    if ($statement_positive === FALSE) {
                        $i = $end_point;
                    }
                } else {
                        throw new EmailTemplateError(
                            'The follow conditional is malformed: ' . $conditional);
                }
            } else {
                // Its the in between of conditionals, so lets pull out all the [] counter
                // operations and process them
                // (never the bracket of <![endif], an email's Outlook lines)
                $operations = preg_split(
                    '/(?<!<!)\[([^\]]+)\]/', $split_template[$i], -1,
                    PREG_SPLIT_DELIM_CAPTURE);

                $operations_size = count($operations);
                for($ii=0;$ii<$operations_size;$ii++) {
                    if ($ii % 2) {
                        $operation_matches = array();
                        if (preg_match('/^([a-zA-Z_]+)(=|\+=|-=| setbit )([0-9]+)$/', $operations[$ii], $operation_matches)) {
                            list($unused_full, $variable, $operation_type, $value) = $operation_matches;
                            switch($operation_type) {
                                case '=':
                                    $set_values[$variable] = intval($value);
                                    break;
                                case '+=':
                                    $set_values[$variable] = intval($set_values[$variable] ?? 0) + intval($value);
                                    break;
                                case '-=':
                                    $set_values[$variable] = intval($set_values[$variable] ?? 0) - intval($value);
                                    break;
                                case ' setbit ':
                                    // Handle the "setbit" operation here, which just flips the bit on the variable
                                    // This is 1-based (not 0 based), so setbit 1 === 2^0, setbit 2 == 2^1, etc.
                                    if (!isset($set_values[$variable])) {
                                        $set_values[$variable] = 1 << (intval($value) - 1);
                                    } else {
                                        $set_values[$variable] |= 1 << (intval($value) - 1);
                                    }
                                    break;
                            }
                        } else if (preg_match('/^([a-zA-Z_]+)="(.+)"$/', $operations[$ii], $operation_matches)) {
                            list($unused_full, $variable, $value) = $operation_matches;
                            $set_values[$variable] = $value;
                            // Handle special conditions here
                            if ($variable == 'template_name') {
                                $this->template_name = $value;
                            } else if ($variable == 'utm_source') {
                                $this->utm_source = $value;
                            }

                            // If any of these special conditions are used, update the email_vars
                            if ($variable == 'template_name' || $variable == 'utm_source') {
                                $values['email_vars'] = $this->_generate_email_vars();
                            }
                            // Done handling special conditions
                        } else if (preg_match('/^([a-zA-Z_]+)$/', $operations[$ii], $operation_matches)) {
                            $set_values[$operation_matches[1]] = TRUE;
                            if ($operation_matches[1] == 'last') {
                                // It is a last, which is a special operator.
                                // Stop processing the template, its over!
                                return array(implode('', $valid_values), $set_values);
                            }
                        } else {
                            // Brackets that hold no operation are text ([if mso], a note).
                            $valid_values[] = '[' . $operations[$ii] . ']';
                        }
                    } else {
                        $valid_values[] = $operations[$ii];
                    }
                }
            }
        }

        return array(implode('', $valid_values), $set_values);
    }
    
}