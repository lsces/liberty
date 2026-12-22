{* Admin: the managed lists behind 'list' xref items (liberty_xref_list) *}
{strip}
<div class="floaticon">{bithelp}</div>

<div class="admin liberty">
	<div class="header">
		<h1>{tr}Xref Lists{/tr}</h1>
	</div>

	<div class="body">
		{formfeedback error=$errors}

		{if !$listNames}
			<p class="help-block">{tr}No xref item uses the list template yet. Define an item with template list (in a package schema or a Local Scheme), then its entries are kept here.{/tr}</p>
		{else}
			<form method="get" action="{$smarty.const.LIBERTY_PKG_URL}admin/admin_xref_lists.php" class="form-inline">
				<div class="form-group">
					<label for="list_name">{tr}List{/tr}</label>
					<select name="list_name" id="list_name" class="form-control" onchange="this.form.submit()">
						{foreach from=$listNames item=name}
							<option value="{$name|escape}"{if $name eq $listName} selected="selected"{/if}>{$name|escape}</option>
						{/foreach}
					</select>
					<noscript><button type="submit" class="btn btn-default">{tr}Show{/tr}</button></noscript>
				</div>
			</form>

			<table class="table table-striped data">
				<caption>{tr}Entries of{/tr} <code>{$listName|escape}</code></caption>
				<thead>
					<tr>
						<th>{tr}Entry{/tr}</th>
						<th>{tr}Code{/tr}</th>
						<th>{tr}Sort{/tr}</th>
						<th>{tr}Note{/tr}</th>
						<th>{tr}Rows using it{/tr}</th>
						<th>{tr}Actions{/tr}</th>
					</tr>
				</thead>
				<tbody>
				{foreach from=$entries item=entry}
					<tr>
						<td>{if $entry.depth}{for $i=1 to $entry.depth}&nbsp;&nbsp;&nbsp;{/for}{/if}{$entry.title|escape}</td>
						<td><code>{$entry.code|escape}</code></td>
						<td>{$entry.sort_order}</td>
						<td>{$entry.note|escape}</td>
						<td>{$entry.uses}</td>
						<td>
							<a href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_xref_lists.php?list_name={$listName|escape:'url'}&amp;edit={$entry.code|escape:'url'}">{biticon ipackage="icons" iname="accessories-text-editor" iforce=icon_text iexplain="Edit"}</a>
							{if !$entry.uses}
								<a href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_xref_lists.php?list_name={$listName|escape:'url'}&amp;fDeleteEntry=1&amp;code={$entry.code|escape:'url'}"
								   onclick="return confirm('{tr}Delete this entry?{/tr}')">{biticon ipackage="icons" iname="user-trash" iforce=icon_text iexplain="Delete"}</a>
							{/if}
						</td>
					</tr>
				{foreachelse}
					<tr class="norecords"><td colspan="6">{tr}No entries yet{/tr}</td></tr>
				{/foreach}
				</tbody>
			</table>

			{if $formRow.is_new}{assign var=formLegend value="Add Entry"}{else}{assign var=formLegend value="Edit Entry"}{/if}
			{form legend=$formLegend action="`$smarty.const.LIBERTY_PKG_URL`admin/admin_xref_lists.php"}
				<input type="hidden" name="list_name" value="{$listName|escape}" />
				<input type="hidden" name="is_new" value="{if $formRow.is_new}1{/if}" />
				<div class="form-group">
					{formlabel label="Code" for="code"}
					{forminput}
						{if $formRow.is_new}
							<input type="text" id="code" name="code" class="form-control input-small" maxlength="32" value="{$formRow.code|escape}" />
							{formhelp note="Stored in each row's value; it cannot be changed afterwards."}
						{else}
							<input type="hidden" name="code" value="{$formRow.code|escape}" />
							<p class="form-control-static"><code>{$formRow.code|escape}</code></p>
						{/if}
					{/forminput}
				</div>
				<div class="form-group">
					{formlabel label="Title" for="title"}
					{forminput}<input type="text" id="title" name="title" class="form-control" value="{$formRow.title|escape}" />{/forminput}
				</div>
				<div class="form-group">
					{formlabel label="Under" for="parent_code"}
					{forminput}
						<select id="parent_code" name="parent_code" class="form-control">
							<option value="">{tr}(top level){/tr}</option>
							{foreach from=$entries item=entry}
								{if $entry.code neq $formRow.code}
									<option value="{$entry.code|escape}"{if $entry.code eq $formRow.parent_code} selected="selected"{/if}>{if $entry.depth}{for $i=1 to $entry.depth}&nbsp;&nbsp;&nbsp;{/for}{/if}{$entry.title|escape}</option>
								{/if}
							{/foreach}
						</select>
						{formhelp note="A filter on an entry also finds everything under it."}
					{/forminput}
				</div>
				<div class="form-group">
					{formlabel label="Sort order" for="sort_order"}
					{forminput}<input type="number" id="sort_order" name="sort_order" class="form-control" style="width:6em" value="{$formRow.sort_order|escape}" />{/forminput}
				</div>
				<div class="form-group">
					{formlabel label="Note" for="note"}
					{forminput}<input type="text" id="note" name="note" class="form-control" value="{$formRow.note|escape}" />{/forminput}
				</div>
				<div class="form-group submit">
					{if !$formRow.is_new}
						<a class="btn btn-default" href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_xref_lists.php?list_name={$listName|escape:'url'}">{tr}Cancel{/tr}</a>
					{/if}
					<input type="submit" class="btn btn-primary" name="fSaveEntry" value="{tr}Save{/tr}" />
				</div>
			{/form}
		{/if}
	</div><!-- end .body -->
</div><!-- end .admin -->
{/strip}
