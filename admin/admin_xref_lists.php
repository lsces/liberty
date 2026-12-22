<?php
/**
 * Admin page for the managed lists behind 'list' xref items (liberty_xref_list): add, edit and delete entries.
 * @package liberty
 */

use Bitweaver\KernelTools;

require_once '../../kernel/includes/setup_inc.php';

$gBitSystem->verifyPermission( 'p_admin' );

$prefix = BIT_DB_PREFIX;

// A list is named after the xref item that carries it: every item with the 'list' template, plus any list that
// already has entries (an item removed from its scheme leaves its entries behind).
$listNames = $gBitDb->getCol( "SELECT DISTINCT `item` FROM `{$prefix}liberty_xref_item` WHERE `template` = 'list' ORDER BY `item`" ) ?: [];
$listNames = array_values( array_unique( array_merge( $listNames, $gBitDb->getCol( "SELECT DISTINCT `list_name` FROM `{$prefix}liberty_xref_list`" ) ?: [] ) ) );
sort( $listNames );

$listName = trim( (string)( $_REQUEST['list_name'] ?? '' ) );
if( $listName === '' || !in_array( $listName, $listNames, true ) ) {
	$listName = $listNames[0] ?? '';
}
$errors = [];

if( $listName !== '' ) {
	$parentOf = function( $pCode ) use ( $gBitDb, $prefix, $listName ) {
		return $gBitDb->getOne( "SELECT `parent_code` FROM `{$prefix}liberty_xref_list` WHERE `list_name` = ? AND `code` = ?", [ $listName, $pCode ] );
	};

	// Save: add a new entry, or change title, parent, sort order and note of an existing one (the code is what rows store in xkey, so it never changes)
	if( !empty( $_REQUEST['fSaveEntry'] ) ) {
		$code    = trim( (string)( $_REQUEST['code'] ?? '' ) );
		$title   = trim( (string)( $_REQUEST['title'] ?? '' ) );
		$parent  = trim( (string)( $_REQUEST['parent_code'] ?? '' ) );
		$sort    = (int)( $_REQUEST['sort_order'] ?? 0 );
		$note    = trim( (string)( $_REQUEST['note'] ?? '' ) );
		$isNew   = !empty( $_REQUEST['is_new'] );
		$exists  = (int)$gBitDb->getOne( "SELECT COUNT(*) FROM `{$prefix}liberty_xref_list` WHERE `list_name` = ? AND `code` = ?", [ $listName, $code ] );
		if( $code === '' || $title === '' ) {
			$errors[] = 'A code and a title are both needed.';
		} elseif( strlen( $code ) > 32 || !preg_match( '/^[A-Za-z0-9_.\-]+$/', $code ) ) {
			$errors[] = 'The code is up to 32 letters, digits, dots, dashes or underscores (it is stored in the row\'s value).';
		} elseif( $isNew && $exists ) {
			$errors[] = "The code '$code' is already in this list.";
		} elseif( !$isNew && !$exists ) {
			$errors[] = "The code '$code' is not in this list.";
		} else {
			if( $parent !== '' ) {
				// A parent must be in this list and must not be the entry itself or one of its own descendants
				$walk = $parent;
				for( $i = 0; $walk !== null && $walk !== '' && $i < 20; $i++ ) {
					if( $walk === $code ) {
						$errors[] = 'An entry cannot sit under itself or under one of its own sub-entries.';
						break;
					}
					$walk = $parentOf( $walk );
				}
				if( !$errors && !$gBitDb->getOne( "SELECT COUNT(*) FROM `{$prefix}liberty_xref_list` WHERE `list_name` = ? AND `code` = ?", [ $listName, $parent ] ) ) {
					$errors[] = "The parent '$parent' is not in this list.";
				}
			}
			if( !$errors ) {
				$hash = [ 'title' => $title, 'sort_order' => $sort, 'parent_code' => $parent !== '' ? $parent : null, 'note' => $note !== '' ? $note : null ];
				if( $isNew ) {
					$gBitDb->associateInsert( $prefix.'liberty_xref_list', array_merge( [ 'list_name' => $listName, 'code' => $code ], $hash ) );
				} else {
					$gBitDb->associateUpdate( $prefix.'liberty_xref_list', $hash, [ 'list_name' => $listName, 'code' => $code ] );
				}
				header( 'Location: '.LIBERTY_PKG_URL.'admin/admin_xref_lists.php?list_name='.urlencode( $listName ) );
				die;
			}
		}
		$_REQUEST['edit'] = $isNew ? '' : $code;
		$formRow = [ 'code' => $code, 'title' => $title, 'parent_code' => $parent, 'sort_order' => $sort, 'note' => $note, 'is_new' => $isNew ];
	}

	// Delete: refused while a live row still holds the code or a sub-entry hangs from it
	if( !empty( $_REQUEST['fDeleteEntry'] ) ) {
		$code  = trim( (string)( $_REQUEST['code'] ?? '' ) );
		$used  = (int)$gBitDb->getOne(
			"SELECT COUNT(*) FROM `{$prefix}liberty_xref` WHERE `item` = ? AND `xkey` = ? AND `end_date` IS NULL", [ $listName, $code ]
		);
		$kids  = (int)$gBitDb->getOne( "SELECT COUNT(*) FROM `{$prefix}liberty_xref_list` WHERE `list_name` = ? AND `parent_code` = ?", [ $listName, $code ] );
		if( $used ) {
			$errors[] = "Cannot delete '$code': $used row(s) still use it.";
		} elseif( $kids ) {
			$errors[] = "Cannot delete '$code': $kids sub-entr".( $kids == 1 ? 'y hangs' : 'ies hang' ).' from it.';
		} else {
			$gBitDb->query( "DELETE FROM `{$prefix}liberty_xref_list` WHERE `list_name` = ? AND `code` = ?", [ $listName, $code ] );
			header( 'Location: '.LIBERTY_PKG_URL.'admin/admin_xref_lists.php?list_name='.urlencode( $listName ) );
			die;
		}
	}

	$entries = \Bitweaver\Liberty\liberty_xref_list_entries( $listName );
	$info = [];
	foreach( $gBitDb->getAll( "SELECT `code`, `parent_code`, `sort_order`, `note` FROM `{$prefix}liberty_xref_list` WHERE `list_name` = ?", [ $listName ] ) ?: [] as $row ) {
		$info[$row['code']] = $row;
	}
	$uses = $gBitDb->getAssoc(
		"SELECT `xkey`, COUNT(*) FROM `{$prefix}liberty_xref` WHERE `item` = ? AND `end_date` IS NULL GROUP BY `xkey`", [ $listName ]
	) ?: [];
	foreach( $entries as &$entry ) {
		$entry['parent_code'] = $info[$entry['code']]['parent_code'] ?? '';
		$entry['sort_order']  = $info[$entry['code']]['sort_order'] ?? 0;
		$entry['note']        = $info[$entry['code']]['note'] ?? '';
		$entry['uses']        = (int)( $uses[$entry['code']] ?? 0 );
	}
	unset( $entry );

	// The form: an entry being edited, a failed save shown again, or a blank new one
	if( empty( $formRow ) ) {
		$editCode = trim( (string)( $_REQUEST['edit'] ?? '' ) );
		if( $editCode !== '' && isset( $info[$editCode] ) ) {
			$formRow = [ 'code' => $editCode, 'title' => '', 'parent_code' => (string)$info[$editCode]['parent_code'], 'sort_order' => $info[$editCode]['sort_order'], 'note' => (string)$info[$editCode]['note'], 'is_new' => false ];
			foreach( $entries as $entry ) {
				if( $entry['code'] === $editCode ) {
					$formRow['title'] = $entry['title'];
				}
			}
		} else {
			$formRow = [ 'code' => '', 'title' => '', 'parent_code' => '', 'sort_order' => ( count( $entries ) + 1 ), 'note' => '', 'is_new' => true ];
		}
	}
	$gBitSmarty->assign( 'entries', $entries );
	$gBitSmarty->assign( 'formRow', $formRow );
}

$gBitSmarty->assign( 'listNames', $listNames );
$gBitSmarty->assign( 'listName', $listName );
$gBitSmarty->assign( 'errors', $errors );

$gBitSystem->display( 'bitpackage:liberty/admin_xref_lists.tpl', KernelTools::tra( 'Xref Lists' ), [ 'display_mode' => 'admin' ] );
