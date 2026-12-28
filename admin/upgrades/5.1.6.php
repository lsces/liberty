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
			.'the old -1 (read-only, many) becomes 3 and -2 (mutually exclusive) becomes 4. The food component items are then flagged: weight and volume per unit become exclusive and versioned (12), the nutrition items and remaining stock become level (16); the assembly line of a stock movement (its kit count) becomes versioned (9), so a change to it keeps the earlier count; the quantity tab of a stock component is retitled Packaging, as it holds the pack and part sizes, and the parts list of a stock assembly gains the heading item that names a group of lines; a stock component gains the Multiples of item, for a part the supplier sells only in multiples. Each statement matches the old value only, so it is safe to run again and does nothing on a site without food or stock. '
			.'No schema change; the packages that use lists require liberty 5.1.6, so running this upgrade is what satisfies them.',
	],
	[
		[ 'QUERY' => [
			'SQL92' => [
				"UPDATE liberty_xref_item SET multiple = 3 WHERE multiple = -1",
				"UPDATE liberty_xref_item SET multiple = 4 WHERE multiple = -2",
				"UPDATE liberty_xref_item SET multiple = 12 WHERE content_type_guid = 'foodcomponent' AND item IN ( 'WT', 'VOL' ) AND multiple = 4",
				"UPDATE liberty_xref_item SET multiple = 16 WHERE content_type_guid = 'foodcomponent' AND multiple = 0 AND item IN ( 'CAL', 'FAT', 'CARB', 'SUGR', 'FIBR', 'PROT', 'SOD', 'VIT', 'MIN', '5AD', 'REM' )",
				"UPDATE liberty_xref_item SET multiple = 9 WHERE content_type_guid = 'stockmovement' AND item = 'ASSEMBLY' AND multiple = 1",
				"UPDATE liberty_xref_group SET title = 'Packaging' WHERE content_type_guid = 'stockcomponent' AND x_group = 'quantity' AND title = 'Quantity'",
				"INSERT INTO liberty_xref_item (item, content_type_guid, x_group, cross_ref_title, multiple, role_id, cross_ref_href, template, data) SELECT 'HEAD', 'stockassembly', 'quantity', 'Heading', 1, role_id, '', 'head', NULL FROM liberty_xref_item WHERE content_type_guid = 'stockassembly' AND item = 'SGL' AND NOT EXISTS ( SELECT 1 FROM liberty_xref_item h WHERE h.content_type_guid = 'stockassembly' AND h.item = 'HEAD' )",
				"INSERT INTO liberty_xref_item (item, content_type_guid, x_group, cross_ref_title, multiple, role_id, cross_ref_href, template, data) SELECT 'MULTI', 'stockcomponent', 'quantity', 'Multiples of', 0, role_id, '', 'value', NULL FROM liberty_xref_item WHERE content_type_guid = 'stockcomponent' AND item = 'PCK' AND NOT EXISTS ( SELECT 1 FROM liberty_xref_item h WHERE h.content_type_guid = 'stockcomponent' AND h.item = 'MULTI' )",
			],
		]],
		[ 'PHP' => '$this->storeVersion( \'liberty\', \'5.1.6\' );' ],
	]
);
