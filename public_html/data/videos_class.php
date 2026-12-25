<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class VideoException extends SystemBaseException {}

class Video extends SystemBase {	public static $prefix = 'vid';
	public static $tablename = 'vid_videos';
	public static $access_class = 'content';
	public static $pkey_column = 'vid_video_id';

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Embedded videos shown on the site.';
	public static $ai_excluded_fields = [];
	public static $url_namespace = 'video';

	protected static $foreign_key_actions = [
		'vid_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'vid_grp_group_id' => ['action' => 'prevent', 'message' => 'videos still use this group for access control']
	];

	/**
	 * The videos the sitemap and SEO inventory list: live and open to any visitor (no permission level, group, access gate or tier), while videos are switched on, the rule Video::is_viewable() applies to a visitor who is not signed in.
	 */
	public static function seo_public_records(): array {
		return SeoPageMetadata::public_link_records('Video', "COALESCE(vid_min_permission, 0) = 0 AND vid_grp_group_id IS NULL AND COALESCE(vid_access_provider, '') = '' AND COALESCE(vid_tier_min_level, 0) = 0", array('videos_active'));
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
	    'vid_video_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'vid_title' => array('type'=>'varchar(255)'),
	    'vid_link' => array('type'=>'varchar(255)'),
	    'vid_description' => array('type'=>'text'),
	    'vid_usr_user_id' => array('type'=>'int4'),
	    'vid_source' => array('type'=>'int2'),
	    'vid_video_number' => array('type'=>'varchar(255)'),
	    'vid_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'vid_video_text' => array('type'=>'text'),
	    'vid_version' => array('type'=>'int2'),
	    'vid_delete_time' => array('type'=>'timestamp(6)'),
	    'vid_min_permission' => array('type'=>'int2'),
	    'vid_grp_group_id' => array('type'=>'int4'),
	    'vid_access_provider' => array('type'=>'varchar(32)', 'is_nullable'=>true),
	    'vid_access_ref' => array('type'=>'int4', 'is_nullable'=>true),
	    'vid_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	);

function get_embed($vidwidth = 560, $vidheight = 315) {
		if($this->get('vid_delete_time')){
			return FALSE;
		}
		
		if($this->get('vid_source') == 1) {
			$elink = 'http://www.youtube.com/v/';
			$link = '<iframe width="560" height="315" src="https://www.youtube-nocookie.com/embed/'.htmlspecialchars((string)$this->get('vid_video_number'), ENT_QUOTES, 'UTF-8').'" frameborder="0" allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>';
			return $link;
			//return $this->get_swfobject_html($elink . $this->get('vid_video_number'), $vidwidth, $vidheight);
		} else if ($this->get('vid_source') == 2) {
			$elink = 'http://video.google.com/googleplayer.swf?docid=';
			return $this->get_swfobject_html($elink . $this->get('vid_video_number'), $vidwidth, $vidheight);
		} else if ($this->get('vid_source') == 3) {
			$elink = 'http://www.liveleak.com/e/';
			return $this->get_swfobject_html($elink . $this->get('vid_video_number'), $vidwidth, $vidheight);
		} else if ($this->get('vid_source') == 4) {
			//DEAL WITH THE TWO WAYS VIMEO STRUCTURES VIDEO EMBEDS
			if (preg_match('((\d+)/([A-Za-z0-9]+))', $this->get('vid_video_number'), $matches)) {
				$vid_video_number = $matches[1];
				$elink = 'https://vimeo.com/';
				$link = '<iframe src="https://player.vimeo.com/video/'.$matches[1].'?h='.$matches[2].'" width="'.$vidwidth.'" height="'.$vidheight.'" frameborder="0" allow="autoplay; fullscreen" allowfullscreen></iframe>';
			} 
			else{
				$elink = 'https://vimeo.com/';
				$link = '<iframe src="https://player.vimeo.com/video/'.htmlspecialchars((string)$this->get('vid_video_number'), ENT_QUOTES, 'UTF-8').'" width="'.$vidwidth.'" height="'.$vidheight.'" frameborder="0" allow="autoplay; fullscreen" allowfullscreen></iframe>';
			}
			return $link;
					
			/*
			$elink = 'http://vimeo.com/moogaloop.swf?clip_id=';
			return $this->get_swfobject_html($elink . $this->get('vid_video_number'), $vidwidth, $vidheight);
			*/
		}  else {
			return FALSE;
		}

		return $src;
	}

	function get_source() {
		if($this->get('vid_source') == 1){
			return 'Youtube';
		}
		else if($this->get('vid_source') == 2){
			return 'Google Video';
		}
		else if($this->get('vid_source') == 3){
			return 'Liveleak';
		}				
		else if($this->get('vid_source') == 4){
			return 'Vimeo';
		}
		else if($this->get('vid_source') == 5){
			return 'Blip';
		}		
	}
	
	static function extract_source_from_url($vid_url) {
		
		if (stripos($vid_url, 'youtube')) {
			$vid_source=1;
		}
		else if (stripos($vid_url, 'youtu.be')) {
			$vid_source=1;
		}		
		else if (stripos($vid_url, 'google')) {
			$vid_source=2;
		}
		else if (stripos($vid_url, 'liveleak')) {
			$vid_source=3;
		}	
		else if (stripos($vid_url, 'vimeo')) {
			$vid_source=4;
		}				
		else if (stripos($vid_url, 'blip')) {
			$vid_source=5;
		}			
		else {
			return FALSE;
		}	
		return $vid_source;	
	}

	static function extract_number_from_url($vid_source, $vid_url) {
		if ($vid_source==1) {
			if (preg_match('(src="http[s]?://www\.youtube\.com/v/([^"&]+)(&|$|"))', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			} 
			else if (preg_match('(http[s]?://www\.youtube\.com/watch\?v=([^&]+)(&|$|"))', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			}
			else if (preg_match('(http[s]?://www\.youtube\.com/user/(?:.+?)#p/(?:.+)/(?:.+)/([^/]+)$)', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			} 
			else if (preg_match('(http[s]?://www\.youtube\.com/embed/([^"&]+)(&|$|"))', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			} 	
			else if (preg_match('(http[s]?://[www\.]?youtu\.be/([^"&]+)(&|$|"))', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			} 				
			else {
				return FALSE;
			}
		}
		else if ($vid_source==2) {
			if (preg_match('/docid=([^&#]*)/', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			} 
			else {
				return FALSE;
			}
		}		
		else if ($vid_source==3) {
			if (preg_match('(src="http[s]?://www\.liveleak\.com/e/([^"&]+)(&|$|"))', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			} 
			else if (preg_match('(http[s]?://www\.liveleak\.com/view\?i=([^"&]+)(&|$))', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			}
			else {
				return FALSE;
			}
		}			
		else if ($vid_source==4) {
			if (preg_match('(src="http[s]?://vimeo.com/moogaloop.swf\?clip_id=(\d+)(&|$|"))', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			} 
			else if (preg_match('(http[s]?://[www\.]?vimeo\.com/(\d+)(&|$|"))', $vid_url, $matches)) {
				//vimeo.com/387usd8
				$vid_video_number = $matches[1];
			}
			else if (preg_match('(http[s]?://[www\.]?vimeo\.com/(\d+)\?(.*))', $vid_url, $matches)) {
				//vimeo.com/387usd8?share=copy
				$vid_video_number = $matches[1];
			}
			else if (preg_match('(http[s]?://[www\.]?vimeo\.com/(\d+)/([A-Za-z0-9]+)(&|$|"))', $vid_url, $matches)) {
				//vimeo.com/387usd8/3874ruso
				$vid_video_number = $matches[1] . '/' . $matches[2];
			}
			else if (preg_match('(http[s]?://[www\.]?vimeo\.com/(\d+)/([A-Za-z0-9]+)\?(.*))', $vid_url, $matches)) {
				//vimeo.com/387usd8/3874ruso?share=copy
				$vid_video_number = $matches[1] . '/' . $matches[2];
			}
			else if (preg_match('(http[s]?://[www\.]?vimeo\.com/manage/videos/(\d+)/([A-Za-z0-9]+)(&|$|"))', $vid_url, $matches)) {
				$vid_video_number = $matches[1] . '/' . $matches[2];
			}
			/*
			else if (preg_match('(http[s]?://[www\.]?vimeo\.com/(\d+)/(\w+)(&|$|"))', $vid_url, $matches)) {
				$vid_video_number = $matches[1];
			}
			*/
			else {
				return FALSE;
			}
		}
		else if ($vid_source==5) {
			return FALSE;
		}						
		else {
			return FALSE;
		}	
		return $vid_video_number;	
	}	

	/**
	 * Content-visibility gate for the video-serving path — NOT API row authorization.
	 * Returns bool: may this session view the video, given min-permission, group
	 * membership, event registration, and tier gating? A separate question from
	 * authenticate_read (API ownership), so it has its own name and takes the session.
	 */
	function is_viewable($session){
		if(!$session){
			throw new SystemDisplayablePermanentError("Session is not present to authenticate.");
		}

		if($this->get('vid_delete_time')){
			return false;
		}

		//DISALLOW IF MIN PERMISSION AND USER IS NOT LOGGED IN OR DOESNT HAVE PERMISSION
		if($this->get('vid_min_permission')){
			if (!$session->get_permission()) {
				return false;
			}
			if (!Access::permits((int)$this->get('vid_min_permission'), $session)){
				return false;
			}
	
		}	
	
		if ($group_id = $this->get('vid_grp_group_id')){
			require_once(PathHelper::getIncludePath('data/groups_class.php'));
			//CHECK TO SEE IF USER IS IN AUTHORIZED GROUP
			$group = new Group($group_id, TRUE);
			if(!$group->is_member_in_group($session->get_user_id())){
				return false;
			}
		}
		
		// Provider-based access gate (event registration, or any future gate kind).
		// Ungated → allowed; a gate whose provider is absent → denied (fail-closed).
		require_once(PathHelper::getIncludePath('includes/AccessGateRegistry.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
		if (!AccessGateRegistry::userMayAccess($this->get('vid_access_provider'), $this->get('vid_access_ref'), $session->get_user_id())){
			return false;
		}

		// Tier gating check
		if ($this->get('vid_tier_min_level')) {
			$tier_access = $this->authenticate_tier($session);
			if (!$tier_access['allowed']) {
				return false;
			}
		}

		return true;
	}

}

class MultiVideo extends SystemMultiBase {
	protected static $model_class = 'Video';

	function get_video_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $video) {
			$items[$video->key] = '('.$video->key.') '.$video->get('vid_title');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}
	
	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['user_id'])) {
            $filters['vid_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['group_id'])) {
            $filters['vid_grp_group_id'] = [$this->options['group_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['link'])) {
            $filters['vid_link'] = [$this->options['link'], PDO::PARAM_STR];
        }


        if (isset($this->options['source'])) {
            $filters['vid_source'] = [$this->options['source'], PDO::PARAM_INT];
        }

        return $this->_get_resultsv2('vid_videos', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
