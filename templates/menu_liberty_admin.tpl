{strip}
{if $packageMenuTitle}<a href="#"> {tr}{$packageMenuTitle|capitalize}{/tr}</a>{/if}
<ul class="{$packageMenuClass}">
	<li><a class="item" href="{$smarty.const.KERNEL_PKG_URL}admin/index.php?page=liberty">{tr}Liberty{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/plugins.php">{tr}Plugins{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/action_logs.php">{tr}Action Logs{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/comments.php">{tr}Comments{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_xref_schema.php">{tr}Xref Schema{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_xref_groups.php">{tr}Xref Groups{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_xref_sources.php">{tr}Xref Sources{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_xref_lists.php">{tr}Xref Lists{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_local_scheme.php">{tr}Local Scheme{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_local_import.php">{tr}Local Imports{/tr}</a></li>
	{* listed only until liberty is upgraded to 5.1.1 (string compare is right for these 5.x.y numbers) *}
	{if $gBitSystem->getVersion( 'liberty', '0.0.0' ) < '5.1.1'}
	<li><a class="item" href="{$smarty.const.LIBERTY_PKG_URL}admin/admin_pdf_text.php">{tr}PDF text{/tr}</a></li>
	{/if}
		{if $gBitSystem->isPackageActive( 'pdf' ) }
			<li><a class="item" href="{$smarty.const.KERNEL_PKG_URL}admin/index.php?page=pdf">{tr}PDF{/tr}</a></li>
		{/if}
		{if $gBitSystem->isPackageActive( 'quota' ) }
			<li><a class="item" href="{$smarty.const.KERNEL_PKG_URL}admin/index.php?page=quota">{tr}Quota{/tr}</a></li>
		{/if}
		{if $gBitSystem->isPackageActive( 'quicktags' ) }
			<li><a class="item" href="{$smarty.const.QUICKTAGS_PKG_URL}admin/index.php">{tr}Quicktags{/tr}</a></li>
		{/if}
		{if $gBitSystem->isPackageActive( 'hotwords' ) }
			<li><a class="item" href="{$smarty.const.HOTWORDS_PKG_URL}admin/index.php">{tr}Hotwords{/tr}</a></li>
		{/if}
	<li><a class="item" href="{$smarty.const.BIT_ROOT_URL}liberty/list_content.php">{tr}List All Content{/tr}</a></li>
</ul>
{/strip}
