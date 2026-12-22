{* A 'list' item row: the entry's title from the managed list in place of its code. *}
{strip}
<td>{$xrefInfo.xref_title|escape}</td>
<td>{$gContent->getXrefListTitle($xrefInfo.item, $xrefInfo.xkey)|escape} {$xrefInfo.xkey_ext|escape}</td>
<td>{$xrefInfo.data|escape}</td>
{include file="bitpackage:liberty/xref/dates_cell.tpl"}
{include file="bitpackage:liberty/xref/action_icons.tpl"}
{/strip}
