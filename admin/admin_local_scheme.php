<?php
/**
 * Gateway admin page for a site's private local scheme(s) -
 * <site root>/config/local/xref_schemes/*.php, same site-specific-but-not-a-package philosophy
 * as config_inc.php. Discovers whatever scheme files exist for the site currently being
 * administered and, on request, applies them: xref group/item rows via LibertyXrefScheme::apply(),
 * and any 'galleries' entries by ensuring each named top-level fisheye gallery exists (checked by
 * title first, so re-running is always safe).
 *
 * Deliberately minimal for now - just discover+apply, no in-browser editing of the scheme files
 * themselves (that's real content-management work, parked as a known follow-up). Runs as a
 * genuine authenticated admin request, so ownership/permissions are handled the normal way -
 * no CLI login impersonation needed, unlike the CLI script this replaces
 * (that was real framework logic, which belongs in the framework and not in server config).
 *
 * @package liberty
 */

use Bitweaver\Liberty\LibertyXrefScheme;
use Bitweaver\KernelTools;

require_once '../../kernel/includes/setup_inc.php';

$gBitSystem->verifyPermission( 'p_admin' );

$schemeDir = BIT_ROOT_PATH.'config/local/xref_schemes';
$schemeFiles = is_dir( $schemeDir ) ? glob( $schemeDir.'/*.php' ) : [];

$results = null;
if( !empty( $_REQUEST['fApply'] ) && $schemeFiles ) {
	// Checkboxes only appear when there's more than one file to choose between (see
	// admin_local_scheme.tpl) - with a single file there's nothing to distinguish "unchecked"
	// from "no selector shown", so always apply it. With more than one, trust fSchemes exactly
	// as submitted (HTML omits unchecked boxes entirely, so an empty/missing value there
	// genuinely means "apply nothing", not "apply everything").
	if( count( $schemeFiles ) <= 1 ) {
		$applyFiles = $schemeFiles;
	} else {
		$selected = $_REQUEST['fSchemes'] ?? [];
		$applyFiles = array_filter( $schemeFiles, function( $file ) use ( $selected ) {
			return in_array( basename( $file ), $selected, true );
		} );
	}

	$groups = [];
	$items  = [];
	$lists  = [];
	$replaceGuids = [];
	$galleryTitles = [];
	// Each file is loaded in a scope of its own: a scheme file is plain top-level code, and one that uses a variable of the same name as this
	// page's ($items, $groups, $lists) would otherwise reset what the files before it had added.
	$loadScheme = static function( string $pFile ) {
		return require $pFile;
	};
	foreach( $applyFiles as $file ) {
		$scheme = $loadScheme( $file );
		$groups = array_merge( $groups, $scheme['groups'] ?? [] );
		$items  = array_merge( $items,  $scheme['items']  ?? [] );
		$lists  = array_merge( $lists,  $scheme['lists']  ?? [] );
		$replaceGuids = array_merge( $replaceGuids, $scheme['replace'] ?? [] );
		$galleryTitles = array_merge( $galleryTitles, $scheme['galleries'] ?? [] );
	}

	// Every selected file's own groups/items are merged above before this one apply() call, not
	// applied file-by-file - a scheme declaring 'replace' for a guid only sees the FULL combined
	// set for it, from every file selected this run, never just its own. Selecting a file that
	// declares 'replace' for a guid without also selecting whichever sibling file owns the rest of
	// that guid's vocabulary would still wipe it with nothing here to reinsert it - see
	// LibertyXrefScheme::apply()'s own docblock.
	$counts = LibertyXrefScheme::apply( $groups, $items, array_unique( $replaceGuids ), $lists );

	$galleryResults = [];
	// Pragmatic simplification, not generic: this creates fisheye galleries specifically,
	// the only real consumer of the 'galleries' key so far. Generalising to "create any named
	// content object of any class" is real design work, parked deliberately for now.
	if( $galleryTitles && class_exists( '\Bitweaver\Fisheye\FisheyeGallery' ) ) {
		foreach( array_unique( $galleryTitles ) as $title ) {
			$existing = $gBitDb->getOne(
				"SELECT lc.content_id FROM `".BIT_DB_PREFIX."liberty_content` lc INNER JOIN `".BIT_DB_PREFIX."fisheye_gallery` fg ON fg.content_id = lc.content_id WHERE lc.content_type_guid = 'fisheyegallery' AND lc.title = ?",
				[ $title ]
			);
			if( $existing ) {
				$galleryResults[] = "'$title' already exists (content_id=$existing)";
				continue;
			}
			$gallery = new \Bitweaver\Fisheye\FisheyeGallery();
			$pParamHash = [ 'title' => $title ];
			if( $gallery->store( $pParamHash ) ) {
				$galleryResults[] = "Created '$title' (content_id={$gallery->mContentId}, gallery_id={$gallery->mGalleryId})";
			} else {
				$galleryResults[] = "FAILED '$title': ".implode( '; ', $gallery->mErrors );
			}
		}
	}

	$results = [
		'counts'          => $counts,
		'gallery_results' => $galleryResults,
	];
}

$gBitSmarty->assign( 'schemeDir',   $schemeDir );
$gBitSmarty->assign( 'schemeFiles', array_map( 'basename', $schemeFiles ) );
$gBitSmarty->assign( 'results',     $results );

$gBitSystem->display( 'bitpackage:liberty/admin_local_scheme.tpl', KernelTools::tra( 'Local Scheme' ), [ 'display_mode' => 'admin' ] );
