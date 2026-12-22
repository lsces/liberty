{* Fields for a 'list' item: Value (xkey) is chosen from the item's managed list (liberty_xref_list, named after the item),
   then Notes (xkey_ext) and Detail (data). A code no longer in the list stays selectable so editing the row does not lose it.
   $xid, when given, prefixes the element ids so several item forms can sit on one page (the add page). *}
{strip}
{assign var=xid value=$xid|default:''}
<div class="form-group">
	{formlabel label="Type"}
	{forminput}
		<p class="form-control-static">{$xrefInfo.template_title|default:$xrefInfo.cross_ref_title|escape}</p>
	{/forminput}
</div>

<div class="form-group">
	{formlabel label="Value" for="`$xid`xkey"}
	{forminput}
		<select class="form-control" name="xkey" id="{$xid}xkey">
			<option value=""></option>
			{assign var=listHasCode value=false}
			{foreach $xrefInfo.list_entries|default:[] as $entry}
				{if $entry.code eq $xrefInfo.xkey}{assign var=listHasCode value=true}{/if}
				<option value="{$entry.code|escape}"{if $entry.code eq $xrefInfo.xkey} selected="selected"{/if}>{if $entry.depth}{for $i=1 to $entry.depth}&nbsp;&nbsp;&nbsp;{/for}{/if}{$entry.title|escape}</option>
			{/foreach}
			{if $xrefInfo.xkey neq '' and not $listHasCode}
				<option value="{$xrefInfo.xkey|escape}" selected="selected">{$xrefInfo.xkey|escape}</option>
			{/if}
		</select>
	{/forminput}
</div>

<div class="form-group">
	{formlabel label="Notes" for="`$xid`xkey_ext"}
	{forminput}
		<input type="text" class="form-control input-small" name="xkey_ext" id="{$xid}xkey_ext" value="{$xrefInfo.xkey_ext|escape}" />
	{/forminput}
</div>

<div class="form-group">
	{formlabel label="Detail" for="`$xid`edit"}
	{forminput}
		<textarea class="form-control" name="edit" id="{$xid}edit" rows="4">{$xrefInfo.data|escape}</textarea>
	{/forminput}
</div>
{/strip}
