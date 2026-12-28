{* Loads scripts/LibertyInlineSave.js once per page: the in-place row actions and the add/edit dialog. Included wherever an xref list can show an icon or an Add link. *}
{if !$xrefInlineLoaded|default:false}
{assign var=xrefInlineLoaded value=true scope=global}
<script src="{$smarty.const.LIBERTY_PKG_URL}scripts/LibertyInlineSave.js"></script>
{/if}
