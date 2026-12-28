<?php
/**
/* Management of Liberty content
*
* @package  liberty
* @author   spider <spider@steelsun.com>
*/

// +----------------------------------------------------------------------+
// | Copyright (c) 2004, bitweaver.org
// +----------------------------------------------------------------------+
// | All Rights Reserved. See below for details and a complete list of authors.
// | Licensed under the GNU LESSER GENERAL PUBLIC LICENSE. See http://www.gnu.org/copyleft/lesser.html for details
// |
// | For comments, please use phpdocu.sourceforge.net documentation standards!!!
// | -> see http://phpdocu.sourceforge.net/
// +----------------------------------------------------------------------+
// | Authors: spider <spider@steelsun.com>
// +----------------------------------------------------------------------+

/**
 * required setup
 */
namespace Bitweaver\Liberty;

use Bitweaver\BitBase;
use Bitweaver\BitCacheable;
use Bitweaver\BitSystem;
use Bitweaver\Users\RoleUser;
use Bitweaver\KernelTools;

/**
 * Maximum lengths for database fields
 */
if( !defined( 'BIT_CONTENT_MAX_TITLE_LEN' ) ) {
	define( 'BIT_CONTENT_MAX_TITLE_LEN', 160);
}
define( 'BIT_CONTENT_MAX_LANGUAGE_LEN', 4);
define( 'BIT_CONTENT_MAX_IP_LEN', 39);
define( 'BIT_CONTENT_MAX_FORMAT_GUID_LEN', 16);

if( !defined( 'BIT_CONTENT_DEFAULT_STATUS' ) ) {
	define( 'BIT_CONTENT_DEFAULT_STATUS', 50);
}
//$gBitSystem->getConfig( 'liberty_status_deleted', -999 ) );
//$gBitSystem->getConfig( 'liberty_status_threshold_private', -40 ) );
//$gBitSystem->getConfig( 'liberty_status_threshold_protected', -20 ) );
//$gBitSystem->getConfig( 'liberty_status_threshold_hidden', -10 ) );

define( 'LIBERTY_SPLIT_REGEX', "!\.[3]split\.[3][\t ]*\n?!" );

/**
 * Base class for all content types managed by the liberty content engine.
 *
 * Every piece of user-visible content in bitweaver — wiki pages, articles, blog posts,
 * contacts, stock items, movements — is backed by a row in liberty_content and
 * represented by a subclass of LibertyContent.  The shared row carries fields common
 * to all content: title, creator/modifier user_id, timestamps, format_guid,
 * content_status_id, and the raw data blob.
 *
 * ## Lifecycle
 *
 * Subclasses follow this pattern:
 *   - **`verify(&$pParamHash)`** — validate and normalise inbound data; build
 *     `$pParamHash['content_store']` ready for DB write.  Call `parent::verify()`
 *     first, then extend with package-specific checks.
 *   - **`store(&$pParamHash)`** — write to liberty_content (insert or update), then
 *     call `parent::store()`.  Opens a transaction; the subclass writes its own table
 *     inside the same transaction.
 *   - **`load()`** — load from DB into `$this->mInfo`.  The subclass loads its own
 *     table joined to liberty_content, then calls `parent::load()` to trigger
 *     services and load preferences.
 *   - **`expunge()`** — delete the content item and all related records.  The
 *     subclass deletes its own table rows first, then calls `parent::expunge()` which
 *     removes xref rows, history, hits, aliases, and the liberty_content row itself.
 *
 * ## Permissions
 *
 * Five permission strings are set as class properties and defaulted in `__construct()`:
 *   - `mViewContentPerm`    — if empty, view is always allowed
 *   - `mCreateContentPerm`  — required to create new content of this type
 *   - `mUpdateContentPerm`  — required to edit existing content
 *   - `mExpungeContentPerm` — required to delete content
 *   - `mAdminContentPerm`   — supersedes all other checks; grants full access
 *
 * Per-item permission overrides (liberty_content_permissions) can supplement or
 * revoke role permissions for a specific content item independently of global roles.
 *
 * ## XRef System
 *
 * LibertyContent is the gateway into the xref system for content subclasses:
 *   - `loadXrefInfo()` — populate `$this->mXrefInfo` (a LibertyXrefContent) with all
 *     display groups and their rows for this content item.  Call this from page files
 *     before assigning `gXrefInfo` to Smarty.  Package classes override this to
 *     enrich rows (e.g. resolving contact titles from xref content_ids).
 *   - `loadXrefTypeList()` — load sort_order=0 type markers into mInfo.
 *   - `storeXref(&$pParamHash)` / `stepXref(&$pParamHash)` — write xref rows.
 *   - `getXrefListTemplate()` / `getXrefRecordTemplate()` / `getXrefEditTemplate()` —
 *     resolve the correct Smarty template for a group or item.
 *
 * ## Content Status
 *
 * `liberty_content.content_status_id` is a numeric threshold:
 *   - >= 50  public / available
 *   - < 0    various hidden/private/deleted tiers (thresholds configurable via kernel_config)
 *
 * ## Services
 *
 * `invokeServices($pServiceFunction, &$param)` calls all registered service functions
 * of a given type (e.g. `content_store_function`, `content_list_sql_function`).
 * Services augment content behaviour — categorisation, search indexing, access
 * control — without modifying this class.
 *
 * @package liberty
 */
class LibertyContent extends LibertyBase implements BitCacheable {
	/**
	 * Content Id if an object has been loaded
	 * @public
	 */
	public $mContentId;

	/**
	 * If this content is being viewed within a structure
	 * @public
	 */
	public $mStructureId;

	/**
	 * Content type GUID for this LibertyContent object
	 * @public
	 */
	public $mContentTypeGuid;

	/** Set when handler_package differs from content_type_guid (e.g. 'stock' for stockcomponent/stockassembly). Used to scope xref_item lookups via IN(). */
	public string $mPackageGuid = '';

	/** Cached LibertyXrefType instance scoped to mContentTypeGuid + mPackageGuid. Lazy-initialised by xrefType(); reset to null in registerContentType() so a re-registration gets a fresh instance. Not serialised — rebuilt on first use after deserialise. */
	protected ?LibertyXrefType $mXrefType = null;

	/**
	 * mInfo key used by loadXrefTypeList(); subclasses may override (e.g. 'contact_types')
	 */
	protected $mXrefTypeKey = 'xref_types';

	/**
	 * Content type hash for this LibertyContent object
	 * @public
	 */
	public $mType;

	/** Populated by loadXrefInfo() — LibertyXrefContent instance for this content item */
	public ?LibertyXrefContent $mXrefInfo = null;

	/**
	 *Permissions hash specific to the user accessing this LibertyContent object
	 * @public
	 */
	public $mUserContentPerms;

	/**
	 * Preferences hash specific to this LibertyContent object - accessed via getPreference/storePreference
	 * @private
	 */
	public $mPrefs = null;

	/**
	 * Control permission specific to this LibertyContent type
	 * @private
	 */
	public $mViewContentPerm;
	public $mUpdateContentPerm;
	public $mCreateContentPerm;
	public $mExpungeContentPerm;
	public $mAdminContentPerm;

	/**
	 * Construct an empty LibertyBase object with a blank permissions array
	 */
	public function __construct() {
		parent::__construct();
		$this->mPrefs = null; // init to null so getPreference can determine if a load is necessary

		// NOTE: we are not assigning anything to mViewContentPerm. if this is empty, we will return true in hasViewPermission()
		if( empty( $this->mUpdateContentPerm )) {
			$this->mUpdateContentPerm = 'p_admin_content';
		}

		if( empty( $this->mCreateContentPerm )) {
			$this->mCreateContentPerm = 'p_admin_content';
		}

		if( empty( $this->mExpungeContentPerm )) {
			$this->mExpungeContentPerm = 'p_admin_content';
		}

		if( empty( $this->mAdminContentPerm )) {
			$this->mAdminContentPerm = 'p_admin_content';
		}
	}

	public static function isCacheableClass() {
		global $gBitSystem;
		// new feature, cache by default in development systems only
		return !$gBitSystem->isLive();
	}

	public function isCacheableObject() {
		return parent::isCacheableObject() && !empty( $this->mContentId );
	}

	public function getCacheKey() {
		if( $this->isValid() ) {
			return $this->mContentId;
		}
	}

	public function __sleep() {
		return array_merge( parent::__sleep(), [ 'mContentId', 'mInfo', 'mStructureId', 'mContentTypeGuid', 'mType', 'mUserContentPerms', 'mPrefs', 'mViewContentPerm', 'mUpdateContentPerm', 'mCreateContentPerm', 'mExpungeContentPerm', 'mAdminContentPerm' ] );
	}

	/**
	 * load Assume a derived class has joined on the liberty_content table, and loaded it's columns already.
	 *
	 * @return void
	 */
	public function load() {
		if( !empty( $this->mInfo['content_type_guid'] )) {
			global $gLibertySystem, $gBitSystem, $gBitUser;
			$this->loadPreferences();
			$this->mInfo['content_type'] = $gLibertySystem->mContentTypes[$this->mInfo['content_type_guid']];
			$this->invokeServices( 'content_load_function', $this );
		}
	}

	/**
	 * Verify the core class data required to update the liberty_content table entries
	 *
	 * Verify will build an array [content_store] with all of the required values
	 * and populate it with the relevent data to create/update the liberty_content
	 * table record
	 *
	 * @param array $pParamHash Array of content data to be stored
	 *
	 * @param array $pParamHash[content_id]
	 * @param array $pParamHash[user_id]
	 * @param array $pParamHash[modifier_user_id]
	 * @param array $pParamHash[created]
	 * @param array $pParamHash[last_modified]
	 * @param array $pParamHash[content_type_guid]
	 * @param array $pParamHash[format_guid]
	 * @param array $pParamHash[last_hit]
	 * @param array $pParamHash[event_time]
	 * @param array $pParamHash[hits]
	 * @param array $pParamHash[lang_code]
	 * @param array $pParamHash[title]
	 * @param array $pParamHash[ip]
	 * @param array $pParamHash[edit]
	 * @access public
	 * @return bool true on success, false on failure - mErrors will contain reason for failure
	 */
	public function verify( array &$pParamHash ): bool {
		global $gLibertySystem, $gBitSystem, $gBitLanguage, $gBitUser;

		// It is possible a derived class set this to something different
		if( empty( $pParamHash['content_type_guid'] ) ) {
			$pParamHash['content_type_guid'] = $this->mContentTypeGuid;
		}

		if( empty( $pParamHash['user_id'] ) ) {
			$pParamHash['user_id'] = $gBitUser->getUserId();
		}

		if( $this->verifyIdParameter( $pParamHash, 'content_id' ) && $pParamHash['content_id'] != $this->mContentId ) {
			// we have request for a content, but is not the same as this object, something stinky going on.
			// Unset the pParamHash['content_id'] and let mContentId be used going forward
			unset( $pParamHash['content_id'] );
		}

		if( !$this->verifyIdParameter( $pParamHash, 'content_id' ) ) {
			if( !$this->verifyId( $this->mContentId ) ) {
				// These should never be updated, only inserted
				$pParamHash['content_store']['created'] = !empty( $pParamHash['created'] ) ? $pParamHash['created'] : $gBitSystem->getUTCTime();
				// This may get overridden by owner set
				$pParamHash['content_store']['user_id'] = $pParamHash['user_id'];
				// Set a default status when creating if none is set
				// This may get overwritten below
				if( empty($pParamHash['content_store']['content_status_id'] ) ){
						$pParamHash['content_store']['content_status_id'] = $gBitSystem->getConfig('liberty_default_status', BIT_CONTENT_DEFAULT_STATUS);
				}
			} else {
				$pParamHash['content_id'] = $this->mContentId;
			}
		}

		if( BitBase::verifyIdParameter( $pParamHash, 'content_id' ) ) {
			$pParamHash['content_store']['content_id'] = $pParamHash['content_id'];
		}

		// Are we allowed to override owner?
		if( !empty($pParamHash['owner_id'] ) ) {
			if( $gBitUser->isAdmin() || ($gBitSystem->isFeatureActive('liberty_allow_change_owner') && $gBitUser->hasPermission('p_liberty_edit_content_owner') && !empty($pParamHash['owner_id']) && !empty($pParamHash['current_owner_id']) && $pParamHash['owner_id'] != $pParamHash['current_owner_id']) ) {
				// If an owner is being set override user_id
				$pParamHash['content_store']['user_id'] = $pParamHash['owner_id'];
			}
		}

		// Do we need to change the status
		if (!empty($pParamHash['content_status_id'])) {
			if( $this->hasUserPermission( 'p_liberty_edit_content_status' ) || $gBitUser->hasUserPermission( 'p_liberty_edit_all_status') ) {
				$allStatus = $this->getAvailableContentStatuses();
				if (empty($allStatus[$pParamHash['content_status_id']])) {
					$this->mErrors['content_status_id'] = "No such status ID or permission denied.";
				} else {
					$pParamHash['content_store']['content_status_id'] = $pParamHash['content_status_id'];
				}
			}
		}

		$pParamHash['field_changed'] = empty( $pParamHash['content_id'] )
					|| (!empty($this->mInfo["data"]) && !empty($pParamHash["edit"]) && (md5($this->mInfo["data"]) != md5($pParamHash["edit"])))
					|| (!empty($pParamHash["title"]) && !empty($this->mInfo["title"]) && (md5($this->mInfo["title"]) != md5($pParamHash["title"])))
					|| (!empty($pParamHash["edit_comment"]) && !empty($this->mInfo["edit_comment"]) && (md5($this->mInfo["edit_comment"]) != md5($pParamHash["edit_comment"])));
		// check some lengths, if too long, then truncate
		if( !empty( $pParamHash['title'] ) ) {
			$pParamHash['content_store']['title'] = substr( preg_replace( '/:space:+/m', ' ', trim( $pParamHash['title'] ) ), 0, BIT_CONTENT_MAX_TITLE_LEN );
		} elseif( isset( $pParamHash['title'] ) ) {
			$pParamHash['content_store']['title'] = null;
		}

		// get the lang code from $_REQUEST if it's not set
		if( !empty( $pParamHash['lang_code'] ) && in_array( $pParamHash['lang_code'], array_keys( $gBitLanguage->mLanguageList ) ) ) {
			$pParamHash['content_store']['lang_code'] = $pParamHash['lang_code'];
		} elseif( !empty( $_REQUEST['i18n']['lang_code'] ) && in_array( $_REQUEST['i18n']['lang_code'], array_keys( $gBitLanguage->mLanguageList ) ) ) {
			$pParamHash['content_store']['lang_code'] = $_REQUEST['i18n']['lang_code'];
		}

		$pParamHash['content_store']['last_modified'] = !empty( $pParamHash['last_modified'] ) ? $pParamHash['last_modified'] : $gBitSystem->getUTCTime();
		if( !empty( $pParamHash['event_time'] ) ) {
			$pParamHash['content_store']['event_time'] = $pParamHash['event_time'];
		}

		// WARNING: Assume WIKI if t
		if( !empty( $pParamHash['content_id'] ) ) {
			// do NOT allow changing of content_type_guid in update for safety of overridden secondary classes (like BitBook )
			unset( $pParamHash['content_store']['content_type_guid'] );
		} elseif( empty( $pParamHash['content_type_guid'] ) ) {
			$this->mErrors['content_type'] = KernelTools::tra( 'System Error: Unknown content type' );
		} else {
			$pParamHash['content_store']['content_type_guid'] = $pParamHash['content_type_guid'];
		}

		// setup some required defaults if not defined
		if( empty( $pParamHash['ip'] ) ) {
			$pParamHash['ip'] =  empty( $_SERVER["REMOTE_ADDR"] ) ? '127.0.0.1' : $_SERVER["REMOTE_ADDR"];
		}
		$pParamHash['content_store']['ip'] = $pParamHash['ip'];

		if( !@$this->verifyId( $pParamHash['modifier_user_id'] ?? '' ) ) {
			$pParamHash['modifier_user_id'] = $gBitUser->getUserId();
		}
		$pParamHash['content_store']['modifier_user_id'] = $pParamHash['modifier_user_id'];

		if( empty( $pParamHash['format_guid'] ) ) {
			$pParamHash['format_guid'] = $gBitSystem->getConfig( 'default_format', 'tikiwiki' );
		}
		$pParamHash['content_store']['format_guid'] = $pParamHash['format_guid'];

		if( !empty( $pParamHash['hits'] ) ) {
			$pParamHash['content_store']['hits'] = $pParamHash['hits'] + 1;
			$pParamHash['content_store']['last_hit'] = $gBitSystem->getUTCTime();
		}

		if( !empty( $pParamHash['edit'] ) && $func = $gLibertySystem->getPluginFunction( $pParamHash['format_guid'], 'verify_function' ) ) {
			$error = $func( $pParamHash );
			if( $error ) {
				$this->mErrors['format'] = $error;
			}
		}

		if( !empty( $pParamHash['content_store']['data'] )) {
			$this->filterData( $pParamHash['content_store']['data'], $pParamHash['content_store'], 'prestore' );
		} else {
			// someone has deleted the data entirely - common for fisheye
			$pParamHash['content_store']['data'] = null;
		}
		$pParamHash['content_store']['format_guid'] = $pParamHash['format_guid'];

		$pParamHash['content_store']['version'] = !BitBase::verifyId( $this->mInfo['version'] ?? 0 ) ? 1 : $this->mInfo['version'] + 1;

		// search related stuff
		if ( ( !(isset($this->mInfo['no_index']) and $this->mInfo['no_index'] == true ) ) and !isset($this->mInfo['index_data']) ) {
			$this->mInfo['index_data'] = "";
			// A save that does not carry a title leaves the stored one alone (see above), so the index keeps it too: without this a
			// description-only save re-indexed the content by its description alone and it could no longer be found by title.
			$indexTitle = $pParamHash["title"] ?? ( $this->mInfo['title'] ?? null );
			if ( $indexTitle !== null )              $this->mInfo['index_data'] .= $indexTitle . ' ';
			if ( isset($pParamHash["author_name"]) ) $this->mInfo['index_data'] .= $pParamHash["author_name"] . ' ';
			if ( isset($pParamHash["edit"]) )        $this->mInfo['index_data'] .= $pParamHash["edit"];
			// Override point for a content type whose own searchable text lives somewhere other
			// than its own title/edit fields - e.g. a season's own episode titles, which live as
			// xref rows on the season's own content_id, never a separate liberty_content row of
			// their own, so they'd otherwise never be indexed at all. Distinct from the older
			// setIndexData() (only consulted by the async/rebuild refresh paths, gated on
			// index_data not already being set) - this runs on every save too, appending rather
			// than replacing, and reads $pParamHash/$this directly since this save's own DB write
			// hasn't happened yet at this point in store() (a fresh re-read would still see the
			// old row).
			if ( method_exists( $this, 'getExtraIndexWords' ) ) {
				$this->mInfo['index_data'] .= ' '.$this->getExtraIndexWords( $pParamHash );
			}
		}

		// content preferences
		$prefs = [];
		if( $gBitUser->hasPermission( 'p_liberty_enter_html' ) ) {
			$prefs[] = 'content_enter_html';
		}

		foreach( $prefs as $pref ) {
			$pParamHash['preferences_store'][$pref] = !empty( $pParamHash['preferences'][$pref] ) ? $pParamHash['preferences'][$pref] : null;
		}
		$pParamHash['data_store']['summary'] = !empty( $pParamHash['summary'] ) ? $pParamHash['summary'] : null ;

		// call verify service to see if any services have errors
		$this->invokeServices( 'content_verify_function', $pParamHash );

		return count( $this->mErrors ) == 0;
	}

	/**
	 * Create a new content object or update an existing one
	 *
	 * @param array Array of content data to be stored <br>
	 * @return bool true on success, false if store could not occur. If false, $this->mErrors will have reason why
	 * See verify for details of the values required
	 */
	public function store( array &$pParamHash ): bool {
		global $gLibertySystem;
		if( LibertyContent::verify( $pParamHash ) ) {
			$this->clearFromCache();
			$this->StartTrans();
			$table = BIT_DB_PREFIX."liberty_content";
			if( !$this->verifyIdParameter( $pParamHash, 'content_id' ) ) {
				// make sure some variables are stuff in case services need getObjectType, mContentId, etc...
				$this->mContentId = $pParamHash['content_id'] = $pParamHash['content_store']['content_id'] = $this->mDb->GenID( 'liberty_content_id_seq' );
				$this->mContentTypeGuid = $this->mInfo['content_type_guid'] = $pParamHash['content_type_guid'];
				$result = $this->mDb->associateInsert( $table, $pParamHash['content_store'] );
				$this->mLogs['content_store'] = "Created";
			} else {
				if( !empty( $pParamHash['content_store']['title'] ) && !empty( $this->mInfo['title'] ) && $pParamHash['content_store']['title'] != $this->mInfo['title'] ) {
					$this->mLogs['rename_page'] = "Renamed from {$this->mInfo['title']} to {$pParamHash['content_store']['title']}.";
				}
				$result = $this->mDb->associateUpdate( $table, $pParamHash['content_store'], [ "content_id" => $pParamHash['content_id'] ] );
				$this->mLogs['content_store'] = "Updated";
			}

			if( !empty( $pParamHash['force_history'] ) || ( empty( $pParamHash['minor'] ) && $this->getField( 'version' ) && $pParamHash['field_changed'] )) {
				if( empty( $pParamHash['has_no_history'] ) ) {
					$this->storeHistory();
				}
				//$action = "Created";
				//$mailEvents = 'wiki_page_changes';
			}

			$this->storeAliases( $pParamHash );

			$this->invokeServices( 'content_store_function', $pParamHash );

			// Call the formatter's save
			if( !empty( $pParamHash['content_store']['data'] )) {
				if( $func = $gLibertySystem->getPluginFunction( $pParamHash['format_guid'], 'store_function' ) ) {
					$ret = $func( $pParamHash );
				}

				// post store filter - this is needed to deal with filters that need the content_id on the first save
				$this->filterData( $pParamHash['content_store']['data'], $pParamHash['content_store'], 'poststore' );
			}
			LibertyContent::expungeCacheFile( $pParamHash['content_id'] );

			// store data
			foreach( $pParamHash['data_store'] AS $dataType => $data ) {
				$this->storeData( $data, $dataType );
			}

			// store content preferences
			if( !empty( $pParamHash['preferences_store'] ) ) {
				foreach( $pParamHash['preferences_store'] as $pref => $value ) {
					$this->storePreference( $pref, $value );
				}
			}

			// store hits and last hit
			if( !empty( $pParamHash['content_store']['hits'] )  ) {
				$this->setHits($pParamHash['content_store']['hits'], $pParamHash['content_store']['last_hit']);
			}
			// store any messages in the logs
			$this->storeActionLog( $pParamHash );

			$this->CompleteTrans();
		}
		return count( $this->mErrors ) == 0;
	}

	/**
	 * Delete comment entries relating to the content object
	 *
	 * @access public
	 * @return void
	 */
	public function expungeComments() {
		// Delete all comments associated with this piece of content
		$query = "SELECT `comment_id` FROM `".BIT_DB_PREFIX."liberty_comments` WHERE `root_id` = ?";
		if( $commentIds = $this->mDb->getCol($query, [ $this->mContentId ] ) ) {
			foreach ($commentIds as $commentId) {
				$tmpComment = new LibertyComment($commentId);
				$tmpComment->expunge();
			}
		}
		parent::expunge();

	}

	/**
	 * Delete content object and all related records
	 *
	 * @return bool
	 */
	public function expunge(): bool {
		global $gBitSystem, $gLibertySystem;
		if( $this->isValid() ) {
			$this->StartTrans();
			$this->expungeComments();

			// services, filters and cache
			$this->invokeServices( 'content_expunge_function', $this );
			if(  $this->getField( 'format_guid' ) && $func = $gLibertySystem->getPluginFunction( $this->getField( 'format_guid' ), 'expunge_function' ) ) {
				$func( $this->mContentId );
			}
			$this->filterData( $this->mInfo['data'], $this->mInfo, 'expunge' );
			LibertyContent::expungeCacheFile( $this->mContentId );

			// remove favorites - this probably should be a content_expunge_function in users
			$this->mDb->query( "DELETE FROM `".BIT_DB_PREFIX."users_favorites_map` WHERE `favorite_content_id`=?", [ $this->mContentId ] );

			// remove entries in the history
			$this->expungeVersion();

			// Remove individual permissions for this object if they exist
			$query = "delete from `".BIT_DB_PREFIX."liberty_content_permissions` where `content_id`=?";
			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			// Remove aliases
			$this->mDb->query( "DELETE FROM `".BIT_DB_PREFIX."liberty_aliases` WHERE `content_id`=?", [ $this->mContentId ] );

			// Remove structures
			// it's not this simple. what about orphans? needs real work. :( xoxo - spider
//			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_structures` WHERE `content_id` = ?";
//			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			// Remove any queued data processing (images, movies, etc.)
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_process_queue` WHERE `content_id` = ?";
			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			// Remove data
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_content_data` WHERE `content_id` = ?";
			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			// Remove hits
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_content_hits` WHERE `content_id` = ?";
			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			// Remove content preferences
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_content_prefs` WHERE `content_id` = ?";
			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			// Remove content links
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_content_links` WHERE `to_content_id` = ? or `from_content_id` = ?";
			$result = $this->mDb->query( $query, [ $this->mContentId, $this->mContentId ] );

			// Remove xref records owned by this content
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ?";
			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			// Remove content
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ?";
			$result = $this->mDb->query( $query, [ $this->mContentId ] );

			$this->mLogs['content_expunge'] = "Deleted";
			$this->storeActionLog();

			$this->CompleteTrans();
			parent::expunge();
			// After parent::expunge() specifically - clearFromCache() there still
			// needs the real mContentId. Marks this object as no longer pointing at
			// a valid content_id, so it can't be mistaken for still-live after a
			// successful delete.
			$this->mContentId = null;
		}
		return true;
	}

	/**
	 * storeAliases will store aliases to a given content item
	 *
	 * @access public
	 * @return bool true on success, false on failure - mErrors will contain reason for failure
	 */
	public function storeAliases( $pParamHash ) {
		$ret = false;
		if( $this->isValid() && isset( $pParamHash['alias_string']) ) {
			$this->mDb->query( "DELETE FROM `".BIT_DB_PREFIX."liberty_aliases` WHERE `content_id`=?", [ $this->mContentId ] );
			$trimmedAliases = trim( $pParamHash['alias_string'] );
			if( !empty( $trimmedAliases ) && $aliases = explode( "\n", $trimmedAliases ) ) {
				foreach( $aliases as $a ) {
					$this->mDb->query( "INSERT INTO `".BIT_DB_PREFIX."liberty_aliases` (`content_id`, `alias_title`) VALUES (?,?)", [ $this->mContentId, trim( $a ) ] );
				}
			}
			$ret = true;
		}
		return $ret;
	}

	/**
	 * storeHistory will store the previous data into the history table for reference
	 *
	 * @access public
	 * @return bool true on success, false on failure - mErrors will contain reason for failure
	 */
	public function storeHistory() {
		global $gBitSystem;

		$ret = false;
		if( $this->isValid() ) {
			$storeHash = [
				"content_id"      => $this->mContentId,
				"version"         => $this->getField( "version" ),
				"last_modified"   => $this->getField( "last_modified" ),
				"user_id"         => $this->getField( "modifier_user_id" ),
				"ip"              => $this->getField( "ip" ),
				"data"            => $this->getField( "data" ),
				"summary"         => $this->getField( "summary" ),
				"history_comment" => (string)substr( $this->getField( "edit_comment", '' ), 0, 200 ),
				"format_guid"     => $this->getField( "format_guid", $gBitSystem->getConfig( "default_format", "tikiwiki" )),
			];
			$this->mDb->associateInsert( BIT_DB_PREFIX."liberty_content_history", $storeHash );
			$ret = true;
		}
		return $ret;
	}

	/**
	 * Get count of the number of historic records for the page
	 *
	 * @access public
	 * @return int count
	 */
	public function getHistoryCount() {
		$ret = null;
		if( $this->isValid() ) {
			$query = "
				SELECT COUNT(*) AS `hcount`
				FROM `".BIT_DB_PREFIX."liberty_content_history`
				WHERE `content_id` = ?";
			$rs = $this->mDb->query($query, [ $this->mContentId ]);
			$ret = $rs->fields['hcount'];
		}
		return $ret;
	}

	/**
	 * Get complete set of historical data in order to display a given wiki page version
	 *
	 * @param array $pVersion
	 * @param array $pUserId
	 * @param int $pOffset
	 * @param array $max_records
	 * @access public
	 * @return array of mInfo data
	 */
	public function getHistory( $pVersion=null, $pUserId=null, $pOffset = 0, $max_records = -1 ) {
		$ret = null;
		$cant = 0;
		if( $this->isValid() ) {
			global $gBitSystem;

			$selectSql = '';
			$joinSql = '';
			$whereSql = '';
			$bindVars = [];
			$this->getServicesSql( 'content_list_history_sql_function', $selectSql, $joinSql, $whereSql, $bindVars );

			$versionSql = '';
			if( BitBase::verifyId( $pUserId ) ) {
				$bindVars[] = $pUserId;
				$whereSql .= ' th.`user_id`=? ';
			} else {
				$bindVars[] = $this->mContentId;
				$whereSql .= ' th.`content_id`=? ';
			}
			if( BitBase::verifyId( $pVersion ) ) {
				array_push( $bindVars, $pVersion );
				$versionSql = ' AND th.`version`=? ';
			}

			$query = "SELECT COUNT(*) AS `hcount`
					FROM `".BIT_DB_PREFIX."liberty_content_history`
					WHERE `content_id` = ?";
			$rs = $this->mDb->query($query, [ $this->mContentId ]);
			$cant = $rs->fields['hcount'];

			# Check for offset out of range
			if ( $pOffset < 0 ) {
				$pOffset = 0;
			} elseif ( $pOffset > $cant ) {
				$lastPageNumber = ceil ( $cant / $max_records ) - 1;
				$pOffset = $max_records * $lastPageNumber;
			}

			$query = "SELECT lc.`title`, th.*,
				uue.`login` AS modifier_user, uue.`real_name` AS modifier_real_name,
				uuc.`login` AS creator_user, uuc.`real_name` AS creator_real_name
				$selectSql
				FROM `".BIT_DB_PREFIX."liberty_content_history` th INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON (lc.`content_id` = th.`content_id`)
				LEFT JOIN `".BIT_DB_PREFIX."users_users` uue ON (uue.`user_id` = th.`user_id`)
				LEFT JOIN `".BIT_DB_PREFIX."users_users` uuc ON (uuc.`user_id` = lc.`user_id`)
				$joinSql
				WHERE $whereSql $versionSql order by th.`version` desc";

			$result = $this->mDb->query( $query, $bindVars, $max_records, $pOffset );
			$data = [];
			while( !$result->EOF ) {
				$aux = $result->fields;
				$aux['creator'] = $aux['creator_real_name'] ?? $aux['creator_user'];
				$aux['editor'] = $aux['modifier_real_name'] ?? $aux['modifier_user'];
				$data[] = $aux;
				//array_push( $ret, $aux );
				$result->MoveNext();
			}
		}
		// Temporary patch to get a $pListHash array for the output
		// this needs to be tidied on the input side
		// TODO: update this to work like newer getList methods
		$pListHash = [];
		$pListHash["data"] = $data;
		$pListHash["cant"] = $cant;
		$pListHash["max_records"] = $max_records;
		$pListHash["offset"] = $pOffset;
		$pListHash["find"] = null;
		$pListHash["sort_mode"] = null;
		LibertyContent::postGetList( $pListHash );
		return $pListHash;
	}

	/**
	 * Removes last version of the page (from pages) if theres some
	 * version in the liberty_content_history then the last version becomes the actual version
	 *
	 * @param string $pComment
	 * @access public
	 * @return void
	 */
	public function removeLastVersion( $pComment = '' ): void {
		if( $this->isValid() ) {
			global $gBitSystem;
			$this->expungeCacheFile($this->mContentId);
			$query = "select * from `".BIT_DB_PREFIX."liberty_content_history` where `content_id`=? order by ".$this->convertSortMode("last_modified_desc");
			$result = $this->mDb->query($query, [ $this->mContentId ] );
			if ($result->numRows()) {
				// We have a version
				$res = $result->fetchRow();
				$this->rollbackVersion( $res["version"] );
				$this->expungeVersion( $res["version"] );
			}
// @TODO Build missing function
//				$this->remove_all_versions($page);

			$action = "Removed last version";
			$t = $gBitSystem->getUTCTime();
			$query = "insert into `".BIT_DB_PREFIX."liberty_action_log`( `log_message`, `content_id`, `last_modified`, `user_id`, `ip`, `error_message`) values( ?, ?, ?, ?, ?, ?)";
			$result = $this->mDb->query( $query, [ $action, $this->mContentId, $t, ROOT_USER_ID, $_SERVER["REMOTE_ADDR"], $pComment ]);
		}
	}

	/**
	 * Roll back to a specific version of a page
	 * @param int pVersion Version number to roll back to
	 * @param string pComment Comment text to be added to the action log
	 * @return bool true if completed successfully
	 */
	public function rollbackVersion( int $pVersion, string $pComment = '' ): bool {
		$ret = false;
		if( $this->isValid() ) {
			global $gBitUser,$gBitSystem;
			$this->StartTrans();
			// JHT - cache invalidation appears to be handled by store function - so don't need to do it here
			$query = "select lch.*, lch.`user_id` AS modifier_user_id, lch.`data` AS `edit` from `".BIT_DB_PREFIX."liberty_content_history` lch where lch.`content_id`=? and lch.`version`=?";
			if( $res = $this->mDb->getRow($query, [ $this->mContentId, $pVersion ] ) ) {
				$res['edit_comment'] = 'Rollback to version '.$pVersion.' by '.$gBitUser->getDisplayName();
				if (!empty($pComment)) {
					$res['edit_comment'] .=": $pComment";
				}
				// JHT 2005-06-19_15:22:18
				// set ['force_history'] to
				// make sure we don't destory current content without leaving a copy in history
				// if rollback can destroy the current page version, it can be used
				// maliciously
				$res['force_history'] = 1;
				// JHT 2005-10-16_22:21:10
				// title must be set or store fails
				// we use current page name
				$res['title'] = $this->getTitle();
				if( $this->store( $res ) ) {
					$ret = true;
				}
				$this->CompleteTrans();
			} else {
				$this->mDb->RollbackTrans();
			}
		}
		return $ret;
	}

	/**
	 * Removes a specific version of a page
	 *
	 * @param int $pVersion Version number to roll back to
	 * @param string $pComment Comment text to be added to the action log
	 * @return bool true if completed successfully
	 */
	public function expungeVersion( int $pVersion = 0, $pComment = '' ): bool {
		global $gBitUser;
		$ret = false;
		if( $this->isValid() ) {
			$this->StartTrans();
			$bindVars = [ $this->mContentId ];
			$versionSql = '';
			if( $pVersion ) {
				$versionSql = " and `version`=? ";
				array_push( $bindVars, $pVersion );
			}
			$hasRows = $this->mDb->getOne( "SELECT COUNT(`version`) FROM `".BIT_DB_PREFIX."liberty_content_history` WHERE `content_id`=? $versionSql ", $bindVars );
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_content_history` WHERE `content_id`=? $versionSql ";
			$result = $this->mDb->query( $query, $bindVars );
			if( $hasRows ) {
				global $gBitSystem;
				$action = "Removed version $pVersion";
				$t = $gBitSystem->getUTCTime();
				$query = "INSERT INTO `".BIT_DB_PREFIX."liberty_action_log` (`log_message`,`content_id`,`last_modified`,`user_id`,`ip`,`error_message`) VALUES (?,?,?,?,?,?)";
				$result = $this->mDb->query($query, [ $action, $this->mContentId, $t, $gBitUser->mUserId, $_SERVER["REMOTE_ADDR"], $pComment ]);
				$ret = true;
			}
			$this->CompleteTrans();
		}
		return $ret;
	}

	public function exportList( array $pList ): array {
		$ret = [];
		foreach( $pList as $keyId=>$hash ) {
			$content = static::getLibertyObject( $keyId );
			$ret[$keyId] = $content->exportHash();
		}
		return $ret;
	}

	/**
	 * Create an export hash from the data
	 *
	 * @access public
	 * @return array export data
	 */
	public function exportHash() {
		$ret = [];
		if( $this->isValid() ) {
			$ret = [
				'content_type_guid'  => $this->getContentType(),
				'content_type'       => $this->getContentTypeName(),
				'content_id'         => $this->mContentId,
				'title'              => $this->getTitle(),
				'display_uri'        => $this->getDisplayUri(),
				'display_url'        => $this->getDisplayUrl(),
				'date_created'       => date( \DateTime::W3C, $this->getField( 'created' ) ),
				'date_last_modified' => date( \DateTime::W3C, $this->getField( 'last_modified' ) ),
			];
			$keys = $this->invokeServices( 'content_export_keys_function', $pList );
			foreach( $keys as $field ) {
				if( $value = $this->getField( $field ) ) {
					$ret[$field] = $value;
				}
			}
		}
		return $ret;
	}

	/**
	 * Check mContentId to establish if the object has been loaded with a valid record
	 *
	 * NOTE: deliberately just an ID-format check, not a real existence check. A stricter
	 * version (query liberty_content for a matching content_id + content_type_guid) was
	 * tried here and reverted 2026-08-10 — LibertyContent::storePreference() calls
	 * `LibertyContent::isValid()` explicitly (bypassing subclass overrides, e.g. RoleUser's),
	 * and RoleUser's mContentId stays null until load() succeeds, so tightening this
	 * base method risks breaking user registration/preference saves. Fix per-package
	 * instead (see StockMovement/StockAssembly/StockComponent, and Contact) where the
	 * blast radius is known and testable.
	 */
	public function isValid() {
		return BitBase::verifyId( $this->mContentId );
	}

	/**
	 * Check permissions to establish if user has permission to view the object
	 * Should be provided by the decendent package
	 */
	public function isViewable($pContentId = null) {
		return true;
	}

	/**
	 * Check permissions to establish if user has permission to edit the object
	 * Should be provided by the decendent package
	 */
	public function isEditable() {
		return false;
	}

	/**
	 * Check permissions to establish if user has permission to admin the object
	 * That would include permission to delete an object or change it's permissions
	 * Should be provided by the decendent package
	 */
	public function isAdminable($pContentId = null) {
		return false;
	}

	/**
	 * Check user_id to establish if the object that has been loaded was created by the current user
	 * @param $pParamHash optionally pass in the hash to check against
	 * @return bool true if user owns the content
	 */
	public function isOwner( $pParamHash = null ) {
		global $gBitUser;
		if( !empty($pParamHash['user_id']) && BitBase::verifyId( $pParamHash['user_id'] ) ) {
			$user_id = $pParamHash['user_id'];
		} elseif( $this->isValid() && @$this->verifyId( $this->mInfo['user_id'] ?? 0 ) ) {
			$user_id = $this->mInfo['user_id'];
		} else {
			$user_id = ANONYMOUS_USER_ID;
	   }
	   return $user_id != ANONYMOUS_USER_ID && BitBase::verifyId( $user_id ) && $user_id == $gBitUser->mUserId;
	}

	/**
	 * Check if content matches content type GUID - must also be a valid content object, it will not work for generic content class
	 */
	public function isContentType( $pContentGuid ) {
		global $gBitUser;
		return $this->isValid() && !empty( $this->mInfo['content_type_guid'] ) && $this->mInfo['content_type_guid'] == $pContentGuid;
	}

	/**
	 * Check permissions to establish if user has permission to access the object
	 */
	public function verifyAccessControl() {
		if( $this->isValid() ) {
			$this->invokeServices( 'content_verify_access' );
		}
	}

	/**
	 * Set up access to services used by the object
	 */
	public function invokeServices( $pServiceFunction, &$pFunctionParam=null ) {
		global $gLibertySystem;
		$errors = [];
		// Invoke any services store functions such as categorization or access control
		if( $serviceFunctions = $gLibertySystem->getServiceValues( $pServiceFunction ) ) {
			foreach ( $serviceFunctions as $func ) {
				$func = "\\Bitweaver\\Liberty\\$func";
				if( function_exists( $func ) ) {
					if( $errors = $func( $this, $pFunctionParam ) ) {
						$this->mErrors = array_merge( $this->mErrors, $errors );
					}
				}
			}
		}
		return $errors;
	}

	/**
	 * check if a service is active for this content type
	 * requires package LCConfig
	 * provisional method until LCConfig package is integrated into the core
	 */
	public function hasService(){
		global $gBitSystem;
		$ret = true; // we return true by default to preserve legacy service opperation which has no content type preferences

/*		if( $gBitSystem->isPackageActive( 'lcconfig' ) ){
			// LCConfig is a singleton class
			$LCConfig = LCConfig::getInstance();
			// LCConfig negates services by content type
			// if result is not 'n' then service should apply to this content type
			if( $LCConfig->getConfig( 'service_'.$pServiceGuid, $this->mContentTypeGuid ) == 'n' ){
				$ret = false;
			}
		}
*/
		return $ret;
	}

	/**
	 * check if a service is required for this content type
	 * requires package LCConfig
	 * provisional method until LCConfig package is integrated into the core
	 */
/*	public function isServiceRequired( $pServiceGuid ){
		global $gBitSystem;
		$ret = true; // we return true by default to preserve legacy service opperation which has no content type preferences

		if( $gBitSystem->isPackageActive( 'lcconfig' ) ){
			// LCConfig is a singleton class
			$LCConfig = LCConfig::getInstance();
			return ( $LCConfig->getConfig( 'service_'.$pServiceGuid, $this->mContentTypeGuid ) == 'required' );
		}

		return $ret;
	}
*/

	/**
	 * Default liberty sql for joining a content object table to liberty.
	 * We are proposing a new way of building queries here where we build up everything in a hash with implicit AND over all
	 * where clauses and then do an array_merge and concatenation in a single function at the end. See convertQueryHash for details.
	 *
	 *	This is an example current, and would be invoked in getList
	 *   $queryHash = [ 'summary', 'users', 'hits', 'avatar', 'primary' ], [ 'select' => ['sql' => $selectSql ], 'join' => [ 'sql' => $joinSql ], 'where' => [ 'sql' => $whereSql, 'var' => $bindVars ] );
	 *	$this->getLibertySql( 'bp.`content_id`', $queryHash);
	 */
	public function getLibertySql( $pJoinColumn, &$pQueryHash, $pJoins = null, $pServiceFunction = null, $pObject = null, $pParamHash = null ) {
		$pQueryHash['select']['sql'][] = "lc.*";
		$pQueryHash['join']['sql'][] = "
				INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON( lc.`content_id` = $pJoinColumn )";
		if( empty( $pJoins ) || in_array( 'summary', $pJoins )) {
			$pQueryHash['select']['sql'][] = "lcds.`data` AS `summary`";
			$pQueryHash['join']['sql'][] = "
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_data` lcds ON( lc.`content_id` = lcds.`content_id` AND lcds.`data_type` = ? )";
			$pQueryHash['join']['var'][] = 'summary';
		}
		if( empty( $pJoins ) || in_array( 'hits', $pJoins )) {
			$pQueryHash['select']['sql'][] = "lch.`hits`, lch.`last_hit`";
			$pQueryHash['join']['sql'][] = "
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_hits` lch ON( lc.`content_id` = lch.`content_id` )";
		}
		if( empty( $pJoins ) || in_array( 'users', $pJoins )) {
			$pQueryHash['select']['sql'][] = "
				uu.`email` AS creator_email, uu.`login` AS creator_user, uu.`real_name` AS creator_real_name,
				uue.`email` AS modifier_email, uue.`login` AS modifier_user, uue.`real_name` AS modifier_real_name";
			$pQueryHash['join']['sql'][] = "
				INNER JOIN `".BIT_DB_PREFIX."users_users` uu ON( uu.`user_id` = lc.`user_id` )
				LEFT OUTER JOIN `".BIT_DB_PREFIX."users_users` uue ON( uue.`user_id` = lc.`modifier_user_id` )";
		}
		if( empty( $pJoins ) || in_array( 'avatar', $pJoins )) {
			$pQueryHash['select']['sql'][] = "ulf.`file_name` AS `avatar_file_name`, ulf.`mime_type` AS `avatar_mime_type`, ula.`attachment_id` AS `avatar_attachment_id`";
			$pQueryHash['join']['sql'][] = "
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_attachments` ula ON( uu.`user_id` = ula.`user_id` AND ula.`attachment_id` = uu.`avatar_attachment_id` )
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_files` ulf ON( ulf.`file_id` = ula.`foreign_id` )";
		}
		if( empty( $pJoins ) || in_array( 'primary', $pJoins )) {
			$pQueryHash['select']['sql'][] = "pla.`attachment_id` AS `primary_attachment_id`, plf.`file_name` AS `primary_file_name`, plf.`mime_type` AS `primary_mime_type`";
			$pQueryHash['join']['sql'][] = "
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_attachments` pla ON( pla.`content_id` = lc.`content_id` AND pla.`is_primary` = 'y' )
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_files` plf ON( plf.`file_id` = pla.`foreign_id` )";
		}

		if( !empty( $pServiceFunction )) {
			$this->getServicesSql2( $pServiceFunction, $pQueryHash, $pObject, $pParamHash );
		}
	}

	/**
	 * getServicesSql2
	 *
	 * @param string $pServiceFunction
	 * @param array $pQueryHash
	 * @param array $pObject
	 * @param array $pParamHash
	 * @access public
	 * @return void
	 * @TODO this function still contains legacy code.
	 * @TODO rename this function to getServicesSql has been weened out
	 */
	public function getServicesSql2( $pServiceFunction, &$pQueryHash, $pObject = null, $pParamHash = null ) {
		global $gLibertySystem;
		if( $loadFuncs = $gLibertySystem->getServiceValues( $pServiceFunction ) ) {
			// TODO: clear out this legacy code
			$pQueryHash['service_select_sql'] = $pQueryHash['service_join_sql'] = $pQueryHash['service_where_sql'] = '';
			foreach( $loadFuncs as $func ) {
				if( function_exists( $func ) ) {
					$queryHash = !empty( $pObject ) && is_object( $pObject )
						? $func( $pObject, $pParamHash )
						: $func( $this, $pParamHash );

					// work out if we're using the old services sql method or the new one
					if( !empty( $queryHash['select'] ) || !empty( $queryHash['from'] ) || !empty( $queryHash['join'] ) || !empty( $queryHash['where'] )) {
						// we're using the new method
						$pQueryHash = array_merge_recursive( $pQueryHash, $queryHash );
					} else {
						// TODO: clean out this legacy code {{{
						// old method: warn the developer
						//deprecated( 'This service is still using the old LibertyContent::getServicesSql() method. Please update the service to use the new SQL hash method' );
						if( !empty( $queryHash['select_sql'] )) {
							$pQueryHash['service_select_sql'] .= $queryHash['select_sql'];
						}
						if( !empty( $queryHash['join_sql'] )) {
							$pQueryHash['service_join_sql'] .= $queryHash['join_sql'];
						}
						if( !empty( $queryHash['where_sql'] )) {
							$pQueryHash['service_where_sql'] .= $queryHash['where_sql'];
						}
						if( !empty( $queryHash['bind_vars'] ) ) {
							$pQueryHash['service_bind_vars'] = is_array( $pQueryHash['service_bind_vars'] )
								? array_merge( $pQueryHash['service_bind_vars'], $queryHash['bind_vars'] )
								: $queryHash['bind_vars'];
						}
					}
				}
			}
		}
	}

	/**
	 * Convert a built up pQueryHash into a single query string and set of bind variables.
	 *
	 * A pQueryHash is an array with required keys select and from, and optional keys join, where and order.
	 * Each key other than order should be an array with an 'sql' key which points to an array with statements.
	 * Statements should not include the keywords to start them excluding join statements nor should they
	 * include trailing delimeters such as commas as the conversion adds these where required.
	 * All where statments are automatically ANDed together.
	 * Each key other than order can optionally have a 'vars' key which points to an array with bind variables.
	 * The order key can either be an array or a single value. convertSortmode is automatically called on each order
	 * statement and built into the ORDER BY clause with delimeters where required.
	 *
	 * @return void Results come back in $pQueryHash['query'] $pQueryHash['bind_vars'] and $pQueryHash['query_count'] if requested
	 * @TODO this function still contains legacy code.
	 */
	public function convertQueryHash( &$pQueryHash, $pCountQuery = false ) {
		global $gBitSystem;

		// initiate some variables
		if( empty( $pQueryHash['query'] )) {
			$pQueryHash['query'] = '';
		}

		if( empty( $pQueryHash['query_count'] )) {
			$pQueryHash['query_count'] = '';
		}

		if( empty( $pQueryHash['bind_vars'] )) {
			$pQueryHash['bind_vars'] = [];
		}

		// Build up all the parts of the query
		$queryParts = [ 'select', 'from', 'join', 'where' ];
		foreach( $queryParts as $part ) {
			if( !empty( $pQueryHash[$part] ) && !empty( $pQueryHash[$part]['sql'] )) {
				// Add the required keyword -- joins include their own
				if( $part != 'join' ) {
					$pQueryHash['query'] .= strtoupper( " $part " );
					if( $pCountQuery ) {
						$pQueryHash['query_count'] .= strtoupper( " $part " );
					}
				}

				// Add the count for the count query
				if( $pCountQuery && $part == 'select' ) {
					$pQueryHash['query_count'] .= 'COUNT( ';
				}

				$first = true;
				foreach( $pQueryHash[$part]['sql'] as $sql ) {
					if( !$first ) {
						// WHERE clauses have an implicit AND over all terms
						if( $part == 'where' ) {
							$pQueryHash['query'] .= " AND ";
							if( $pCountQuery ) {
								$pQueryHash['query_count'] .= " AND ";
							}
						} elseif( $part == 'select' || $part == 'from' ) {
							$pQueryHash['query'] .= ", ";
							if( $pCountQuery ) {
								$pQueryHash['query_count'] .= ", ";
							}
						}
					} else {
						$first = false;
					}

					$pQueryHash['query'] .= $sql;
					if( $pCountQuery ) {
						$pQueryHash['query_count'] .= $sql;
					}
				}

				// Close the count for the count query
				if( $pCountQuery && $part == 'select' ) {
					$pQueryHash['query_count'] .= ' )';
				}

				if( !empty( $pQueryHash[$part]['var'] )) {
					$pQueryHash['bind_vars'] = array_merge( $pQueryHash['bind_vars'], $pQueryHash[$part]['var'] );
				}
			}

			// TODO: clean out this legacy code {{{
			// append old style serivce sql arguments
			// since we don't allow bind_vars in the old services style, we can append everything here and then later on add the bind vars
			if( !empty( $pQueryHash['service_'.$part.'_sql'] )) {
				$pQueryHash['query'] .= $pQueryHash['service_'.$part.'_sql'];
				if( $pCountQuery ) {
					$pQueryHash['query_count'] .= $pQueryHash['service_'.$part.'_sql'];
				}
			}
			// }}}
		}

		// TODO: clean out this legacy code {{{
		// append legacy service bind vars
		if( !empty( $pQueryHash['service_bind_vars'] )) {
			$pQueryHash['bind_vars'] = array_merge( $pQueryHash['bind_vars'], $pQueryHash['service_bind_vars'] );
		}
		/// }}}

		// Order can be a single value or an array of values all of which get passed to convertSortmode
		if( !empty( $pQueryHash['order'] )) {
			if( is_array( $pQueryHash['order'] )) {
				$first = true;
				foreach( $pQueryHash['order'] as $order ) {
					if( !$first ) {
						$pQueryHash['query'] .= ', ';
					} else {
						$pQueryHash['query'] .= ' ORDER BY ';
						$first = false;
					}
					$pQueryHash['query'] .= $gBitSystem->mDb->convertSortmode( $order );
				}
			} else {
				$pQueryHash['query'] .= ' ORDER BY '.$gBitSystem->mDb->convertSortmode( $pQueryHash['order'] );
			}
		}
	}

	/**
	* Set up SQL strings for services used by the object
	* TODO: set this function deprecated and eventually nuke it
	*/
	public static function getServicesSql( $pServiceFunction, &$pSelectSql, &$pJoinSql, &$pWhereSql, &$pBindVars, $pObject = null, &$pParamHash = null ) {
		global $gLibertySystem;
		if( $loadFuncs = $gLibertySystem->getServiceValues( $pServiceFunction ) ) {
			foreach( $loadFuncs as $func ) {
				$func = "\\Bitweaver\\Liberty\\$func";
				if( function_exists( $func ) ) {
					$loadHash = !empty( $pObject ) && is_object( $pObject )
						? $func( $pObject, $pParamHash )
						: $func( !empty( $pObject ) ? $pObject : null, $pParamHash );
					if( !empty( $loadHash['select_sql'] ) ) {
						$pSelectSql .= $loadHash['select_sql'];
					}
					if( !empty( $loadHash['join_sql'] ) ) {
						$pJoinSql .= $loadHash['join_sql'];
					}
					if( !empty( $loadHash['where_sql'] ) ) {
						$pWhereSql .= $loadHash['where_sql'];
					}
					if( !empty( $loadHash['bind_vars'] ) ) {
						$pBindVars = is_array( $pBindVars )
							? $pBindVars = array_merge( $pBindVars, $loadHash['bind_vars'] )
							: $loadHash['bind_vars'];
					}
				}
			}
		}
	}

	// -------------------------------- Content Permission Functions

	/**
	 * Check to see if the loaded content has individually assigned permissions
	 *
	 * @access public
	 * @return int Number of custom assigned permissions set for the loaded content item
	 */
	public function hasUserPermissions() {
		$ret = false;
		if( $this->isValid() ) {
			$ret = $this->mDb->getOne( "SELECT COUNT(`perm_name`) FROM `".BIT_DB_PREFIX."liberty_content_permissions` WHERE `content_id` = ?", [ $this->mContentId ]);
		}
		return $ret;
	}

	/**
	 * getContentPermissionsSql
	 *
	 * @param string $pPermName
	 * @param string $pSelectSql
	 * @param string $pJoinSql
	 * @param string $pWhereSql
	 * @param array $pBindVars
	 * @return void set of 3 strings and array of variables updated by reference
	 */
	public function getContentPermissionsSql( $pPermName, &$pSelectSql, &$pJoinSql, &$pWhereSql, &$pBindVars ) {
		global $gBitUser;
		$pJoinSql .= "
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_permissions` lcperm ON (lc.`content_id`=lcperm.`content_id`)
				LEFT OUTER JOIN `".BIT_DB_PREFIX."users_roles_map` urm ON (urm.`role_id`=lcperm.`role_id`) ";
		$pWhereSql .= " OR (lcperm.perm_name=? AND (urm.user_id=? OR urm.user_id=?)) ";
		$pBindVars[] = $pPermName;
		$pBindVars[] = $gBitUser->mUserId;
		$pBindVars[] = ANONYMOUS_USER_ID;
	}

	/**
	 * getContentListPermissionsSql
	 *
	 * @param array $pPermName
	 * @param array $pSelectSql
	 * @param array $pJoinSql
	 * @param array $pWhereSql
	 * @param array $pBindVars
	 * @return void set of 3 strings and array of variables updated by reference
	 */
	public static function getContentListPermissionsSql( $pPermName, &$pSelectSql, &$pJoinSql, &$pWhereSql, &$pBindVars ) {
		global $gBitUser;
		$pJoinSql .= "
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_permissions` lcperm ON (lc.`content_id`=lcperm.`content_id`)
				LEFT OUTER JOIN `".BIT_DB_PREFIX."users_roles_map` urm ON (urm.`role_id`=lcperm.`role_id`) ";
		$pWhereSql .= " AND ( lcperm.perm_name IS null OR ( lcperm.perm_name=? AND urm.user_id=? AND ( (lcperm.is_revoked !=? OR lcperm.is_revoked IS null) OR lc.`user_id`=? ) ) )";
		$pBindVars[] = $pPermName;
		$pBindVars[] = $gBitUser->mUserId;
		$pBindVars[] = "y";
		$pBindVars[] = $gBitUser->mUserId;
	}

	/**
	 * Check is a user has permission to access the object
	 *
	 * @param array $pParamHash
	 * @var integer User Identifier
	 * @param integer Content Itentifier
	 * @param string Content Type GUID
	 * @param string Name of the permission
	 * @return bool true if access is allowed
	 */
	public function checkContentPermission( $pParamHash ) {
		global $gBitUser;

		$ret = false;

		if( !empty( $this->mAdminContentPerm ) && $gBitUser->hasPermission( $this->mAdminContentPerm ) ) {
			// content admin shortcut
			$ret = true;
		} else {
			$selectSql = ''; $joinSql = ''; $whereSql = '';
			$bindVars = [];

			if( !empty( $pParamHash['content_id'] ) ) {
				$bindVars[] = $pParamHash['content_id'];
			} elseif( $this->isValid() ) {
				$bindVars[] = $this->mContentId;
			}

			if( @$this->verifyId( $pParamHash['user_id'] ) ) {
				$whereSql .= " AND lc.`user_id` = ? ";
				$bindVars[] = $pParamHash['user_id'];
			}

			if( !empty( $pParamHash['group_id'] ) ) {
				$whereSql .= " AND lcperm.`group_id` = ? ";
				$bindVars[] = $pParamHash['group_id'];
			}

			if( !empty( $pParamHash['role_id'] ) ) {
				$whereSql .= " AND lcperm.`role_id` = ? ";
				$bindVars[] = $pParamHash['role_id'];
			}

			$permWhereSql = '';
			$this->getContentPermissionsSql( $pParamHash['perm_name'], $selectSql, $joinSql, $permWhereSql, $bindVars );

			if( !empty( $whereSql ) ) {
				$whereSql = preg_replace( '/^[\s]*AND/', '  ', $whereSql );
			}

			$query = "SELECT COUNT(*)
					  FROM `".BIT_DB_PREFIX."liberty_content` lc  $joinSql
					  WHERE lc.`content_id`=? AND ( $whereSql $permWhereSql ) ";
			$ret = $this->mDb->getOne( $query, $bindVars );
		}
		return !empty( $ret );
	}

	/**
	 * Load all permissions assigned to a given object.
	 * This function is mainly used to fetch a list of custom permissions of a given content item.
	 *
	 * @access public
	 */
	public function getContentPermissionsList() {
		global $gBitUser;
		$ret = false;
		if( $this->isValid() ) {
			$query = "
					SELECT lcperm.`perm_name`, lcperm.`is_revoked`, ur.`role_id`, ur.`role_name`, up.`perm_desc`
					FROM `".BIT_DB_PREFIX."liberty_content_permissions` lcperm
						INNER JOIN `".BIT_DB_PREFIX."users_roles` ur ON( lcperm.`role_id`=ur.`role_id` )
						LEFT OUTER JOIN `".BIT_DB_PREFIX."users_permissions` up ON( up.`perm_name`=lcperm.`perm_name` )
					WHERE lcperm.`content_id` = ?";
			$perms = $this->mDb->getAll( $query, [ $this->mContentId ]);
			foreach( $perms as $perm ) {
				$ret[$perm['role_id']][$perm['perm_name']] = $perm;
			}
		}
		return $ret;
	}

	/**
	 * Get a list of content with permissions
	 *
	 * @return array
	 */
	public static function getContentWithPermissionsList() {
		global $gBitSystem;
		$ret = [];
		$query = "
				SELECT lcperm.`perm_name`, lc.`title`, lc.`content_id`, lc.`content_type_guid`, lcperm.`is_revoked`, ur.`role_id`, ur.`role_name`, up.`perm_desc`
				FROM `".BIT_DB_PREFIX."liberty_content_permissions` lcperm
					INNER JOIN `".BIT_DB_PREFIX."users_roles` ur ON( lcperm.`role_id`=ur.`role_id` )
					INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON( lcperm.`content_id`=lc.`content_id` )
					LEFT OUTER JOIN `".BIT_DB_PREFIX."users_permissions` up ON( up.`perm_name`=lcperm.`perm_name` )
				ORDER BY ".$gBitSystem->mDb->convertSortmode( 'content_type_guid_asc' ).", ".$gBitSystem->mDb->convertSortmode( 'title_asc' );

		$perms = $gBitSystem->mDb->getAll( $query );
		foreach( $perms as $perm ) {
			$ret[$perm['content_type_guid']][$perm['content_id']][] = $perm;
		}
		return $ret;
	}

	/**
	 * Expunge Content Permissions
	 *
	 * @access public
	 * @return bool true on success, false on failure - mErrors will contain reason for failure
	 */
	public function expungeContentPermissions() {
		$ret = false;
		if( $this->isValid() ) {
			$query = "DELETE FROM `".BIT_DB_PREFIX."liberty_content_permissions` WHERE `content_id` = ?";
			$ret = $this->mDb->query( $query, [ $this->mContentId ]);
		}
		return $ret;
	}

	/**
	 * Function that determines if this content specified permission for the current gBitUser, and will throw a fatal error if not.
	 *
	 * @param string Name of the permission to check
	 * @param string Message if permission denigned
	 */
	public function verifyUserPermission( $pPermName, $pFatalMessage = null ) {
		$ret = true;
		if( $this->isValid() && !$this->hasUserPermission( $pPermName ) ) {
			global $gBitSystem;
			$gBitSystem->fatalPermission( $pPermName, $pFatalMessage );
		}
		return $ret;
	}

	/**
	 * public function that determines if this content specified permission for the current gBitUser.
	 * Assigned content perms override the indvidual global perms, so the result is the union of the global permission set + overridden individual content perms
	 *
	 * @param string Name of the permission to check
	 * @param string Check access control service if available
	 * @param string return default user permission setting when no content perms are set
	 * @return bool true if user has permission to access file
	 */
	function hasUserPermission( $pPermName, $pVerifyAccessControl=true ) {
		global $gBitUser;
		$ret = false;
		if( !$this->isValid() ) {
			// return default user permission setting when no content is loaded
			$ret = $gBitUser->hasPermission( $pPermName );
		} elseif( !$gBitUser->isRegistered() || !( $ret = $this->isOwner() || $ret = $gBitUser->isAdmin() )) {
			if( $gBitUser->isAdmin() || $gBitUser->hasPermission( $this->mAdminContentPerm )) {
				$ret = true;
			} else {
				if( $pVerifyAccessControl ) {
					$this->verifyAccessControl();
				}
				$checkPerms = $this->getUserPermissions();
				if ( !empty( $checkPerms ) ) {
					// Do they have the admin permission or the one we want?
					if ( !empty( $checkPerms[$this->mAdminContentPerm] ) ) {
						$ret = true;
					} elseif ( !empty( $checkPerms[$pPermName] ) ) {
						$ret = true;
					}
				} else {
					// return default user permission setting when no content perms are set
					$ret = $gBitUser->hasPermission( $pPermName );
				}
			}
		}
		return $ret;
	}

	/**
	 * Determine if current user has the ability to administer this type of content
	 *
	 * @return bool True if user has this type of content administration permission
	 */
	public function hasAdminPermission( $pVerifyAccessControl=true ) {
		return $this->hasUserPermission( $this->mAdminContentPerm, $pVerifyAccessControl ) ;
	}

	// === verifyAdminPermission
	/**
	 * This code was duplicated _EVERYWHERE_ so here is an easy template to cut that down.
	 * It will verify if a given user has a given $permission and if not, it will display the error template and die()
	 * @param $pVerifyAccessControl check access control service if available
	 * @return bool true if permitted, method will fatal out if not
	 * @access public
	 */
	function verifyAdminPermission( $pVerifyAccessControl=true ) {
		global $gBitSystem;
		if( $this->hasAdminPermission( $pVerifyAccessControl ) ) {
			return true;
		}
			$gBitSystem->fatalPermission( $this->mAdminContentPerm );

		return false;
	}

	/**
	 * Determine if current user has the ability to delete/expunge this type of content
	 *
	 * @return bool True if user has this type of content expunge permission
	 */
	public function hasExpungePermission( $pVerifyAccessControl=true ) {
		return $this->hasUserPermission( $this->mExpungeContentPerm, $pVerifyAccessControl );
	}

	// === verifyExpungePermission
	/**
	 * It will verify if a given user has a given $permission and if not, it will display the error template and die()
	 * @param $pVerifyAccessControl check access control service if available
	 * @return bool true if permitted, method will fatal out if not
	 */
	public function verifyExpungePermission( $pVerifyAccessControl=true ) {
		global $gBitSystem;
		if( $this->hasExpungePermission( $pVerifyAccessControl ) ) {
			return true;
		}
			$gBitSystem->fatalPermission( $this->mExpungeContentPerm );

		return false;
	}

	/**
	 * Determine if current user has the ability to edit this type of content
	 *
	 * @return bool True if user has this type of content administration permission
	 */
	public function hasUpdatePermission( $pVerifyAccessControl=true ) {
		return $this->hasUserPermission( $this->mUpdateContentPerm, $pVerifyAccessControl );
	}

	/**
	 * Deprecated, use hasUpdatePermission
	 *
	 * @return bool True if user has this type of content administration permission
	 */
	function hasEditPermission( $pVerifyAccessControl=true, $pCheckGlobalPerm=true ) {
		KernelTools::deprecated( "LibertyContent::hasEditPermission has been replaced with LibertyContent::hasUpdatePermission and pCheckGlobal has been change to always be the case" );
		return $this->hasUpdatePermission( $pVerifyAccessControl );
	}

	// === verifyUpdatePermission
	/**
	 * This code was duplicated _EVERYWHERE_ so here is an easy template to cut that down.
	 * It will verify if a given user has a given $permission and if not, it will display the error template and die()
	 * @param $pVerifyAccessControl check access control service if available
	 * @return bool true if permitted, method will fatal out if not
	 * @access public
	 */
	public function verifyUpdatePermission( $pVerifyAccessControl=true ) {
		global $gBitSystem;
		if( $this->hasUpdatePermission( $pVerifyAccessControl ) ) {
			return true;
		}
			$gBitSystem->fatalPermission( $this->mUpdateContentPerm );

		return false;
	}

	// === verifyEditPermission
	/**
	 * Deprecated, use verifyUpdatePermission
	 */
	public function verifyEditPermission( $pVerifyAccessControl=true, $pCheckGlobalPerm=true ) {
		KernelTools::deprecated( "LibertyContent::verifyEditPermission has been replaced with LibertyContent::verifyUpdatePermission and pCheckGlobal has been change to always be the case" );
		$this->verifyUpdatePermission( $pVerifyAccessControl );
	}

	/**
	 * Determine if current user has the ability to craete this type of content
	 *
	 * @return bool True if user has this type of content administration permission
	 */
	public function hasCreatePermission( $pVerifyAccessControl=true ) {
		return $this->hasUserPermission( $this->mCreateContentPerm, $pVerifyAccessControl );
	}

	// === verifyCreatePermission
	/**
	 * Determine if current user has the ability to create this type of content
	 * Note this will always return falseif the content isValid
	 *
	 * @return bool True if user has this type of content administration permission
	 **/
	public function verifyCreatePermission( $pVerifyAccessControl=true ) {
		global $gBitSystem;
		if( !$this->isValid() && $this->hasCreatePermission( $pVerifyAccessControl ) ) {
			return true;
		}
			$gBitSystem->fatalPermission( $this->mCreateContentPerm );

		return false;
	}

	/**
	 * Determine if current user has the ability to view this type of content
	 * Note that this will always return true if you haven't set the mViewContentPerm in your class
	 *
	 * @return bool True if user has this type of content administration permission
	 */
	public function hasViewPermission( $pVerifyAccessControl=true ) {
		return $this->hasUpdatePermission( $pVerifyAccessControl ) || empty( $this->mViewContentPerm ) || $this->hasUserPermission( $this->mViewContentPerm, $pVerifyAccessControl );
	}

	// === verifyViewPermission
	/**
	 * This code was duplicated _EVERYWHERE_ so here is an easy template to cut that down.
	 * It will verify if a given user has a given $permission and if not, it will display the error template and die()
	 * @param $pVerifyAccessControl check access control service if available
	 * @return bool true if permitted, method will fatal out if not
	 * @access public
	 */
	public function verifyViewPermission( $pVerifyAccessControl=true ) {
		global $gBitSystem;
		if( $this->hasViewPermission( $pVerifyAccessControl ) ) {
			return true;
		}
			$gBitSystem->fatalPermission( $this->mViewContentPerm );

		return false;
	}

	/**
	 * Determine if current user has the ability to post comments to this type of content
	 *
	 * @return bool True if user has this type of content administration permission
	 */
	public function hasPostCommentsPermission( $pVerifyAccessControl=true ) {
		return $this->hasUserPermission( 'p_liberty_post_comments', $pVerifyAccessControl );
	}

	// === verifyPostCommentsPermission
	/**
	 * It will verify if a given user has a given $permission and if not, it will display the error template and die()
	 * @param $pVerifyAccessControl check access control service if available
	 * @return bool true if permitted, method will fatal out if not
	 * @access public
	 */
	public function verifyPostCommentsPermission( $pVerifyAccessControl=true ) {
		global $gBitSystem;
// @TODO Missing function
/*		if( $this->hasPostCommentPermission( $pVerifyAccessControl ) ) {
			return true;
		} else {
			$gBitSystem->fatalPermission( 'p_liberty_post_comments' );
		}
*/
		return false;
	}

	/**
	 * Get specific permissions for the specified user for this content
	 *
	 * @return array of all permissions for the current user joined with perms
	 *         for the current content. This should handle cases where
	 *         non-default permissions is assigned, default permission is
	 *         removed, and duplicate default permissions where one team's perm
	 *         is revoked, but another is still permitted. If the permission is
	 *         revoked, is_revoked will be set to 'y'
	 */
	public function getUserPermissions() {
		global $gBitUser;

		$userId = $gBitUser->mUserId;
		// Prevent null entires when creating database
		if( !is_numeric( $userId ) ) $userId = 0;
		if( !is_numeric( $this->mContentId ) ) $this->mContentId = 0;
		if( !isset( $this->mUserContentPerms )) {
			// get the default permissions for specified user
			$query = "
					SELECT urp.`perm_name` as `hash_key`, 1 as `role_perm`, urp.`perm_name`, urp.`perm_value`, urp.`role_id`
					FROM `".BIT_DB_PREFIX."users_roles_map` urm
						LEFT JOIN `".BIT_DB_PREFIX."users_role_permissions` urp ON(urm.`role_id`=urp.`role_id`)
						LEFT JOIN `".BIT_DB_PREFIX."liberty_content_permissions` lcp ON(lcp.`role_id`=urm.`role_id` AND lcp.`content_id`=? AND urp.`perm_name`=lcp.`perm_name`)
					WHERE (urm.`user_id`=? OR urm.`user_id`=?) AND lcp.`perm_name` IS null";

			if( !$defaultPerms = $this->mDb->getAssoc( $query, [ $this->mContentId, $userId, ANONYMOUS_USER_ID ] ) ) {
				$defaultPerms = [];
			}
			$query = "
					SELECT lcp.`perm_name` AS `hash_key`, lcp.*
					FROM `".BIT_DB_PREFIX."liberty_content_permissions` lcp
						INNER JOIN `".BIT_DB_PREFIX."users_roles_map` urm ON(lcp.role_id=urm.role_id)
						LEFT JOIN `".BIT_DB_PREFIX."users_role_permissions` urp ON(urm.role_id=urp.role_id AND urp.role_id!=lcp.role_id AND urp.perm_name=lcp.perm_name)
					WHERE lcp.content_id=? AND (urm.user_id=? OR urm.user_id=?) AND lcp.is_revoked IS null";

			if( !$nonDefaultPerms = $this->mDb->getAssoc( $query, [ $this->mContentId, $userId, ANONYMOUS_USER_ID ] ) ) {
				$nonDefaultPerms = [];
			}

			$this->mUserContentPerms = array_merge( $defaultPerms, $nonDefaultPerms );

			$this->invokeServices( 'content_user_perms_function' );
		}

		return $this->mUserContentPerms;
	}

	/**
	 * Store a permission for the object that has been loaded in the permission database
	 *
	 * Any old copy of the permission is deleted prior to loading the new copy
	 * @param integer $pTeamId Group Identifier
	 * @param string Name of the permission
	 * @param integer Content Itentifier
	 * @return bool true ( will not currently report a failure )
	 */
	public function storePermission( $pTeamId, $pPermName, $pIsRevoked=false, $pContentId=null ){
		$ret = false;
		$pContentId = $pContentId == null?$this->mContentId:$pContentId;
		if( BitBase::verifyId( $pTeamId ) && !empty( $pPermName ) && BitBase::verifyId( $pContentId ) ) {
			$this->removePermission( $pTeamId, $pPermName, $pContentId );
			$storeHash = [
				'perm_name' => $pPermName,
				'content_id' => $pContentId,
			];
			$storeHash['role_id'] = $pTeamId;
			// check to see if this is an exclusion
			if( $pIsRevoked ) {
				$storeHash['is_revoked'] = 'y';
			}
			$ret = $this->mDb->associateInsert( BIT_DB_PREFIX."liberty_content_permissions", $storeHash );
		}
		return $ret;
	}

	/**
	 * Remove a permission to access the content
	 *
	 * @param integer Group Identifier
	 * @param string Name of the permission
	 * @return bool true ( will not currently report a failure )
	 */
	public function removePermission( $pTeamId, $pPermName, $pContentId=null ) {
		$pContentId = $pContentId == null?$this->mContentId:$pContentId;
		if( BitBase::verifyId( $pTeamId ) && !empty( $pPermName ) && BitBase::verifyId( $pContentId ) ) {
			$query = "
				DELETE FROM `".BIT_DB_PREFIX."liberty_content_permissions`
				WHERE `role_id` = ? and `content_id` = ? and `perm_name` = ?";
			$bindVars = [ $pTeamId, $pContentId, $pPermName ];
			$result = $this->mDb->query( $query, $bindVars );
		}
		return true;
	}

	/**
	 * Check to see if this permission is already in the global permissions table.
	 *
	 * @param array $pTeamId
	 * @param array $pPermName
	 * @access public
	 * @return bool true if present, false if not
	 */
	public function isExcludedPermission( $pTeamId, $pPermName ) {
		if( BitBase::verifyId( $pTeamId ) && !empty( $pPermName )) {
			$query = "SELECT `perm_name` FROM `".BIT_DB_PREFIX."users_role_permissions` WHERE `role_id` = ? AND `perm_name` = ?";
			return $this->mDb->getOne( $query, [ $pTeamId, $pPermName ] ) == $pPermName;
		}
		return false;
	}

	// =-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-= Preferences Functions

	/**
	 * Returns the content preferences value for the passed in key.
	 *
	 * @param string Hash key for the mPrefs value
	 * @param string Default value to return if the preference is empty
	 * @param int Optional content_id for arbitrary content preference
	 */
	public static function getContentPreference( $pContentId, $pPrefName, $pPrefDefault=null ) {
		global $gBitDb;
		$ret = null;

		if( parent::verifyId( $pContentId ) && !empty( $pPrefName )) {
			// Get a user preference for an arbitrary user
			$sql = "SELECT `pref_value` FROM `".BIT_DB_PREFIX."liberty_content_prefs` WHERE `content_id`=? AND `pref_name`=?";

			if( !$ret = $gBitDb->getOne( $sql, [ $pContentId, $pPrefName ] ) ) {
				$ret = $pPrefDefault;
			}
		}
		return $ret;
	}

	/**
	 * Returns the content preferences value for the passed in key.
	 *
	 * @param string Hash key for the mPrefs value
	 * @param string Default value to return if the preference is empty
	 * @param int Optional content_id for arbitrary content preference
	 */
	public function getPreference( $pPrefName, $pPrefDefault=null ) {
		global $gBitDb;
		$ret = null;

		if( $this->isValid() ) {
			if( is_null( $this->mPrefs ) ) {
				$this->loadPreferences();
			}
			$ret = isset( $this->mPrefs ) && isset( $this->mPrefs[$pPrefName] ) ? $this->mPrefs[$pPrefName] : $pPrefDefault;
		}
		return $ret;
	}

	/**
	 * loadPreferences of the currently loaded object or pass in to get preferences of a specific content_id
	 *
	 * @param numeric $pContentId content_id of the item we want the prefs from (optional)
	 * @access public
	 * @return array of preferences if $pContentId is set or pass preferences on to $this->mPrefs
	 */
	public function loadPreferences( $pContentId = null ) {
		global $gBitSystem;
		if( BitBase::verifyId( $pContentId )) {
			return $gBitSystem->mDb->getAssoc( "SELECT `pref_name`, `pref_value` FROM `".BIT_DB_PREFIX."liberty_content_prefs` WHERE `content_id`=?", [ $pContentId ]);
		} elseif( $this->isValid() ) {
			// If no results, getAssoc will return an empty array (ie not a true null value) so getPreference can tell we have attempted a load
			$this->mPrefs = @$this->mDb->getAssoc( "SELECT `pref_name`, `pref_value` FROM `".BIT_DB_PREFIX."liberty_content_prefs` WHERE `content_id`=?", [ $this->mContentId ]);
		}
		return [];
	}

	/**
	 * Set a hash value in the mPrefs hash. This does *NOT* store the value in the database. It does no checking for existing or duplicate values. the main point of this function is to limit direct accessing of the mPrefs hash. I will probably make mPrefs private one day.
	 *
	 * @param string Hash key for the mPrefs value
	 * @param string Value for the mPrefs hash key
	 */
	public function setPreference( $pPrefName, $pPrefValue ) {
		$this->mPrefs[$pPrefName] = $pPrefValue;
	}

	/**
	 * Saves a preference to the liberty_content_prefs database table with the given pref name and value. If the value is null, the existing value will be delete and the value will not be saved. However, a zero will be stored. This will update the mPrefs hash.
	 *
	 * @param string Hash key for the mPrefs value
	 * @param string Value for the mPrefs hash key
	 */
	public function storePreference( $pPrefName, $pPrefValue = null ) {
		$ret = false;
		if( LibertyContent::isValid() ) {
			$this->StartTrans();
			$query    = "DELETE FROM `".BIT_DB_PREFIX."liberty_content_prefs` WHERE `content_id`=? AND `pref_name`=?";
			$bindvars = [ $this->mContentId, $pPrefName ];
			$result   = $this->mDb->query($query, $bindvars);
			if( !is_null( $pPrefValue )) {
				$query      = "INSERT INTO `".BIT_DB_PREFIX."liberty_content_prefs` (`content_id`,`pref_name`,`pref_value`) VALUES(?, ?, ?)";
				$bindvars[] = substr( $pPrefValue, 0, 510 );
				$result     = $this->mDb->query( $query, $bindvars );
				$this->mPrefs[$pPrefName] = $pPrefValue;
			}
			$this->mPrefs[$pPrefName] = $pPrefValue;
			$this->CompleteTrans();
			$this->clearFromCache();
		}
		return $ret;
	}

	/**
	 * Register the content type for reference
	 *
	 * @param string Content Type GUID
	 * @param array Array of content type data
	 * Populates the mType array with the following entries
	 * string	content_type_guid
	 * string
	 */
	public function registerContentType( $pContentGuid, $pTypeParams ) {
		global $gLibertySystem;
		$gLibertySystem->registerContentType( $pContentGuid, $pTypeParams );
		$this->mType = $pTypeParams;
		$this->mContentTypeGuid = $pContentGuid;
		$pkg = $pTypeParams['handler_package'] ?? '';
		$this->mPackageGuid = ( $pkg && $pkg !== $pContentGuid ) ? $pkg : '';
		$this->mXrefType = null;
	}

	/**
	 * Increment the content item hit flag by 1
	 *
	 * @return bool true ( will not currently report a failure )
	 */
	public function addHit() {
		global $gBitUser,$gBitSystem;
		if( empty( $_REQUEST['post_comment_submit'] ) && empty( $_REQUEST['post_comment_request'] ) ) {
			if( BitBase::verifyId( $this->mContentId ) && (( $gBitUser->isRegistered() && !$this->isOwner() ) || ( $gBitUser->getField( 'user_id' ) == ANONYMOUS_USER_ID )) && ( $gBitSystem->isFeatureActive( 'users_count_admin_pageviews' ) || !$gBitUser->isAdmin() ) ) {
				$now = $gBitSystem->getUTCTime();
				try {
					$this->mDb->query( "UPDATE `".BIT_DB_PREFIX."liberty_content_hits` SET `hits`=`hits`+1, `last_hit`=? WHERE `content_id`=?", [ $now, $this->mContentId ] );
					if( $this->mDb->Affected_Rows() == 0 ) {
						$this->mDb->query( "INSERT INTO `".BIT_DB_PREFIX."liberty_content_hits` (`hits`,`last_hit`,`content_id`) VALUES (1,?,?)", [ $now, $this->mContentId ] );
					}
				} catch( \Exception $e ) {
					// Race: concurrent request inserted between our UPDATE (0 rows) and INSERT — harmless
				}
			}
		}
		return true;
	}

	/**
	 * Set Hits and Last Hit
	 *
	 * @return bool true ( will not currently report a failure )
	 */
	public function setHits($pHits, $pLastHit=0) {
		if( $this->mContentId && !empty($pHits) ) {
			$query = "UPDATE `".BIT_DB_PREFIX."liberty_content_hits` SET `hits`= ?, `last_hit`= ? WHERE `content_id` = ?";
			$result = $this->mDb->query( $query, [ $pHits, $pLastHit, $this->mContentId ] );
			$affected_rows = $this->mDb->Affected_Rows();
			if( !$affected_rows ) {
				$query = "INSERT INTO `".BIT_DB_PREFIX."liberty_content_hits` ( `hits`, `last_hit`, `content_id` ) VALUES (?,?,?)";
				$result = $this->mDb->query( $query, [ $pHits, $pLastHit, $this->mContentId ] );
			}
		}
		return true;
	}

	/**
	 * Get Hits and Last Hit
	 *
	 * @return bool true ( will not currently report a failure )
	 */
	public function getHits() {
		if( $this->mContentId  ) {
			$query = "SELECT `hits`,`last_hit` FROM `".BIT_DB_PREFIX."liberty_content_hits` where `content_id` = ?";
			$row = $this->mDb->getRow( $query, [ $this->mContentId ] );
			if ( !empty($row) ) {
				$this->mInfo['hits'] = $row['hits'];
				$this->mInfo['last_hit'] = $row['last_hit'];
			}
		}
		return true;
	}

	/**
	 * Create the generic title for a content item
	 *
	 * This can be overwriten by extended classes to provide an appropriate title string
	 * @param array pHash type hash of data to be used to provide base data
	 * @return string Descriptive title for the page
	 */
	public static function getTitleFromHash( &$pHash, $pDefault=true ) {
		$ret = '';
		if( !empty( $pHash['title'] ) ) {
			$ret = $pHash['title'];
		} elseif( $pDefault && !empty( $pHash['content_name'] ) ) {
			$ret = $pHash['content_name'];
		}
		return $ret;
	}

	/**
	 * Create the generic title for a content item
	 *
	 * This will normally be overwriten by extended classes to provide
	 * an appropriate title string
	 * @return string Descriptive title for the page
	 */
	public function getTitle() {
		$ret = null;
		if( $this->isValid() ) {
			$ret = static::getTitleFromHash( $this->mInfo );
		}
		return $ret;
	}

	/**
	 * Generic title/item search across one or more content types, for JSON
	 * autocomplete endpoints (e.g. contact/includes/lookup_contact.php,
	 * stock/includes/lookup_component.php). No permission check — callers gate
	 * access themselves before calling this.
	 *
	 * @param string[]    $pTypes  content_type_guid values to search within
	 * @param string      $pLike   search substring (matched case-insensitively)
	 * @param string|null $pItem   also OR-match against this xref item's xkey,
	 *                             and return it as 'xkey' on each row
	 * @param int         $pLimit  max rows returned
	 * @param string|null $pList   only content holding a live row of this managed-list item: 'stock' (any entry) or
	 *                             'stock:pcb' (that entry or one below it), see liberty_xref_list
	 * @return array[]  {content_id, title[, xkey]}
	 */
	public static function lookupTitles( array $pTypes, string $pLike, ?string $pItem = null, int $pLimit = 30, ?string $pList = null ): array {
		global $gBitDb;
		$like = '%'.strtolower( $pLike ).'%';
		$typePlaceholders = implode( ',', array_fill( 0, count( $pTypes ), '?' ) );
		$listSql  = '';
		$listBind = [];
		if( $pList !== null && $pList !== '' ) {
			$bits     = explode( ':', $pList, 2 );
			$listSql  = " AND EXISTS ( SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref` lxl WHERE lxl.`content_id` = lc.`content_id` AND lxl.`item` = ? AND lxl.`end_date` IS NULL";
			$listBind = [ $bits[0] ];
			if( isset( $bits[1] ) && $bits[1] !== '' ) {
				$codes    = liberty_xref_list_codes( $bits[0], $bits[1] );
				$listSql .= " AND lxl.`xkey` IN (".implode( ',', array_fill( 0, count( $codes ), '?' ) ).")";
				$listBind = array_merge( $listBind, $codes );
			}
			$listSql .= " )";
		}

		if( $pItem ) {
			$rows = $gBitDb->getArray(
				"SELECT FIRST $pLimit lc.content_id, lc.title,
					(SELECT FIRST 1 x.xkey FROM `".BIT_DB_PREFIX."liberty_xref` x
					 WHERE x.content_id = lc.content_id AND x.item = ?) AS xkey
				 FROM `".BIT_DB_PREFIX."liberty_content` lc
				 WHERE lc.content_type_guid IN ($typePlaceholders)
				   AND (LOWER(lc.title) LIKE ? OR EXISTS (
					SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref` x
					WHERE x.content_id = lc.content_id AND x.item = ? AND LOWER(x.xkey) LIKE ?
				   ))$listSql
				 ORDER BY lc.title",
				[ $pItem, ...$pTypes, $like, $pItem, $like, ...$listBind ]
			);
		} else {
			$rows = $gBitDb->getArray(
				"SELECT FIRST $pLimit lc.content_id, lc.title
				 FROM `".BIT_DB_PREFIX."liberty_content` lc
				 WHERE lc.content_type_guid IN ($typePlaceholders) AND LOWER(lc.title) LIKE ?$listSql
				 ORDER BY lc.title",
				[ ...$pTypes, $like, ...$listBind ]
			);
		}
		return array_values( $rows ?? [] );
	}

	/**
	 * Resolve a content_id from a typeahead pick, falling back to an exact
	 * title match — "the user either picked a suggestion (trust it, but verify
	 * it's still the right type rather than a tampered/stale id) or typed a
	 * title with nothing picked (fall back to an exact match within that
	 * type)". Returns 0 if neither resolves, leaving "create a new one" to the
	 * caller. Found hand-rolled identically (same SQL, same comments) across
	 * `food/edit_movement.php`, `edit_assembly.php`, `add_assembly_item.php` —
	 * stock's movement add had the simpler title-only half of this (never
	 * sent a picked id at all).
	 *
	 * @param int|null $pPickedId        candidate content_id from the dropdown, or null/0 if none picked
	 * @param string   $pTitle           typed title, used for the exact-match fallback
	 * @param string   $pContentTypeGuid content type the resolved id must belong to
	 * @return int  resolved content_id, or 0 if nothing matched
	 */
	public static function resolveContentIdByTitle( ?int $pPickedId, string $pTitle, string $pContentTypeGuid ): int {
		global $gBitDb;
		if( $pPickedId ) {
			$valid = (bool)$gBitDb->getOne(
				"SELECT 1 FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ? AND `content_type_guid` = ?",
				[ $pPickedId, $pContentTypeGuid ]
			);
			if( $valid ) {
				return $pPickedId;
			}
		}
		return (int)$gBitDb->getOne(
			"SELECT lc.`content_id` FROM `".BIT_DB_PREFIX."liberty_content` lc
			 WHERE lc.`content_type_guid` = ? AND lc.`title` = ?",
			[ $pContentTypeGuid, $pTitle ]
		);
	}

	/**
	 * Find content_id(s) whose xref for $pItem matches $pValue exactly, checking
	 * both xkey and xkey_ext. The exact-match counterpart to lookupTitles()'s
	 * substring search — for callers that have a known value (an email address,
	 * a code) and need to know which content item(s) it belongs to.
	 *
	 * @param string $pItem   xref item code (e.g. '#E' for email)
	 * @param string $pValue  exact value to match
	 * @return int[]  matching content_id values
	 */
	public static function lookupByXref( string $pItem, string $pValue ): array {
		global $gBitDb;
		return $gBitDb->getCol(
			"SELECT content_id FROM `".BIT_DB_PREFIX."liberty_xref` WHERE item = ? AND (xkey = ? OR xkey_ext = ?)",
			[ $pItem, $pValue, $pValue ]
		) ?: [];
	}

	/**
	 * List content of a given type that has a live (non-archived) xref row for
	 * a specific item — "which contactbusiness rows are tagged B04/Supplier",
	 * existence only, not a value match like lookupByXref() (the item's own
	 * xkey/xkey_ext is irrelevant here, a pure type-tag has none worth
	 * matching). Found hand-rolled identically across food's own files
	 * (list_components.php, list_pantry.php, edit_movement.php, and the
	 * supplier add page since replaced) for its B04 shop/supplier picker —
	 * none filtered out archived rows, this does.
	 *
	 * @param string $pItem
	 * @param string $pContentTypeGuid
	 * @param string|null $pListCode  for an item whose xkey is an entry of a managed list (liberty_xref_list, named
	 *                                after the item): only rows holding that entry or one of its sub-entries
	 * @return array[]  {content_id, title} rows, ordered by title
	 */
	public static function listContentByXrefItem( string $pItem, string $pContentTypeGuid, ?string $pListCode = null ): array {
		global $gBitDb;
		$codeSql = '';
		$bind    = [ $pItem, time() ];
		if( $pListCode !== null ) {
			$codes   = liberty_xref_list_codes( $pItem, $pListCode );
			$codeSql = " AND lx.`xkey` IN (".implode( ',', array_fill( 0, count( $codes ), '?' ) ).")";
			$bind    = array_merge( $bind, $codes );
		}
		$bind[] = $pContentTypeGuid;
		return $gBitDb->getAll(
			"SELECT DISTINCT lc.`content_id`, lc.`title` FROM `".BIT_DB_PREFIX."liberty_content` lc
			 JOIN `".BIT_DB_PREFIX."liberty_xref` lx ON ( lx.`content_id` = lc.`content_id` AND lx.`item` = ?
			     AND ( lx.`end_date` IS NULL OR lx.`end_date` > ? )$codeSql )
			 WHERE lc.`content_type_guid` = ?
			 ORDER BY lc.`title`",
			$bind
		) ?: [];
	}

	/**
	 * Batch-fetch one item's xkey for several content_ids at once — the reverse
	 * direction of lookupByXref(), for a bulk listing that needs to merge in one
	 * extra xref column per row without an N+1 query per row.
	 *
	 * @param int[]  $pContentIds
	 * @param string $pItem  xref item code
	 * @return array<int,string>  content_id => xkey, only for content_ids with a match
	 */
	public static function lookupXrefValues( array $pContentIds, string $pItem ): array {
		global $gBitDb;
		if( empty( $pContentIds ) ) return [];
		$placeholders = implode( ',', array_fill( 0, count( $pContentIds ), '?' ) );
		return $gBitDb->getAssoc(
			"SELECT content_id, xkey FROM `".BIT_DB_PREFIX."liberty_xref` WHERE item = ? AND content_id IN ($placeholders)",
			[ $pItem, ...$pContentIds ]
		) ?: [];
	}

	/**
	 * Return one content item's first live xref row for whichever item has the
	 * given template (e.g. 'address') — for callers that want "the address" (or
	 * similar) without knowing which specific item code holds it.
	 *
	 * @return array{xkey: ?string, xkey_ext: ?string}|null
	 */
	public static function lookupXrefByTemplate( int $pContentId, string $pTemplate, string $pContentTypeGuid, ?string $pPackageGuid = null ): ?array {
		global $gBitDb;
		$guidFilter = $pPackageGuid
			? "IN ('$pContentTypeGuid', '$pPackageGuid')"
			: "= '$pContentTypeGuid'";
		return $gBitDb->getRow(
			"SELECT FIRST 1 x.xkey, x.xkey_ext FROM `".BIT_DB_PREFIX."liberty_xref` x
			 JOIN `".BIT_DB_PREFIX."liberty_xref_item` i ON i.item = x.item AND i.content_type_guid $guidFilter
			 WHERE x.content_id = ? AND i.template = ? AND ".LibertyXref::currentSql( 'x' ),
			[ $pContentId, $pTemplate ]
		) ?: null;
	}

	/**
	 * Return one content item's first live xref row for a specific item code,
	 * or the first live row matching any of several - "one content_id, one
	 * item (or one of a mutually-exclusive set), give me the row"
	 * (item/xref_id/xkey/xkey_ext/data), the gap between lookupXrefByTemplate()
	 * (one item by template, not code) and lookupXrefValues() (one item's
	 * xkey, across many content_ids). Content-type-scoped per
	 * [[feedback_liberty_xref_item_collision]] - item codes are reused with
	 * different meaning by different content classes.
	 *
	 * @param string|string[] $pItem  a single item code, or an array of
	 *                                mutually-exclusive alternatives (e.g. WT/VOL)
	 * @return array{item: string, xref_id: int, xkey: ?string, xkey_ext: ?string, data: ?string}|null
	 */
	public static function lookupXrefByItem( int $pContentId, $pItem, string $pContentTypeGuid, ?string $pPackageGuid = null ): ?array {
		global $gBitDb;
		$guidFilter = $pPackageGuid
			? "IN ('$pContentTypeGuid', '$pPackageGuid')"
			: "= '$pContentTypeGuid'";
		// $pItem as an array: for a mutually-exclusive item set (EXCLUSIVE,
		// e.g. food's WT/VOL quantity-mode pair) where a caller wants "whichever
		// one is actually set", not one specific code - at most one row can
		// exist across the set, same FIRST 1 semantics either way.
		if( is_array( $pItem ) ) {
			$itemSql = 'IN (' . implode( ',', array_fill( 0, count( $pItem ), '?' ) ) . ')';
			$bindVars = array_merge( [ $pContentId ], $pItem );
		} else {
			$itemSql = '= ?';
			$bindVars = [ $pContentId, $pItem ];
		}
		return $gBitDb->getRow(
			"SELECT FIRST 1 x.item, x.xref_id, x.xkey, x.xkey_ext, x.data FROM `".BIT_DB_PREFIX."liberty_xref` x
			 JOIN `".BIT_DB_PREFIX."liberty_xref_item` i ON i.item = x.item AND i.content_type_guid $guidFilter
			 WHERE x.content_id = ? AND x.item $itemSql AND ".LibertyXref::currentSql( 'x' ),
			$bindVars
		) ?: null;
	}

	/**
	 * Does this content_id have any row under this item — a plain existence
	 * check, no content_type_guid scoping (same reasoning as
	 * insertXrefReadingIfNew(): content_id already scopes to one specific
	 * content item, no cross-package item-code collision risk here). Unlike
	 * lookupXrefByItem() above, deliberately does NOT filter out archived/
	 * expired rows (end_date) — matches the exact behaviour of the hand-
	 * rolled query this replaces, found identically in stock's
	 * view_component.php/edit_component.php (`(bool)$gBitDb->getOne("SELECT
	 * COUNT(*) FROM liberty_xref WHERE content_id=? AND item=?", ...)`); add
	 * an end_date filter here only if a real caller actually needs it.
	 *
	 * @param int             $pContentId
	 * @param string|string[] $pItem  a single item code, or an array of
	 *                                alternatives (same convention as
	 *                                lookupXrefByItem()) — "does any of these
	 *                                exist"
	 * @return bool
	 */
	public static function hasXrefItem( int $pContentId, $pItem ): bool {
		global $gBitDb;
		if( is_array( $pItem ) ) {
			$itemSql  = 'IN (' . implode( ',', array_fill( 0, count( $pItem ), '?' ) ) . ')';
			$bindVars = array_merge( [ $pContentId ], $pItem );
		} else {
			$itemSql  = '= ?';
			$bindVars = [ $pContentId, $pItem ];
		}
		return (bool)$gBitDb->getOne(
			"SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` $itemSql",
			$bindVars
		);
	}

	/**
	 * Reverse lookup: which content_id carries this exact item+xkey value —
	 * e.g. "which stock component has KLID='36A'", "which contact has
	 * SCREF='rapid'". The other direction from every other helper in this
	 * family (those all take content_id in; this takes item+xkey in, gives
	 * content_id out). Found hand-rolled identically in stock's
	 * ImportKitlockerStockPredict.php (case-sensitive) and
	 * ImportSimpleComponent.php's stockImportFindSupplier() (case-
	 * insensitive, wrapped in its own request-scoped cache — that caching
	 * layer is caller-specific, kept there, not duplicated here).
	 *
	 * No content_type_guid scoping, same as hasXrefItem()/
	 * insertXrefReadingIfNew() — but unlike those, item+xkey together (not
	 * content_id) is the whole search key here, so a genuinely colliding
	 * item code reused with the same value across two packages *would*
	 * silently return the wrong package's row. Only safe for item codes a
	 * caller knows are effectively unique enough for this (e.g. Kitlocker's
	 * KLID, a contact SCREF) — not a general-purpose substitute for a real
	 * content_type_guid-scoped query.
	 *
	 * @param string $pItem
	 * @param string $pXkey
	 * @param bool   $pCaseInsensitive
	 * @return int|null
	 */
	public static function lookupContentIdByXrefValue( string $pItem, string $pXkey, bool $pCaseInsensitive = false ): ?int {
		global $gBitDb;
		$xkeySql = $pCaseInsensitive ? 'UPPER(`xkey`) = UPPER(?)' : '`xkey` = ?';
		$contentId = $gBitDb->getOne(
			"SELECT `content_id` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `item` = ? AND $xkeySql",
			[ $pItem, $pXkey ]
		);
		return $contentId ? (int)$contentId : null;
	}

	/**
	 * Insert a new xref row for one timestamped reading, unless a row already
	 * exists for this exact content_id + item + start_date — the "safe to
	 * re-run against an overlapping/refreshed import" dedupe check, found
	 * hand-rolled identically (differing only by item code and value fields)
	 * across 14+ of health's own healthStoreXxx() import functions
	 * (health/import/Import*.php). Computes its own xorder (next in sequence
	 * for this content_id+item) rather than relying on LibertyXref's own
	 * fAddXref auto-increment path, which a READONLY item — as
	 * most reading types are — rejects outright.
	 *
	 * No content_type_guid scoping (unlike lookupXrefByItem()): content_id
	 * already scopes to one specific content item, which only ever has its own
	 * package's items on it, so there's no cross-package item-code collision
	 * risk here the way there is for a lookup keyed by item code alone.
	 *
	 * @param  int    $pContentId
	 * @param  string $pItem       xref item code
	 * @param  int    $pStartDate  unix timestamp of the reading (UTC)
	 * @param  array  $pValues     xkey/xkey_ext/data('edit')/etc. — anything
	 *                             LibertyXref::store()'s own $pParamHash
	 *                             accepts, other than content_id/item/xorder/
	 *                             start_date (set here)
	 * @return bool  true if a new row was inserted, false if one already
	 *               existed for this timestamp (skipped)
	 */
	public static function insertXrefReadingIfNew( int $pContentId, string $pItem, int $pStartDate, array $pValues ): bool {
		global $gBitDb;
		$existing = $gBitDb->getOne(
			"SELECT `xref_id` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = ? AND `start_date` = ?",
			[ $pContentId, $pItem, $pStartDate ]
		);
		if( $existing ) {
			return false;
		}
		$nextXorder = (int)$gBitDb->getOne(
			"SELECT COALESCE( MAX(`xorder`) + 1, 0 ) FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = ?",
			[ $pContentId, $pItem ]
		);
		$xrefHash = array_merge( $pValues, [
			'content_id' => $pContentId,
			'item'       => $pItem,
			'xorder'     => $nextXorder,
			'start_date' => $pStartDate,
		] );
		$xref = new LibertyXref();
		$xref->store( $xrefHash );
		return true;
	}

	/**
	 * Delete every xref row for this content_id + item — bulk, no audit trail
	 * (a genuine DELETE, not stepXref()'s expunge=3 single-row archive/hard-
	 * delete, which needs one specific xref_id, not "every row of this item").
	 * For rebuild-style callers that regenerate a content item's own item-code
	 * rows from scratch each run rather than diffing against what's already
	 * there — re-running with unchanged source data just reproduces the same
	 * rows, so losing history here isn't a real loss. Found hand-rolled
	 * identically in health's RebuildHRDerived.php and food's
	 * FoodAssembly::clearItems().
	 *
	 * @param int             $pContentId
	 * @param string|string[] $pItem  a single item code, or an array of item
	 *                                codes to bulk-delete together in one
	 *                                statement (same convention as
	 *                                lookupXrefByItem()/upsertXrefByContentId())
	 * @return int  rows deleted
	 */
	public static function deleteXrefByItem( int $pContentId, $pItem ): int {
		global $gBitDb;
		if( is_array( $pItem ) ) {
			$itemSql  = 'IN (' . implode( ',', array_fill( 0, count( $pItem ), '?' ) ) . ')';
			$bindVars = array_merge( [ $pContentId ], $pItem );
		} else {
			$itemSql  = '= ?';
			$bindVars = [ $pContentId, $pItem ];
		}
		$gBitDb->query(
			"DELETE FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` $itemSql",
			$bindVars
		);
		return (int)$gBitDb->Affected_Rows();
	}

	/**
	 * Count this content item's "real" xref rows — excluding type markers (any
	 * item whose group has sort_order=0), not by item-code prefix. A prefix-based
	 * exclusion silently breaks the moment items get renamed (found live: contact's
	 * type markers moved from a '$'-prefixed convention to P01/P02/B01-B04, and a
	 * caller still excluding by '$' started counting them as real entries).
	 *
	 * Dual-guid join (see LibertyXrefType's class docblock) — needs $pContentTypeGuid
	 * and, where applicable, $pPackageGuid: an exact-match join silently drops any
	 * item whose group lives at the package level rather than the content type's own
	 * guid, undercounting rather than erroring.
	 */
	public static function countXrefEntries( int $pContentId, string $pContentTypeGuid, ?string $pPackageGuid = null ): int {
		global $gBitDb;
		$guidFilter = $pPackageGuid
			? "IN ('$pContentTypeGuid', '$pPackageGuid')"
			: "= '$pContentTypeGuid'";
		return (int)$gBitDb->getOne(
			"SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref` x
			 JOIN `".BIT_DB_PREFIX."liberty_xref_item` i ON i.item = x.item AND i.content_type_guid $guidFilter
			 JOIN `".BIT_DB_PREFIX."liberty_xref_group` g ON g.x_group = i.x_group AND g.content_type_guid $guidFilter
			 WHERE x.content_id = ? AND g.sort_order > 0",
			[ $pContentId ]
		);
	}

	/**
	 * Get the time this object was created
	 *
	 * @return int Unix epoch of time object was created
	 */
	public function getTimeCreated() {
		$ret = null;
		if( $this->isValid() ) {
			$ret = $this->getField( 'created' );
		}
		return $ret;
	}

	/**
	 * Get the time this object was last modified
	 *
	 * @return int Unix epoch of time object was last modified
	 */
	public function getTimeModified() {
		$ret = null;
		if( $this->isValid() ) {
			$ret = $this->getField( 'last_modified' );
		}
		return $ret;
	}

	/**
	 * Attempt to create a brief description of this object, most useful for <meta name="description" />
	 *
	 * @return string list of aliases
	 */
	public function generateDescription() {
		$ret = '';
		if( $this->isValid() ) {
			if( $this->getField('summary') ) {
				$ret = $this->getField('summary');
			} elseif( $this->getField('data') ) {
				$text = trim( preg_replace('/\s+/', ' ', strip_tags( $this->getParsedData() ?? '' ) ) );
				// 250 to 300 is max description
				$ret = substr( $text, 0, 250 );
			}
		}
		return $ret;
	}

	/**
	 * Attempt to create a collection of relevant words about this object, most useful for <meta name="keywords" />
	 *
	 * @return array list of aliases
	 */
	public function generateKeywords() {
		$ret = [];
		if( $this->isValid() ) {
		}
		return $ret;
	}

	/**
	 * Get array of aliases for this content object
	 *
	 * @return array list of aliases
	 */
	public function getAliases( $pUpperCase = false ) {
		global $gBitSystem;
		$ret = [];
		if( $this->isValid() ) {
			$selectColumn =  $pUpperCase ? $gBitSystem->mDb->getCaseLessColumn('alias_title') : '`alias_title`';
			$ret = $this->mDb->getCol( "SELECT ".$selectColumn." FROM `".BIT_DB_PREFIX."liberty_aliases` lal INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON(lal.`content_id`=lc.`content_id`) WHERE lal.`content_id`=? ", [ $this->mContentId ], BIT_QUERY_CACHE_TIME );
		}
		return $ret;
	}

	/**
	 * Access a content item type GUID
	 *
	 * @return string content_type_guid for the content
	 */
	public function getContentType() {
		$ret = null;
		if( isset( $this->mInfo['content_type_guid'] ) ) {
			$ret = $this->mInfo['content_type_guid'];
		} elseif( $this->mContentTypeGuid ) {
			// for unloaded classes
			$ret = $this->mContentTypeGuid;
		} elseif( $this->mType['content_type_guid'] ) {
			// unloaded content might have this
			$ret = $this->mType['content_type_guid'];
		}
		return $ret;
	}

	/**
	 * Get the display name of the content type
	 * @param boolean $pPlural true will return the plural form of the content type display name
	 * @return string the display name of the content type
	 */
	public function getContentTypeName( $pPlural=false ){
		global $gLibertySystem;
		return $gLibertySystem->getContentTypeName( $this->getContentType(), $pPlural );
	}

	/**
	 * Access a content item content_id
	 *
	 * @return string content_type_guid for the object
	 */
	public function getContentId() {
		$ret = null;
		if( isset( $this->mContentId ) ) {
			$ret = $this->mContentId;
		}
		return $ret;
	}

	/**
	 * Return content type description for this content object.
	 *
	 * @return string content_type_guid description for the object
	 */
	public function getContentDescription() {
		KernelTools::deprecated( 'You are calling the deprecated method getContentDescription, use getContentTypeName( $pPlural )' );
		return $this->getContentTypeName();
	}

	/**
	 * returns a path to the template type requested
	 * this is intended for package override. while not a requirement please use a naming convention of center_<action>_<content_type_guid>.tpl for new tpls
	 *
	 * @param string $pAction the type of template. common types are view and list
	 */
	public function getViewTemplate( $pAction ) {
		$ret = null;
		switch ( $pAction ){
			case "view":
			case "list":
				$ret = "bitpackage:liberty/center_".$pAction."_generic.tpl";
				break;
		}
		return $ret;
	}

	/**
	 * Pure virtual function that returns the include file that should render a page of content of this type
	 * @return string the fully specified path to file to be included
	 */
	public function getRenderFile() {
		return LIBERTY_PKG_INCLUDE_PATH.'display_content_inc.php';
	}

	public function getDisplayLink( $pParamHash, $pLinkText=null, $pAnchor=null ) {
		return self::getDisplayLinkFromHash( $this->mInfo, $pLinkText, $pAnchor );
	}

	/**
	 * Pure virtual function that returns link to display a piece of content
	 *
	 * @param string $pLinkText Text for the link unless overriden by object title
	 * @param array $pParamHash different possibilities depending on derived class
	 * @param string $pAnchor anchor string e.g.: #comment_123
	 * @return string Formated html the link to display the page.
	 */
	public static function getDisplayLinkFromHash( &$pParamHash, $pLinkText=null, $pAnchor=null ) {
		global $gBitSmarty, $gBitweaverExtension;
		$ret = '';

		if( empty( $pLinkText )) {
			if( !empty( $pParamHash['title'] )) {
				$pLinkText = $pParamHash['title'];
			} elseif( !empty( $pParamHash['content_name'] ) ) {
				$pLinkText = "[ ".$pParamHash['content_name']." ]";
			}
		}

		if( empty( $pLinkText )) {
			$pLinkText = "[ ".KernelTools::tra( "No Title" )." ]";
		}

		// we add some more info to the title of the link
		$linkTitle = !empty( $pParamHash['created'] )
			? KernelTools::tra( 'Created' ).': ' . $gBitweaverExtension->smarty_modifier_bit_short_date( $pParamHash['created'] )
			: $pLinkText;

		// finally we are ready to create the full link
		if( !empty( $pParamHash['content_id'] )) {
			$ret = '<a title="'.htmlspecialchars( $linkTitle ).'" href="'.LibertyContent::getDisplayUrlFromHash( $pParamHash ).$pAnchor.'">'.htmlspecialchars( $pLinkText ).'</a>';
		}
		return $ret;
	}

	/**
	 * Not-so-pure virtual function that returns fully qualified URI to a piece of content
	 * @param string Text for DisplayLink function
	 * @param array different possibilities depending on derived class
	 * @return string Formated URL address to display the page.
	 */
	public function getDisplayUri() {
		if( $this->isValid() ) {
			return BIT_ROOT_URI.substr( static::getDisplayUrlFromHash( $this->mInfo ), strlen( BIT_ROOT_URL ) );
		}
		return '';
	}

	/**
	 * Not-so-pure virtual function that returns fully qualified URI to a piece of content
	 * @param string Text for DisplayLink function
	 * @param array different possibilities depending on derived class
	 * @return string Formated URL address to display the page.
	 */
	public static function getDisplayUriFromHash( &$pParamHash ) {
		return BIT_ROOT_URI.substr( static::getDisplayUrlFromHash( $pParamHash ), strlen( BIT_ROOT_URL ) );
	}

	/**
	 * Not-so-pure virtual function that returns Request_URI to a piece of content
	 * @param array $pParamHash a hash of params to add to the url
	 * @return string Formated URL address to display the page.
	 */
	public static function getDisplayUrlFromHash( &$pParamHash ) {
		$ret = null;
		if( BitBase::verifyId( $pParamHash['content_id'] ) ) {
			$ret = BIT_ROOT_URL.'index.php?content_id='.$pParamHash['content_id'];
		}
		return $ret;
	}

	/**
	 * Returns Request URL to a piece of content
	 */
	public function getDisplayUrl() {
		$ret = null;
		if( !empty( $this ) && $this->isValid() ) {
			$ret = static::getDisplayUrlFromHash( $this->mInfo );
		}
		return $ret;
	}

	/**
	 * Returns the create/edit url to a piece of content
	 * @param number $pContentId a valid content id
	 * @param array $pMixed a hash of params to add to the url
	 */
	/**
	 * Hook for packages to enrich a single xref row after it has been loaded.
	 *
	 * Called by edit_xref.php when displaying a single xref for editing. The view path
	 * (list_xref.tpl et al) gets `linked_title`/`linked_data` for free from
	 * LibertyXrefType::loadContent()'s own JOIN — this edit path doesn't go through
	 * that query (single-row `loadXref()` instead), so this base implementation fills
	 * the same `linked_title` in generically whenever `xref` is a real content_id, for
	 * the generic 'link' item template's edit form. Purely additive (a new key, never
	 * removes/changes anything already on the row) — safe as a base-class default.
	 * Override in a package class to add further computed fields (e.g. component pack
	 * size) directly into the row array before it reaches the template; call
	 * `parent::enrichXrefDisplay($pXrefInfo)` first to keep this default.
	 *
	 * @param array &$pXrefInfo  the raw xref row from liberty_xref (mutate in place)
	 */
	public function enrichXrefDisplay( array &$pXrefInfo ): void {
		if( !empty( $pXrefInfo['xref'] ) && BitBase::verifyId( $pXrefInfo['xref'] ) ) {
			$pXrefInfo['linked_title'] = $this->mDb->getOne(
				"SELECT `title` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ?",
				[ $pXrefInfo['xref'] ]
			);
		}
		// A 'list' item: the entries of its managed list (liberty_xref_list, named after the item) for the drop-down.
		if( ( $pXrefInfo['template'] ?? '' ) === 'list' && !empty( $pXrefInfo['item'] ) ) {
			$pXrefInfo['list_entries'] = liberty_xref_list_entries( $pXrefInfo['item'] );
		}
		// A json-list/json-text item (or any item whose definition data carries options): the parsed
		// options, the row's JSON values and the field names to offer, for the shared fields template.
		// A row with no JSON yet starts from the plain columns the item's "legacy" map names.
		$hint = LibertyXrefType::parseItemHint( $pXrefInfo['item_data'] ?? null );
		if( $hint ) {
			$values = json_decode( (string)( $pXrefInfo['data'] ?? '' ), true );
			$values = is_array( $values ) ? $values : [];
			if( !$values && !empty( $hint['legacy'] ) && is_array( $hint['legacy'] ) ) {
				foreach( $hint['legacy'] as $column => $key ) {
					if( (string)( $pXrefInfo[$column] ?? '' ) !== '' ) {
						$values[$key] = $pXrefInfo[$column];
					}
				}
			}
			$pXrefInfo['item_hint']   = $hint;
			$pXrefInfo['json_values'] = $values;
			$pXrefInfo['json_fields'] = !empty( $hint['fields'] ) ? $hint['fields'] : array_keys( $values );
		}
	}

	/**
	 * The title a 'list' item's row shows for its entry code (liberty_xref_list), for the view templates.
	 */
	public function getXrefListTitle( string $pItem, ?string $pCode ): string {
		return (string)$pCode === '' ? '' : liberty_xref_list_title( $pItem, (string)$pCode );
	}

	/**
	 * Resolve the Smarty group template for an xref group.
	 *
	 * Template resolution order (first match wins):
	 *   1. `<package>/templates/xref/<content_type_guid>/view_<template>_group.tpl`
	 *   2. `<package>/templates/xref/view_<template>_group.tpl`
	 *   3. `bitpackage:liberty/list_xref.tpl`  (generic fallback)
	 *
	 * The package is taken from `$this->mType['handler_package']`, defaulting to
	 * 'liberty'.  Pass the value of `$xrefGroup->mTemplate` as `$pTemplate`.
	 * A null or empty template skips straight to the fallback.
	 *
	 * Called from templates as: `$gContent->getXrefListTemplate($xrefGroup->mTemplate)`
	 *
	 * @param string|null $pTemplate  liberty_xref_group.template value
	 * @return string  bitpackage: path to the group template
	 */
	public function getXrefListTemplate( ?string $pTemplate = null ): string {
		if( $pTemplate ) {
			$package  = $this->mType['handler_package'] ?? 'liberty';
			$pkgConst = strtoupper( $package ).'_PKG_PATH';
			if( defined( $pkgConst ) ) {
				$base = constant( $pkgConst ).'templates/xref/';
				$file = 'view_'.$pTemplate.'_group.tpl';
				if( $this->mContentTypeGuid && file_exists( $base.$this->mContentTypeGuid.'/'.$file ) ) {
					return 'bitpackage:'.$package.'/xref/'.$this->mContentTypeGuid.'/'.$file;
				}
				if( file_exists( $base.$file ) ) {
					return 'bitpackage:'.$package.'/xref/'.$file;
				}
			}
		}
		return 'bitpackage:liberty/list_xref.tpl';
	}

	/**
	 * Resolve the Smarty group template for adding to an xref group - same resolution chain as
	 * getXrefListTemplate(), just the 'add' family instead of 'view'. A group whose only item
	 * needs something the generic add_xref.tpl form can't do (e.g. fisheye's 'image' item needs
	 * a real file upload) gets a real override here instead.
	 *
	 * Template resolution order (first match wins):
	 *   1. `<package>/templates/xref/<content_type_guid>/add_<template>_group.tpl`
	 *   2. `<package>/templates/xref/add_<template>_group.tpl`
	 *   3. `bitpackage:liberty/add_xref.tpl`  (generic fallback)
	 *
	 * @param string|null $pTemplate  liberty_xref_group.template value
	 * @return string  bitpackage: path to the group add template
	 */
	public function getXrefAddTemplate( ?string $pTemplate = null ): string {
		if( $pTemplate ) {
			$package  = $this->mType['handler_package'] ?? 'liberty';
			$pkgConst = strtoupper( $package ).'_PKG_PATH';
			if( defined( $pkgConst ) ) {
				$base = constant( $pkgConst ).'templates/xref/';
				$file = 'add_'.$pTemplate.'_group.tpl';
				if( $this->mContentTypeGuid && file_exists( $base.$this->mContentTypeGuid.'/'.$file ) ) {
					return 'bitpackage:'.$package.'/xref/'.$this->mContentTypeGuid.'/'.$file;
				}
				if( file_exists( $base.$file ) ) {
					return 'bitpackage:'.$package.'/xref/'.$file;
				}
			}
		}
		return 'bitpackage:liberty/add_xref.tpl';
	}

	/**
	 * Whether a row's Archive icon is offered. A content class says no for rows that must stay as they are in its own history (a stock
	 * movement's lines, which count towards stock whatever their dates); restoring an archived row is not affected.
	 *
	 * @param array|\ArrayAccess $pXrefInfo  the row as listed (a row array, or the row object on an edit page)
	 */
	public function xrefAllowsArchive( array|\ArrayAccess $pXrefInfo ): bool {
		return true;
	}

	/**
	 * True when this group's own add form (getXrefAddTemplate() found one besides the generic form) works inside the add dialog:
	 * one plain form posting to add_xref.php, no file upload, no script that waits for the page to finish loading. Otherwise
	 * the dialog opens the add page instead.
	 *
	 * @param string|null $pTemplate  liberty_xref_group.template value
	 */
	public function xrefAddInDialog( ?string $pTemplate = null ): bool {
		return false;
	}

	/**
	 * Resolve the Smarty item template for displaying a single xref row (view path).
	 *
	 * Template resolution order (first match wins):
	 *   1. `<package>/templates/xref/<content_type_guid>/view_<template>_item.tpl`
	 *   2. `<package>/templates/xref/view_<template>_item.tpl`
	 *   3. `bitpackage:liberty/xref/view_<template>_item.tpl`
	 *   4. `bitpackage:liberty/xref/view_text_item.tpl`  (hardcoded fallback)
	 *
	 * Defaults to 'text' if `$pTemplate` is null/empty.
	 *
	 * @param string|null $pTemplate  liberty_xref_item.template value
	 * @return string  bitpackage: path to the item view template
	 */
	public function getXrefRecordTemplate( ?string $pTemplate = null ): string {
		$pTemplate = $pTemplate ?: 'text';
		$package  = $this->mType['handler_package'] ?? 'liberty';
		$pkgConst = strtoupper( $package ).'_PKG_PATH';
		if( defined( $pkgConst ) ) {
			$base = constant( $pkgConst ).'templates/xref/';
			$file = 'view_'.$pTemplate.'_item.tpl';
			if( $this->mContentTypeGuid && file_exists( $base.$this->mContentTypeGuid.'/'.$file ) ) {
				return 'bitpackage:'.$package.'/xref/'.$this->mContentTypeGuid.'/'.$file;
			}
			if( file_exists( $base.$file ) ) {
				return 'bitpackage:'.$package.'/xref/'.$file;
			}
		}
		$libertyTpl = LIBERTY_PKG_PATH.'templates/xref/view_'.$pTemplate.'_item.tpl';
		return file_exists( $libertyTpl )
			? 'bitpackage:liberty/xref/view_'.$pTemplate.'_item.tpl'
			: 'bitpackage:liberty/xref/view_text_item.tpl';
	}

	/**
	 * Resolve the Smarty item template for editing a single xref row (edit path).
	 *
	 * Template resolution order (first match wins):
	 *   1. `<package>/templates/xref/<content_type_guid>/edit_<template>_item.tpl`
	 *   2. `<package>/templates/xref/edit_<template>_item.tpl`
	 *   3. `bitpackage:liberty/xref/edit_<template>_item.tpl`
	 *   4. `bitpackage:liberty/edit_xref.tpl`  (hardcoded fallback, page-level, not in xref/)
	 *
	 * Defaults to 'text' if `$pTemplate` is null/empty.
	 *
	 * @param string|null $pTemplate  liberty_xref_item.template value
	 * @return string  bitpackage: path to the item edit template
	 */
	public function getXrefEditTemplate( ?string $pTemplate = null ): string {
		$pTemplate = $pTemplate ?: 'text';
		$package  = $this->mType['handler_package'] ?? 'liberty';
		$pkgConst = strtoupper( $package ).'_PKG_PATH';
		if( defined( $pkgConst ) ) {
			$base = constant( $pkgConst ).'templates/xref/';
			$file = 'edit_'.$pTemplate.'_item.tpl';
			if( $this->mContentTypeGuid && file_exists( $base.$this->mContentTypeGuid.'/'.$file ) ) {
				return 'bitpackage:'.$package.'/xref/'.$this->mContentTypeGuid.'/'.$file;
			}
			if( file_exists( $base.$file ) ) {
				return 'bitpackage:'.$package.'/xref/'.$file;
			}
		}
		if( file_exists( LIBERTY_PKG_PATH.'templates/xref/edit_'.$pTemplate.'_item.tpl' ) ) {
			return 'bitpackage:liberty/xref/edit_'.$pTemplate.'_item.tpl';
		}
		return 'bitpackage:liberty/edit_xref.tpl';
	}

	public function getEditUrl( $pContentId = null, $pMixed = null ){
		global $gLibertySystem;
		$package = $gLibertySystem->mContentTypes[$this->mType['content_type_guid']]['handler_package'];

		$pathConst = strtoupper( $package ).'_PKG_URL';
		$packagePath = defined( $pathConst ) ? constant( $pathConst ) : BIT_ROOT_URL.$package."/";

		if( BitBase::verifyId( $pContentId ) ) {
			$ret = $packagePath.'edit.php?content_id='.$pContentId;
		} elseif( $this->isValid() ) {
			$ret = $packagePath.'edit.php?content_id='.$this->mContentId;
		} else {
			$ret = $packagePath.'edit.php'.(!empty( $pMixed )?"?":"");
		}
		foreach( $pMixed as $key => $value ){
			if( $key != "content_id" || ( $key == "content_id" && BitBase::verifyId( $value ) ) ) {
				$ret .= (isset($amp)?"&":"").$key."=".$value;
			}
			$amp = true;
		}
		return $ret;
	}

	/**
	 * Not-so-pure virtual function that returns Request_URI to the preview.
	 * @param string Text for DisplayLink function
	 * @param array different possibilities depending on derived class
	 * @return string Formated URL address to display the page.
	 */
	public static function getPreviewUrl( $pContentId = 0, $pMixed = null ) {
		if( BitBase::verifyId( $pContentId ) ) {
			$ret = LIBERTY_PKG_URL.'preview.php?content_id='.$pContentId;
		} elseif( BitBase::verifyId( $pMixed['content_id'] ) ) {
			$ret = LIBERTY_PKG_URL.'preview.php?content_id='.$pMixed['content_id'];
//		} elseif( $this->isValid() ) {
//			$ret = LIBERTY_PKG_URL.'preview.php?content_id='.$this->mContentId;
		} else {
			$ret = '#';
		}
		return $ret;
	}

	/**
	 * Not-so-pure virtual function that returns Request_URI to a content's thumbnail representation. It is up to the derived content what exactly this means
	 * If not implemented in the content's class, this class will return null, which is an acceptable case meaning no thumbnail is available.
	 * FisheyeGallery, BitUser might return pictures, BitArticle might return the article topic image, etc.
	 * @param string Size of the url to return - should be a standard thumbnail size such as 'icon', 'avatar', 'small', 'medium', or 'large'
	 * @param array optional $mInfo, such as user_id or products_id, etc
	 * @param int optional $pSecondaryid, such as user_id or products_id, etc
	 * @param int optional contentId tp generate the thumbnail, if empty, the mContentId variable should be used
	 * @return string Formated URL address to display the page.
	 */
	public function getThumbnailUrl( string $pSize = 'small', ?array $mInfo = null, ?int $pSecondaryId = null, ?int $pDefault = null ): string|null {
		if( $this->isValid() ) {
			return $this->getThumbnailUrlFromHash( $this->mInfo, $pSize );
		}
		return '';
	}

	public static function getThumbnailUrlFromHash( array &$pMixed, string $pSize = 'small', ?int $pSecondaryId = null, ?int $pDefault = null ): string {
		$ret = '';
		if( !empty( $pMixed['content_type']['handler_package'] ) ) {
			$pkgName = $pMixed['content_type']['handler_package'];
			if( $pkgPath = constant( strtoupper( $pkgName ).'_PKG_PATH' ) ) {
				if( file_exists( $pkgPath.'icons/pkg_'.$pkgName.'.png' ) ) {
					$ret = constant( strtoupper( $pkgName ).'_PKG_URL' ).'icons/pkg_'.$pkgName.'.png';
				}
			}
		}
		return $ret;
	}

	public function getThumbnailUri( string $pSize='small' ) {
		if( $this->isValid() ) {
			return $this->getThumbnailUriFromHash( $this->mInfo, $pSize );
		}
	}

	public static function getThumbnailUriFromHash( array &$pMixed, string $pSize='small', ?int $pSecondaryId = -2, ?int $pDefault = -2 ): string {
		$ret = static::getThumbnailUrlFromHash( $pMixed, $pSize );
		// Check to make sure we don't have an absolute URI already, which could be the case for custom classes
		if( strpos( $ret, 'http' ) !== 0 ) {
			$ret = STORAGE_HOST_URI.substr( $ret, strlen( BIT_ROOT_URL ) );
		}
		return $ret;
	}

	public function getThumbnailFile( $pSize='small' ) {
		if( $this->isValid() ) {
			return $this->getThumbnailFileFromHash( $this->mInfo, $pSize );
		}
	}

	public static function getThumbnailFileFromHash( array &$pMixed, string $pSize='small', ?int $pSecondaryId = -2, ?int $pDefault = -2 ): string {
		$ret = static::getThumbnailUrlFromHash( $pMixed, $pSize );
		// Check to make sure we don't have an absolute URI already, which could be the case for custom classes
		if( strpos( $ret, 'http' ) !== 0 ) {
			$ret = substr( $ret, strlen( BIT_ROOT_URL ) );
		}
		return BIT_ROOT_PATH.$ret;
	}

	/**
	 * Validate inbound sort_mode parameter
	 * @param array pParamHash hash of parameters for any getList() function
	 * @return array link to display the page.
	 */
	public static function getSortModeFields(): array {
		return [
			'content_id',
			'modifier_user',
			'modifier_real_name',
			'creator_user',
			'creator_real_name',
			'title',
			'content_type_guid',
			'ip',
			'last_modified',
			'created',
			// Missing entirely until 2026-08-26 - any caller passing an event_time-based
			// sort_mode (Calendar::getList() hardcodes 'event_time_asc' for every day/
			// week/month/weeklist view) silently fell through convertSortMode()'s
			// whitelist check to its last_modified_desc default instead, so calendar
			// day-cell item order was never actually chronological - it only looked
			// right when a day's records also happened to have been last-edited in
			// event_time order. Confirmed against real data: last_modified DESC exactly
			// matched the reversed render order for an unfixed day, event_time ASC
			// exactly matched the correct order.
			'event_time',
		];
	}

	/**
	 * Validate inbound sort_mode parameter
	 * @param string pSortHash hash of parameters for any getList() function
	 * @return string the link to display the page.
	 */
	public function convertSortMode( $pSortMode, $pDefault='last_modified_desc', ?array $pFields = null ) {
		if( !static::isValidSortMode( $pSortMode, $pFields ) ) {
			$pSortMode = $pDefault;
		}

		return $this->mDb->convertSortmode( $pSortMode );
	}

	/**
	 * The table aliases a sort_mode may carry in front of its column ('lch.hits_desc'). A class whose list query uses others adds them by overriding this.
	 * Anything else is refused: the alias is pasted into the SQL, and one the query does not have is an 'unknown table' error from the database.
	 */
	public static function getSortModeAliases(): array {
		return [ 'lc', 'lch', 'uu', 'uuc', 'uue' ];
	}

	/**
	 * Whether a sort_mode names a column this list can sort by: an optional known table alias, the column, then _asc or _desc. The request's sort_mode
	 * reaches ORDER BY, and BitDb::convertSortmode() only cleans the characters - it cannot tell that a made-up name is not a column - so every
	 * getList() must pass it through here (convertSortMode() does) rather than call $this->mDb->convertSortmode() on it; PHP method names ignore case,
	 * so the two look alike and the unchecked one is easy to call by mistake.
	 * @param string     $pSortMode the sort_mode as received
	 * @param array|null $pFields   the sortable columns for this query; null for static::getSortModeFields()
	 */
	public static function isValidSortMode( $pSortMode, ?array $pFields = null ): bool {
		// 'random' is a sort in its own right, not a column: BitDb::convertSortmode() turns it into the database's random function. Code sets it
		// (the random pages / images / banner / specials / components modules) and it has to pass.
		if( $pSortMode === 'random' ) {
			return true;
		}
		if( !is_string( $pSortMode ) || !preg_match( '/^(?:([a-z][a-z0-9]*)\.)?([a-z][a-z0-9_]*?)(?:_(?:asc|desc))?$/i', $pSortMode, $m ) ) {
			return false;
		}
		return ( $m[1] === '' || in_array( strtolower( $m[1] ), static::getSortModeAliases(), true ) )
			&& in_array( $m[2], $pFields ?? static::getSortModeFields(), true );
	}

	/**
	 * Liberty override to stuff content_status_id and prepares parameters with default values for any getList function
	 * @param array pListHash hash of parameters for any getList() function
	 * @return array the link to display the page.
	 */
	public static function prepGetList( array &$pListHash ): void {
		global $gBitUser;
		$pListHash['min_content_status_id'] = $gBitUser->isAdmin() ? -9999 : 1;
//		if( !empty( $this ) && is_object( $this ) ) {
//			$pListHash['min_content_status_id'] = $this->hasAdminPermission() ? -999
//				: $this->hasUpdatePermission() ? -99 : 1;
//		}

		if( empty( $pListHash['query_cache_time'] ) ) {
			$pListHash['query_cache_time'] = 0;
		}

		// if sort_mode is not set then use last_modified_desc
		if( !empty( $pListHash['sort_mode'] )) {
			if( is_string( $pListHash['sort_mode'] ) && strpos( $pListHash['sort_mode'], 'hits_' ) === 0 ) {
				// if sort mode is hits_*, then assume liberty content
				$pListHash['sort_mode'] = 'lch.'.$pListHash['sort_mode'];
			} elseif( is_array( $pListHash['sort_mode'] )) {
				foreach( $pListHash['sort_mode'] as $key => $mode ) {
					if( strpos( $mode, 'hits_' ) === 0 ) {
						$pListHash['sort_mode'][$key] = 'lch.'.$mode;
					}
				}
			}
		} else {
			// if sort_mode is not set then use last_modified_desc
			$pListHash['sort_mode'] = 'last_modified_desc';
		}

		// Users without permission can only see their own content listing
		if( $gBitUser->isRegistered() && !$gBitUser->hasPermission( 'p_liberty_list_content' ) ) {
			$pListHash['user_id'] = $gBitUser->mUserId;
		}

		// A content type guid is letters, digits and underscores, at most 16 of them (the column is VARCHAR(16)). A request value that is anything else
		// is junk, and a longer string bound to the column makes Firebird throw "string right truncation" - an uncaught exception, a 500 and a fatal-error
		// mail for every request a scanner sends. Keep what a guid can contain and cut it to 16; the search's "group:" scopes are resolved by the search
		// itself and pass through untouched.
		if( isset( $pListHash['content_type_guid'] ) ) {
			$cleanGuid = static fn( $pGuid ) => is_string( $pGuid ) && !str_starts_with( $pGuid, 'group:' )
				? substr( preg_replace( '/[^A-Za-z0-9_]/', '', $pGuid ), 0, 16 ) : $pGuid;
			$pListHash['content_type_guid'] = is_array( $pListHash['content_type_guid'] )
				? array_map( $cleanGuid, $pListHash['content_type_guid'] ) : $cleanGuid( $pListHash['content_type_guid'] );
		}

		parent::prepGetList( $pListHash );
	}

	/**
	 * Get a list of users who have created entries in the content table
	 *
	 * @param array hash of parameters ( content_type_guid will limit list to a single content type
	 * @return - none the hash is updated via the reference
	 **/
	public function getAuthorList( &$pListHash ) {
		$ret = null;
		$mid = '';

		$bindVars = [];
		if( !empty( $pListHash['content_type_guid'] ) ) {
			$mid .= ' AND lc.`content_type_guid`=? ';
			$bindVars[] = $pListHash['content_type_guid'];
		}

		LibertyContent::prepGetList( $pListHash );
		$query = "SELECT DISTINCT(uu.`user_id`) AS hash_key, uu.`user_id`, SUM( lch.`hits` ) AS `ag_hits`, uu.`login`, uu.`real_name`
				FROM `".BIT_DB_PREFIX."liberty_content` lc INNER JOIN `".BIT_DB_PREFIX."users_users` uu ON( uu.`user_id`=lc.`user_id` )
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_hits` lch
					ON (`lc`.`content_id` =  `lch`.`content_id`)
				WHERE uu.`user_id` != ".ANONYMOUS_USER_ID." AND lch.`hits` > 0 $mid
				GROUP BY uu.`user_id`, uu.`login`, uu.`real_name`
				ORDER BY `ag_hits` DESC";
		$result = $this->mDb->query( $query, $bindVars, $pListHash['max_records'], $pListHash['offset'] );
		while( $aux = $result->fetchRow() ) {
			$ret[] = $aux;
		}
		return $ret;
	}

	/**
	 * Get a list of content ranked by certain criteria set in $pListHash['sort_mode']
	 *
	 * @param array hash of parameters ( content_type_guid will limit list to a single content type
	 * @return - data
	 **/
	public function getContentRanking( $pListHash ) {
		$pListHash['sort_mode'] = !empty( $pListHash['sort_mode'] ) ? $pListHash['sort_mode'] : 'hits_desc';

		if( $pListHash['sort_mode'] == 'top_authors' ) {
			global $gBitUser;
			$ret['data'] = $gBitUser->getAuthorList( $pListHash );
		} else {
			$libertyContent = new LibertyContent();
			$ret['data'] = $libertyContent->getContentList( $pListHash );
		}

		$ret['title']     = !empty( $pListHash['title'] ) ? $pListHash['title'] : KernelTools::tra( "Content Ranking" );
		$ret['attribute'] = !empty( $pListHash['attribute'] ) ? $pListHash['attribute'] : KernelTools::tra( "Hits" );

		return $ret;
	}

	/**
	 * A list-hash value that getContentList() has to paste into the SQL text because it cannot be bound as data -
	 * a column, a table alias, a select expression. Only a plain identifier passes: 'column' is `name`, 'qualified'
	 * is `name` or `alias.name`, 'alias' is `alias.` (a table alias with its dot, as in `lc.`). Anything else
	 * returns '' and the caller leaves that part of the query out, so a hash filled from a request can never carry SQL.
	 *
	 * @param mixed  $pValue
	 * @param string $pKind  'column', 'qualified' or 'alias'
	 */
	private static function listHashIdentifier( $pValue, string $pKind ): string {
		$id = '[A-Za-z_][A-Za-z0-9_]*';
		$pattern = match( $pKind ) {
			// D: "$" must mean the very end, not just before a final newline.
			'column'    => "/^$id$/D",
			'qualified' => "/^$id(\\.$id)?$/D",
			'alias'     => "/^$id\\.$/D",
			default     => '/^$/D',
		};
		return is_string( $pValue ) && preg_match( $pattern, $pValue ) ? $pValue : '';
	}

	/**
	 * Get a list of all content
	 *
	 * @param string $pListHash['content_type_guid'] Content GUID to limit the list to
	 * @param integer $pListHash['max_records'] Number of the first record to access ( used to page the list )
	 * @param integer $pListHash['offset'] Number of records to return
	 * @param string $pListHash['sort_mode'] Name of the field to sort by ( extended by _asc or _desc for sort direction )
	 * @param array $pListHash['find'] List of text elements to filter the results by
	 * @param integer $pListHash[''] User ID - If set, then only the objcets created by that user will be returned
	 * $pListHash['last_modified'] date - modified since
	 * $pListHash['end_date'] date - modified before
	 * @return array An array of mInfo type arrays of content objects
	 **/
	public function getContentList( &$pListHash ) {
		global $gLibertySystem, $gBitSystem, $gBitUser, $gBitSmarty;

		LibertyContent::prepGetList( $pListHash );

		$hashSql = [ 'select' => [], 'join' => [], 'where' => [] ];
		$hashBindVars = [ 'select' => [], 'where' => [], 'join' => [] ];

		if( !empty( $pListHash['content_type_guid'] ) && is_array( $pListHash['content_type_guid'] )) {
			foreach( $pListHash['content_type_guid'] as $contentTypeGuid ) {
				$this->getFilter( $contentTypeGuid, $hashSql, $hashBindVars, $pListHash );
			}
		} elseif( !empty( $pListHash['content_type_guid'] )) {
			$this->getFilter( $pListHash['content_type_guid'], $hashSql, $hashBindVars, $pListHash );
		}

		$selectSql = !empty( $hashSql['select'] ) ? ','.implode( ',', $hashSql['select'] ) : '';

		$joinSql = implode( ' ', $hashSql['join'] );
		if( !empty( $pListHash['join_sql'] ) ) {
			$joinSql .= $pListHash['join_sql'];
		}

		$whereSql = '';
		$bindVars = $hashBindVars['join'] ?? [];
		$this->getServicesSql( 'content_list_sql_function', $selectSql, $joinSql, $whereSql, $bindVars, null, $pListHash );

		if( $pListHash['sort_mode'] == 'size_desc' ) {
			$pListHash['sort_mode'] = 'wiki_page_size_desc';
		}

		if( $pListHash['sort_mode'] == 'size_asc' ) {
			$pListHash['sort_mode'] = 'wiki_page_size_asc';
		}

		$old_sort_mode = '';

		$sortHash = [
			'versions_desc',
			'versions_asc',
			'links_asc',
			'links_desc',
			'backlinks_asc',
			'backlinks_desc',
		];

		if( in_array( $pListHash['sort_mode'], $sortHash ) ) {
			$old_offset = $pListHash['offset'];
			$old_max_records = $pListHash['max_records'];
			$old_sort_mode = $pListHash['sort_mode'];
			$pListHash['sort_mode'] = 'modifier_user_desc';
			$pListHash['offset'] = 0;
			$pListHash['max_records'] = -1;
		}

		if( is_array( $pListHash['find'] ) ) { // you can use an array of titles
			$whereSql .= " AND lc.`title` IN ( ".implode( ',',array_fill( 0,count( $pListHash['find'] ),'?' ) ).") ";
			$bindVars = array_merge( $pListHash['find'], $pListHash['find'] );
		} elseif( !empty( $pListHash['find'] ) && is_string( $pListHash['find'] ) ) { // or a string
			$whereSql .= " AND UPPER(lc.`title`) like ? ";
			$bindVars[] =  '%' . strtoupper( $pListHash['find'] ) . '%';
		}

		if( !empty( $pListHash['content_id_list'] ) ) { // you can use an array of titles
			$whereSql .= " AND lc.`content_id` IN ( ".implode( ',',array_fill( 0,count( $pListHash['content_id_list'] ),'?' ) ).") ";
			$bindVars = array_merge( $bindVars, $pListHash['content_id_list'] );
		}

		// this is necessary to display useful information in the liberty RSS feed
		if( !empty( $pListHash['include_data'] ) ) {
			$selectSql .= ", lc.`data`, lc.`format_guid`";
		}

		// if we want the primary attachment for each object
		if(  $gBitSystem->isFeatureActive( 'liberty_display_primary_attach' )  ){
			$selectSql .= ', lfp.`file_name`, lfp.`mime_type`, la.`attachment_id`, ';
			$joinSql .= "LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_attachments` la ON( la.`content_id` = lc.`content_id` AND la.`is_primary` = 'y' )
						 LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_files` lfp ON( lfp.`file_id` = la.`foreign_id` )";
		}

		// Allow selection based on arbitrary time limits -- used in calendar
		// TODO: We should replace usages of from_date and until_date with this generic setup and depricate those
		// Both are pasted into the SQL (identifiers cannot be bound), so only a plain column name and table alias are used.
		$timeLimitColumn = self::listHashIdentifier( $pListHash['time_limit_column'] ?? '', 'column' );
		if( $timeLimitColumn !== '' ) {
			$timeLimitTable = self::listHashIdentifier( $pListHash['time_limit_table'] ?? '', 'alias' ) ?: 'lc.';
			if( !empty( $pListHash['time_limit_start'] ) ) {
				$whereSql .= " AND ".$timeLimitTable."`".$timeLimitColumn."` >= ? ";
				$bindVars[] = $pListHash['time_limit_start'];
			}
			if( !empty( $pListHash['time_limit_stop'] ) ) {
				$whereSql .= " AND ".$timeLimitTable."`".$timeLimitColumn."` <= ? ";
				$bindVars[] = $pListHash['time_limit_stop'];
			}
		}

		if( @$this->verifyId( $pListHash['user_id'] ?? 0 ) ) {
			$whereSql .= " AND lc.`user_id` = ? ";
			$bindVars[] = $pListHash['user_id'];
		}

		if( @$this->verifyId( $pListHash['link_content_id'] ?? 0 ) ){
			$joinSql .= " INNER JOIN `".BIT_DB_PREFIX."liberty_content_links` lclk ON ( lc.`content_id` = lclk.`to_content_id` )";
			$whereSql .= " AND lclk.`from_content_id` = ? ";
			$bindVars[] = (int)$pListHash['link_content_id'];
		}

		if( $gBitSystem->isFeatureActive( 'liberty_display_status' ) &&  $gBitUser->hasPermission( 'p_liberty_view_all_status' )) {
			$selectSql .= ", lcs.`content_status_id`, lcs.`content_status_name`";
			$joinSql   .= " LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_status` lcs ON ( lc.`content_status_id` = lcs.`content_status_id` )";
			if( !empty( $pListHash['content_status_id'] )) {
				if( $pListHash['content_status_id'] == 'not_available' ) {
					$whereSql .= " AND lcs.`content_status_id` <> ? ";
					$bindVars[] = 50;
				} else {
					$whereSql .= " AND lcs.`content_status_id` = ? ";
					$bindVars[] = (int)$pListHash['content_status_id'];
				}
			}
		}

		// join on specific content_type_guids
		if( !empty( $pListHash['content_type_guid'] ) && is_string( $pListHash['content_type_guid'] ) ) {
			$whereSql .= ' AND lc.`content_type_guid`=? ';
			$bindVars[] = $pListHash['content_type_guid'];
		} elseif( !empty( $pListHash['content_type_guid'] ) && is_array( $pListHash['content_type_guid'] ) ) {
			$whereSql .= " AND lc.`content_type_guid` IN ( ".implode( ',',array_fill ( 0, count( $pListHash['content_type_guid'] ),'?' ) )." )";
			$bindVars = array_merge( $bindVars, $pListHash['content_type_guid'] );
		}

		// exclude by content_type_guids
		if( !empty( $pListHash['exclude_content_type_guid'] ) && is_string( $pListHash['exclude_content_type_guid'] ) ) {
			$whereSql .= " AND lc.`content_type_guid` != ?";
			$bindVars[] = $pListHash['exclude_content_type_guid'];
		} elseif( !empty( $pListHash['exclude_content_type_guid'] ) && is_array( $pListHash['exclude_content_type_guid'] ) ) {
			$whereSql .= " AND lc.`content_type_guid` NOT IN ( ".implode( ',',array_fill ( 0, count( $pListHash['exclude_content_type_guid'] ),'?' ) )." )";
			$bindVars = array_merge( $bindVars, $pListHash['exclude_content_type_guid'] );
		}

		// only display content modified more recently than this (UTC timestamp)
		if( !empty( $pListHash['from_date'] ) ) {
			$whereSql .= ' AND lc.`last_modified` >= ?';
			$bindVars[] = $pListHash['from_date'];
		}

		// only display content modified before this (UTC timestamp)
		if( !empty( $pListHash['until_date'] ) ) {
			$whereSql .= ' AND lc.`last_modified` <= ?';
			$bindVars[] = $pListHash['until_date'];
		}

		// Should results be hashed or sequential indexed
		$hashKeySql = '';
		$hashKey = self::listHashIdentifier( $pListHash['hash_key'] ?? '', 'qualified' );
		if( $hashKey !== '' ) {
			$hashKeySql = $hashKey.' AS `hash_key`, ';
		}

		if( $gBitSystem->isPackageActive( 'gatekeeper' ) ) {
			if( $gBitSystem->isPackageActive( 'fisheye' ) ) {
				// This is really ugly to have in here, and really would be better off somewhere else.
				// However, because of the specific nature of the current implementation of fisheye galleries, I am afraid
				// this is the only place it can go to properly enforce gatekeeper protections. Hopefully a new content generic
				// solution will be available in ReleaseTwo - spiderr
				if( $this->mDb->isAdvancedPostgresEnabled() ) {
// 					$joinSql .= " LEFT OUTER JOIN  `".BIT_DB_PREFIX."fisheye_gallery_image_map` fgim ON (fgim.`item_content_id`=lc.`content_id`)";
					$whereSql .= " AND (SELECT ls.`security_id` FROM connectby('fisheye_gallery_image_map', 'gallery_content_id', 'item_content_id', 'item_content_id', text( lc.`content_id` ), 0, '/')  AS t(`cb_gallery_content_id` int, `cb_item_content_id` int, level int, branch text, pos int), `".BIT_DB_PREFIX."gatekeeper_security_map` cgm,  `".BIT_DB_PREFIX."gatekeeper_security` ls
							WHERE ls.`security_id`=cgm.`security_id` AND cgm.`content_id`=`cb_gallery_content_id` LIMIT 1) IS null";
				}
			}
		}

		$sortHash = [
			'content_id_desc',
			'content_id_asc',
			'modifier_user_desc',
			'modifier_user_asc',
			'modifier_real_name_desc',
			'modifier_real_name_asc',
			'creator_user_desc',
			'creator_user_asc',
			'creator_real_name_desc',
			'creator_real_name_asc',
		];

		if( in_array( $pListHash['sort_mode'], $sortHash ) ) {
			$orderTable = '';
		} elseif( self::listHashIdentifier( $pListHash['order_table'] ?? '', 'alias' ) !== '' ) {
			$orderTable = $pListHash['order_table'];
		} elseif( !empty( $pListHash['sort_mode'] ) && strtolower( substr( $pListHash['sort_mode'], 0, 4 ) ) =='hits' ) {
			$orderTable = 'lch.';
		} elseif( strpos( $pListHash['sort_mode'], '.' ) ) {
			// do not specifiy orderTable of sort_mode already has a . in it
			$orderTable = '';
		} else {
			$orderTable = 'lc.';
		}

		if (!empty($hashSql['where'])) {
			$whereSql .= ' AND '.implode(' ', $hashSql['where']);
		}
		if (!empty($hashBindVars['where'])) {
			$bindVars = array_merge($bindVars, $hashBindVars['where']);
		}

		$whereSql = preg_replace( '/^[\s]*AND\b/i', 'WHERE ', $whereSql );

		// If sort mode is versions then offset is 0, max_records is -1 (again) and sort_mode is nil
		// If sort mode is links then offset is 0, max_records is -1 (again) and sort_mode is nil
		// If sort mode is backlinks then offset is 0, max_records is -1 (again) and sort_mode is nil
		$query = "
			SELECT
				$hashKeySql
				uue.`login` AS `modifier_user`,
				uue.`real_name` AS `modifier_real_name`,
				uue.`user_id` AS `modifier_user_id`,
				uuc.`login` AS `creator_user`,
				uuc.`real_name` AS `creator_real_name`,
				uuc.`user_id` AS `creator_user_id`,
				lch.`hits`,
				lch.`last_hit`,
				lc.`event_time`,
				lc.`title`,
				lc.`last_modified`,
				lc.`content_type_guid`,
				lc.`ip`,
				lc.`created`,
				lc.`content_id`,
				lcds.`data` AS `summary`
				$selectSql
			FROM `".BIT_DB_PREFIX."liberty_content` lc
				INNER JOIN `".BIT_DB_PREFIX."users_users` uuc ON (lc.`user_id`=uuc.`user_id`)
				LEFT OUTER JOIN `".BIT_DB_PREFIX."users_users` uue ON (lc.`modifier_user_id`=uue.`user_id`)
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_hits` lch ON( lc.`content_id` =  lch.`content_id`)
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_data` lcds ON (lc.`content_id` = lcds.`content_id` AND lcds.`data_type`='summary')
				$joinSql
				$whereSql
			ORDER BY ".$orderTable.$this->convertSortMode($pListHash['sort_mode']);

		$query_cant = "
			SELECT
				COUNT(lc.`content_id`)
			FROM `".BIT_DB_PREFIX."liberty_content` lc
			$joinSql
			$whereSql";

		$cant = $this->mDb->getOne( $query_cant, $bindVars );
		$pListHash["cant"] = $cant;

		# Check for offset out of range
		if( $pListHash['offset'] < 0 ) {
			$pListHash['offset'] = 0;
		} elseif ( $pListHash['offset']	> $pListHash["cant"] ) {
			$lastPageNumber = ceil ( $pListHash["cant"] / $pListHash['max_records'] ) - 1;
			$pListHash['offset'] = $pListHash['max_records'] * $lastPageNumber;
		}

		if( !empty( $hashBindVars['select'] ) ) {
			$bindVars = array_merge($hashBindVars['select'], $bindVars);
		}
		$result = $this->mDb->query( $query, $bindVars, $pListHash['max_records'], $pListHash['offset'] );

		$ret = [];
		$contentTypes = $gLibertySystem->mContentTypes;
		while( $aux = $result->fetchRow() ) {
			if( !empty( $contentTypes[$aux['content_type_guid']] ) ) {
				// quick alias for code readability
				$type                       = &$contentTypes[$aux['content_type_guid']];
				$aux['content_name'] 		= $type['content_name'];
				$aux['creator']             = $aux['creator_real_name'] ?? $aux['creator_user'];
				$aux['real_name']           = $aux['creator_real_name'] ?? $aux['creator_user'];
				$aux['editor']              = $aux['modifier_real_name'] ?? $aux['modifier_user'];
				$aux['user']                = $aux['creator_user'];
				$aux['user_id']             = $aux['creator_user_id'];
				if( !empty( $gBitSystem->mPackages[$type['handler_package']] ) ) {
					if( !class_exists( $type['handler_class'] ) ) {
						$type['handler_class'] = $gLibertySystem->getContentClassName( $aux['content_type_guid'] );
					}
					if( class_exists( $type['handler_class'] ) ) {
						$userInfo = null;
						if( $aux['content_type_guid'] == BITUSER_CONTENT_TYPE_GUID ) {
							$userInfo = $gBitUser->getUserInfo( ['content_id' => $aux['content_id'] ] );
						}
						if( !empty( $userInfo ) && is_array( $userInfo ) ) {
							// here we provide getDisplay(Link|Url) with user-specific information that we get the correct links to display in pages
							$aux['title']        = $type['handler_class']::getTitleFromHash( $userInfo );
							$aux['display_link'] = $type['handler_class']::getDisplayLinkFromHash( $userInfo, $userInfo['login'] ?? '' );
							$aux['display_url']  = $type['handler_class']::getDisplayUrlFromHash( $userInfo );
						} elseif( $aux['content_type_guid'] == BITUSER_CONTENT_TYPE_GUID ) {
							// A user content row with no user record behind it (a user deleted, or one that was
							// only half made): there is nothing to build a name or a link from, so it is listed
							// by whatever title it has instead of failing the whole list.
							$aux['title']        = trim( (string)( $aux['title'] ?? '' ) ) !== '' ? $aux['title'] : KernelTools::tra( 'Unknown user' );
							$aux['display_link'] = htmlspecialchars( $aux['title'] );
							$aux['display_url']  = '';
						} else {
							$aux['title']        = $type['handler_class']::getTitleFromHash( $aux );
							$aux['display_link'] = $type['handler_class']::getDisplayLinkFromHash( $aux, $aux['title'] );
							/**
							 * The *instance* getDisplayUrl($pContentId, $pMixed) can't be called
							 * generically here — individual classes have gone off the reservation
							 * changing the params they accept, so a distributed package could break
							 * on a signature nobody enforced (@TODO standardize that, still true).
							 * getDisplayUrlFromHash($aux) is a different, narrower contract every
							 * class already follows (just the one row hash, same as
							 * getTitleFromHash()/getDisplayLinkFromHash() right above) — used safely
							 * for BitUser a few lines up, and LibertyContent's own base
							 * implementation IS this exact index.php?content_id= fallback, so any
							 * class that hasn't overridden it behaves identically to before.
							 **/
							$aux['display_url'] = $type['handler_class']::getDisplayUrlFromHash( $aux );
						}

						// Optional per-content-type override for calendar-style day-grid
						// rendering: a content type can supply a whole rendered summary
						// (e.g. Health's WT/BP/PULSE day tile) instead of the plain
						// title/link every other consumer of getContentList() still gets.
						// Purely additive — nothing is set here unless a type opts in by
						// implementing the method, so every existing caller (search,
						// wiki lists, calendar itself for types that don't implement it)
						// is unaffected.
						if( method_exists( $type['handler_class'], 'getDayCellHtml' ) ) {
							$aux['cell_html'] = $type['handler_class']::getDayCellHtml( $aux );
						}
					}

					if( !empty( $pListHash['thumbnail_size'] ) ) {
						$aux['content_object'] = static::getLibertyObject( $aux['content_id'], $aux['content_type_guid'] );
						if( $aux['content_object']->load( false ) ) {
							$aux['thumbnail_url'] = $aux['content_object']->getThumbnailUrl( $pListHash['thumbnail_size'] );
						}
					}

				}

				/**
				 * @TODO standardize use of thumbnail_url and provision for hash of thumbnail sizes
				 *
				 * We have a bit of a mess with the use of thumbnail_url where sometimes it is a hash of sizes, and sometimes it is a single size
				 * we should standardize the param and what kind of value it returns, and if we need both types then have two params.
				 * This ultimately might need to be more sophisticated to deal with different mime types.
				 **/
				if(  $gBitSystem->isFeatureActive( 'liberty_display_primary_attach' ) ) {
					$aux['thumbnail_urls'] = liberty_fetch_thumbnails( $aux );
				}

				if( isset( $aux['hash_key'] ) ) {
					$ret[$aux['hash_key']] = $aux;
				} else {
					$ret[] = $aux;
				}
			}
		}

		// If sortmode is versions, links or backlinks sort using the ad-hoc function and reduce using old_offse and old_max_records
		if( $old_sort_mode == 'versions_asc' && !empty( $ret['versions'] ) ) {
			usort( $ret, 'compare_versions' );
		}

		if( $old_sort_mode == 'versions_desc' && !empty( $ret['versions'] ) ) {
			usort( $ret, 'r_compare_versions' );
		}

		if( $old_sort_mode == 'links_desc' && !empty( $ret['links'] ) ) {
			usort( $ret, 'compare_links' );
		}

		if( $old_sort_mode == 'links_asc' && !empty( $ret['links'] ) ) {
			usort( $ret, 'r_compare_links' );
		}

		if( $old_sort_mode == 'backlinks_desc' && !empty( $ret['backlinks'] ) ) {
			usort( $ret, 'compare_backlinks' );
		}

		if( $old_sort_mode == 'backlinks_asc' && !empty( $ret['backlinks'] ) ) {
			usort( $ret, 'r_compare_backlinks' );
		}

		if( in_array( $old_sort_mode, [
			'versions_desc',
			'versions_asc',
			'links_asc',
			'links_desc',
			'backlinks_asc',
			'backlinks_desc',
		])) {
			$ret = array_slice( $ret, $old_offset, $old_max_records );
		}

		LibertyContent::postGetList( $pListHash );
		return $ret;
	}

	/**
	 * Get a list of all structures this content is a member of
	 **/
	public function getStructures() {
		$ret = [];
		if( $this->isValid() ) {
			$structures_added = [];
			$query = 'SELECT ls.*, lc.`title`, tcr.`title` AS `root_title`
				FROM `'.BIT_DB_PREFIX.'liberty_content` lc, `'.BIT_DB_PREFIX.'liberty_structures` ls
				INNER JOIN  `'.BIT_DB_PREFIX.'liberty_structures` tsr ON( tsr.`structure_id`=ls.`root_structure_id` )
				INNER JOIN `'.BIT_DB_PREFIX.'liberty_content` tcr ON( tsr.`content_id`=tcr.`content_id` )
				WHERE lc.`content_id`=ls.`content_id` AND ls.`content_id`=?';
			if( $result = $this->mDb->query( $query,[ $this->mContentId ] ) ) {
				while ($res = $result->fetchRow()) {
					$ret[] = $res;
				}
			}
		}
		return $ret;
	}

	/*
	 * Splits content either at the ...split... or at the
	 * length specified if no manual split is in the content.
	 *
	 * @param pParseHash a hash with 'data' in it and any
	 *        arguments to the parser as required
	 * @param pLength the length to split at if no ...split... is present
	 * @param pForceLength force split at length (default false)
	 * @return string parsed data cut at LIBERTY_SPLIT_REGEX or at $pLength
	 */
	public function parseSplit( $pParseHash, $pLength = 500, $pForceLength = false ) {
		global $gLibertySystem, $gBitSystem;

		if( $pForceLength ) {
			$res['data'] = preg_replace( LIBERTY_SPLIT_REGEX, '', $pParseHash['data'] ?? '' );
		}

		// Indicate that we are parsing split data. This will clean up the HTML better and avoid pre / post filters
		$pParseHash['split_parse'] = true;

		// copy data that we can compare strings later on
		$res['data'] = $pParseHash['data'] ?? '';

		// allways set the cache extension to description if it's not set manually
		$pParseHash['cache_extension'] = !empty( $pParseHash['cache_extension'] ) ? $pParseHash['cache_extension'] : 'desc';

		// split data according to user specifications
		if( preg_match( LIBERTY_SPLIT_REGEX, $res['data'] )) {
			// this has been manually split
			$res['man_split'] = true;
			$parts = preg_split( LIBERTY_SPLIT_REGEX, $res['data'] );
			$pParseHash['data'] = $parts[0];
		} else {
			// Include length in cache file
			$pParseHash['cache_extension'] .= '.'.$pLength;
			$pParseHash['data'] = substr( $res['data'], 0, $pLength );
			// snip off a broken tag at the end if there is one
			$pParseHash['data'] = preg_replace( '!<[a-zA-Z/][^>]*?$!', '', $pParseHash['data'] );
		}

		// set 'has_more' and remove cache_extension if we don't need it
		if( !( $res['has_more'] = $res['data'] != $pParseHash['data'] )) {
			$pParseHash['cache_extension'] = null;
		}

		if( !empty( $pParseHash['data'] )) {
			// parse data and run it through postsplit filter
			if( $parsed = self::parseDataHash( $pParseHash )) {
				// parsing split content can break stuff so we remove trailing junk
				$res['parsed'] = $res['parsed_description'] = preg_replace( '!((<br\b[^>]*>)*\s*)*$!si', '', $parsed );

				// we append '...' when the split was generated automagically
				if( empty( $res['man_split'] ) && !empty( $res['has_more'] )) {
					$res['parsed_description'] .= '&hellip;';
				}
			}
		} else {
			// did we parse an empty page?
			$res['parsed'] = $res['parsed_description'] = '';
			$res['has_more'] = false;
		}

		return $res;
	}

	public function getParsedData() {
		if( empty( $this->mInfo['parsed_data'] ) ) {
			$this->parseData();
		}
		return $this->mInfo['parsed_data'];
	}

	protected function parseData() {
		// Copy mInfo so parseDataHash's placeholder substitution does not corrupt mInfo['data']
		$copy = $this->mInfo;
		$this->mInfo['parsed_data'] = self::parseDataHash( $copy );
	}

	/**
	 * Process the raw content blob using the speified content GUID processor
	 *
	 * This is the "object like" method. It should be more object like,
	 * but for now, we'll just point to the old lib style "parse_data" - XOXO spiderr
	 * @param array   pParseHash can be a string or a hash - if a string is given, it will be parsed without the use of cache
	 * @var string  pMixed['data'] string to be parsed
	 * @var int     pMixed['content_id'] content_id or the item to be parsed - required for caching and optimal parser performance
	 * @var boolean pMixed['no_cache'] disable caching
	 * @var string  pMixed['cache_extension'] cache to a separate file. useful for truncated displays of parsed content such as article front page
	 * @var string pFormatGuid processor to use
	 * @param object pObject
	 * @return string Formated data string
	 */
	public static function parseDataHash( &$pParseHash, $pObject=null ) {
		global $gLibertySystem, $gBitSystem, $gBitUser;

		if( !is_array( $pParseHash ) ) {
			$pParseHash['data'] = $pParseHash;
		} elseif( empty( $pParseHash['data'] ) ) {
			$pParseHash['data'] = '';
		}

		// sanitise pParseHash a bit
		$pParseHash['content_id']		??= null;
		$pParseHash['cache_extension']	??= null;
		$pParseHash['user_id']			??= is_object( $gBitUser ) ? $gBitUser->mUserId : ANONYMOUS_USER_ID;

		// Ensure we have a format
		if( empty( $pParseHash['format_guid'] ) ) {
			// use system wide default
			$pParseHash['format_guid'] = $gBitSystem->getConfig( 'default_format', 'tikiwiki' );
			if( is_a( $pObject, '\Bitweaver\Liberty\LibertyContent' ) && ($objectFormat = $pObject->getField( 'format_guid' ) ) ) {
				// if pObject has a specified format, use that...
				$pParseHash['format_guid'] = $objectFormat;
			}
		}

		$ret = null;
		// Handle caching if it is enabled.
		if( $gBitSystem->isFeatureActive( 'liberty_cache' ) && !empty( $pParseHash['content_id'] ) && empty( $pParseHash['no_cache'] ) ) {
			if( $cacheFile = LibertyContent::getCacheFile( $pParseHash['content_id'], $pParseHash['cache_extension'] ) ) {
				// Attempt to read cache file
				if( !( $ret = LibertyContent::readCacheFile( $cacheFile ))) {
					// failed to read from cache.
					$parseAndCache = true;
				} else {
					// Note that we read from cache.
					$pParseHash['is_cached'] = true;
				}
			}
		}

		// if $ret is empty, we haven't read anything from cache yet - we need to parse the raw data
		if( empty( $ret ) || !empty( $parseAndCache )) {
			if( !empty( $pParseHash['data'] ) && $pParseHash['format_guid'] ) {
				$replace = [];
				// extract and protect ~pp~...~/pp~ and ~np~...~/np~ sections
				parse_protect( $pParseHash['data'], $replace );

				// some few filters such as stencils need to be before the data plugins
				self::filterDataHash( $pParseHash['data'], $pParseHash, 'preplugin' );

				// handle all liberty data plugins like {code} and {attachment} usage in all formats
				parse_data_plugins( $pParseHash['data'], $replace, $pObject, $pParseHash );

				// pre parse filter according to what we're parsing - split or full body
				$filter = empty( $pParseHash['split_parse'] ) ? 'parse' : 'split';
				self::filterDataHash( $pParseHash['data'], $pParseHash, 'pre'.$filter );

				if( $func = $gLibertySystem->getPluginFunction( $pParseHash['format_guid'], 'load_function' ) ) {
					// get the beast parsed
					if( $ret = $func( $pParseHash, $pObject ) ) {
						// post parse filter
						self::filterDataHash( $ret, $pParseHash, 'post'.$filter );

						// before we cache we insert the protected sections back - even after the filters.
						// might not be ideal but it allows stuff like ~pp~{maketoc}~/pp~
						$replace = array_reverse( $replace );
						foreach( $replace as $rep ) {
							$ret = str_replace( $rep["key"], $rep["data"], $ret );
							$pParseHash['data'] = str_replace( $rep["key"], $rep["data"], $pParseHash['data'] );
						}

						if( !empty( $parseAndCache )) {
							LibertyContent::writeCacheFile( $cacheFile, $ret );
						}
					}
				}
			}
		}

		return $ret;
	}

	protected function filterData( &$pData, &$pFilterHash, $pFilterStage = 'preparse' ) {
		self::filterDataHash( $pData, $pFilterHash, $pFilterStage, $this );
	}

	/**
	 * filterData will apply one of the specified filter stages to the input data
	 *
	 * @param array $pFilterHash array of data that should be filtered
	 * @param string $pFilterHash[data] is the actual data that needs to be filtered
	 * @param string $pFilterStage specify what filter stage the data is at: pre, post, presplit or postsplit
	 * @return void filtered data in arrays
	 */
	public static function filterDataHash( &$pData, &$pFilterHash, $pFilterStage = 'preparse', $pObject = null ) {
		global $gLibertySystem;
		if( !empty( $pData ) && ($filters = $gLibertySystem->getPluginsOfType( FILTER_PLUGIN )) ) {
			foreach( $filters as $guid => $filter ) {
//vvd( $guid, $gLibertySystem->isPluginActive( $guid ), $pFilterStage, $gLibertySystem->getPluginFunction( $guid, $pFilterStage.'_function' ));//, $pData ); //, $pFilterHash, $pObject );
				if( $gLibertySystem->isPluginActive( $guid ) ) {
					$func = $gLibertySystem->getPluginFunction( $guid, $pFilterStage.'_function' );
					if ( is_callable( $func ) ) {
						$func( $pData, $pFilterHash, $pObject );
					}
				}
			}
		}
	}

	/**
	 * Special parsing for multipage articles
	 *
	 * Temporarily remove <pre>...</pre> sections to protect
	 * from broke <pre>pre</pre> tags and leave well known <pre>pre</pre>
	 * behaviour (i.e. type all text inside AS IS w/o
	 * any interpretation)
	 * @param string Data to process
	 * @return string Extracted pages
	 */
	public function getNumberOfPages( &$data ) {
		$data = $data ?? '';
		$preparsed = [];

		preg_match_all("/(<[Pp][Rr][Ee]>)((.|\n)*?)(<\/[Pp][Rr][Ee]>)/", $data, $preparse);
		$idx = 0;

		foreach (array_unique($preparse[2])as $pp) {
			$key = md5(BitSystem::genPass());

			$aux["key"] = $key;
			$aux["data"] = $pp;
			$preparsed[] = $aux;
			$data = str_replace($preparse[1][$idx] . $pp . $preparse[4][$idx], $key, $data);
			$idx++;
		}

		$parts = explode(defined('PAGE_SEP') ? PAGE_SEP : "...page...", $data);
		return count($parts);
	}

	/**
	 * Special parsing for a particular page of a multipage article
	 *
	 * Temporary remove &lt;PRE&gt;&lt;/PRE&gt; secions to protect
	 * from broke &lt;PRE&gt; tags and leave well known &lt;PRE&gt;
	 * behaviour (i.e. type all text inside AS IS w/o
	 * any interpretation)
	 * @param string Data to process
	 * @param integer Number of page to extract
	 * @return string Extracted page
	 */
	public function getPage( &$data, $i ) {
		$preparsed = [];

		preg_match_all("/(<[Pp][Rr][Ee]>)((.|\n)*?)(<\/[Pp][Rr][Ee]>)/", $data, $preparse);
		$idx = 0;

		foreach (array_unique($preparse[2])as $pp) {
			$key = md5(BitSystem::genPass());

			$aux["key"] = $key;
			$aux["data"] = $pp;
			$preparsed[] = $aux;
			$data = str_replace($preparse[1][$idx] . $pp . $preparse[4][$idx], $key, $data);
			$idx++;
		}

		// Get slides
		$parts = explode(defined('PAGE_SEP') ? PAGE_SEP : "...page...", $data);

			$ret = (substr($parts[$i - 1], 1, 5) == "<br/>")
				? substr($parts[$i - 1], 6)
				: $parts[$i - 1];

		// Replace back <PRE> sections
		foreach ($preparsed as $pp) {
			$ret = str_replace($pp["key"], "<pre>" . $pp["data"] . "</pre>", $ret);
		}

		return $ret;
	}

	/**
	 * convenience function to process a $_REQUEST array
	 **/
	public function decodeAjaxRequest( &$pParamHash ){
		foreach( $pParamHash as $key => $value ){
			if( is_string($value) ){
				$pParamHash[$key] = htmlspecialchars_decode( $value );
			}
		}
	}

	/**
	 * Set content related mStructureId
	 *
	 * @param integer Structure ID
	 */
	public function setStructure( $pStructureId ) {
		if( $this->verifyId( $pStructureId ) ) {
			$this->mStructureId = $pStructureId;
		}
	}

	/**
	 * Check the number of structures that the content object is being used in
	 *
	 * @param integer Structure ID ( If null or not supplied check all structures )
	 * @return integer Number of structures that this content object is located in
	 */
	public function isInStructure( $pStructureId=null ) {
		if( $this->isValid() ) {
			$whereSql = null;
			$bindVars = [ $this->mContentId ];
			if( $pStructureId ) {
				array_push( $bindVars, $pStructureId );
				$whereSql = ' AND ls.`root_structure_id`=? ';
			}
			$query  = "SELECT `structure_id` FROM `".BIT_DB_PREFIX."liberty_structures` ls
					WHERE ls.`content_id`=? $whereSql";
			$cant = $this->mDb->getOne( $query, $bindVars );
			return $cant;
		}
		return 0;
	}

	/**
	 * This is a generic liberty content function to gather indexable words. Override this function
	 * in your BitPackage.php file if you need to add more indexable words from files other than
	 * tiki_content and users_users.
	 */
	public function setIndexData( $pContentId = 0 ) {
		global $gBitSystem ;
		if ( $pContentId == 0 ) $pContentId = $this->mContentId;
		$sql = "SELECT lc.`title`, lc.`data`, lcds.`data` AS `summary`, uu.`login`, uu.`real_name`
				FROM `" . BIT_DB_PREFIX . "liberty_content` lc
					INNER JOIN `" . BIT_DB_PREFIX . "users_users` uu ON uu.`user_id`    = lc.`user_id`
					LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_data` lcds ON (lc.`content_id` = lcds.`content_id` AND lcds.`data_type`='summary')
				WHERE lc.`content_id` = ?" ;
		$res = $gBitSystem->mDb->getRow($sql, [ $pContentId ]);
		if ( isset($res["title"] ) and !(isset($this->mInfo['no_index']) and $this->mInfo['no_index'] == true)) {
			$this->mInfo['index_data'] = $res["title"] . " " . $res["data"] . " " . $res["login"] . " " . $res["real_name"];
			// Same getExtraIndexWords() hook verify()'s own index_data block consults on a normal
			// save - this method is the async/rebuild refresh paths' own equivalent (see there for
			// why it's a separate hook rather than reusing this method for both).
			if ( method_exists( $this, 'getExtraIndexWords' ) ) {
				$this->mInfo['index_data'] .= ' '.$this->getExtraIndexWords( [] );
			}
		}
	}

	// -------------------- Cache Funtions -------------------- //

	/**
	 * Check if content has a cache file
	 *
	 * @param array $pContentId Content id of cached item
	 * @access public
	 * @return string absolute path
	 */
	public function isCached( $pContentId = null ) {
		global $gBitSystem;
		return $gBitSystem->getConfig( 'liberty_cache' ) && is_file( LibertyContent::getCacheFile( $pContentId ));
	}

	/**
	 * Get the path where we store liberty cached content
	 *
	 * @access public
	 * @return string absolute path
	 */
	public static function getCacheBasePath() {
		return str_replace( '//', '/', TEMP_PKG_PATH.LIBERTY_PKG_NAME.'/cache/' );
	}

	/**
	 * Get the path to directory where an individual cache item is stored
	 *
	 * @param array $pContentId Content id of cached item
	 * @access public
	 * @return string path on success, false on failure
	 */
	public static function getCachePath( $pContentId = null ) {
		global $gBitSystem;

		$ret = false;
		if( BitBase::verifyId( $pContentId ) ) {
			if( $gBitSystem->isFeatureActive( 'liberty_flat_cache' )) {
				$subdir = floor( $pContentId / 1000 );
				$path = LibertyContent::getCacheBasePath().$subdir.'/';
			} else {
				$subdir = $pContentId % 1000;
				$path = LibertyContent::getCacheBasePath().$subdir.'/'.$pContentId.'/';
			}
			if( is_dir( $path ) || KernelTools::mkdir_p( $path ) ) {
				$ret = $path;
			}
		}

		return $ret;
	}

	/**
	 * Attempts to read from the specified cache file checking if the
	 * cached data has expired.
	 *
	 * @param string the name of the cache file from getCacheFile()
	 * @return string the contents of the cache file or null
	 */
	public static function readCacheFile( $pCacheFile ) {
		global $gBitSystem;
		$ret = null;
		if( is_file( $pCacheFile ) && ( time() - filemtime( $pCacheFile )) < $gBitSystem->getConfig('liberty_cache') && filesize( $pCacheFile ) > 0 ) {
			// a concurrent writer can truncate the file between the checks and the read, so read in one call
			$data = @file_get_contents( $pCacheFile );
			if( $data !== false && $data !== '' ) {
				$ret = $data;
			}
		}
		return $ret;
	}

	/**
	 * Unconditionally writes data to the cache file.
	 * Does not check for error assuming if write failed that the
	 * read will as well.
	 *
	 * @param string the name of the cache file from getCacheFile() to write
	 * @param string the contents to write to the file
	 */
	public static function writeCacheFile( $pCacheFile, $pData ) {
		// Cowardly refuse to write nothing.
		if( !empty( $pData )) {
			// write parsed contents to cache file
			$h = fopen( $pCacheFile, 'w' );
			fwrite( $h, $pData );
			fclose( $h );
		}
	}

	/**
	 * Get the path to file where an individual cache item is stored
	 *
	 * @param array $pContentId Content id of cached item
	 * @access public
	 * @return string filename on success, false on failure
	 */
	public static function getCacheFile( $pContentId = null, $pCacheExtension = null ) {
		if( $ret = LibertyContent::getCachePath( $pContentId ) ) {
			return $ret.$pContentId.( !empty( $pCacheExtension ) ? '.'.$pCacheExtension : '');
		}
			return false;

	}

	/**
	 * Delete cache files for a given content item
	 *
	 * @param array $pContentId
	 * @access public
	 * @return bool true on success, false on failure
	 */
	public static function expungeCacheFile( $pContentId = null ) {
		global $gBitSystem;
		if( $gBitSystem->isFeatureActive( 'liberty_cache' ) && BitBase::verifyId( $pContentId ) ) {
			// we need to unlink all files with the same id and any extension
			if( $dh = opendir( $cacheDir = LibertyContent::getCachePath( $pContentId ) ) ) {
				while( false !== ( $file = readdir( $dh ) ) ) {
					if( $file != '.' && $file != '..' && ( preg_match( "/^".$pContentId."$/", $file ) || preg_match( "/^".$pContentId."\..*/", $file ) ) ) {
						@unlink( $cacheDir.$file );
					}
				}
			}
		}

		return true;
	}

	/**
	 * Delete liberty cache
	 *
	 * @access public
	 * @return bool true on success, false on failure
	 */
	public static function expungeCache() {
		global $gBitSystem;
		$ret = false;
		if( $gBitSystem->isFeatureActive( 'liberty_cache' )) {
			$cacheDir = LibertyContent::getCacheBasePath();
			// make sure that we're in the temp dir at least
			if( strstr( $cacheDir, str_replace( '//', '/', TEMP_PKG_PATH ))) {
				KernelTools::unlink_r( $cacheDir );
				// make sure we have a usable cache directory to work with
				$ret = is_dir( $cacheDir ) || KernelTools::mkdir_p( $cacheDir );
			}
		}
		return $ret;
	}

	/**
	 * getFilter
	 *
	 * @param string $pContentTypeGuid
	 * @param string $pSql
	 * @param array $pBindVars
	 * @param array $pHash
	 * @access public
	 * @return void
	 * @todo
	 * - i think this function is not being used and will hopefully be removed soon - xing - Saturday Jul 07, 2007   19:54:02 CEST
	 * - it is called in getContentList but I think that services can do what it does now - nick - Sunday Sep 30, 2007
	 */
	public function getFilter( $pContentTypeGuid, &$pSql, &$pBindVars, $pHash = null): void {
		global $gLibertySystem, $gBitSystem;
		foreach ($gLibertySystem->mContentTypes as $type) {
			if ($type['content_type_guid'] == $pContentTypeGuid) {
				if( !empty( $gBitSystem->mPackages[$type['handler_package']]['path'] ) ) {
					$path = $gBitSystem->mPackages[$type['handler_package']]['path'];//constant(strtoupper($type['handler_package']).'_PKG_PATH');
					if( file_exists( $path.$type['handler_file'] ) ) {
						include_once $path.$type['handler_file'];
						if ( class_exists( $type['handler_class'] ) ) {
							$content = new $type['handler_class'];
							if (method_exists($content, 'getFilterSql')) {
								$content->getFilterSql($pSql, $pBindVars, $pHash);
							}
						}
					}
				}
			}
		}
	}

	// -------------------- Action Logging Funtions -------------------- //

	/**
	 * storeActionLog
	 * Note: use $gBitSystem throughout that this function can be called statically if needed
	 *
	 * @param array $pParamHash
	 * @return bool true on success, false on failure - mErrors will contain reason for failure
	 */
	public static function storeActionLogFromHash( $pParamHash = null ): void {
		global $gBitSystem;

		if( $gBitSystem->isFeatureActive( 'liberty_action_log' ) && $gBitSystem->verifyActionLog( $pParamHash ) ) {
			$gBitSystem->mDb->associateInsert( BIT_DB_PREFIX."liberty_action_log", $pParamHash['action_log_store'] );
		}
	}

	/**
	 * storeActionLog
	 * Note: use $gBitSystem throughout that this function can be called statically if needed
	 *
	 * @param array $pParamHash
	 * @return void
	 */
	public function storeActionLog( $pParamHash = null ) {
		global $gBitSystem;

		if( !empty( $this ) && BitBase::verifyId( $this->mContentId ) ) {
			$pParamHash['action_log']['content_id'] = $this->mContentId;
		}
		if( !empty( $this->mInfo['title'] ) ) {
			$pParamHash['action_log']['title'] = $this->mInfo['title'];
		}
		if( empty($pParamHash['action_log']['user_id']) && !empty( $pParamHash['user_id'] ) ) {
			$pParamHash['action_log']['user_id'] = $pParamHash['user_id'];
		}
		$log_message = '';
		if( empty( $pParamHash['action_log']['log_message'] ) && !empty( $this->mLogs ) ) {
			foreach( $this->mLogs as $key => $msg ) {
				$log_message .= "$msg";
			}
			$pParamHash['action_log']['log_message'] = $log_message;
		}
		$error_message = '';
		if( empty( $pParamHash['action_log']['error_message'] ) && !empty( $this->mErrors ) ) {
			foreach( $this->mErrors as $key => $msg ) {
				$error_message .= "$msg\n";
			}
			$pParamHash['action_log']['error_message'] = $error_message;
		}
		if( $gBitSystem->isFeatureActive( 'liberty_action_log' ) && $this->verifyActionLog( $pParamHash ) ) {
			$gBitSystem->mDb->associateInsert( BIT_DB_PREFIX."liberty_action_log", $pParamHash['action_log_store'] );
		}
	}

	/**
	 * verify the data in the action log is ready for storing
	 * First checks $pParamHash['action_log'] for information and then the content_store stuff
	 * Note: use $gBitSystem throughout that this function can be called statically if needed
	 *
	 * @param array $pParamHash
	 * @return bool true on success, false on failure
	 */
	public static function verifyActionLog( &$pParamHash ) {
		global $gBitUser, $gBitSystem;

		// we will set $ret false if there is a problem along the way
		// we can't populate mErrors since it would defeat the purpose having errors about the logging system
		$ret = true;

		// content_id isn't strictly needed
		if( BitBase::verifyId( $pParamHash['action_log']['content_id'] ) ) {
			$pParamHash['action_log_store']['content_id'] = $pParamHash['action_log']['content_id'];
		} elseif( BitBase::verifyId( $pParamHash['content_id'] ) ) {
			$pParamHash['action_log_store']['content_id'] = $pParamHash['content_id'];
		}
		// generic information needed in log
		$pParamHash['action_log_store']['user_id'] = !empty( $pParamHash['action_log']['user_id'] )
			? $pParamHash['action_log']['user_id'] : $gBitUser->mUserId;

		if( !empty( $pParamHash['action_log']['title'] ) ) {
			$pParamHash['action_log_store']['title'] = $pParamHash['action_log']['title'];
		} elseif( !empty( $pParamHash['content_store']['title'] ) ) {
			$pParamHash['action_log_store']['title'] = $pParamHash['content_store']['title'];
		} else {
			$ret = false;
		}
		// IP of the user
		if( empty( $pParamHash['action_log']['ip'] ) ) {
			if( !empty( $pParamHash['content_store']['ip'] ) ) {
				$pParamHash['action_log']['ip'] = $pParamHash['content_store']['ip'];
			} elseif( empty( $_SERVER["REMOTE_ADDR"] ) ) {
				$pParamHash['action_log']['ip'] = '127.0.0.1';
			} else {
				$pParamHash['action_log']['ip'] = $_SERVER["REMOTE_ADDR"];
			}
		}
		$pParamHash['action_log_store']['ip'] = $pParamHash['action_log']['ip'];
		$pParamHash['action_log_store']['last_modified'] = $gBitSystem->getUTCTime();

		// the log message
		$log_message = '';
		if( empty( $pParamHash['action_log']['log_message'] ) && !empty( $gBitSystem ) && !empty( $gBitSystem->mLogs ) ) {
			foreach( $gBitSystem->mLogs as $key => $msg ) {
				$log_message .= "$msg";
			}
		} elseif( !empty( $pParamHash['action_log']['log_message'] ) ) {
			$log_message = $pParamHash['action_log']['log_message'];
		}

		// trim down log
		if( !empty( $log_message ) ) {
			$pParamHash['action_log_store']['log_message'] = substr( $log_message, 0, 250 );
		}
		// error message - default is to put in any stuff in mErrors
		$error_message = '';
		if( !empty( $pParamHash['action_log']['error_message'] ) ) {
			$error_message = $pParamHash['action_log']['error_message'];
		}

		// trim down error message
		if( !empty( $error_message ) ) {
			$pParamHash['action_log_store']['error_message'] = substr( $error_message, 0, 250 );
		}

		if( empty( $pParamHash['action_log_store']['error_message'] ) && empty( $pParamHash['action_log_store']['log_message'] )) {
			$ret = false;
		}
		// if we get as far as here, we can
		return $ret;
	}

	/**
	 * Get a list of action log entries
	 *
	 * @param array $pListHash List options
	 * @access public
	 * @return array List of entries on success, false on failure
	 */
	public function getActionLogs( &$pListHash ) {
		LibertyContent::prepGetList( $pListHash );

		$ret = $bindVars = [];
		$selectSql = $joinSql = $orderSql = $whereSql = '';

		if( !empty( $pListHash['find'] ) ) {
			$whereSql .= empty( $whereSql ) ? ' WHERE ' : ' AND ';
			$whereSql .= " UPPER( lal.`log_message` ) LIKE ? ";
			$bindVars[] = '%'.strtoupper( $pListHash['find'] ).'%';
		}

		if( !empty( $pListHash['find_title'] ) ) {
			$whereSql .= empty( $whereSql ) ? ' WHERE ' : ' AND ';
			$whereSql .= " UPPER( lal.`title` ) LIKE ? ";
			$bindVars[] = '%'.strtoupper( $pListHash['find_log'] ).'%';
		}

		if( !empty( $pListHash['user_id'] ) ) {
			$whereSql .= empty( $whereSql ) ? ' WHERE ' : ' AND ';
			$whereSql .= " lal.`user_id` = ? ";
			$bindVars[] = $pListHash['user_id'];
		}

		if( !empty( $pListHash['content_id'] ) ) {
			$whereSql .= empty( $whereSql ) ? ' WHERE ' : ' AND ';
			$whereSql .= " lal.`content_id` = ? ";
			$bindVars[] = $pListHash['content_id'];
		}

		if( !empty( $pListHash['sort_mode'] )) {
			if( preg_match( "/^last_modified|^title/", $pListHash['sort_mode'] )) {
				$pListHash['sort_mode'] = "lal.".$pListHash['sort_mode'];
			}
			$orderSql = " ORDER BY ".$this->convertSortMode( $pListHash['sort_mode'] )." ";
		}

		$query = "
			SELECT lal.*,
				lc.`content_type_guid`, lc.`created`, lct.`content_name`, lct.`content_name_plural`,
				uue.`login` AS modifier_user, uue.`real_name` AS modifier_real_name
			FROM `".BIT_DB_PREFIX."liberty_action_log` lal
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON ( lc.`content_id` = lal.`content_id` )
				LEFT OUTER JOIN `".BIT_DB_PREFIX."liberty_content_types` lct ON ( lct.`content_type_guid` = lc.`content_type_guid` )
				LEFT OUTER JOIN `".BIT_DB_PREFIX."users_users` uue ON ( uue.`user_id` = lal.`user_id` )
			$whereSql $orderSql";

		$result = $this->mDb->query( $query, $bindVars, $pListHash['max_records'], $pListHash['offset'] );

		while( $aux = $result->fetchRow() ) {
			$aux['user']         = $aux['modifier_user'];
			$aux['editor']       = $aux['modifier_real_name'] ?? $aux['modifier_user'];
			$aux['display_name'] = RoleUser::getDisplayNameFromHash( $aux );
			$ret[]               = $aux;
		}

		$query = "SELECT COUNT( lal.`user_id` ) FROM `".BIT_DB_PREFIX."liberty_action_log` lal $whereSql";
		$pListHash['cant'] = $this->mDb->getOne( $query, $bindVars );
		LibertyContent::postGetList( $pListHash );

		return $ret;
	}

	/**
	 * expungeActionLog
	 *
	 * @param array $pTimeSpan Anything older than this timespan will be removed
	 * @access public
	 * @return bool true on success, false on failure - mErrors will contain reason for failure
	 */
	public function expungeActionLog( $pTimeSpan = null ) {
		global $gBitSystem;
		$where = '';
		$bindVars = [];
		if( BitBase::verifyId( $pTimeSpan ) ) {
			$where = "WHERE `last_modified` < ?";
			$bindVars[] = $gBitSystem->mServerTimestamp->getUTCTime() - $pTimeSpan;
		}
		$this->mDb->query( "DELETE FROM `".BIT_DB_PREFIX."liberty_action_log` $where", $bindVars );
		return true;
	}

	/**
	 * getAvailableContentStatus
	 *
	 * @access public
	 * @return array of content_status_id, content_status_names the current
	 * user can use on this content. Subclases may easily override with return
	 * LibertyContent::getAvailableContentStatus(-100, 0) for example to restrict to
	 * only hidden content types.
	 */
	public function getAvailableContentStatuses( $pUserMinimum=-100, $pUserMaximum=100 ) {
		global $gBitUser;
		if( $gBitUser->hasPermission( 'p_liberty_edit_all_status' )) {
			return $this->mDb->getAssoc( "SELECT `content_status_id`,`content_status_name` FROM `".BIT_DB_PREFIX."liberty_content_status` ORDER BY `content_status_id`" );
		}
			return $this->mDb->getAssoc( "SELECT `content_status_id`, `content_status_name` FROM `".BIT_DB_PREFIX."liberty_content_status` WHERE `content_status_id` > ? AND `content_status_id` < ? ORDER BY `content_status_id`", [ $pUserMinimum, $pUserMaximum ]);

	}

	/**
	 * getContentStatus will return the content status of the currently loaded content.
	 *
	 * @param array $pContentId Content ID of the content in question
	 * @access public
	 * @return int Status ID
	 */
	public function getContentStatus( $pDefault = 50, $pContentId = null ) {
		$ret = null;
		if ( @!BitBase::verifyId( $pContentId ) && $this->isValid() ){
			if ( !( $ret = $this->getField( 'content_status_id' ) ) ){
				$pContentId = $this->mContentId;
			}
		}
		if( !is_null( $pContentId )) {
			$ret = $this->mDb->getOne( "SELECT `content_status_id` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ?", [ $pContentId ]);
		}
		$ret = is_null( $ret ) ? $pDefault : $ret;
		return $ret;
	}

	/**
	 * isDeleted status test
	 *
	 * @return bool true when the content status = -999
	 */
	public function isDeleted() {
		global $gBitSystem;
		return $this->getField( 'content_status_id' ) <= $gBitSystem->getConfig( 'liberty_status_deleted', -999 );
	}

	/**
	 * isPrivate status test
	 *
	 * @return bool true when the content status = -999
	 */
	public function isPrivate() {
		global $gBitSystem;
		return $this->getField( 'content_status_id' ) <= $gBitSystem->getConfig( 'liberty_status_threshold_private', -40 );
	}

	/**
	 * isProtected status test
	 *
	 * @return bool true when the content status = -20 or content has protection flag set
	 */
	public function isProtected() {
		global $gBitSystem;
		return $this->getField( 'content_status_id' ) <= $gBitSystem->getConfig( 'liberty_status_threshold_protected', -20 );
	}

	/**
	 * isHidden status test
	 *
	 * @return bool true when the content status = -10
	 */
	public function isHidden() {
		global $gBitSystem;
		return $this->getField( 'content_status_id' ) <= $gBitSystem->getConfig( 'liberty_status_threshold_hidden', -10 );
	}

	/**
	 * isHidden status test
	 *
	 * @return bool true when the content status = -10
	 */
	public function isPublic() {
		global $gBitSystem;
		return $this->getField( 'content_status_id' ) >= $gBitSystem->getConfig( 'liberty_status_threshold_public', 50 );
	}

	/**
	 * getContentStatusName
	 *
	 * @param array $pStatusId Status ID if not available in $this->mInfo['content_status_id']
	 * @access public
	 * @return string The name of the content status based on the status id of the content
	 */
	public function getContentStatusName( $pStatusId = null ) {
		$ret = 'Not a valid content status';

		// check to see where we can get the status information from
		if( !empty( $this ) && !empty( $this->mInfo['content_status_name'] )) {
			return $this->mInfo['content_status_name'];
		} elseif( is_null( $pStatusId ) && !empty( $this ) && !empty( $this->mInfo['content_status_id'] )) {
			$pStatusId = $this->mInfo['content_status_id'];
		}

		// fetch from db if needed
		if( !is_null( $pStatusId )) {
			if( $ret = $this->mDb->getOne( "SELECT `content_status_name` FROM `".BIT_DB_PREFIX."liberty_content_status` WHERE `content_status_id` = ?", [ $pStatusId ])) {
			}
		}

		return $ret;
	}

	/**
	 * Store Data into liberty_content_data
	 *
	 * @return bool true ( will not currently report a failure )
	 */
	public function storeData( $pData, $pType ) {
		if( $this->mContentId ) {
			$pData = trim( $pData  ?? '' );
			if( empty( $pData ) ) {
				$this->mDb->query( "DELETE FROM `".BIT_DB_PREFIX."liberty_content_data` WHERE `content_id`=? AND `data_type`=?", [ $this->mContentId, $pType ] );
			} else {
				if( $this->mDb->getOne( "SELECT `content_id` FROM `".BIT_DB_PREFIX."liberty_content_data` WHERE `content_id`=? AND `data_type`=?", [ $this->mContentId, $pType ] ) ) {
					$query = "UPDATE `".BIT_DB_PREFIX."liberty_content_data` SET `data`= ? WHERE `content_id` = ? AND `data_type`=?";
				} else {
					$query = "INSERT INTO `".BIT_DB_PREFIX."liberty_content_data` ( `data`, `content_id`, `data_type` ) VALUES (?,?,?)";
				}
				$result = $this->mDb->query( $query, [ $pData, $this->mContentId, $pType ] );
			}
		}
		return true;
	}

	/**
	 * storeStatus store liberty contenet status
	 *
	 * @param string $pContentStatusId
	 * @access public
	 * @return void
	 */
	public function storeStatus( $pContentStatusId ) {
		if( $this->isValid() && $pContentStatusId ) {
			return $this->mDb->query( "UPDATE `".BIT_DB_PREFIX."liberty_content` SET `content_status_id`=? WHERE `content_id`=?", [ $pContentStatusId, $this->mContentId ] );
		}
	}

	/**
	 * isCommentable will check allow_comments in mInfo or if it's set as a preference.
	 *
	 * @access public
	 * @return bool true on success, false on failure
	 */
	public function isCommentable() {
		if( $this->getPreference( 'allow_comments' ) == 'y' ) {
			return true;
		}
			$setting = $this->getField( 'allow_comments' );
			return $setting == true || $setting == 'y';

	}

	/**
	 * getListingPreview -- Returns a string with a preview of the content.
	 * @access public
	 * @return string the preview string
	 **/
	public function getListingPreview( $pMixed ) {
		global $gBitSystem, $gContent, $gBitSmarty;
		// TODO!
		return '';
	}

	/**
	 * getPreview -- Returns a string with a preview of the content. Default implementation runs getRenderFile() with $liberty_preview set in the context and gBitSystem set to only render the content.
	 *
	 * @access public
	 * @return string the preview string
	 **/
	public function getPreview() {
		global $gBitSystem, $gContent, $gBitSmarty, $gBitThemes;
		// Tell gBitSystem not to do modules and such
		$gBitThemes->setFormatHeader( "center_only" );
		// Tell the content we are previewing (in case they care)
		$gBitSmarty->assign('liberty_preview', true);
		// Save current gContent
		$oldGContent = $gContent;
		// Make us the content
		$gContent = $this;

		$ret = KernelTools::get_include_contents($this->getRenderFile());

		// Return gBitSystem to full render mode
		$gBitThemes->setFormatHeader( "html" );
		// Clear the preview flag
		$gBitSmarty->assign('liberty_preview', false);
		// Restore gContent
		$gContent = $oldGContent;

		return $ret;
	}

	// =========================================================================
	// Xref methods — delegates to LibertyXrefType (query logic) and
	// LibertyXref / LibertyXrefContent (data logic).
	// =========================================================================

	/**
	 * Return a LibertyXrefType instance scoped to this content object.
	 *
	 * The instance is created once from mContentTypeGuid and mPackageGuid, then
	 * cached in mXrefType for the lifetime of the request.  mPackageGuid is set
	 * by registerContentType() when handler_package differs from the content type
	 * guid (e.g. 'stock' for stockcomponent/stockassembly), enabling the dual-guid
	 * IN() query that covers both package-level and content-type-level xref schema rows.
	 *
	 * All public xref query methods on LibertyContent delegate here — do not
	 * construct LibertyXrefType directly in page or subclass code.
	 */
	protected function xrefType(): LibertyXrefType {
		return $this->mXrefType ??= new LibertyXrefType( $this->mContentTypeGuid, $this->mPackageGuid ?: null );
	}

	/**
	 * The visibility term to compose into a query that reads this content's liberty_xref rows with its own SQL.
	 * @see LibertyXrefType::visibleRowSql()
	 */
	public function getVisibleXrefSql( string $pAlias = 'x' ): array {
		return $this->xrefType()->visibleRowSql( $pAlias );
	}

	/**
	 * May the current user see this xref row of this content? For the pages that stream a row's file by xref_id.
	 */
	public function isXrefRowVisible( int $pXrefId ): bool {
		$vis = $this->getVisibleXrefSql( 'x' );
		return (bool)$this->mDb->getOne(
			"SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref` x WHERE x.`xref_id` = ? AND x.`content_id` = ?".$vis['where_sql'],
			[ $pXrefId, $this->mContentId, ...$vis['bind_vars'] ]
		);
	}

	/** @see LibertyXrefType::getDisplayGroups() */
	public function getXrefGroupList(): array {
		return $this->xrefType()->getDisplayGroups();
	}

	/** @see LibertyXrefType::getTypeMarkers() */
	public function getXrefSourceList(): array {
		return $this->xrefType()->getTypeMarkers();
	}

	/** @see LibertyXrefType::getAvailableItems() */
	public function getXrefTypeList( $xrefGroup = 0, $xrefTemplate = null ): array {
		return $this->xrefType()->getAvailableItems( $this->mContentId, $xrefGroup, $xrefTemplate );
	}

	/** @see LibertyXrefType::getTemplateFormats() */
	public function getXrefFormatList(): array {
		return $this->xrefType()->getTemplateFormats();
	}

	/**
	 * Whether the edit and add pages for this content type's xref rows offer the start/end date fields
	 * (a "Time period" tab). Dates are a property of the row, not of its item type, so the page shows
	 * them once around the item's fields. Off by default; a content type whose rows are date-bounded
	 * (a contact's addresses and numbers) turns it on.
	 */
	public function xrefShowsDates(): bool {
		return false;
	}

	/** @see LibertyXrefType::getItemDefinition() */
	public function getXrefItemDefinition( string $pItem ): ?array {
		return $this->xrefType()->getItemDefinition( $pItem );
	}

	/**
	 * Resolve the Smarty *fields* template for one xref item template: just the inputs, with no
	 * heading, form tag or buttons, so the edit page and the add page can both show the same fields.
	 * Same resolution order as getXrefEditTemplate(), with `edit_<t>_fields.tpl`:
	 *   1. `<package>/templates/xref/<content_type_guid>/edit_<t>_fields.tpl`
	 *   2. `<package>/templates/xref/edit_<t>_fields.tpl`
	 *   3. `liberty/templates/xref/edit_<t>_fields.tpl`
	 * An empty or `generic` template means `text`. Returns null when no fields template exists, which
	 * tells the caller this item still has only a whole-page edit template (getXrefEditTemplate()).
	 *
	 * @param string|null $pTemplate  liberty_xref_item.template
	 * @return string|null            a `bitpackage:` template path, or null
	 */
	public function getXrefFieldsTemplate( ?string $pTemplate = null ): ?string {
		$pTemplate = trim( (string)$pTemplate );
		if( $pTemplate === '' || $pTemplate === 'generic' ) {
			$pTemplate = 'text';
		}
		$file     = 'edit_'.$pTemplate.'_fields.tpl';
		$package  = $this->mType['handler_package'] ?? 'liberty';
		$pkgConst = strtoupper( $package ).'_PKG_PATH';
		if( defined( $pkgConst ) ) {
			$base = constant( $pkgConst ).'templates/xref/';
			if( $this->mContentTypeGuid && file_exists( $base.$this->mContentTypeGuid.'/'.$file ) ) {
				return 'bitpackage:'.$package.'/xref/'.$this->mContentTypeGuid.'/'.$file;
			}
			if( file_exists( $base.$file ) ) {
				return 'bitpackage:'.$package.'/xref/'.$file;
			}
		}
		if( file_exists( LIBERTY_PKG_PATH.'templates/xref/'.$file ) ) {
			return 'bitpackage:liberty/xref/'.$file;
		}
		return null;
	}

	/**
	 * Load sort_order=0 type markers for this content item into mInfo.
	 *
	 * Results land in mInfo[$this->mXrefTypeKey] (default: 'xref_types').
	 * Subclasses set $mXrefTypeKey to a package-specific key, e.g. Contact uses
	 * 'contact_types' so edit.php can detect $isPerson.  No-ops if already populated.
	 *
	 * @see LibertyXrefType::getContentTypeMarkers()
	 */
	public function loadXrefTypeList(): void {
		if( $this->isValid() && empty( $this->mInfo[$this->mXrefTypeKey] ) ) {
			$this->mInfo[$this->mXrefTypeKey] = $this->xrefType()->getContentTypeMarkers( $this->mContentId );
		}
	}

	/**
	 * Populate mXrefInfo with a LibertyXrefContent for this content item.
	 * Creates one LibertyXrefGroup per display group (sort_order > 0), each holding
	 * LibertyXref instances for its active rows, plus a synthetic 'history' group
	 * when expired rows exist.
	 */
	public function loadXrefInfo(): void {
		if( $this->isValid() && !empty( $this->mContentTypeGuid ) ) {
			$this->mXrefInfo = $this->xrefType()->loadContent( $this->mContentId );
		}
	}

	/**
	 * Load a single xref row and its parent content item by xref_id.
	 *
	 * Used by edit_xref.php to populate the edit form for one row.  Loads the
	 * content item this xref belongs to into $this, then stores the xref's own
	 * data into mInfo['xref_store'] and mInfo['xref_title'] for template use.
	 *
	 * @param int|null $pXrefId  liberty_xref.xref_id to load
	 */
	public function loadXref( $pXrefId = NULL ): void {
		if ( BitBase::verifyId( $pXrefId ) ) {
			$xref = new LibertyXref();
			$xref->mContentTypeGuid = $this->mContentTypeGuid;
			$xref->mPackageGuid     = $this->mPackageGuid;
			$xref->load( $pXrefId );
			if ( $xref->mContentId ) {
				$this->load( $xref->mContentId );
				$this->mInfo['xref_title'] = $xref->mContentId;
				$this->mInfo['xref_store'] = $xref->mInfo;
				$this->mInfo['format_guid'] = 'text';
			}
		}
	}

	/**
	 * Fetch one xref row by xref_id, but only if it actually belongs to this
	 * content item — the "confirm ownership, then read the values I need for
	 * follow-up logic" check that recurs wherever a caller-supplied xref_id
	 * (from a form/URL) needs verifying before being acted on, not just
	 * trusted. Since xref_id is the primary key (one content_id per xref_id),
	 * the content_id condition isn't a lookup filter, it's the ownership
	 * check itself. Returns null if the xref_id doesn't exist or belongs to a
	 * different content_id — either way, "no such line exists on this content
	 * item" is the right response, not distinguishing the two. Found
	 * hand-rolled identically (differing only in which columns each caller
	 * went on to use) in food's FoodMovement::removeComponentLine()/
	 * updateComponentLine() and FoodAssembly::removeItem()/updateItem().
	 *
	 * @param int $pXrefId
	 * @return array|null  Full liberty_xref row, or null if not owned by this content item.
	 */
	public function getOwnedXrefRow( int $pXrefId ): ?array {
		return $this->mDb->getRow(
			"SELECT * FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `xref_id` = ? AND `content_id` = ?",
			[ $pXrefId, $this->mContentId ]
		) ?: null;
	}

	/**
	 * Write one xref row for this content item (insert or update).
	 *
	 * Delegates to LibertyXref::store().  On success, reloads the content item
	 * so mInfo reflects the current DB state, and writes the new xref_id back
	 * into $pParamHash['xref_id'].
	 *
	 * IMPORTANT: always pass a named variable — LibertyXref::store() takes
	 * &$pParamHash by reference; passing a literal array is a fatal error.
	 *
	 * @param array &$pParamHash  see LibertyXref::verify() for expected keys
	 * @return bool true on success
	 */
	public function storeXref( &$pParamHash ): bool {
		$xref = new LibertyXref();
		$xref->mContentTypeGuid = $this->mContentTypeGuid;
		$xref->mPackageGuid     = $this->mPackageGuid;
		if ( BitBase::verifyId( $pParamHash['xref_id'] ?? null ) ) {
			$xref->load( $pParamHash['xref_id'] );
		}
		if ( $xref->store( $pParamHash ) ) {
			$this->mInfo['xref_title'] = $xref->mContentId;
			$this->mInfo['xref_store'] = $xref->mInfo;
			$pParamHash['xref_id']     = $xref->mXrefId;
			$this->load();
			return true;
		}
		return false;
	}

	/**
	 * Reconcile one xref item's live rows on this content item against a wanted list, never wiping
	 * history or hand edits - see LibertyXref::reconcileItem() for the rules and parameters.
	 * Reloads the content item once afterwards if anything was written.
	 *
	 * @return array<string,int>  counts: inserted/archived/unchanged/kept_local
	 */
	public function reconcileXrefItem( string $pItem, array $pWanted, string|callable|null $pKey, bool $pStrictOwnership = false, bool $pKeepLinks = false ): array {
		$xref = new LibertyXref();
		$xref->mContentTypeGuid = $this->mContentTypeGuid;
		$xref->mPackageGuid     = $this->mPackageGuid;
		$counts = $xref->reconcileItem( (int)$this->mContentId, $pItem, $pWanted, $pKey, $pStrictOwnership, $pKeepLinks );
		if( !empty( $counts['failed'] ) ) {
			$this->mErrors['xref_'.$pItem] = implode( ' ', array_unique( $xref->mErrors ) );
		}
		if( $counts['inserted'] || $counts['archived'] ) {
			$this->load();
		}
		return $counts;
	}

	/**
	 * Upsert one xref item's value(s) for this content item — the "does a live
	 * row for this item already exist? update it in place; otherwise create
	 * one" shape that keeps recurring per-package (found hand-rolled twice in
	 * contact's own Contact::store() alone: the NAME item's single-row lookup,
	 * and, per-item inside, the P01/P02/B01+ type-tag diffing loop's own add
	 * case). Looks up the existing row via lookupXrefByItem(); everything else
	 * is delegated straight to storeXref().
	 *
	 * Only handles the single-item add-or-update half — a *set* of items
	 * (add some, remove others, per a caller-supplied "wanted" list, as the
	 * type-tag checkboxes need) still needs its own diff loop against
	 * getTypeMarkerXrefs() or similar; this isn't a replacement for that,
	 * just the one-item primitive it (and simpler single-value cases) can
	 * both build on.
	 *
	 * @param int    $pContentId
	 * @param string $pItem     xref item code
	 * @param array  $pValues   xkey/xkey_ext/data('edit')/etc. — anything
	 *                          storeXref()'s own $pParamHash accepts, other
	 *                          than content_id/item/xref_id/fAddXref (set here)
	 * @return bool  true on success
	 */
	public function upsertXref( int $pContentId, string $pItem, array $pValues ): bool {
		$existing = self::lookupXrefByItem( $pContentId, $pItem, $this->mContentTypeGuid, $this->mPackageGuid );
		$xrefHash = array_merge( $pValues, [ 'content_id' => $pContentId, 'item' => $pItem ] );
		if ( $existing ) {
			$xrefHash['xref_id'] = $existing['xref_id'];
		} else {
			$xrefHash['fAddXref'] = 1;
		}
		return $this->storeXref( $xrefHash );
	}

	/**
	 * Static counterpart to upsertXref() for callers with no loaded content
	 * object at hand (import scripts, mostly) — same existing-or-add shape for
	 * a single-cardinality item (one row per content_id+item; for a
	 * timestamped reading series instead, see insertXrefReadingIfNew()). No
	 * content_type_guid scoping, same reasoning as insertXrefReadingIfNew():
	 * content_id already scopes to one specific content item, so there's no
	 * cross-package item-code collision risk here the way there is for a
	 * lookup keyed by item code alone. Found hand-rolled in food's
	 * ImportFoodInfo.php (foodStoreXref()).
	 *
	 * @param int             $pContentId
	 * @param string|string[] $pItem     a single item code, or an array of
	 *                                   mutually-exclusive alternatives (same
	 *                                   convention as lookupXrefByItem()) —
	 *                                   "update whichever of these is
	 *                                   actually set". With an array and no
	 *                                   existing row under any of them, there's
	 *                                   no single item code to create under, so
	 *                                   this is a no-op (returns false) rather
	 *                                   than guessing one.
	 * @param array  $pValues  xkey/xkey_ext/data('edit')/xref/entry_date/
	 *                         last_update_date/etc — anything LibertyXref::
	 *                         store()'s own $pParamHash accepts, other than
	 *                         content_id/item/xref_id/fAddXref (set here).
	 *                         Any field NOT included is left alone on an
	 *                         update — EXCEPT xorder, which LibertyXref::
	 *                         verify() always defaults to 0 unless it's
	 *                         explicitly present; this method preserves the
	 *                         row's existing xorder on update in that case,
	 *                         so a caller doing a genuinely partial update
	 *                         (e.g. just start_date) doesn't silently reset
	 *                         it. Pass 'xorder' explicitly to really change it.
	 * @return bool  true on success, false on failure or the no-op case above
	 */
	public static function upsertXrefByContentId( int $pContentId, $pItem, array $pValues ): bool {
		global $gBitDb;
		if( is_array( $pItem ) ) {
			$itemSql  = 'IN (' . implode( ',', array_fill( 0, count( $pItem ), '?' ) ) . ')';
			$bindVars = array_merge( [ $pContentId ], $pItem );
		} else {
			$itemSql  = '= ?';
			$bindVars = [ $pContentId, $pItem ];
		}
		// the current row only: an archived row is history (a VERSIONED item keeps its old rows) and is never written to again
		$existing = $gBitDb->getRow(
			"SELECT `xref_id`, `item`, `xorder` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` $itemSql AND ( `end_date` IS NULL OR `end_date` > ".time()." )",
			$bindVars
		);
		if( !$existing && is_array( $pItem ) ) {
			return false;
		}
		$xrefHash = array_merge( $pValues, [ 'content_id' => $pContentId, 'item' => $existing['item'] ?? $pItem ] );
		if( $existing ) {
			$xrefHash['xref_id'] = (int)$existing['xref_id'];
			if( !isset( $xrefHash['xorder'] ) ) {
				$xrefHash['xorder'] = (int)$existing['xorder'];
			}
		} else {
			$xrefHash['fAddXref'] = 1;
		}
		$xref = new LibertyXref();
		return $xref->store( $xrefHash );
	}

	/**
	 * Write an xref row using the audit-trail stepping pattern.
	 *
	 * Delegates to LibertyXref::stepXref().  The expunge value in $pParamHash
	 * controls whether the row is hard-deleted outright (3), closed and a new
	 * one opened (2), just closed/archived (1), or restored/updated in place
	 * (0).  See LibertyXref::stepXref() for the full semantics.  Reloads the
	 * content item on success.
	 *
	 * @param array &$pParamHash  must include 'xref_id' and 'expunge'
	 * @return bool true on success
	 */
	public function stepXref( &$pParamHash ): bool {
		$xref = new LibertyXref();
		$xref->mContentTypeGuid = $this->mContentTypeGuid;
		$xref->mPackageGuid     = $this->mPackageGuid;
		$xref->load( $pParamHash['xref_id'] );
		if ( $xref->stepXref( $pParamHash ) ) {
			$this->mInfo['xref_title'] = $xref->mContentId;
			$this->mInfo['xref_store'] = $xref->mInfo;
			$this->load();
			return true;
		}
		$this->mErrors = array_merge( $this->mErrors, $xref->mErrors );
		return false;
	}

	/**
	 * Hard-delete every row the History tab lists for this item (the retired rows: end_date in the past), the same as pressing each row's Delete
	 * (expunge=3) except that no file is touched - a retired image row's file stays on disk, only the records go. The rows come from the same load
	 * the tab uses, so exactly what the visitor's roles let them see is removed and nothing else (a live row, or one the tab hides, is safe).
	 * The caller checks the expunge permission.
	 * @return int the number of rows removed
	 */
	public function clearXrefHistory(): int {
		if( !$this->isValid() ) {
			return 0;
		}
		$ids = [];
		foreach( $this->xrefType()->loadContent( (int)$this->mContentId )->mGroups['history']->mXrefs ?? [] as $row ) {
			$ids[] = (int)$row['xref_id'];
		}
		if( !$ids ) {
			return 0;
		}
		$this->StartTrans();
		foreach( array_chunk( $ids, 200 ) as $chunk ) {
			$this->mDb->query( "DELETE FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `end_date` IS NOT NULL AND `xref_id` IN (".implode( ',', array_fill( 0, count( $chunk ), '?' ) ).")", array_merge( [ (int)$this->mContentId ], $chunk ) );
		}
		$this->CompleteTrans();
		return count( $ids );
	}

}
