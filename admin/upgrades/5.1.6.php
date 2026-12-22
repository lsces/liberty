<?php
/**
 * @package liberty
 */

global $gBitInstaller;

$gBitInstaller->registerPackageUpgrade(
	[
		'package'     => 'liberty',
		'version'     => '5.1.6',
		'description' => 'Brings liberty to the 5.1.6 baseline that the managed xref lists (liberty_xref_list, from 5.1.2) are written against: '
			.'the Xref Lists admin page, the list item template and the list filters in the contact, food, stock and accounts packages. '
			.'No schema change; the packages that use lists require liberty 5.1.6, so running this upgrade is what satisfies them.',
	],
	[
		[ 'PHP' => '$this->storeVersion( \'liberty\', \'5.1.6\' );' ],
	]
);
