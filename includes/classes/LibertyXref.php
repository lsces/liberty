<?php
/**
 * @package liberty
 * @subpackage classes
 */

namespace Bitweaver\Liberty;

use Bitweaver\BitBase;
use Bitweaver\BitDate;
use Bitweaver\KernelTools;

/**
 * Represents a single row in liberty_xref.
 *
 * liberty_xref is the live data table of the xref system.  Each row attaches a
 * typed key-value record to a content item:
 *
 *   content_id   — the liberty_content row this xref belongs to
 *   item         — the slot key (matches liberty_xref_item.item), e.g. '#P', 'REQN', 'SGL'
 *   xorder       — sequence within multiple-cardinality items; 0 for single items
 *   xref         — optional FK to another content_id (e.g. linked contact or component)
 *   xkey         — short key value (max 32 chars), e.g. SCREF code, postcode, quantity
 *   xkey_ext     — longer extension of xkey (max 250 chars), e.g. pipe-separated name parts
 *   data         — free-text blob, e.g. notes or a "from" label
 *   start_date   — when this xref became active (NULL = open / not date-bounded)
 *   end_date     — when this xref expired (NULL = still active)
 *   entry_date   — when this row was first created; set once on insert, never touched by
 *                  updates thereafter. Pass 'entry_date' in $pParamHash to override the
 *                  default (current UTC time) — e.g. to stamp a batch of related xrefs
 *                  (inserted across several store() calls) with one shared value for later
 *                  grouping.
 *   last_update_date — last write timestamp
 *
 * This class handles load/verify/store for a single row.  For bulk loading of all
 * xref rows belonging to a content item, use LibertyXrefGroup / LibertyXrefContent.
 *
 * The stepXref() method implements an audit-trail pattern: instead of updating a row
 * in place it closes the current row (sets end_date) and opens a new one, preserving
 * history. Expired rows are swept into the synthetic 'history' group by LibertyXrefType::loadContent().
 */
class LibertyXref extends BitBase implements \ArrayAccess {
	/**
	 * Item flags: bits in liberty_xref_item.multiple. 0 is a single-row item with the default in-place save, 1 (MANY) the old multiple=1.
	 * The old -1 (read-only, many) is 3 and -2 (mutually exclusive, single) is 4; the liberty 5.1.6 upgrade converts them.
	 * VERSIONED, LEVEL and TAG are alternatives; READONLY and EXCLUSIVE stand alone.
	 */
	public const FLAG_MANY      = 1;
	public const FLAG_READONLY  = 2;
	public const FLAG_EXCLUSIVE = 4;
	public const FLAG_VERSIONED = 8;
	public const FLAG_LEVEL     = 16;
	public const FLAG_TAG       = 32;

	/** Flag names by bit, for the schema pages. */
	public const FLAG_NAMES = [
		self::FLAG_MANY => 'MANY', self::FLAG_READONLY => 'READONLY', self::FLAG_EXCLUSIVE => 'EXCLUSIVE',
		self::FLAG_VERSIONED => 'VERSIONED', self::FLAG_LEVEL => 'LEVEL', self::FLAG_TAG => 'TAG',
	];

	/** The flags of a stored `multiple` value. */
	public static function flags( $pMultiple ): int {
		return max( 0, (int)$pMultiple );
	}

	/** True when a stored `multiple` value has the flag set. */
	public static function hasFlag( $pMultiple, int $pFlag ): bool {
		return ( self::flags( $pMultiple ) & $pFlag ) === $pFlag;
	}

	/** The names of the flags set in a stored `multiple` value, comma-joined ('' for none), for the schema pages. */
	public static function flagNames( $pMultiple ): string {
		$f = self::flags( $pMultiple );
		return implode( ', ', array_filter( self::FLAG_NAMES, fn( $bit ) => ( $f & $bit ) === $bit, ARRAY_FILTER_USE_KEY ) );
	}

	/** True when an item's flags combine more than one of VERSIONED, LEVEL and TAG, which are alternatives. */
	public static function flagsConflict( $pMultiple ): bool {
		$f = self::flags( $pMultiple );
		return ( ( $f & self::FLAG_VERSIONED ) ? 1 : 0 ) + ( ( $f & self::FLAG_LEVEL ) ? 1 : 0 ) + ( ( $f & self::FLAG_TAG ) ? 1 : 0 ) > 1;
	}

	/** SQL condition: the column has the flag set, the SQL twin of hasFlag(). */
	public static function flagSql( string $pColumn, int $pFlag ): string {
		return "( $pColumn > 0 AND BIN_AND( $pColumn, $pFlag ) = $pFlag )";
	}

	/** x_group value of the loaded xref's item definition */
	public $mType;
	/** item key of the loaded row (matches liberty_xref_item.item) */
	public $mItem;
	/** primary key of the loaded liberty_xref row */
	public $mXrefId;
	/** content_id this xref belongs to */
	public $mContentId;
	/** BitDate instance used for start/end date conversions */
	public $mDate;
	/** when set, scopes liberty_xref_item lookups to this content type */
	public $mContentTypeGuid = '';
	/** when set alongside mContentTypeGuid, extends the scope to include package-level items (dual-guid schema) */
	public string $mPackageGuid = '';
	/** flat row data — populated by load() and fromRow(); underpins ArrayAccess */
	protected array $mRow = [];

	public function __construct( $iXrefId = NULL ) {
		$this->mXrefId = NULL;
		$this->mItem = NULL;
		parent::__construct();
		if( $iXrefId ) {
			$this->load( $iXrefId );
		}

		$this->mDate = new BitDate();
		$this->mDate->get_display_offset();
	}

	/**
	 * Construct a LibertyXref instance from a bulk-loaded result row.
	 *
	 * Used by LibertyXrefType::loadContent() to populate LibertyXrefGroup::mXrefs
	 * without going through load(). The row is stored flat in $mRow; ArrayAccess
	 * exposes it so templates continue to use {$xrefInfo.xkey} syntax unchanged.
	 *
	 * @param array $row  result row from the LibertyXrefType::loadContent() query
	 */
	public static function fromRow( array $row ): self {
		$xref              = new self();
		$xref->mRow        = $row;
		if( array_key_exists( 'multiple', $row ) ) {
			// templates cannot test bits: ready-made yes/no
			$xref->mRow['item_readonly'] = self::hasFlag( $row['multiple'], self::FLAG_READONLY );
			$xref->mRow['item_level']    = self::hasFlag( $row['multiple'], self::FLAG_LEVEL );
		}
		$xref->mXrefId     = $row['xref_id'] ?? null;
		$xref->mItem       = $row['item'] ?? null;
		$xref->mContentId  = $row['content_id'] ?? null;
		return $xref;
	}

	// ArrayAccess — lets templates use {$xrefInfo.key} dot notation on bulk-loaded rows.
	public function offsetExists( mixed $offset ): bool  { return isset( $this->mRow[$offset] ); }
	public function offsetGet( mixed $offset ): mixed    { return $this->mRow[$offset] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void { $this->mRow[$offset] = $value; }
	public function offsetUnset( mixed $offset ): void   { unset( $this->mRow[$offset] ); }

	/** @return bool true if a row has been loaded (mXrefId is a valid integer) */
	public function isValid() {
		return $this->verifyId( $this->mXrefId );
	}

	/**
	 * Load a single liberty_xref row by its primary key.
	 *
	 * Joins liberty_xref_item to resolve the group (mType), item display title,
	 * and template.  Also derives source_title by appending xorder to the item
	 * title for multi-cardinality rows, and computes ignore_start/end_date flags
	 * so templates can treat NULL dates as "not set".
	 *
	 * On success populates mXrefId, mContentId, mType, mItem, and mInfo.
	 *
	 * @param int|null $pXrefId  liberty_xref.xref_id to load
	 */
	public function load( $pXrefId = NULL ) {
		if( BitBase::verifyId( $pXrefId ) ) {
			if( !empty( $this->mContentTypeGuid ) && !empty( $this->mPackageGuid ) ) {
				$guidFilter = "AND s.`content_type_guid` IN(?,?)";
				$bindVars   = [ $this->mContentTypeGuid, $this->mPackageGuid, $pXrefId ];
			} elseif( !empty( $this->mContentTypeGuid ) ) {
				$guidFilter = "AND s.`content_type_guid` = ?";
				$bindVars   = [ $this->mContentTypeGuid, $pXrefId ];
			} else {
				$guidFilter = '';
				$bindVars   = [ $pXrefId ];
			}
			$sql = "SELECT x.*, CASE
					WHEN x.`xorder` = 0 THEN s.`cross_ref_title`
					ELSE s.`cross_ref_title` || '-' || x.`xorder` END
					AS source_title, s.`item`, s.`x_group`,
					CASE WHEN x.`start_date` IS NULL THEN 'y' ELSE 'n' END AS `ignore_start_date`,
					CASE WHEN x.`end_date` IS NULL THEN 'y' ELSE 'n' END AS `ignore_end_date`,
					s.`cross_ref_title` AS `template_title`, s.`template`,
					s.`data` AS `item_data`, s.`multiple`
					FROM `".BIT_DB_PREFIX."liberty_xref` x
					JOIN `".BIT_DB_PREFIX."liberty_xref_item` s ON s.`item` = x.`item` $guidFilter
					WHERE x.`xref_id` = ?
					ORDER BY x.`xorder`";
			$result = $this->mDb->getRow( $sql, $bindVars );
			if( $result['content_id'] ) {
				$this->mXrefId    = $pXrefId;
				$this->mContentId = $result['content_id'];
				$this->mType      = $result["x_group"];
				$this->mItem      = $result['item'];
				$this->mInfo['title']       = $result['source_title'];
				$this->mInfo['format_guid'] = 'text';
				unset( $result['source_title'] );
				$this->mInfo['data'] = $result;
				$this->mRow = $result;
			}
		}
	}

	/**
	 * Validate and normalise the param hash before store().
	 *
	 * Reads raw POST/form values from $pParamHash and builds a clean
	 * $pParamHash['xref_store'] array ready for associateInsert/Update.
	 *
	 * Special flags in the hash:
	 *   fAddXref   — new row for a multiple-cardinality item; auto-increments xorder
	 *   fStepXref  — audit-trail step: opens a new row as the continuation of this one
	 *
	 * Date fields (start_Month/Day/Year/Hour/Minute + ignore_start_date etc.) are
	 * converted from display timezone to UTC and stored as SQL TIMESTAMP strings.
	 * Setting ignore_start_date/ignore_end_date to 'on' stores NULL for that date.
	 *
	 * @param array &$pParamHash  in/out; errors appended to $this->mErrors on failure
	 * @return bool true if no errors
	 */
	public function verify( &$pParamHash ) {
		global $gBitSystem;
		$pParamHash['xref_id'] = ( @$this->verifyId( $pParamHash['xref_id'] ) ) ? (int) $pParamHash['xref_id'] : null;

		if( isset( $pParamHash['content_id'] ) ) {
			$pParamHash['xref_store']['content_id'] = $pParamHash['content_id'];
		}
		if( isset( $pParamHash['item'] ) ) {
			$pParamHash['xref_store']['item'] = $pParamHash['item'];
		}

		// Default xorder only for a new row. An update (xref_id given) leaves the stored xorder
		// alone unless the caller passes one - defaulting it here silently reset every edited
		// row's position to 0 for any caller that hadn't load()ed the row first.
		if( empty( $pParamHash['xref_id'] ) ) {
			$pParamHash['xref_store']['xorder'] = 0;
		}

		if( isset( $pParamHash['fAddXref'] ) ) {
			$pParamHash['xref_store']['item']       = isset( $pParamHash['Array_xref_type_list'] ) ? $pParamHash['Array_xref_type_list']['Array.item'] : $pParamHash['item'];
			$pParamHash['xref_store']['content_id'] = $pParamHash['content_id'];
			if( !empty( $this->mContentTypeGuid ) && !empty( $this->mPackageGuid ) ) {
				$guidWhere = "AND x.`content_type_guid` IN(?,?)";
				$guidBind  = [ $pParamHash['xref_store']['item'], $this->mContentTypeGuid, $this->mPackageGuid ];
			} elseif( !empty( $this->mContentTypeGuid ) ) {
				$guidWhere = "AND x.`content_type_guid` = ?";
				$guidBind  = [ $pParamHash['xref_store']['item'], $this->mContentTypeGuid ];
			} else {
				$guidWhere = '';
				$guidBind  = [ $pParamHash['xref_store']['item'] ];
			}
			$sql  = "SELECT x.`multiple` FROM `".BIT_DB_PREFIX."liberty_xref_item` x WHERE x.`item` = ? $guidWhere";
			$itemMultiple = (int)$this->mDb->getOne( $sql, $guidBind );
			// READONLY items (the old multiple = -1, see liberty/DEVELOPER.md's Data model section) — the
			// item picker already excludes these (LibertyXrefType::getAvailableItems()),
			// this is defense-in-depth against a direct POST bypassing that. An EXCLUSIVE item
			// (the old -2) is NOT rejected here — it's a normal single-cardinality
			// add, store() evicts any sibling EXCLUSIVE item afterward (see there).
			if( self::hasFlag( $itemMultiple, self::FLAG_READONLY ) ) {
				$this->mErrors[] = KernelTools::tra( 'This item is read-only and cannot be added to.' );
				$next = 0;
			} elseif( self::hasFlag( $itemMultiple, self::FLAG_MANY ) ) {
				$sql  = "SELECT COALESCE( MAX(x.`xorder`) + 1, 1 ) FROM `".BIT_DB_PREFIX."liberty_xref` x WHERE x.`content_id` = ? AND x.`item` = ?";
				$next = $this->mDb->getOne( $sql, [ $pParamHash['xref_store']['content_id'], $pParamHash['xref_store']['item'] ] );
			} else {
				$next = 0;
			}
			$pParamHash['xref_store']['xorder'] = (int)$next;
		} elseif( !isset( $pParamHash['fStepXref'] ) && self::hasFlag( $this->mRow['multiple'] ?? 0, self::FLAG_READONLY )
			&& ( !isset( $pParamHash['expunge'] ) || isset( $pParamHash['xkey'] ) || isset( $pParamHash['xkey_ext'] ) || isset( $pParamHash['edit'] ) ) ) {
			// Editing an existing row in place (not adding, not audit-trail stepping) whose
			// item is flagged read-only — $this->mRow is only populated when load() has run,
			// i.e. LibertyContent::storeXref() pre-loaded this row for an edit. EXCLUSIVE
			// items are freely editable in place, only READONLY ones are rejected.
			//
			// The read-only flag is specifically about the stored VALUE (xkey/xkey_ext/data) -
			// stepXref()'s expunge family (1=archive, 2=step, default=restore) never touches
			// those, only end_date/lifecycle state, so a *pure* expunge call (isset(expunge),
			// none of xkey/xkey_ext/edit present) is exempted, the same way fStepXref already
			// exempts case 2 specifically. Still rejected if expunge is set but xkey/xkey_ext/
			// edit are ALSO present - edit_xref.php's own expunge branch passes the whole
			// $_REQUEST straight into stepXref(), so without this a crafted request could sneak
			// a real value edit through under an expunge=1 archive call on a read-only item.
			// Confirmed 2026-08-28: without any of this, archiving a read-only item's row (every
			// health xref item is READONLY) silently failed verify() and end_date never got
			// set, with no error surfaced to the caller.
			$this->mErrors[] = KernelTools::tra( 'This item is read-only and cannot be edited.' );
		}

		// VERSIONED, LEVEL and TAG are alternatives: an item defined with more than one has no single rule to follow
		if( self::flagsConflict( isset( $pParamHash['fAddXref'] ) ? ( $itemMultiple ?? 0 ) : ( $this->mRow['multiple'] ?? 0 ) ) ) {
			$this->mErrors[] = KernelTools::tra( 'This item is defined as more than one of versioned, level and tag, so it cannot be saved.' );
		}

		// Editing an existing row in place (not fAddXref) must preserve its current xorder rather
		// than the unconditional 0 default set above - a plain save otherwise silently zeroed a
		// multiple-cardinality item's xorder, which getAvailableItems() then reads as "this row
		// doesn't really count", hiding the item from the add picker despite multiple=1.
		if( !isset( $pParamHash['fAddXref'] ) && isset( $this->mRow['xorder'] ) ) {
			$pParamHash['xref_store']['xorder'] = (int)$this->mRow['xorder'];
		}

		if( isset( $pParamHash['fStepXref'] ) ) {
			$pParamHash['xref_store']['item']       = $this->mItem;
			$pParamHash['xref_store']['xorder']     = $this->mInfo['data']['xorder'] + 1;
			$pParamHash['xref_store']['content_id'] = $this->mContentId;
			$pParamHash['start_date']               = time();
			$pParamHash['ignore_end_date']          = 'on';
			$pParamHash['xref_store']['xref']       = 0;
			$pParamHash['xref_store']['xkey']       = '';
			$pParamHash['xref_store']['xkey_ext']   = '';
			$pParamHash['xref_store']['data']       = '';
		}

		// Truncated defensively (mb_substr, not a byte-oriented cut - a value ending mid-character
		// on a multi-byte name/tag would otherwise store mangled instead of just short) to this
		// class's own documented xkey/xkey_ext limits above - a caller occasionally hands this an
		// unexpectedly long value it had no reason to length-check itself (found live: a
		// MusicBrainz box-set release's CATALOGNUMBER tag listing every disc's own catalog code
		// joined together, 314 characters against xkey_ext's 250-char column) and a silent
		// truncation beats a fatal SQLSTATE 22001 on whatever the next surprisingly-long value
		// turns out to be, for every content type built on this class, not just the one that
		// happened to find it first.
		if( isset( $pParamHash['xorder'] ) )   { $pParamHash['xref_store']['xorder']   = (int)$pParamHash['xorder']; }
		if( isset( $pParamHash['xref'] ) )     { $pParamHash['xref_store']['xref']     = $pParamHash['xref']; }
		if( isset( $pParamHash['xkey'] ) )     { $pParamHash['xref_store']['xkey']     = mb_substr( (string)$pParamHash['xkey'], 0, 32 ); }
		if( isset( $pParamHash['xkey_ext'] ) ) { $pParamHash['xref_store']['xkey_ext'] = mb_substr( (string)$pParamHash['xkey_ext'], 0, 250 ); }
		if( isset( $pParamHash['edit'] ) )     { $pParamHash['xref_store']['data']     = $pParamHash['edit']; }

		// entry_date: stamped once at insert time, left untouched on update — unless the
		// caller explicitly overrides it (e.g. to align a batch of related xrefs, or an
		// importer backdating to the source record's own timestamp). Epoch int throughout,
		// matching liberty_content's created/last_modified convention — a non-int override is
		// assumed to be a plain UTC-formatted "Y-m-d H:i:s" string (the pre-migration column's
		// own shape), not a display-timezone-aware value.
		if( isset( $pParamHash['entry_date'] ) ) {
			// A numeric string is an epoch that arrived typed as string (strtotime() returns
			// false for it, which stored NULL and orphaned any rows matched on that stamp).
			$pParamHash['xref_store']['entry_date'] = is_int( $pParamHash['entry_date'] ) || ctype_digit( (string)$pParamHash['entry_date'] )
				? (int)$pParamHash['entry_date'] : strtotime( $pParamHash['entry_date'].' UTC' );
		} elseif( empty( $pParamHash['xref_id'] ) ) {
			$pParamHash['xref_store']['entry_date'] = $gBitSystem->getUTCTime();
		}

		// last_update_date: same override convention as entry_date above.
		$pParamHash['xref_store']['last_update_date'] = isset( $pParamHash['last_update_date'] )
			? ( is_int( $pParamHash['last_update_date'] ) || ctype_digit( (string)$pParamHash['last_update_date'] ) ? (int)$pParamHash['last_update_date'] : strtotime( $pParamHash['last_update_date'].' UTC' ) )
			: $gBitSystem->getUTCTime();

		$gBitSystem->mServerTimestamp->get_display_offset();

		// start_date/end_date: dual semantics preserved (see this method's own history in
		// kernel/DATETIME.md) — an int is already epoch UTC, a string is assumed to come from
		// display-timezone-aware form input and goes through getUTCFromDisplayDate(), which
		// already returns an epoch int on its own; no further conversion needed either way now.
		if( !empty( $pParamHash['start_date'] ) ) {
			$d = $pParamHash['start_date'];
			if( !is_int( $d ) ) {
				$d = str_replace( 'T', ' ', trim( (string)$d ) );
				if( strlen( $d ) === 16 ) { $d .= ':00'; }
				$d = $gBitSystem->mServerTimestamp->getUTCFromDisplayDate( $d );
			}
			$pParamHash['xref_store']['start_date'] = $d;
		}
		if( isset( $pParamHash['ignore_start_date'] ) && $pParamHash['ignore_start_date'] == 'on' ) { $pParamHash['xref_store']['start_date'] = null; }

		if( !empty( $pParamHash['end_date'] ) ) {
			$d = $pParamHash['end_date'];
			if( !is_int( $d ) ) {
				$d = str_replace( 'T', ' ', trim( (string)$d ) );
				if( strlen( $d ) === 16 ) { $d .= ':00'; }
				$d = $gBitSystem->mServerTimestamp->getUTCFromDisplayDate( $d );
			}
			$pParamHash['xref_store']['end_date'] = $d;
		}
		if( isset( $pParamHash['ignore_end_date'] ) && $pParamHash['ignore_end_date'] == 'on' ) { $pParamHash['xref_store']['end_date'] = null; }

		return count( $this->mErrors ) == 0;
	}

	/**
	 * Persist one liberty_xref row (insert or update).
	 *
	 * Calls verify() first.  Inserts if $pParamHash['xref_id'] is absent;
	 * updates the matching row otherwise.  On insert, allocates a new xref_id
	 * from liberty_xref_seq and writes it back into $pParamHash['xref_id'].
	 * Always reloads the row after writing so mInfo reflects the stored state.
	 *
	 * IMPORTANT: always pass a named variable — this method takes &$pParamHash
	 * by reference and will fatal if given a literal array.
	 *
	 * @param array &$pParamHash  see verify() for expected keys
	 * @return bool true on success
	 */
	public function store( &$pParamHash = NULL ) {
		global $gBitSystem;
		if( $this->verify( $pParamHash ) && $this->verifyItemDefined( $pParamHash ) ) {
			$table = BIT_DB_PREFIX."liberty_xref";
			$this->mDb->StartTrans();
			if( isset( $pParamHash['xref_id'] ) ) {
				if( !$this->storeVersioned( $pParamHash ) ) {
					$this->mDb->associateUpdate( $table, $pParamHash['xref_store'], [ "xref_id" => $pParamHash['xref_id'] ] );
				}
			} else {
				$this->mXrefId                        = $this->mDb->GenID( 'liberty_xref_seq' );
				$pParamHash['xref_id']                = $this->mXrefId;
				$pParamHash['xref_store']['xref_id']  = $this->mXrefId;
				$this->mDb->associateInsert( $table, $pParamHash['xref_store'] );
			}
			$this->load( $this->mXrefId );
			// EXCLUSIVE (the old multiple = -2) = mutually exclusive within the same group (see liberty/DEVELOPER.md's
			// Data model section) — a successful store of one such item evicts any *other*
			// item in the same x_group that's also EXCLUSIVE, for this content_id. Hard
			// delete, not stepXref's archive path — mirrors stepXref's own expunge=3 case,
			// no history trace kept for the choice that lost out. Runs on every store (add or
			// in-place edit) of an EXCLUSIVE item, not just fAddXref, so it's self-healing against any
			// stale sibling left over from before this item was flagged EXCLUSIVE.
			if( self::hasFlag( $this->mRow['multiple'] ?? 0, self::FLAG_EXCLUSIVE ) ) {
				if( !empty( $this->mContentTypeGuid ) && !empty( $this->mPackageGuid ) ) {
					$guidWhere = "AND s.`content_type_guid` IN(?,?)";
					$guidBind  = [ $this->mContentTypeGuid, $this->mPackageGuid ];
				} elseif( !empty( $this->mContentTypeGuid ) ) {
					$guidWhere = "AND s.`content_type_guid` = ?";
					$guidBind  = [ $this->mContentTypeGuid ];
				} else {
					$guidWhere = '';
					$guidBind  = [];
				}
				$siblings = "SELECT s.`item` FROM `".BIT_DB_PREFIX."liberty_xref_item` s
						WHERE s.`x_group` = ? $guidWhere AND ".self::flagSql( 's.`multiple`', self::FLAG_EXCLUSIVE )." AND s.`item` != ?";
				$siblingBind = array_merge( [ $this->mType ], $guidBind, [ $this->mItem ] );
				// a VERSIONED sibling is archived, so the choice that lost out leaves its history; any other is deleted
				$now = $gBitSystem->getUTCTime();
				$this->mDb->query(
					"UPDATE `".BIT_DB_PREFIX."liberty_xref` SET `end_date` = ? WHERE `content_id` = ? AND ( `end_date` IS NULL OR `end_date` > ? )
					 AND `item` IN ( $siblings AND ".self::flagSql( 's.`multiple`', self::FLAG_VERSIONED )." )",
					array_merge( [ $now, $this->mContentId, $now ], $siblingBind )
				);
				$this->mDb->query(
					"DELETE FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` IN ( $siblings AND NOT ".self::flagSql( 's.`multiple`', self::FLAG_VERSIONED )." )",
					array_merge( [ $this->mContentId ], $siblingBind )
				);
			}
			$this->mDb->CompleteTrans();
			return true;
		}
		return false;
	}

	/**
	 * The save rule of a VERSIONED item: an edit archives the row as it was (end_date = the change date, nothing else touched) and
	 * starts a new live row from that date with the new values, in the same place (same xorder). A 'minor_change' request flag saves
	 * in place instead (a typo, a correction), and last_update_date moves. Anything that is not an edit of a live row is left to the
	 * plain update: adding, stepping, archiving or restoring (expunge, end_date and ignore_end_date), an edit that changes nothing.
	 * 'change_date' (epoch) in the parameters overrides the change date, default now.
	 *
	 * @param array &$pParamHash  as verified by verify(); xref_id is the row being edited and is replaced by the new row's id
	 * @return bool true when the versioned save was made (the caller then does not update the row in place)
	 */
	protected function storeVersioned( array &$pParamHash ): bool {
		global $gBitSystem;
		if( !empty( $pParamHash['minor_change'] ) || isset( $pParamHash['fAddXref'] ) || isset( $pParamHash['fStepXref'] ) || isset( $pParamHash['expunge'] )
			|| isset( $pParamHash['end_date'] ) || isset( $pParamHash['ignore_end_date'] ) ) {
			return false;
		}
		if( (int)( $this->mRow['xref_id'] ?? 0 ) !== (int)$pParamHash['xref_id'] ) {
			$this->load( $pParamHash['xref_id'] );
		}
		$old = $this->mRow;
		if( empty( $old['xref_id'] ) || !self::hasFlag( $old['multiple'] ?? 0, self::FLAG_VERSIONED ) ) {
			return false;
		}
		$now = $gBitSystem->getUTCTime();
		if( !empty( $old['end_date'] ) && (int)$old['end_date'] <= $now ) {
			return false;
		}
		$new = $pParamHash['xref_store'];
		$changed = false;
		foreach( [ 'xref', 'xkey', 'xkey_ext', 'data' ] as $col ) {
			if( array_key_exists( $col, $new ) && (string)$new[$col] !== (string)( $old[$col] ?? '' ) ) {
				$changed = true;
			}
		}
		if( !$changed ) {
			return false;
		}
		$change = isset( $pParamHash['change_date'] ) ? (int)$pParamHash['change_date'] : $now;
		$this->mDb->query( "UPDATE `".BIT_DB_PREFIX."liberty_xref` SET `end_date` = ? WHERE `xref_id` = ?", [ $change, (int)$old['xref_id'] ] );
		$row = [];
		foreach( [ 'content_id', 'item', 'xorder', 'xref', 'xkey', 'xkey_ext', 'data' ] as $col ) {
			$row[$col] = array_key_exists( $col, $new ) ? $new[$col] : ( $old[$col] ?? null );
		}
		$row['start_date']       = $change;
		$row['end_date']         = null;
		// The new version is entered now unless the caller gives an entry_date of its own (null included): a record that
		// finds its dependent rows by that stamp keeps them attached across versions this way.
		$row['entry_date']       = array_key_exists( 'entry_date', $pParamHash ) ? ( $pParamHash['xref_store']['entry_date'] ?? null ) : $now;
		$row['last_update_date'] = $now;
		$this->mXrefId       = $this->mDb->GenID( 'liberty_xref_seq' );
		$row['xref_id']      = $this->mXrefId;
		$this->mDb->associateInsert( BIT_DB_PREFIX."liberty_xref", $row );
		$pParamHash['xref_id']               = $this->mXrefId;
		$pParamHash['xref_store']['xref_id'] = $this->mXrefId;
		return true;
	}

	/**
	 * A new row must be for an item the content's type (or its package) defines. Without a definition nothing can
	 * list, edit or order the row, and a type whose scheme was never applied (or was wiped by a restore) would take
	 * writes happily and show an empty page afterwards - so refuse, and say what to apply. Updates of an existing row
	 * are left alone.
	 *
	 * @param array $pParamHash  as verified: xref_store carries the item and content_id
	 */
	protected function verifyItemDefined( array $pParamHash ): bool {
		if( isset( $pParamHash['xref_id'] ) ) {
			return true;
		}
		$item      = $pParamHash['xref_store']['item'] ?? null;
		$contentId = $pParamHash['xref_store']['content_id'] ?? null;
		if( $item === null || $contentId === null ) {
			return true;
		}
		global $gLibertySystem;
		$typeGuid    = $this->mContentTypeGuid ?: (string)$this->mDb->getOne( "SELECT `content_type_guid` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ?", [ $contentId ] );
		$packageGuid = $this->mPackageGuid ?: (string)( $gLibertySystem->mContentTypes[$typeGuid]['handler_package'] ?? '' );
		if( $typeGuid === '' ) {
			return true;
		}
		$guids = array_values( array_unique( array_filter( [ $typeGuid, $packageGuid ] ) ) );
		$defined = (int)$this->mDb->getOne(
			"SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref_item` WHERE `item` = ? AND `content_type_guid` IN (".implode( ',', array_fill( 0, count( $guids ), '?' ) ).")",
			array_merge( [ $item ], $guids )
		);
		if( !$defined ) {
			$this->mErrors['xref_item'] = sprintf( KernelTools::tra( 'The xref item "%s" is not defined for %s, so it cannot be stored. Apply the type\'s xref scheme from liberty/admin/admin_local_scheme.php.' ), $item, $typeGuid );
			return false;
		}
		return true;
	}

	/**
	 * SQL for "this xref row is current": not ended, or ending in the future. The one definition for every
	 * query that reads a versioned item (an edit archives the old row by setting end_date), so a caller
	 * writing its own join does not retype the test and cannot get it subtly different.
	 *
	 * @param string   $pAlias  the liberty_xref table alias in the query (letters, digits, underscore)
	 * @param int|null $pNow    unix time to test against, default now
	 * @return string           a parenthesised condition, ready to follow AND
	 */
	public static function currentSql( string $pAlias = 'x', ?int $pNow = null ): string {
		$alias = preg_replace( '/[^A-Za-z0-9_]/', '', $pAlias );
		return "( $alias.`end_date` IS NULL OR $alias.`end_date` > ".( $pNow ?? time() )." )";
	}

	/**
	 * Store an xref row using the audit-trail stepping pattern.
	 *
	 * The expunge value in $pParamHash controls the step behaviour:
	 *   3  — hard delete: removes the row from liberty_xref outright, no history trace
	 *        left behind. Caller must gate this behind expunge permission specifically
	 *        (stricter than the update permission the other cases use) — see
	 *        LibertyContent::stepXref()'s caller, edit_xref.php.
	 *   2  — close the current row now (end_date = now) and immediately open a fresh
	 *        continuation row (fStepXref), preserving the full history chain
	 *   1  — close the current row (end_date = now) with no continuation; the xref
	 *        is retired (archived) and will appear in the history group on next load —
	 *        fully reversible, see the 0/default case
	 *   0  — restore: update in place with end_date cleared; standard non-stepping store
	 *
	 * @param array &$pParamHash  must include 'expunge' and 'xref_id'
	 * @return bool always true
	 */
	public function stepXref( &$pParamHash = NULL ) {
		if( isset( $pParamHash["expunge"] ) ) {
			$itemMultiple = $this->mRow['multiple'] ?? 0;
			if( in_array( (int)$pParamHash["expunge"], [ 1, 2, 3 ], true ) && self::hasFlag( $itemMultiple, self::FLAG_LEVEL ) ) {
				// LEVEL: edit only, a level is corrected in place and never archived or deleted
				$this->mErrors[] = KernelTools::tra( 'This item can only be edited, not archived or deleted.' );
				return false;
			}
			if( self::hasFlag( $itemMultiple, self::FLAG_TAG ) ) {
				// TAG: removed with no history, whichever way it was asked for; a step makes no sense
				if( (int)$pParamHash["expunge"] === 2 ) {
					$this->mErrors[] = KernelTools::tra( 'A tag is added and removed, it has no steps.' );
					return false;
				}
				if( (int)$pParamHash["expunge"] === 1 ) {
					$pParamHash["expunge"] = 3;
				}
			}
			switch( $pParamHash["expunge"] ) {
				case 3:
					$this->mDb->query(
						"DELETE FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `xref_id` = ?",
						[ $this->mXrefId ]
					);
					return true;
				case 2:
					$pParamHash['end_date'] = time();
					$this->store( $pParamHash );
					unset( $pParamHash['xref_id'] );
					$pParamHash['fStepXref'] = 1;
					break;
				case 1:
					$pParamHash['end_date'] = time();
					break;
				default:
					$pParamHash['ignore_end_date'] = 'on';
					break;
			}
		}
		$this->store( $pParamHash );
		return true;
	}

	/**
	 * Bring one xref item's live rows on a content item in line with what a source now says, without
	 * ever wiping them - the xref table records when each row was created and last edited, and a
	 * reload must keep that. Rows are matched by a natural key (a track's own file path, a person's
	 * MusicBrainz id, or '' for a single-valued item):
	 *   - no live row for a key          -> insert
	 *   - live row locally owned         -> left alone (see below), whatever the files say
	 *   - live row, different value      -> old row archived as-is (end_date set, fully reversible
	 *                                       via the xref history), new value inserted in its place
	 *   - live row, same value           -> untouched, nothing written
	 *   - live row the files no longer
	 *     mention, not locally owned     -> archived
	 *
	 * "Locally owned" = hand-edited: last_update_date later than entry_date. This routine only ever
	 * inserts or archives, never edits a live row in place, so a live row carrying a later update
	 * stamp can only have come from a hand edit (the xref edit page) - a correction a reload must
	 * never overwrite. A few seconds' grace covers entry_date/last_update_date being stamped by two
	 * separate clock reads on insert. With $pStrictOwnership (credit rows), a row with no 'source'
	 * in its data is also locally owned - every row this code writes carries one, so a row without
	 * it was added by hand. The one exception is xorder 0: the old single-row common-tag storage
	 * (the whole credit string in one 'artist' row, say) never carried a source either, and is
	 * exactly what the per-person rows replace.
	 *
	 * Not LibertyXref::stepXref(expunge=2): that writes the incoming values onto the row it closes
	 * (losing the old value) and numbers the continuation xorder+1 (colliding with the next track).
	 *
	 * @param int $pContentId  the content item whose rows are reconciled
	 * @param string $pItem
	 * @param list<array{key:string, xorder:int, xref?:int, xkey_ext?:string, xkey?:string, data?:array}> $pWanted
	 * @param string|callable|null $pKey  how a live row's key is read: a column name ('xkey_ext'
	 *                                    for a track's path), a callable taking the row, or null
	 *                                    for a single-valued item
	 * @param bool $pStrictOwnership
	 * @param bool $pKeepLinks  a live row's contact link (xref/xkey) survives a reload that doesn't carry one
	 *                         itself - a credit's name comes from Plex, the link to its contact from here, so
	 *                         a changed order or value must not unlink it
	 * @return array<string,int>  counts: inserted/archived/unchanged/kept_local
	 */
	public function reconcileItem( int $pContentId, string $pItem, array $pWanted, string|callable|null $pKey, bool $pStrictOwnership = false, bool $pKeepLinks = false ): array {
		$counts = [ 'inserted' => 0, 'archived' => 0, 'unchanged' => 0, 'kept_local' => 0 ];
		$live = $this->mDb->getAll(
			"SELECT `xref_id`, `xorder`, `xref`, `xkey`, `xkey_ext`, `data`, `entry_date`, `last_update_date`
			 FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = ? AND `end_date` IS NULL",
			[ $pContentId, $pItem ]
		);
		$liveByKey = [];
		foreach( $live as $row ) {
			$key = $pKey === null ? '' : ( is_callable( $pKey ) ? $pKey( $row ) : (string)$row[$pKey] );
			$liveByKey[$key][] = $row;
		}
		$isLocal = function( array $row ) use ( $pStrictOwnership ): bool {
			if( (int)$row['last_update_date'] - (int)$row['entry_date'] > 5 ) {
				return true;
			}
			if( $pStrictOwnership && (int)$row['xorder'] > 0 ) {
				$data = !empty( $row['data'] ) ? json_decode( $row['data'], true ) : null;
				return empty( $data['source'] );
			}
			return false;
		};
		$archive = function( array $row ) use ( &$counts ) {
			$stepHash = [ 'xref_id' => (int)$row['xref_id'], 'expunge' => 1 ];
			$xref = $this->newScopedXref();
			$xref->load( $stepHash['xref_id'] );
			$xref->stepXref( $stepHash );
			$counts['archived']++;
		};

		foreach( $pWanted as $want ) {
			$candidates = $liveByKey[$want['key']] ?? [];
			unset( $liveByKey[$want['key']] );
			if( array_filter( $candidates, $isLocal ) ) {
				// A hand-corrected row wins outright; any other live row under the same key is
				// left too rather than second-guessed.
				$counts['kept_local']++;
				continue;
			}
			$current = array_shift( $candidates );
			foreach( $candidates as $duplicate ) {
				$archive( $duplicate );
			}
			if( $pKeepLinks && $current ) {
				foreach( [ 'xref', 'xkey' ] as $field ) {
					if( empty( $want[$field] ) && !empty( $current[$field] ) ) {
						$want[$field] = $current[$field];
					}
				}
			}
			if( $current
				&& (int)$current['xorder'] === (int)$want['xorder']
				&& (int)$current['xref'] === (int)( $want['xref'] ?? 0 )
				&& (string)$current['xkey_ext'] === (string)( $want['xkey_ext'] ?? '' )
				&& (string)$current['xkey'] === (string)( $want['xkey'] ?? '' )
				&& ( !empty( $current['data'] ) ? json_decode( $current['data'], true ) : null ) == ( $want['data'] ?? null ) ) {
				$counts['unchanged']++;
				continue;
			}
			if( $current ) {
				$archive( $current );
			}
			$xrefHash = [ 'content_id' => $pContentId, 'item' => $pItem, 'xorder' => (int)$want['xorder'] ];
			if( !empty( $want['xref'] ) ) {
				$xrefHash['xref'] = (int)$want['xref'];
			}
			foreach( [ 'xkey_ext', 'xkey' ] as $field ) {
				if( isset( $want[$field] ) && $want[$field] !== '' ) {
					$xrefHash[$field] = $want[$field];
				}
			}
			if( isset( $want['data'] ) ) {
				$xrefHash['edit'] = json_encode( $want['data'] );
			}
			$inserting = $this->newScopedXref();
			if( $inserting->store( $xrefHash ) ) {
				$counts['inserted']++;
			} else {
				// Most likely an item with no definition for this type (verifyItemDefined()) - counted and reported, not
				// passed over as if it had been written.
				$counts['failed'] = ( $counts['failed'] ?? 0 ) + 1;
				foreach( $inserting->mErrors as $message ) {
					$this->mErrors[] = $message;
				}
			}
		}

		// Whatever's left is no longer in the files - archived, unless locally owned.
		foreach( $liveByKey as $rows ) {
			foreach( $rows as $row ) {
				if( $isLocal( $row ) ) {
					$counts['kept_local']++;
				} else {
					$archive( $row );
				}
			}
		}
		return $counts;
	}

	/**
	 * A fresh LibertyXref carrying this instance's content-type/package scope, for the row-level
	 * work reconcileItem() does (one instance per row - load()/store() keep per-row state).
	 */
	private function newScopedXref(): self {
		$xref = new self();
		$xref->mContentTypeGuid = $this->mContentTypeGuid;
		$xref->mPackageGuid     = $this->mPackageGuid;
		return $xref;
	}
}
