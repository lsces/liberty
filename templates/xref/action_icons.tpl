{strip}
{if $xrefAllowEdit|default:true}
{* xrefContentId: optional override for a group whose rows actually belong to a different
   content_id than the page's own $gContent (e.g. a show's page merging in its one season's own
   Episodes group) - defaults to $gContent's own id, unchanged for every other caller. *}
{assign var=actionContentId value=$xrefContentId|default:$gContent->mInfo.content_id}
{include file="bitpackage:liberty/xref/inline_script.tpl"}
<td>
	<span class="actionicon" data-inline-actions="1">
		{if $gContent->hasUpdatePermission() && !$isHistory && !$xrefInfo.item_readonly}
			{smartlink ititle="Edit" ipackage="liberty" ifile="edit_xref.php" biticon="edit" content_id=$actionContentId xref_id=$xrefInfo.xref_id}
		{/if}
		{if $gContent->hasUpdatePermission() && !$xrefProtected|default:false && !$xrefInfo.item_level}
			{if $isHistory}
				{smartlink ititle="Restore" ipackage="liberty" ifile="edit_xref.php" biticon="edit" content_id=$actionContentId xref_id=$xrefInfo.xref_id expunge=-1}
			{elseif $gContent->xrefAllowsArchive($xrefInfo)}
				{smartlink ititle="Archive" ipackage="liberty" ifile="edit_xref.php" biticon="archive-insert" content_id=$actionContentId xref_id=$xrefInfo.xref_id expunge=1}
			{/if}
		{/if}
		{if $gContent->hasExpungePermission() && !$xrefProtected|default:false && !$xrefInfo.item_level}
			{smartlink ititle="Delete" ipackage="liberty" ifile="edit_xref.php" biticon="user-trash" content_id=$actionContentId xref_id=$xrefInfo.xref_id expunge=3 ionclick="return confirm('{tr}Delete this row for good?{/tr}')"}
		{/if}
	</span>
</td>
{/if}
{/strip}
