<?php
/**
 * @package liberty
 * @subpackage classes
 */

namespace Bitweaver\Liberty;

/**
 * Read-only query class for the xref schema tables.
 *
 * The xref system is defined by two DB tables before any data exists:
 *
 *   liberty_xref_group  — one row per logical group of xref slots for a content type
 *                         (e.g. 'address', 'reference', 'quantity').  The group sets
 *                         the display title, sort order, Smarty template, and role gate
 *                         for all items within it.
 *
 *   liberty_xref_item   — one row per named slot within a group (e.g. '#P', 'REQN',
 *                         'SGL').  Defines the item key, display title, cardinality
 *                         (multiple), role gate, and which Smarty template renders it.
 *
 * Neither table holds user data.  Live data lives in liberty_xref.
 *
 * ## Dual-guid schema (package-level + content-type-level)
 *
 * A package with multiple content types may define groups/items at two levels:
 *
 *   Package-level   — groups shared across all content types in the package.
 *                     content_type_guid = the package guid (e.g. 'stock').
 *                     Example: 'stgrp', 'supplier', 'kitlocker' in stock — these
 *                     apply equally to stockcomponent and stockassembly.
 *
 *   Content-type-level — groups specific to one content type.
 *                        content_type_guid = the content type guid
 *                        (e.g. 'stockcomponent', 'stockassembly').
 *                        Example: 'quantity', 'values' for stockcomponent.
 *
 * To cover both levels, supply $packageGuid to the constructor. Two different join
 * strategies are used, depending on what the method already knows:
 *
 *   - getTypeMarkers()/getAvailableItems()/getContentTypeMarkers()/getDisplayGroups()
 *     query items/groups generically and use the same IN(contentTypeGuid, packageGuid)
 *     filter on both sides of the item↔group JOIN — safe because that admits only this
 *     one content type's own two guid levels, never a sibling type's guid (a
 *     stockcomponent instance's filter can never match a stockassembly-only group).
 *     Handles a site whose groups were never split per content type (item rows
 *     split, but their shared group still sits at the package level) transparently.
 *   - loadContent() loads groups first (via the same IN-filter), then joins each
 *     group's own items using that specific row's own real content_type_guid —
 *     exact-match there is what prevents two guids sharing an x_group name (e.g.
 *     'quantity' on both stockcomponent and stockassembly) from cross-attributing
 *     rows to the wrong loaded group once several groups are loaded side by side.
 *
 * The stock package is the reference implementation of this pattern.
 *
 * ## Usage
 *
 * Always access via LibertyContent::xrefType(), which lazily constructs and caches
 * the instance using mContentTypeGuid and mPackageGuid (set by registerContentType()).
 * Do not instantiate directly in page code.
 *
 * Instance methods — content-type-scoped runtime queries, role-filtered.
 * Static methods  — unfiltered admin queries across all content types.
 */
class LibertyXrefType {

	public function __construct(
		private string $contentTypeGuid,
		private ?string $packageGuid = null
	) {}

	// -------------------------------------------------------------------------
	// Runtime queries — role-filtered, content-type-scoped.
	// Called via LibertyContent::xrefType()->method().
	// -------------------------------------------------------------------------

	/**
	 * The role gate every xref query applies to one role_id column (a group's or an item's): visible when the viewer
	 * carries that role, or is mapped to it in users_roles_map. Anonymous carries -1, and every user carries it too.
	 *
	 * @param string $pAlias  table alias holding the role_id column, e.g. 'g' for a group, 's' for an item
	 * @return array{join:string,where:string,bind:array}  LEFT JOIN text, the WHERE term, and its bind values in order
	 */
	protected static function roleGate( string $pAlias ): array {
		global $gBitUser;
		$roles  = array_keys( $gBitUser->mRoles ?? [] ) ?: [-1];
		$userId = (int)( $gBitUser->mUserId ?? 0 );
		$map    = 'purm_'.$pAlias;
		return [
			'join'  => "LEFT OUTER JOIN `".BIT_DB_PREFIX."users_roles_map` $map ON $map.`user_id` = $userId AND $map.`role_id` = $pAlias.`role_id`",
			'where' => "($pAlias.`role_id` IN(".implode( ',', array_fill( 0, count( $roles ), '?' ) ).") OR $map.`user_id` = ?)",
			'bind'  => [ ...$roles, $userId ],
		];
	}

	/**
	 * Visibility term for code that reads liberty_xref rows with its own SQL (a file to stream, an Extras list, a credits
	 * query) rather than through loadContent(), which already applies it. Same shape as protector's content_list_sql_function:
	 * join_sql, where_sql (starts with AND) and bind_vars, to compose into the caller's query. Write paths and importers do
	 * not use it: they read every row on purpose.
	 *
	 * A row is visible when its item is defined for this content type (either guid level) and both the item and its group
	 * pass the role gate, as loadContent() decides. A row whose item has no definition at all is treated as Registered
	 * only, so a missing definition cannot lock logged-in users out, nor open the row to anonymous.
	 *
	 * @param string $pAlias  alias of the liberty_xref table in the caller's query
	 * @return array{join_sql:string,where_sql:string,bind_vars:array}
	 */
	public function visibleRowSql( string $pAlias = 'x' ): array {
		$guids = $this->packageGuid
			? "IN ('$this->contentTypeGuid', '$this->packageGuid')"
			: "= '$this->contentTypeGuid'";
		return self::buildVisibleRowSql( $pAlias, $guids );
	}

	/**
	 * visibleRowSql() for a query over rows of several content types in one package, such as a show's seasons: each row is
	 * judged by the definitions of its own content type (or the package's), taken from the query's liberty_content alias.
	 *
	 * @param string $pPackageGuid  the package the content types belong to, e.g. 'fisheyemedia'
	 * @param string $pAlias        alias of the liberty_xref table in the caller's query
	 * @param string $pContentAlias alias of the liberty_content table the caller has joined on content_id
	 * @return array{join_sql:string,where_sql:string,bind_vars:array}
	 */
	public static function visibleRowSqlForPackage( string $pPackageGuid, string $pAlias = 'x', string $pContentAlias = 'lc' ): array {
		return self::buildVisibleRowSql( $pAlias, "IN ($pContentAlias.`content_type_guid`, '$pPackageGuid')" );
	}

	/**
	 * @param string $pGuids  SQL comparing s.content_type_guid, e.g. "IN ('stockcomponent','stock')"
	 */
	private static function buildVisibleRowSql( string $pAlias, string $pGuids ): array {
		global $gBitUser;
		$itemGate   = self::roleGate( 's' );
		$groupGate  = self::roleGate( 'g' );
		$registered = $gBitUser->isRegistered() ? '1 = 1' : '1 = 0';
		$where = " AND ( EXISTS ( SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref_item` s
		                          JOIN `".BIT_DB_PREFIX."liberty_xref_group` g ON g.`x_group` = s.`x_group` AND g.`content_type_guid` = s.`content_type_guid`
		                          $itemGate[join] $groupGate[join]
		                          WHERE s.`item` = $pAlias.`item` AND s.`content_type_guid` $pGuids
		                            AND $itemGate[where] AND $groupGate[where] )
		          OR ( $registered AND NOT EXISTS ( SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref_item` d
		                                           WHERE d.`item` = $pAlias.`item` AND d.`content_type_guid` $pGuids ) ) )";
		return [ 'join_sql' => '', 'where_sql' => $where, 'bind_vars' => [ ...$itemGate['bind'], ...$groupGate['bind'] ] ];
	}

	/**
	 * Return display groups (sort_order > 0) for this content type, filtered to the
	 * current user's roles.
	 *
	 * Used by add-xref pages to build the group selector.  Sort_order = 0 is the
	 * 'type' group (category markers); that is excluded here and loaded separately
	 * via getContentTypeMarkers().
	 *
	 * @return array[]  liberty_xref_group rows ordered by sort_order
	 */
	public function getDisplayGroups(): array {
		global $gBitSystem;
		$gate       = self::roleGate( 'g' );
		// Dual-guid join — see class docblock.
		$guidFilter = $this->packageGuid
			? "IN ('$this->contentTypeGuid', '$this->packageGuid')"
			: "= '$this->contentTypeGuid'";
		$result = $gBitSystem->mDb->query(
			"SELECT g.* FROM `".BIT_DB_PREFIX."liberty_xref_group` g
			 $gate[join]
			 WHERE g.`content_type_guid` $guidFilter AND g.`sort_order` > 0
			   AND $gate[where]
			 ORDER BY g.`sort_order`",
			$gate['bind']
		);
		$ret = [];
		while( $res = $result->fetchRow() ) {
			$ret[] = $res;
		}
		return $ret;
	}

	/**
	 * Return item slots in the x_group='type' group (sort_order=0) for this
	 * content type, filtered to the current user's roles.
	 *
	 * These are top-level type/category markers (e.g. contact's P01/P02 person
	 * subtypes). Used by type-selector forms in add_business.php, edit.php and
	 * similar. Scoped to x_group='type' specifically, not just any sort_order=0
	 * group - sort_order=0 alone only means "hidden from the general xref grid"
	 * (see loadContent()'s own sort_order>0 filter), a property some other,
	 * non-toggleable items also want (e.g. contact's own NAME item, x_group=
	 * 'name') without being swept into this picker too — sharing 'type'
	 * instead would leak such an item into this list as a bogus toggle option.
	 *
	 * @return array[]  [{item: string, name: string}, ...] ordered by item key
	 */
	public function getTypeMarkers(): array {
		global $gBitSystem;
		$gate       = self::roleGate( 'g' );
		// Dual-guid join — see class docblock.
		$guidFilter = $this->packageGuid
			? "IN ('$this->contentTypeGuid', '$this->packageGuid')"
			: "= '$this->contentTypeGuid'";
		$result = $gBitSystem->mDb->query(
			// EXISTS, not a JOIN, on the group: with the dual-guid filter a site can have the 'type'
			// group at both the package and the content-type level (mid-migration), and a JOIN then
			// returned every item once per matching group row.
			"SELECT g.`cross_ref_title` AS `type_name`, g.`item`
			 FROM `".BIT_DB_PREFIX."liberty_xref_item` g
			 $gate[join]
			 WHERE g.`content_type_guid` = '$this->contentTypeGuid' AND g.`x_group` = 'type'
			   AND EXISTS ( SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref_group` t
			                WHERE t.`x_group` = 'type' AND t.`content_type_guid` $guidFilter AND t.`sort_order` = 0 )
			   AND $gate[where]
			 ORDER BY g.`sort_order`, g.`item`",
			$gate['bind']
		);
		$ret = [];
		$cnt = 0;
		while( $res = $result->fetchRow() ) {
			$ret[$cnt]['item'] = $res['item'];
			$ret[$cnt++]['name'] = trim( $res['type_name'] );
		}
		return $ret;
	}

	/**
	 * Return the xref_id actually stored for each of this content item's own
	 * type-marker rows, keyed by item code — the "what's actually set" counterpart
	 * to getTypeMarkers() above (which returns what's *possible*, from schema
	 * metadata only, not what's stored for any particular content item).
	 *
	 * Type-marker items live in the x_group='type' group (sort_order=0), which
	 * loadContent() only loads groups with sort_order > 0 for — so they never
	 * appear in a loaded LibertyXrefContent (mXrefInfo), by design, not an
	 * omission. Callers managing a content item's own type markers (e.g.
	 * Contact's P01/P02/B01-B04 checkboxes) need this instead of reading
	 * mXrefInfo, and should use this rather than querying `liberty_xref`
	 * directly. Scoped to x_group='type' specifically (not just any
	 * sort_order=0 group) — see getTypeMarkers()'s own docblock for why.
	 *
	 * @param  int $pContentId
	 * @return array<string,int>  item code => xref_id
	 */
	public function getTypeMarkerXrefs( int $pContentId ): array {
		global $gBitSystem;
		// Dual-guid join — see class docblock. A false negative here makes a caller's
		// diff logic think nothing is set yet and re-insert an existing item as new.
		$guidFilter = $this->packageGuid
			? "IN ('$this->contentTypeGuid', '$this->packageGuid')"
			: "= '$this->contentTypeGuid'";
		$result = $gBitSystem->mDb->query(
			"SELECT x.`item`, x.`xref_id`
			 FROM `".BIT_DB_PREFIX."liberty_xref` x
			 JOIN `".BIT_DB_PREFIX."liberty_xref_item` i ON i.`item` = x.`item` AND i.`content_type_guid` $guidFilter
			 JOIN `".BIT_DB_PREFIX."liberty_xref_group` g ON g.`x_group` = i.`x_group` AND g.`content_type_guid` $guidFilter
			 WHERE x.`content_id` = ? AND g.`x_group` = 'type' AND g.`sort_order` = 0",
			[ $pContentId ]
		);
		$ret = [];
		while( $row = $result->fetchRow() ) {
			$ret[$row['item']] = (int)$row['xref_id'];
		}
		return $ret;
	}

	/**
	 * An item's definition data (liberty_xref_item.data) as an array. Two shapes are accepted: a plain
	 * list of field names, or an object. The list is treated as {"fields": [...]}. Options an object may
	 * carry (all optional):
	 *   fields  names of the JSON keys a json-list/json-text form offers
	 *   labels  {key: label} for the form (default: the key, capitalised)
	 *   wide    true for full-width inputs
	 *   follows another item this item's rows sort after (see orderFollowingRows())
	 *   key     a field whose value is also written to the row's `xkey` when saved through the form
	 *   ext     a list of fields whose non-empty values, joined with ", ", are also written to `xkey_ext`
	 *   legacy  {column: key} - for a row with no JSON yet, the form starts from these plain columns
	 *
	 * @param string|null $pItemData
	 * @return array  empty if the item has no usable definition data
	 */
	public static function parseItemHint( ?string $pItemData ): array {
		$hint = json_decode( (string)$pItemData, true );
		if( !is_array( $hint ) ) {
			return [];
		}
		return array_is_list( $hint ) ? [ 'fields' => $hint ] : $hint;
	}

	/**
	 * Turn the `json_field[key]` inputs of a json-list/json-text form into the row's JSON text (the `edit`
	 * param, which storeXref() saves as the row's `data`), and mirror flat columns from it as the item's
	 * definition data asks (`key` -> xkey, `ext` -> xkey_ext). Shared by edit_xref.php and add_xref.php.
	 *
	 * The row's existing JSON is the starting point, so keys the form does not carry (a list, a thumbnail
	 * path) survive. Every key the form did send replaces what was there, and a blank one is removed - a
	 * field emptied on the form is emptied in the data. A numeric-looking value becomes a number only when
	 * it reads back the same, so 007 and 1e3 stay text.
	 *
	 * @param array       &$pParamHash   the request; json_field in, edit (and maybe xkey, xkey_ext) out
	 * @param string|null  $pItemData    liberty_xref_item.data for the item
	 * @param string|null  $pExistingData the row's current `data` (null for a new row)
	 */
	public static function applyJsonFields( array &$pParamHash, ?string $pItemData, ?string $pExistingData ): void {
		if( !isset( $pParamHash['json_field'] ) || !is_array( $pParamHash['json_field'] ) ) {
			return;
		}
		$hint   = self::parseItemHint( $pItemData );
		$merged = json_decode( (string)$pExistingData, true );
		$merged = is_array( $merged ) ? $merged : [];
		foreach( $pParamHash['json_field'] as $key => $value ) {
			unset( $merged[$key] );
			$value = is_string( $value ) ? trim( $value ) : $value;
			if( is_numeric( $value ) && (string)( $value + 0 ) === (string)$value ) {
				$value = $value + 0;
			}
			if( $value !== '' && $value !== 0 && $value !== 0.0 && $value !== null ) {
				$merged[$key] = $value;
			}
		}
		if( !empty( $hint['key'] ) ) {
			$pParamHash['xkey'] = mb_substr( (string)( $merged[$hint['key']] ?? '' ), 0, 32 );
		}
		if( !empty( $hint['ext'] ) && is_array( $hint['ext'] ) ) {
			$parts = [];
			foreach( $hint['ext'] as $field ) {
				if( isset( $merged[$field] ) && !is_array( $merged[$field] ) && (string)$merged[$field] !== '' ) {
					$parts[] = (string)$merged[$field];
				}
			}
			$pParamHash['xkey_ext'] = mb_substr( implode( ', ', $parts ), 0, 250 );
		}
		$pParamHash['edit'] = json_encode( (object)$merged );
	}

	/**
	 * The definition of one item as a loaded row would carry it - the same aliases LibertyXref::load()
	 * puts on a row (template_title, item_data), so a template can be rendered for a row that does not
	 * exist yet (the add page). A definition registered at the content type's own level wins over the
	 * package-level one with the same item code.
	 *
	 * @param string $pItem  liberty_xref_item.item
	 * @return array|null    item, x_group, template_title, template, item_data, multiple, cross_ref_href; null if unknown
	 */
	public function getItemDefinition( string $pItem ): ?array {
		global $gBitSystem;
		$guidFilter = $this->packageGuid
			? "IN (?, ?)"
			: "= ?";
		$bindVars = $this->packageGuid
			? [ $pItem, $this->contentTypeGuid, $this->packageGuid, $this->contentTypeGuid ]
			: [ $pItem, $this->contentTypeGuid, $this->contentTypeGuid ];
		$row = $gBitSystem->mDb->getRow(
			"SELECT s.`item`, s.`x_group`, s.`cross_ref_title` AS `template_title`, s.`template`,
			        s.`data` AS `item_data`, s.`multiple`, s.`cross_ref_href`
			 FROM `".BIT_DB_PREFIX."liberty_xref_item` s
			 WHERE s.`item` = ? AND s.`content_type_guid` $guidFilter
			 ORDER BY CASE WHEN s.`content_type_guid` = ? THEN 0 ELSE 1 END",
			$bindVars
		);
		return $row ?: null;
	}

	/**
	 * Return available item slots for the add-xref type selector.
	 *
	 * Three modes controlled by the arguments:
	 *   $xrefTemplate set  — all items whose template matches, regardless of group
	 *   $xrefGroup > -1    — items in the group at that sort_order, excluding slots
	 *                        already filled for this content item (single-cardinality
	 *                        items that already have an active row; an item with
	 *                        multiple > 0 is always offered, whatever its rows' xorder)
	 *   $xrefGroup == -1   — same but across all groups (sort_order > 0)
	 *
	 * When a packageGuid was supplied at construction, item/group rows for both guids
	 * are included; each item only joins its own group (guid-consistent join).
	 *
	 * @param int         $contentId     liberty_content.content_id of the current item
	 * @param int         $xrefGroup     sort_order of the target group, or -1 for all
	 * @param string|null $xrefTemplate  filter by template name instead of group
	 * @return array{list: array<string,string>, type: array<string,string>}
	 */
	public function getAvailableItems( int $contentId, int $xrefGroup = 0, ?string $xrefTemplate = null ): array {
		global $gBitSystem;

		$db = $gBitSystem->mDb;
		$guidFilter = $this->packageGuid
			? "IN ('$this->contentTypeGuid', '$this->packageGuid')"
			: "= '$this->contentTypeGuid'";
		// READONLY items (the old multiple = -1, see liberty/DEVELOPER.md's Data model section) — never
		// offer a read-only item as something to add. An EXCLUSIVE item (the old -2)
		// stays offered — that's a normal, still-addable item, just one that evicts a
		// sibling on store.
		$notReadOnly = 'NOT '.LibertyXref::flagSql( 's.`multiple`', LibertyXref::FLAG_READONLY );
		$isMany      = LibertyXref::flagSql( 's.`multiple`', LibertyXref::FLAG_MANY );
		if( $xrefTemplate ) {
			$result = $db->query(
				"SELECT s.`cross_ref_title` AS `type_name`, s.`item`, s.`template`
				 FROM `".BIT_DB_PREFIX."liberty_xref_item` s
				 WHERE s.`content_type_guid` $guidFilter AND s.`template` = ? AND $notReadOnly
				 ORDER BY s.`sort_order`, s.`cross_ref_title`",
				[ $xrefTemplate ]
			);
		} elseif( $xrefGroup > -1 ) {
			$result = $db->query(
				"SELECT s.`cross_ref_title` AS `type_name`, s.`item`, s.`template`
				 FROM `".BIT_DB_PREFIX."liberty_xref_item` s
				 JOIN `".BIT_DB_PREFIX."liberty_xref_group` t
				     ON t.`x_group` = s.`x_group` AND t.`content_type_guid` $guidFilter
				 LEFT JOIN `".BIT_DB_PREFIX."liberty_xref` x
				     ON x.`item` = s.`item` AND x.`content_id` = ? AND (x.`end_date` IS NULL OR x.`end_date` > ?)
				 WHERE s.`content_type_guid` $guidFilter AND t.`sort_order` = ?
				   AND (x.`xref_id` IS NULL OR x.`xorder` > 0 OR $isMany) AND $notReadOnly
				 ORDER BY s.`sort_order`, s.`cross_ref_title`",
				[ $contentId, $gBitSystem->getUTCTime(), $xrefGroup ]
			);
		} else {
			$result = $db->query(
				"SELECT s.`cross_ref_title` AS `type_name`, s.`item`, s.`template`
				 FROM `".BIT_DB_PREFIX."liberty_xref_item` s
				 JOIN `".BIT_DB_PREFIX."liberty_xref_group` t
				     ON t.`x_group` = s.`x_group` AND t.`content_type_guid` $guidFilter
				 LEFT JOIN `".BIT_DB_PREFIX."liberty_xref` x
				     ON x.`item` = s.`item` AND x.`content_id` = ? AND (x.`end_date` IS NULL OR x.`end_date` > ?)
				 WHERE s.`content_type_guid` $guidFilter AND t.`sort_order` > 0
				   AND (x.`xref_id` IS NULL OR x.`xorder` > 0 OR $isMany) AND $notReadOnly
				 ORDER BY s.`sort_order`, s.`cross_ref_title`",
				[ $contentId, $gBitSystem->getUTCTime() ]
			);
		}
		$ret = [];
		while( $res = $result->fetchRow() ) {
			$ret['list'][$res['item']] = trim( $res['type_name'] );
			$ret['type'][$res['item']] = trim( $res['template'] ) !== '' ? trim( $res['template'] ) : 'generic';
		}
		if( !empty( $ret['list'] ) ) {
			$ret['replaces'] = $this->getExclusiveReplaced( $contentId, array_keys( $ret['list'] ) );
		}
		return $ret;
	}

	/**
	 * For each of the given items that is EXCLUSIVE, the titles of the live rows this content item already holds that saving it would
	 * replace: those of the other EXCLUSIVE items of the same group (weight or volume, say). Items that would replace nothing are absent.
	 *
	 * @param  int      $contentId
	 * @param  string[] $pItems  item codes
	 * @return array  item => [ title, ... ]
	 */
	protected function getExclusiveReplaced( int $contentId, array $pItems ): array {
		global $gBitSystem;
		$guidFilter = $this->packageGuid
			? "IN ('$this->contentTypeGuid', '$this->packageGuid')"
			: "= '$this->contentTypeGuid'";
		$excl = LibertyXref::flagSql( 's.`multiple`', LibertyXref::FLAG_EXCLUSIVE );
		$stored = $gBitSystem->mDb->getAll(
			"SELECT DISTINCT s.`item`, s.`x_group`, s.`cross_ref_title` FROM `".BIT_DB_PREFIX."liberty_xref_item` s
			 JOIN `".BIT_DB_PREFIX."liberty_xref` x ON x.`item` = s.`item` AND x.`content_id` = ? AND ( x.`end_date` IS NULL OR x.`end_date` > ? )
			 WHERE s.`content_type_guid` $guidFilter AND $excl",
			[ $contentId, $gBitSystem->getUTCTime() ]
		);
		if( !$stored ) {
			return [];
		}
		$groups = $gBitSystem->mDb->getAssoc(
			"SELECT s.`item`, s.`x_group` FROM `".BIT_DB_PREFIX."liberty_xref_item` s
			 WHERE s.`content_type_guid` $guidFilter AND $excl AND s.`item` IN (".implode( ',', array_fill( 0, count( $pItems ), '?' ) ).")",
			$pItems
		);
		$ret = [];
		foreach( $groups as $item => $group ) {
			foreach( $stored as $row ) {
				if( $row['x_group'] == $group && $row['item'] !== $item ) {
					$ret[$item][] = trim( $row['cross_ref_title'] );
				}
			}
		}
		return $ret;
	}

	/**
	 * Rows of an item whose liberty_xref_item.data declares {"follows":"<item>"} are moved to sit
	 * directly after the row of that item with the same xorder - e.g. a 'track_artist' row beside
	 * its 'track' in the same group, rather than all of them after every track (the group query
	 * orders by item first). Items that don't declare it keep the query's order exactly; a follower
	 * with no matching row stays at the end. Item data is either a plain list of json-list field
	 * names, or an object {"fields":[...], "follows":"<item>"} (see edit_json-list_fields.tpl).
	 *
	 * @param array $pRows  one group's live rows, in query order
	 * @return array
	 */
	protected static function orderFollowingRows( array $pRows ): array {
		$followers = [];
		$rest = [];
		foreach( $pRows as $row ) {
			$itemData = !empty( $row['item_data'] ) ? json_decode( $row['item_data'], true ) : null;
			if( is_array( $itemData ) && !empty( $itemData['follows'] ) && is_string( $itemData['follows'] ) ) {
				$followers[$itemData['follows']][(int)$row['xorder']][] = $row;
			} else {
				$rest[] = $row;
			}
		}
		if( !$followers ) {
			return $pRows;
		}
		$ret = [];
		foreach( $rest as $row ) {
			$ret[] = $row;
			if( isset( $followers[$row['item']][(int)$row['xorder']] ) ) {
				array_push( $ret, ...$followers[$row['item']][(int)$row['xorder']] );
				unset( $followers[$row['item']][(int)$row['xorder']] );
			}
		}
		foreach( $followers as $byOrder ) {
			foreach( $byOrder as $rows ) {
				array_push( $ret, ...$rows );
			}
		}
		return $ret;
	}

	/**
	 * Load all xref groups and their rows for a specific content item.
	 *
	 * Replaces the former LibertyXrefInfo::load() + LibertyXrefGroup::loadXrefs()
	 * two-class pattern. Returns a LibertyXrefContent whose mGroups array is keyed
	 * by x_group name. A synthetic 'history' group (sort_order 999) is appended
	 * when any expired rows are found.
	 *
	 * Each group's mXrefs array holds LibertyXref instances built via
	 * LibertyXref::fromRow(). Templates continue to use {$xrefInfo.xkey} dot
	 * notation — LibertyXref::ArrayAccess maps this transparently.
	 *
	 * Packages that enrich rows after loading (e.g. resolving contact titles)
	 * should override loadXrefInfo() in their class, call the parent, then walk
	 * $this->mXrefInfo->mGroups and mutate as needed.
	 *
	 * Rows within a group are ordered by liberty_xref_item.sort_order first (added
	 * 2026-08-21 — previously the query ignored that column entirely and rows fell
	 * back to alphabetical-by-item-code, which is why an item-level sort_order was
	 * effectively dead everywhere despite the column existing and several packages
	 * already populating it). Ties (the common case — most items still default to
	 * sort_order=0) fall back to item code, then xorder, matching prior behaviour
	 * exactly, so this is backward compatible for every group that hasn't set it.
	 *

	 * @param int $contentId  liberty_content.content_id to load rows for
	 * @return LibertyXrefContent
	 */
	public function loadContent( int $contentId ): LibertyXrefContent {
		global $gBitSystem, $gBitUser;

		$db          = $gBitSystem->mDb;
		$groupGate   = self::roleGate( 'g' );
		$itemGate    = self::roleGate( 's' );
		$guidFilter  = $this->packageGuid
			? "IN ('$this->contentTypeGuid', '$this->packageGuid')"
			: "= '$this->contentTypeGuid'";

		$content    = new LibertyXrefContent();
		$allHistory = [];

		// Live rows with no item definition for this type (under either guid): data that exists but that no group can
		// show. Reported, not left to read as an empty page.
		$undefined = $db->getCol(
			"SELECT DISTINCT x.`item` FROM `".BIT_DB_PREFIX."liberty_xref` x
			 WHERE x.`content_id` = ? AND x.`end_date` IS NULL
			   AND NOT EXISTS ( SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref_item` s WHERE s.`item` = x.`item` AND s.`content_type_guid` $guidFilter )
			 ORDER BY x.`item`",
			[ $contentId ]
		);
		if( $undefined ) {
			$content->mUndefinedItems = array_map( 'strval', $undefined );
			error_log( $content->getSchemeProblem( $this->contentTypeGuid ).' (content_id '.$contentId.')' );
		}

		$groupResult = $db->query(
			"SELECT g.`x_group`, g.`title`, g.`sort_order`, g.`template`, g.`role_id`, g.`content_type_guid` AS group_guid
			 FROM `".BIT_DB_PREFIX."liberty_xref_group` g
			 $groupGate[join]
			 WHERE g.`content_type_guid` $guidFilter AND g.`sort_order` > 0
			   AND $groupGate[where]
			 ORDER BY g.`sort_order`",
			$groupGate['bind']
		);
		if( !$groupResult ) return $content;

		while( $groupRow = $groupResult->fetchRow() ) {
			$group     = new LibertyXrefGroup( $groupRow, $this->contentTypeGuid, $this->packageGuid );
			$xGroup    = $groupRow['x_group'];
			$groupGuid = $groupRow['group_guid'];
			$rowResult = $db->query(
				"SELECT x.`xref_id`, x.`item`, x.`xref`, x.`xkey`, x.`xkey_ext`,
				        x.`xorder`, x.`data`, x.`start_date`, x.`end_date`, x.`last_update_date`, x.`entry_date`,
				        s.`template`, s.`cross_ref_href`, s.`multiple`, s.`data` AS `item_data`,
				        CASE WHEN x.`xorder` = 0 THEN s.`cross_ref_title`
				             ELSE s.`cross_ref_title` || '-' || x.`xorder` END AS xref_title,
				        CASE WHEN x.`end_date` IS NOT NULL AND x.`end_date` <= ? THEN 'history'
				             ELSE s.`x_group` END AS type_source,
				        lc_linked.`title` AS linked_title,
				        lc_linked.`data` AS linked_data
				 FROM `".BIT_DB_PREFIX."liberty_xref` x
				 JOIN `".BIT_DB_PREFIX."liberty_xref_item` s
				     ON s.`item` = x.`item`
				     AND s.`content_type_guid` = '$groupGuid'
				     AND s.`x_group` = '$xGroup'
				 LEFT JOIN `".BIT_DB_PREFIX."liberty_content` lc_linked ON lc_linked.`content_id` = x.`xref`
				 $itemGate[join]
				 WHERE x.`content_id` = ?
				   AND $itemGate[where]
				 ORDER BY s.`sort_order`, x.`item`, x.`xorder`",
				array_merge( [ $gBitSystem->getUTCTime(), $contentId ], $itemGate['bind'] )
			);
			if( $rowResult ) {
				$groupRows = [];
				while( $row = $rowResult->fetchRow() ) {
					if( $row['type_source'] === 'history' ) {
						$allHistory[] = LibertyXref::fromRow( $row );
					} else {
						$groupRows[] = $row;
					}
				}
				foreach( self::orderFollowingRows( $groupRows ) as $row ) {
					$group->mXrefs[] = LibertyXref::fromRow( $row );
				}
			}
			$content->mGroups[$xGroup] = $group;
		}

		// The synthetic history group is built here in PHP rather than fetched by the
		// role-filtered query above, so it never goes through that query's role_id
		// check — admin-only visibility has to be enforced explicitly instead.
		if( !empty( $allHistory ) && $gBitUser->isAdmin() ) {
			$historyGroup          = new LibertyXrefGroup(
				[ 'x_group' => 'history', 'title' => 'History', 'sort_order' => 999, 'template' => null, 'role_id' => 0 ],
				$this->contentTypeGuid,
				$this->packageGuid
			);
			$historyGroup->mXrefs  = $allHistory;
			$content->mGroups['history'] = $historyGroup;
		}

		return $content;
	}

	/**
	 * Return the distinct template format names defined across all item slots for
	 * this content type, filtered to the current user's roles.
	 *
	 * Used by the add-xref UI to know which item template types are available.
	 * Empty template values are normalised to 'generic'.
	 *
	 * @return string[]
	 */
	public function getTemplateFormats(): array {
		global $gBitSystem;
		$gate   = self::roleGate( 'g' );
		$result = $gBitSystem->mDb->query(
			"SELECT DISTINCT g.`template`
			 FROM `".BIT_DB_PREFIX."liberty_xref_item` g
			 $gate[join]
			 WHERE g.`content_type_guid` = '$this->contentTypeGuid'
			   AND $gate[where]
			 ORDER BY g.`template`",
			$gate['bind']
		);
		$ret = [];
		while( $res = $result->fetchRow() ) {
			$ret[] = trim( $res['template'] ) !== '' ? trim( $res['template'] ) : 'generic';
		}
		return $ret;
	}

	/**
	 * Return x_group='type' markers (sort_order=0) for a content item, showing
	 * which apply.
	 *
	 * Queries all item slots in the 'type' group for this content type and
	 * left-joins liberty_xref to show which ones have an active row for the
	 * given content item. Each row includes 'content_id' (non-null when the
	 * marker is set on the item). Scoped to x_group='type' specifically — see
	 * getTypeMarkers()'s own docblock for why.
	 *
	 * @param int $contentId  liberty_content.content_id of the item to check
	 * @return array[]
	 */
	public function getContentTypeMarkers( int $contentId ): array {
		global $gBitSystem;
		$gate       = self::roleGate( 'r' );
		$bindVars   = array_merge( [ $contentId ], $gate['bind'] );
		// Dual-guid join — see class docblock.
		$guidFilter = $this->packageGuid
			? "IN ('$this->contentTypeGuid', '$this->packageGuid')"
			: "= '$this->contentTypeGuid'";
		$result = $gBitSystem->mDb->query(
			"SELECT r.`item`, r.`cross_ref_title`, d.`content_id`
			 FROM `".BIT_DB_PREFIX."liberty_xref_item` r
			 JOIN `".BIT_DB_PREFIX."liberty_xref_group` t
			     ON t.`x_group` = r.`x_group` AND t.`content_type_guid` $guidFilter
			 LEFT JOIN `".BIT_DB_PREFIX."liberty_xref` d ON d.`content_id` = ? AND d.`item` = r.`item`
			 $gate[join]
			 WHERE r.`content_type_guid` = '$this->contentTypeGuid' AND t.`x_group` = 'type' AND t.`sort_order` = 0
			   AND $gate[where]
			 ORDER BY r.`sort_order`, r.`item`",
			$bindVars
		);
		$ret = [];
		while( $res = $result->fetchRow() ) {
			$ret[] = $res;
		}
		return $ret;
	}

	// -------------------------------------------------------------------------
	// Admin queries — unfiltered, with usage counts.
	// -------------------------------------------------------------------------

	/**
	 * Return all liberty_xref_item rows, optionally filtered.
	 *
	 * Each returned row is augmented with num_entries: the count of live liberty_xref
	 * rows that use that item key (across all content).  Useful for admin listings.
	 *
	 * Supported keys in $pOptionHash:
	 *   content_type_guid  — restrict to one content type
	 *   active_role        — restrict to items visible to one role_id
	 *   item               — restrict to one item key
	 *
	 * @param array|null $pOptionHash optional filter hash
	 * @return array[] liberty_xref_item rows with num_entries appended
	 */
	public static function getXrefTypeList( $pOptionHash = NULL ) {
		global $gBitSystem;

		$where     = '';
		$bindVars  = [];

		if( !empty( $pOptionHash['content_type_guid'] ) ) {
			$where     = " WHERE cxs.`content_type_guid` = ? ";
			$bindVars[] = $pOptionHash['content_type_guid'];
		}
		if( !empty( $pOptionHash['active_role'] ) ) {
			$where     = " WHERE cxs.`role_id` = ? ";
			$bindVars[] = $pOptionHash['active_role'];
		}
		if( !empty( $pOptionHash['item'] ) ) {
			$where     = " WHERE cxs.`item` = ? ";
			$bindVars[] = $pOptionHash['item'];
		}

		$query = "SELECT cxs.*
				  FROM `".BIT_DB_PREFIX."liberty_xref_item` cxs
				  $where ORDER BY cxs.`x_group`, cxs.`item`";

		$result = $gBitSystem->mDb->query( $query, $bindVars );

		$ret = [];
		while( $res = $result->fetchRow() ) {
			// Item codes are reused across content types (BP is blood pressure on a health day and a
			// bill payment on an account), so count only rows on content of this item's own type.
			$res["num_entries"] = $gBitSystem->mDb->getOne(
				"SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref` x
				 INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = x.`content_id`
				 WHERE x.`item` = ? AND lc.`content_type_guid` = ?",
				[ $res["item"], $res["content_type_guid"] ]
			);
			$ret[] = $res;
		}

		return $ret;
	}

	/**
	 * Return the distinct content_type_guid values that have at least one group defined.
	 *
	 * @return string[]
	 */
	public static function getContentTypeGuids(): array {
		global $gBitSystem;
		$result = $gBitSystem->mDb->query(
			"SELECT DISTINCT `content_type_guid` FROM `".BIT_DB_PREFIX."liberty_xref_group` ORDER BY `content_type_guid`",
			[]
		);
		$ret = [];
		while ( $res = $result->fetchRow() ) {
			$ret[] = $res['content_type_guid'];
		}
		return $ret;
	}

	/**
	 * Return liberty_xref_group rows, optionally filtered by content_type_guid.
	 *
	 * Each row is augmented with num_sources: count of liberty_xref_item rows
	 * defined for that group.  Rows are ordered by content_type_guid, sort_order.
	 *
	 * @param array|null $pOptionHash  optional; supports key 'content_type_guid'
	 * @return array[]
	 */
	public static function getGroupList( $pOptionHash = NULL ): array {
		global $gBitSystem;
		$where    = '';
		$bindVars = [];
		if ( !empty( $pOptionHash['content_type_guid'] ) ) {
			$where     = " WHERE cxt.`content_type_guid` = ?";
			$bindVars[] = $pOptionHash['content_type_guid'];
		}
		$query = "SELECT cxt.* FROM `".BIT_DB_PREFIX."liberty_xref_group` cxt
				  $where ORDER BY cxt.`content_type_guid`, cxt.`sort_order`";
		$result = $gBitSystem->mDb->query( $query, $bindVars );
		$ret = [];
		while ( $res = $result->fetchRow() ) {
			$res['num_sources'] = $gBitSystem->mDb->getOne(
				"SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref_item` WHERE `x_group` = ? AND `content_type_guid` = ?",
				[ $res["x_group"], $res['content_type_guid'] ]
			);
			$ret[] = $res;
		}
		return $ret;
	}

	/**
	 * Return every liberty_xref_item row registered for a content type, across
	 * every group - not just the 'type' group (see getTypeMarkers()), and with
	 * no role/permission filtering or per-content-item exclusion (see
	 * getAvailableItems()) - a plain content-type-wide item catalog, for a
	 * picker/summary that wants to know about every registered item regardless
	 * of who's asking or what's already set on any one content item. Found
	 * hand-rolled identically in health's list_item.php and
	 * HealthIndexSummary.php.
	 *
	 * @param string $pContentTypeGuid
	 * @return array[]  Full liberty_xref_item rows, ordered by sort_order then item.
	 */
	public static function getItemList( string $pContentTypeGuid ): array {
		global $gBitSystem;
		$result = $gBitSystem->mDb->query(
			"SELECT * FROM `".BIT_DB_PREFIX."liberty_xref_item`
			 WHERE `content_type_guid` = ? ORDER BY `sort_order`, `item`",
			[ $pContentTypeGuid ]
		);
		$ret = [];
		while ( $res = $result->fetchRow() ) {
			$ret[] = $res;
		}
		return $ret;
	}

	/**
	 * Every content_type_guid that carries xref groups or items, grouped by the package it belongs to, for the schema admin.
	 * A content type belongs to its handler_package; a guid that is itself a package name (stock's package-level groups) belongs to
	 * that package; anything else (a type that is no longer registered) is listed under '' so it can still be seen.
	 *
	 * @return array<string,string[]>  package => its guids, packages in name order, '' last
	 */
	public static function getSchemaPackages(): array {
		global $gBitSystem, $gLibertySystem;
		$guids = $gBitSystem->mDb->getCol(
			"SELECT `content_type_guid` FROM `".BIT_DB_PREFIX."liberty_xref_group`
			 UNION SELECT `content_type_guid` FROM `".BIT_DB_PREFIX."liberty_xref_item` ORDER BY 1"
		) ?: [];
		$ret = [];
		foreach( $guids as $guid ) {
			$pkg = $gLibertySystem->mContentTypes[$guid]['handler_package'] ?? ( isset( $gBitSystem->mPackages[$guid] ) ? $guid : '' );
			$ret[$pkg][] = $guid;
		}
		uksort( $ret, fn( $a, $b ) => ( $a === '' ) <=> ( $b === '' ) ?: strcmp( $a, $b ) );
		return $ret;
	}

	/** @return array<int,string>  role_id => role name, every role there is */
	public static function getSchemaRoles(): array {
		global $gBitSystem;
		$ret = [];
		foreach( $gBitSystem->mDb->getAll( "SELECT `role_id`, `role_name` FROM `".BIT_DB_PREFIX."users_roles` ORDER BY `role_id`" ) ?: [] as $row ) {
			$ret[(int)$row['role_id']] = $row['role_name'];
		}
		return $ret;
	}

	/**
	 * How many groups and items each role gates, for each of these content types.
	 *
	 * @param string[] $pGuids
	 * @return array<string,array<int,array{groups:int,items:int}>>  guid => role_id => counts
	 */
	public static function getSchemaRoleCounts( array $pGuids ): array {
		global $gBitSystem;
		$ret = [];
		if( !$pGuids ) {
			return $ret;
		}
		$in = implode( ',', array_fill( 0, count( $pGuids ), '?' ) );
		foreach( [ 'groups' => 'liberty_xref_group', 'items' => 'liberty_xref_item' ] as $key => $table ) {
			foreach( $gBitSystem->mDb->getAll(
				"SELECT `content_type_guid`, `role_id`, COUNT(*) AS n FROM `".BIT_DB_PREFIX."$table` WHERE `content_type_guid` IN ($in) GROUP BY `content_type_guid`, `role_id`",
				$pGuids
			) ?: [] as $row ) {
				$ret[$row['content_type_guid']][(int)$row['role_id']] ??= [ 'groups' => 0, 'items' => 0 ];
				$ret[$row['content_type_guid']][(int)$row['role_id']][$key] = (int)$row['n'];
			}
		}
		return $ret;
	}

	/**
	 * Move every group and item of these content types that sits at one role to another: the package switch between
	 * Registered (3) and Anonymous (-1). Rows at any other role (Editors, Administrators, a private role) are left as they are.
	 *
	 * @param string[] $pGuids  content types to touch; the caller has already checked them against the chosen package
	 * @return array{groups:int,items:int}  rows moved
	 */
	public static function moveSchemaRoles( array $pGuids, int $pFromRole, int $pToRole ): array {
		global $gBitSystem;
		$moved = [ 'groups' => 0, 'items' => 0 ];
		if( !$pGuids || $pFromRole === $pToRole ) {
			return $moved;
		}
		$in = implode( ',', array_fill( 0, count( $pGuids ), '?' ) );
		foreach( [ 'groups' => 'liberty_xref_group', 'items' => 'liberty_xref_item' ] as $key => $table ) {
			$moved[$key] = (int)$gBitSystem->mDb->getOne(
				"SELECT COUNT(*) FROM `".BIT_DB_PREFIX."$table` WHERE `role_id` = ? AND `content_type_guid` IN ($in)",
				[ $pFromRole, ...$pGuids ]
			);
			if( $moved[$key] ) {
				$gBitSystem->mDb->query(
					"UPDATE `".BIT_DB_PREFIX."$table` SET `role_id` = ? WHERE `role_id` = ? AND `content_type_guid` IN ($in)",
					[ $pToRole, $pFromRole, ...$pGuids ]
				);
			}
		}
		return $moved;
	}

	/** Set the role of one group. */
	public static function setGroupRole( string $pGuid, string $pGroup, int $pRoleId ): void {
		global $gBitSystem;
		$gBitSystem->mDb->query(
			"UPDATE `".BIT_DB_PREFIX."liberty_xref_group` SET `role_id` = ? WHERE `content_type_guid` = ? AND `x_group` = ?",
			[ $pRoleId, $pGuid, $pGroup ]
		);
	}

	/** Set the role of one item. */
	public static function setItemRole( string $pGuid, string $pGroup, string $pItem, int $pRoleId ): void {
		global $gBitSystem;
		$gBitSystem->mDb->query(
			"UPDATE `".BIT_DB_PREFIX."liberty_xref_item` SET `role_id` = ? WHERE `content_type_guid` = ? AND `x_group` = ? AND `item` = ?",
			[ $pRoleId, $pGuid, $pGroup, $pItem ]
		);
	}
}
