<?php
/**
 * @package liberty
 */

global $gBitInstaller;

// A site that already has the table (it came with the schema, or the upgrade has run on another copy of the database) must not
// have it created again: the installer's CREATE replaces a table, which would empty the lists. The version is still stored.
$listTableSteps = [
	[ 'DATADICT' => [
		[ 'CREATE' => [
			'liberty_xref_list' => "
				list_name C(20) PRIMARY,
				code C(20) PRIMARY,
				title C(64) NOTNULL,
				sort_order I2 NOTNULL DEFAULT(0),
				parent_code C(20),
				template C(32),
				note X
			",
		]],
		[ 'CREATEINDEX' => [
			'liberty_xref_list_parent_idx' => [ 'liberty_xref_list', 'list_name, parent_code', null ],
		]],
	]],
];
if( $gBitInstaller->mDb->tableExists( BIT_DB_PREFIX.'liberty_xref_list' ) ) {
	$listTableSteps = [ [ 'PHP' => '$this->storeVersion( \'liberty\', \'5.1.2\' );' ] ];
}

$gBitInstaller->registerPackageUpgrade(
	[
		'package'     => 'liberty',
		'version'     => '5.1.2',
		'description' => 'Add liberty_xref_list: managed lists of entries (a code, a title, an optional parent, an optional display template and a note) '
			.'for xref items whose value is one of a list, such as the kinds of food or stock a contact supplies. The list is named after the item '
			.'that carries it, the entry code is kept in the xref row\'s xkey, and the list filter accepts ITEM:CODE to match an entry and its '
			.'sub-entries. The same filter now combines entries of different x_groups as "all of" (entries within one group stay "any of"). '
			.'The table starts empty: each package seeds the entries of its own lists, and a site adds more through its local scheme (a \'lists\' section) or the Xref Lists admin page.',
	],
	$listTableSteps
);
