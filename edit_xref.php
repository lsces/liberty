<?php
/**
 * @package liberty
 * @subpackage functions
 */

namespace Bitweaver\Liberty;

require_once '../kernel/includes/setup_inc.php';

global $gBitSystem, $gBitSmarty, $gBitUser, $gContent;

// dialog=1: the form is wanted as a bare fragment for the dialog (LibertyInlineSave.js); a save is answered in JSON.
$dialog = !empty( $_REQUEST['dialog'] );

if( empty( $_REQUEST['content_id'] ) || !is_numeric( $_REQUEST['content_id'] ) ) {
	$gBitSystem->fatalError( 'No content ID specified.' );
}

$gContent = LibertyContent::getLibertyObject( (int)$_REQUEST['content_id'] );

if( !$gContent || !$gContent->isValid() ) {
	$gBitSystem->fatalError( 'Content not found.' );
}

if( !empty( $_REQUEST['xref_id'] ) ) {
	$gContent->loadXref( $_REQUEST['xref_id'] );
}

// READONLY items (the old multiple = -1, see liberty/DEVELOPER.md's Data model section) — refuse to even
// render the edit form, not just reject a save; LibertyXref::verify() rejects the write
// too (defense-in-depth for any caller that bypasses this controller). EXCLUSIVE items
// (the old -2) are freely editable in place, only READONLY ones are blocked here.
if( \Bitweaver\Liberty\LibertyXref::hasFlag( $gContent->mInfo['xref_store']['data']['multiple'] ?? 0, \Bitweaver\Liberty\LibertyXref::FLAG_READONLY ) ) {
	if( $dialog ) {
		LibertyInlineSave::reply( false, null, false, 'This item cannot be edited.' );
	}
	header( 'Location: '.$gContent->getEditUrl() );
	die;
}

if( !empty( $_REQUEST['fCancel'] ) ) {
	header( 'Location: '.$gContent->getEditUrl() );
	die;
}

// The History tab's Clear button: every retired row of this item removed at once (records only, no files). A hard delete, so the same permission
// as a row's own Delete.
if( !empty( $_REQUEST['fClearHistory'] ) ) {
	$gContent->verifyExpungePermission();
	$gContent->clearXrefHistory();
	header( 'Location: '.$gContent->getEditUrl() );
	die;
}

if( !empty( $_REQUEST['fSaveXref'] ) ) {
	$gContent->verifyUpdatePermission();
	if( isset( $_REQUEST['json_field'] ) && is_array( $_REQUEST['json_field'] ) ) {
		// json-list/json-text forms send one field per JSON key; reassemble them into the JSON text
		// storeXref() saves as `data`, and mirror the flat columns the item asks for (postcode to
		// xkey, say). See LibertyXrefType::applyJsonFields().
		LibertyXrefType::applyJsonFields(
			$_REQUEST,
			$gContent->mInfo['xref_store']['data']['item_data'] ?? null,
			$gContent->mInfo['xref_store']['data']['data'] ?? null
		);
	}
	if( isset( $_REQUEST['sod_salt'] ) || isset( $_REQUEST['sod_sodium'] ) ) {
		// Food-specific: SOD's edit form (food/templates/xref/foodcomponent/edit_sod_item.tpl)
		// lets a human enter either the UK-label salt figure or sodium directly — salt takes
		// priority when given (sodium_mg = salt_g / 2.5 * 1000, the standard conversion).
		// Only triggers when one of these fields is actually present, so it can't affect any
		// other item type's save.
		$salt = trim( (string)( $_REQUEST['sod_salt'] ?? '' ) );
		if( $salt !== '' && is_numeric( $salt ) ) {
			$_REQUEST['xkey'] = (string)(int)round( (float)$salt / 2.5 * 1000 );
		} else {
			$_REQUEST['xkey'] = trim( (string)( $_REQUEST['sod_sodium'] ?? '' ) );
		}
	}
	if( method_exists( $gContent, 'replaceXrefFile' ) ) {
		// Generic file-lifecycle hook - deliberately no knowledge here of what content type or
		// item this is (was fisheye/'image'-specific hardcoded logic until 2026-09-02, moved onto
		// the content class itself so this controller stays package-agnostic; also fixed a real
		// bug in passing - the old code always resolved a film's storage root regardless of
		// content type, silently wrong for a season/show on any deployment where that root
		// genuinely differs). Accepts whatever file was actually uploaded, under any field name.
		foreach( $_FILES as $file ) {
			if( !empty( $file['tmp_name'] ) && is_uploaded_file( $file['tmp_name'] ) ) {
				$gContent->replaceXrefFile(
					$gContent->mInfo['xref_store']['data']['item'] ?? '',
					$gContent->mInfo['xref_store']['data']['xkey_ext'] ?? '',
					$file['tmp_name']
				);
				break;
			}
		}
	}
	if( $gContent->storeXref( $_REQUEST ) ) {
		if( $dialog ) {
			LibertyInlineSave::reply( true );
		}
		header( 'Location: '.$gContent->getEditUrl() );
		die;
	}
	$xrefInfo = $_REQUEST;
	$xrefInfo['data'] = $_REQUEST['edit'] ?? '';
} elseif( !empty( $_REQUEST['fSetAsThumbnail'] ) ) {
	// A second named submit button on the same form - fSaveXref is never set when this one is
	// clicked, so this needs its own top-level branch, not a nested check inside fSaveXref's.
	$gContent->verifyUpdatePermission();
	if( method_exists( $gContent, 'promoteImageToThumbnail' ) ) {
		// Generic hook, same shape as replaceXrefFile()/deleteXrefFile() - lets a content class
		// expose "make this xref row's file my own real thumbnail" without this controller
		// needing to know what that means.
		$gContent->promoteImageToThumbnail( $gContent->mInfo['xref_store']['data']['xkey_ext'] ?? '' );
	}
	header( 'Location: '.$gContent->getEditUrl() );
	die;
} elseif( isset( $_REQUEST['expunge'] ) ) {
	// expunge=3 is a real hard delete (no history trace left) — gated behind the
	// stricter expunge permission. Archive (1), restore (default/-1), and step (2)
	// are all reversible/audit-trail operations, gated behind ordinary update
	// permission like any other edit.
	// Archive, restore and delete from a row's icons come by script (LibertyInlineSave.js): answered in JSON, the
	// row goes. Anything else keeps the redirect.
	$byScript = LibertyInlineSave::wants() && in_array( (int)$_REQUEST['expunge'], [ -1, 1, 3 ], true );
	if( $byScript && !( (int)$_REQUEST['expunge'] === 3 ? $gContent->hasExpungePermission() : $gContent->hasUpdatePermission() ) ) {
		LibertyInlineSave::reply( false, null, false, 'You may not do that.' );
	}
	if( (int)$_REQUEST['expunge'] === 3 ) {
		$gContent->verifyExpungePermission();
	} else {
		$gContent->verifyUpdatePermission();
	}
	if( (int)$_REQUEST['expunge'] === 3 && method_exists( $gContent, 'deleteXrefFile' ) ) {
		// Generic file-lifecycle hook, same reasoning as replaceXrefFile() above - the content
		// class itself decides whether this item has a disposable file worth cleaning up at all
		// (only true for fisheye's 'image' items; an 'episode' row's own xkey_ext is the real,
		// precious video file and must never be touched here). Read before stepXref() runs - the
		// xref row (and its xkey_ext) won't exist to read afterward.
		$gContent->deleteXrefFile(
			$gContent->mInfo['xref_store']['data']['item'] ?? '',
			$gContent->mInfo['xref_store']['data']['xkey_ext'] ?? ''
		);
	}
	if( $gContent->stepXref( $_REQUEST ) ) {
		if( $byScript ) {
			LibertyInlineSave::reply( true, null, true );
		}
		header( 'Location: '.$gContent->getEditUrl() );
		die;
	}
	if( $byScript ) {
		LibertyInlineSave::reply( false, null, false, implode( ' ', array_values( $gContent->mErrors ) ) ?: 'Not done.' );
	}
	$xrefInfo = $gContent->mInfo['xref_store']['data'] ?? [];
} else {
	$gContent->verifyUpdatePermission();
	$xrefInfo = $gContent->mInfo['xref_store']['data'] ?? [];
}

$gContent->enrichXrefDisplay( $xrefInfo );

$gBitSmarty->assign( 'gContent', $gContent );
$gBitSmarty->assign( 'dialog', $dialog );
$gBitSmarty->assign( 'xrefInfo', $xrefInfo );
$gBitSmarty->assign( 'errors', $gContent->mErrors );
$gBitSmarty->assign( 'xrefDates', $gContent->xrefShowsDates() );
// a VERSIONED item offers 'minor change': a save in place, without archiving the row as it was
$gBitSmarty->assign( 'itemVersioned', \Bitweaver\Liberty\LibertyXref::hasFlag( $gContent->mInfo['xref_store']['data']['multiple'] ?? 0, \Bitweaver\Liberty\LibertyXref::FLAG_VERSIONED ) );

$xrefTemplate = $gContent->mInfo['xref_store']['data']['template'] ?? 'text';
// An item whose template has a fields file is shown inside the shared page (the same fields the
// add page uses); one that still has only a whole-page edit template keeps rendering that.
$fieldsTemplate = $gContent->getXrefFieldsTemplate( $xrefTemplate );
if( $fieldsTemplate ) {
	$gBitSmarty->assign( 'fieldsTemplate', $fieldsTemplate );
	$editTemplate = 'bitpackage:liberty/edit_xref_page.tpl';
} else {
	$editTemplate = $gContent->getXrefEditTemplate( $xrefTemplate );
	if( $dialog ) {
		// a whole-page edit template does not fit the dialog: the script opens the page instead
		LibertyInlineSave::reply( false, null, false, '', [ 'page' => true ] );
	}
}
$gBitSystem->display( $editTemplate, 'Edit Detail', $dialog ? [ 'format' => 'center_only' ] : [ 'display_mode' => 'edit' ] );
