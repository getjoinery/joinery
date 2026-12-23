<?php
/**
 * A blog post (pst_posts), with MultiPost. Its page is
 * /{blog area word}/post/{pst_link} (Post::$url_area); its tag listing is
 * Post::tagUrl().
 *
 * @version 2.2.0 - bodyExcerpt() shows no more of a post kept for a subscription tier than the site's preview length
 * @version 2.1.0 - bodyExcerpt(): the plain start of a post, for a listing
 * @version 2.0.0 - in the Joinery Blog plugin; the post page is under the blog area
 */

class PostException extends SystemBaseException {}

class Post extends SystemBase {	public static $prefix = 'pst';
	public static $tablename = 'pst_posts';
	public static $access_class = 'content';
	public static $pkey_column = 'pst_post_id';

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;
	public static $public_area_settings = array('blog_active');

	/** Held back while the post's subscription tier is not met (PublicRows). */
	public static $tier_gated_fields = array('pst_body');

	/** The row its page shows a visitor (PublicRows). */
	public function is_public_row(): bool {
		return (bool)$this->get('pst_is_published') && !$this->get('pst_delete_time');
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('published' => TRUE, 'deleted' => FALSE, 'listed' => TRUE) + PublicRows::tierListingOptions();
	}

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Public blog posts.';
	public static $ai_excluded_fields = [];
	public static $ai_untrusted_fields = ['pst_body', 'pst_title', 'pst_short_description'];
	// [plugin, area, sub-path]: a post's page is {blog area}/post/{pst_link}.
	public static $url_area = array('joinery_blog', 'blog', 'post');

	/** The listing page of one tag: {blog area}/tag/{tag}. */
	public static function tagUrl(string $tag): string {
		return PluginAreas::areaPath('joinery_blog', 'blog', 'tag/' . rawurlencode($tag));
	}

	/**
	 * The start of the post's text as one plain line, at most $length
	 * characters, with an ellipsis where it was cut. It is text, not HTML: a
	 * page escapes it. Someone without the post's subscription tier gets as
	 * much of it as the site shows before the tier prompt
	 * (tier_gate_preview_length), which may be nothing.
	 */
	public function bodyExcerpt(int $length): string {
		if (!$this->authenticate_tier(SessionControl::get_instance())['allowed']) {
			$length = min($length, (int)Globalvars::get_instance()->get_setting('tier_gate_preview_length'));
			if ($length <= 0) {
				return '';
			}
		}
		$html = (string)$this->get('pst_body');
		$html = preg_replace('#<(script|style)\b.*?</\1\s*>#is', ' ', $html) ?? $html;
		// Two blocks, or two lines, are two words.
		$html = preg_replace('#<(?=/?(?:p|div|h[1-6]|li|ul|ol|dl|dt|dd|blockquote|pre|table|tr|td|th|figure|figcaption|section|article|hr|br)\b)#i', ' <', $html) ?? $html;
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text);
		return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length)) . '…' : $text;
	}

	protected static $foreign_key_actions = [
		'pst_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'pst_fil_file_id' => ['action' => 'null']
	];

	/**
	 * The posts the sitemap and SEO inventory list: published and not deleted, while the blog is switched on, the same rule post_logic applies before showing one.
	 */
	public static function seo_public_records(): array {
		return SeoPageMetadata::public_link_records('Post', 'pst_is_published = TRUE', array('blog_active'));
	}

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
	    'pst_post_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'pst_title' => array('type'=>'varchar(255)'),
	    'pst_link' => array('type'=>'varchar(255)'),
	    'pst_usr_user_id' => array('type'=>'int4', 'required'=>true),
	    'pst_body' => array('type'=>'text'),
	    'pst_is_published' => array('type'=>'bool'),
	    'pst_published_time' => array('type'=>'timestamp(6)'),
	    'pst_is_on_homepage' => array('type'=>'bool', 'default'=>true),
	    'pst_is_pinned' => array('type'=>'bool'),
	    'pst_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'pst_short_description' => array('type'=>'varchar(255)'),
	    'pst_fil_file_id' => array('type'=>'int4'),
	    'pst_delete_time' => array('type'=>'timestamp(6)'),
	    'pst_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	    'pst_tier_public_after_hours' => array('type'=>'int4', 'is_nullable'=>true),
	);

function prepare() {	
		//CHECK FOR DUPLICATES
		if($this->check_for_duplicate(array('pst_link'))){
			throw new DisplayableUserException(
					'This page link is a duplicate.');
		}
	}	

	function save($debug=false) {
		$was_published = false;
		if ($this->key) {
			//SAVE THE OLD VERSION IN THE CONTENT_VERSION TABLE
			// This save's own rule first: the version below is its bookkeeping.
			$this->guard_raw_write('write');
			ContentVersion::NewVersion(ContentVersion::TYPE_POST, $this->key, $this->access_stored('pst_body'), $this->access_stored('pst_title'), $this->access_stored('pst_title'));			
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				'SELECT pst_published_time IS NOT NULL AND pst_delete_time IS NULL FROM pst_posts WHERE pst_post_id = ?');
			$q->execute(array((int)$this->key));
			$was_published = (bool)$q->fetchColumn();
		}
		parent::save($debug);

		// Published by this save: it has a publish time now and is not deleted,
		// and had no publish time (or was deleted) before.
		if (!$was_published && $this->get('pst_published_time') && !$this->get('pst_delete_time')) {
			SignalBus::dispatch('post.published', array(
				'post_id'        => (int)$this->key,
				'post_title'     => (string)$this->get('pst_title'),
				'post_url'       => $this->get_url('full'),
				'author_user_id' => (int)$this->get('pst_usr_user_id'),
				'source_user_id' => isset($_SESSION['usr_user_id']) ? (int)$_SESSION['usr_user_id'] : null,
			));
		}
	}
	
	/**
	 * Get picture URL for display
	 *
	 * @param string $size_key Image size key (default 'original')
	 * @return string|false URL or false if no picture
	 */
	function get_picture_link($size_key='original'){
		if($this->get('pst_fil_file_id')){
			$file = new File($this->get('pst_fil_file_id'), TRUE);
			return $file->get_url($size_key, 'full');
		}
		return false;
	}

	/**
	 * Set a photo as the primary photo for this post
	 *
	 * @param int $photo_id EntityPhoto ID to set as primary
	 */
	function set_primary_photo($photo_id) {
		// Only one of this post's own photos (EntityPhoto::fileOfPhotoFor()).
		$this->set('pst_fil_file_id', EntityPhoto::fileOfPhotoFor($photo_id, 'post', $this->key));
		$this->save();
	}

	/**
	 * Clear the primary photo for this post
	 */
	function clear_primary_photo() {
		$this->set('pst_fil_file_id', NULL);
		$this->save();
	}

	/**
	 * Get all photos for this post
	 *
	 * @return MultiEntityPhoto
	 */
	function get_photos() {
		$photos = new MultiEntityPhoto(
			['entity_type' => 'post', 'entity_id' => $this->key, 'deleted' => false],
			['eph_sort_order' => 'ASC']
		);
		$photos->load();
		return $photos;
	}

	/**
	 * Get the primary photo EntityPhoto object
	 *
	 * @return EntityPhoto|null
	 */
	function get_primary_photo() {
		$file_id = $this->get('pst_fil_file_id');
		if (!$file_id) return null;
		$photos = new MultiEntityPhoto(
			['entity_type' => 'post', 'entity_id' => $this->key, 'file_id' => $file_id, 'deleted' => false],
			[], 1
		);
		$photos->load();
		return $photos->count() > 0 ? $photos->get(0) : null;
	}

	function permanent_delete($debug=false){
		DbConnector::transaction(function () use ($debug) {
			//DELETE ANY GROUP MEMBERSHIPS
			$groups = Group::get_groups_in_category('post_tag', false, 'objects');
			foreach($groups as $group){
				$group->remove_member($this->key);
			}

			//DELETE ENTITY PHOTOS
			$photos = new MultiEntityPhoto(
				['entity_type' => 'post', 'entity_id' => $this->key]
			);
			foreach($photos as $photo){
				$photo->permanent_delete();
			}

			// Its saved versions go with it.
			ContentVersion::delete_with(ContentVersion::TYPE_POST, $this->key, function () use ($debug) { return parent::permanent_delete($debug); }, $debug);
		});

		return true;
	}
	
}

class MultiPost extends SystemMultiBase {
	protected static $model_class = 'Post';

	function get_post_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $post) {
			$items[$post->key] = '('.$post->key.') '.$post->get('pst_title');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}
	
	static function get_posts_for_tag($tag, $numperpage=NULL, $page_offset=NULL){ 
		$group = Group::get_by_name($tag, 'post_tag');

		if(!$group){
			return false;
		}
		
		$group_members = new MultiGroupMember(
			array('group_id' => $group->key),  //SEARCH CRITERIA
			array('group_member_id'=>'desc'),
			$numperpage,
			$page_offset
		);
		$group_members->load();

		$posts = new MultiPost(NULL); // hand-built: a tag with no shown posts lists none, never every post
		foreach ($group_members as $group_member){
			$post = new Post($group_member->get('grm_foreign_key_id'), TRUE);
			if(!$post->get('pst_delete_time') && $post->get('pst_is_on_homepage') && $post->get('pst_published_time')){ 
				$posts->add($post);
			}
		}	

		return $posts;
	}	
	
	static function get_num_posts_for_tag($tag, $numperpage=NULL, $page_offset=NULL){ 
		$group = Group::get_by_name($tag, 'post_tag');

		if(!$group){
			return false;
		}
		
		$group_members = new MultiGroupMember(
			array('group_id' => $group->key),  //SEARCH CRITERIA
			array('group_member_id'=>'desc'),
			$numperpage,
			$page_offset
		);
		return $group_members->count_all();
	}

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['user_id'])) {
			$filters['pst_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['link'])) {
			$filters['pst_link'] = [$this->options['link'], PDO::PARAM_STR];
		}

		if (isset($this->options['published'])) {
			$filters['pst_is_published'] = $this->options['published'] ? "= TRUE" : "= FALSE";
		}

		if (isset($this->options['pinned'])) {
			$filters['pst_is_pinned'] = $this->options['pinned'] ? "= TRUE" : "= FALSE";
		}

		if (isset($this->options['listed'])) {
			$filters['pst_is_on_homepage'] = $this->options['listed'] ? "= TRUE" : "= FALSE";
		}


		if (isset($this->options['after_date'])) {
			$filters['pst_published_time'] = SqlCondition::bind('> ?', (string)$this->options['after_date']);
		}

		if (isset($this->options['before_date'])) {
			$filters['pst_published_time'] = SqlCondition::bind('< ?', (string)$this->options['before_date']);
		}

		if (isset($this->options['max_visible_tier_level'])) {
			$level = intval($this->options['max_visible_tier_level']);
			$filters['(pst_tier_min_level'] = SqlCondition::bind('<= ? OR pst_tier_min_level IS NULL)', $level);
		}

		return $this->_get_resultsv2('pst_posts', $filters, $this->order_by, $only_count, $debug);
	}

}

?>
