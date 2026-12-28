{* Loads scripts/LibertyInlineSave.js once per page (the file's change time is on the address, so an edited script is fetched again and not taken from the browser's copy): the in-place row actions and the add/edit dialog. Included wherever an xref list can show an icon or an Add link. *}
{if !$xrefInlineLoaded|default:false}
{assign var=xrefInlineLoaded value=true scope=global}
<script src="{$libertyInlineScriptUrl}"></script>
{/if}
