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
			.'Item flags: liberty_xref_item.multiple becomes named bits (1 many, 2 read-only, 4 exclusive, 8 versioned, 16 level, 32 tag); '
			.'the old -1 (read-only, many) becomes 3 and -2 (mutually exclusive) becomes 4. Only values below zero change, so it is safe to run again and does nothing on a site that has none. '
			.'No schema change; the packages that use lists require liberty 5.1.6, so running this upgrade is what satisfies them.',
	],
	[
		[ 'QUERY' => [
			'SQL92' => [
				"UPDATE liberty_xref_item SET multiple = 3 WHERE multiple = -1",
				"UPDATE liberty_xref_item SET multiple = 4 WHERE multiple = -2",
			],
		]],
		[ 'PHP' => '$this->storeVersion( \'liberty\', \'5.1.6\' );' ],
	]
);
