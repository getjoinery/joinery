<?php


class CommentException extends SystemBaseException {}
class CommentNotSentException extends CommentException {};
// A comment its writer can put right and send again. The post page shows the
// message at the form, with what was typed still in it (post_logic()).
class CommentRefused extends CommentException implements DisplayableErrorMessageNoLog {}

class Comment extends SystemBase {	public static $prefix = 'cmt';
	public static $tablename = 'cmt_comments';
	public static $access_class = 'content';
	public static $pkey_column = 'cmt_comment_id';

	protected static $foreign_key_actions = array(
		'cmt_usr_user_id' => array('action' => 'set_value', 'value' => User::USER_DELETED),
		'cmt_pst_post_id' => array('action' => 'cascade'),
	);

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Comments authored by users on posts and other content.';
	public static $ai_excluded_fields = [];
	public static $ai_untrusted_fields = ['cmt_body', 'cmt_author_name'];

		/**
	 * Field specifications define database column properties and validation rules
	 * 
	 * Database schema properties (used by update_database):
	 *   'type' => 'varchar(255)' | 'int4' | 'int8' | 'text' | 'timestamp' | 'bool' | etc.
	 *   'is_nullable' => true/false - Whether NULL values are allowed
	 *   'serial' => true/false - Auto-incrementing field
	 * 
	 * Validation and behavior properties (used by SystemBase):
	 *   'required' => true/false - Field must have non-empty value on save
	 *   'default' => mixed - Default value for new records (applied on INSERT only)
	 *   'zero_on_create' => true/false - Set to 0 when creating if NULL (INSERT only)
	 * 
	 * Note: Timestamp fields are auto-detected based on type for smart_get() and export_as_array()
	 */
	public static $field_specifications = array(
	    'cmt_comment_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'cmt_comment_id_parent' => array('type'=>'int4'),
	    'cmt_usr_user_id' => array('type'=>'int4'),
	    'cmt_author_name' => array('type'=>'varchar(255)'),
	    'cmt_pst_post_id' => array('type'=>'int4', 'required'=>true),
	    'cmt_body' => array('type'=>'text', 'required'=>true),
	    'cmt_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    // Held for moderation unless a code path explicitly approves (every
	    // current creator sets this) — a forgotten set means a comment waits,
	    // never that spam auto-publishes.
	    'cmt_is_approved' => array('type'=>'bool', 'default'=>false),
	    'cmt_delete_time' => array('type'=>'timestamp(6)'),
	);

	/** A comment has no page of its own: it stands on its post's. */
	public function kept_page_roots(): array {
		return self::area_roots('joinery_blog', 'blog');
	}

	function display_title(){
		if($this->get('cmt_body')){
			return mb_substr($this->get('cmt_body'), 0, 100);
		}
		else{
			return '';
		}
	}

	/**
	 * The comment and the name are kept as typed but for a NUL: it is no
	 * character, and the database would end the text at it.
	 */
	function prepare(){
		foreach(array('cmt_body', 'cmt_author_name') as $field){
			$text = (string)$this->get($field);
			if(strpos($text, "\0") !== false){
				$this->set($field, str_replace("\0", '', $text));
			}
		}
	}

	function get_sanitized_comment(){
		$url = '~(?:(https?)://([^\s<]+)|(www\.[^\s<]+?\.[^\s<]+))(?<![\.,:])~i'; 
		$body = $this->get('cmt_body');
		$body = htmlspecialchars($body);
		$body = preg_replace($url, '<a href="$0" rel="nofollow" title="$0">$0</a>', $body);	
		return $body;
	}

	/** At most this many comments, in this many seconds, from one member or one visitor's network. */
	const LIMIT = 3;
	const LIMIT_SECONDS = 60;

	static function add_comment($post_id, $session, $data){
		$settings = Globalvars::get_instance();
		// The post page hides the form when comments are off, or off for
		// visitors; a post made anyway gets the same answer here.
		if(!$settings->get_setting('comments_active')){
			throw new SystemDisplayableError('Comments are turned off.');
		}
		if(!$session->get_user_id() && !$settings->get_setting('comments_unregistered_users')){
			throw new SystemDisplayableError('Please sign in to comment.');
		}
		$state = $session->get_user_id()
			? RequestLogger::rate_limit_state('blog_comment', self::LIMIT, self::LIMIT_SECONDS, null, (int)$session->get_user_id())
			: RequestLogger::attempt_limit_state('blog_comment', self::LIMIT, self::LIMIT_SECONDS);
		if(!$state['allowed']){
			throw new CommentRefused('You are commenting quickly. Try again in ' . $state['retry_after'] . ' seconds; your text is still here.');
		}
		if(!$session->get_user_id()){
			if(!empty($data['email'])){
				LibraryFunctions::display_404_page();
			}
			if(!empty($data['comment'])){
				LibraryFunctions::display_404_page();			
			}		

			$formwriter = new FormWriterV2HTML5('form1');

			if(!$formwriter->honeypot_check($data)){
				LibraryFunctions::display_404_page();		
			}

			if(!$formwriter->antispam_question_check($data, 'blog')){
				throw new CommentRefused(
					'Please type the correct value into the anti-spam field.');			
			}

			$captcha_success = $formwriter->captcha_check($data, 'blog');
			if (!$captcha_success) {
				$errormsg = 'Sorry, you must click the CAPTCHA to submit the form.';
				throw new CommentRefused($errormsg);	
			}	
		}

		// A field left out, or sent as a list, is an empty one.
		foreach(array('cmt', 'name') as $field){
			$data[$field] = is_string($data[$field] ?? null) ? $data[$field] : '';
		}
		if(trim($data['cmt']) === ''){
			throw new CommentRefused('Please write a comment.');
		}

		$comment = new Comment(NULL);  
		if($session->get_user_id()){
			$comment->set('cmt_usr_user_id', $session->get_user_id()); 
		}
		
		// Both are text, stored as typed ("I <3 this", "x < y"); whatever shows
		// them escapes them.
		$comment_text = iconv(mb_detect_encoding($data['cmt'], mb_detect_order(), true), "UTF-8", $data['cmt']);
		$author_name = iconv(mb_detect_encoding($data['name'], mb_detect_order(), true), "UTF-8", $data['name']);
		
		// A reply stands under its comment only while the post shows that one; under
		// one that is gone nobody would see it, so it is a comment on the post.
		$parent = $data['cmt_comment_id_parent'] ?? '';
		$parent = is_scalar($parent) && preg_match('/^[0-9]{1,9}$/D', (string)$parent) ? (int)$parent : 0;
		if($parent && (new MultiComment(array('cmt_comment_id' => $parent, 'post_id' => $post_id, 'approved' => true, 'deleted' => false)))->count_all()){
			$comment->set('cmt_comment_id_parent', $parent);
		}
		$comment->set('cmt_pst_post_id', $post_id);
		$comment->set('cmt_author_name', $author_name);
		$comment->set('cmt_body', $comment_text);
		if($settings->get_setting('default_comment_status') == 'approved'){
			$comment->set('cmt_is_approved', TRUE);
		}
		else{
			$comment->set('cmt_is_approved', FALSE);
		}
		$comment->prepare();
		// A member's comment is theirs (cmt_usr_user_id). A visitor's has no
		// owner: the comments settings, honeypot, anti-spam question and
		// CAPTCHA above admitted it.
		SystemBase::rule_checked_write(function () use ($comment) { $comment->save(); });
		RequestLogger::log('blog_comment', 'comment', true, array('user_id' => $session->get_user_id() ? (int)$session->get_user_id() : null));

		return $comment;
	}

}

class MultiComment extends SystemMultiBase {
	protected static $model_class = 'Comment';

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['author_id'])) {
            $filters['cmt_usr_user_id'] = [$this->options['author_id'], PDO::PARAM_INT];
        }
    
        if (isset($this->options['approved'])) {
            $filters['cmt_is_approved'] = $this->options['approved'] ? "= TRUE" : "= FALSE";
        }

        
        if (isset($this->options['post_id'])) {
            $filters['cmt_pst_post_id'] = [$this->options['post_id'], PDO::PARAM_INT];
        }
                
        if (isset($this->options['parent_id'])) {
            $filters['cmt_comment_id_parent'] = [$this->options['parent_id'], PDO::PARAM_INT];
        }
    
        if (isset($this->options['has_parent_id'])) {
            if($this->options['has_parent_id']){
                $filters['cmt_comment_id_parent'] = "IS NOT NULL";
            }
            else{
                $filters['cmt_comment_id_parent'] = "IS NULL";
            }
        }

        return $this->_get_resultsv2('cmt_comments', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
