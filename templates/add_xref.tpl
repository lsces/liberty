{* Add a detail row. The type list shows every addable item of the group; each item has a panel with its
   own fields (xref_item_form), and choosing a type shows that panel and disables the others so only the
   chosen item's inputs are submitted. Same show/hide approach as the gallery layout options. *}
{literal}
<script>//<![CDATA[
function updateXrefPanel() {
	var select = document.querySelector('form#addXrefForm select#item');
	if( !select ) { return; }
	document.querySelectorAll('form#addXrefForm div.xref-add-panel').forEach(function(div, i) {
		var on = ( i === select.selectedIndex );
		div.style.display = on ? 'block' : 'none';
		div.querySelectorAll('input, select, textarea').forEach(function(el) { el.disabled = !on; });
	});
}
// On a page the form is there once the document has loaded; in the dialog it arrives after that, so the
// script wires the select straight away. The flag stops a second listener if the script runs twice.
function initXrefPanel() {
	var select = document.querySelector('form#addXrefForm select#item');
	if( select && !select.getAttribute('data-xref-panel') ) {
		select.setAttribute('data-xref-panel', '1');
		select.addEventListener('change', updateXrefPanel);
	}
	updateXrefPanel();
}
if( document.readyState === 'loading' ) {
	document.addEventListener('DOMContentLoaded', initXrefPanel);
} else {
	initXrefPanel();
}
//]]></script>
{/literal}
{strip}
<div class="edit liberty">
	{if !$dialog|default:false}
	<div class="header">
		<h1>{tr}Add Detail{/tr}: {$gContent->getTitle()|escape}</h1>
	</div>
	{/if}

	<div class="body">
		{formfeedback error=$errors}

		{form id="addXrefForm" enctype="multipart/form-data"}
			<input type="hidden" name="content_id" value="{$gContent->mContentId}" />
			<input type="hidden" name="group"  value="{$group}" />
			{if $dialog|default:false}<input type="hidden" name="dialog" value="1" />{/if}

			<div class="form-group">
				{formlabel label="Type" for="item"}
				{forminput}
					{html_options name="item" id="item" options=$xrefTypeList.list selected=$smarty.request.item|default:null}
				{/forminput}
			</div>

			{capture assign=panelsHtml}
				{foreach $xrefTypeList.list as $itemCode => $itemTitle}
					{* Element ids are prefixed per panel (p1_, p2_, ...) so no two fields on the page share one. *}
					{assign var=panelId value="p`$itemTitle@iteration`_"}
					<div class="xref-add-panel">
						{if !empty($xrefTypeList.replaces[$itemCode])}<p class="help-block">{tr}Saving this replaces{/tr}: {foreach $xrefTypeList.replaces[$itemCode] as $replacedTitle}{$replacedTitle|escape}{if !$replacedTitle@last}, {/if}{/foreach}</p>{/if}
						{if $postedRow && $postedRow.item eq $itemCode}
							{xref_item_form content=$gContent item=$itemCode template=$xrefTypeList.type[$itemCode] row=$postedRow xid=$panelId}
						{else}
							{xref_item_form content=$gContent item=$itemCode template=$xrefTypeList.type[$itemCode] xid=$panelId}
						{/if}
					</div>
				{/foreach}
			{/capture}

			{if $xrefDates}
				{jstabs}
					{jstab title="Details"}
						{$panelsHtml nofilter}
					{/jstab}
					{include file="bitpackage:liberty/edit_xref_dates.tpl"}
				{/jstabs}
			{else}
				{$panelsHtml nofilter}
			{/if}

			<div class="form-group submit">
				<input type="submit" class="btn btn-default" name="fCancel" value="{tr}Cancel{/tr}" />
				<input type="submit" class="btn btn-primary" name="fAddXref" value="{tr}Save{/tr}" />
			</div>
		{/form}
	</div><!-- end .body -->
</div><!-- end .liberty -->
{/strip}
