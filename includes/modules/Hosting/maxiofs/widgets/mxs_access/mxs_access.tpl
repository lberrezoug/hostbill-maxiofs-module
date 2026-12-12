<div class="widget widget-append">
<div class="wbox">
<div class="wbox_header">{if $lang.mxs_console_access}{$lang.mxs_console_access|escape}{else}Console Access{/if}</div>
<div class="wbox_content">
{if $state == 'inactive'}
<p>{if $lang.mxs_suspended}{$lang.mxs_suspended|escape}{else}Service suspended or inactive{/if}</p>
{elseif $state == 'other'}
<p>{if $lang.mxs_not_available}{$lang.mxs_not_available|escape}{else}Not available for this service{/if}</p>
{else}
<table class="checker table table-striped">
{if $consoleUrl}
<tr><td width="260" align="right">{if $lang.mxs_console_url}{$lang.mxs_console_url|escape}{else}Console URL{/if}</td><td><a href="{$consoleUrl|escape}" target="_blank" rel="noopener">{$consoleUrl|escape}</a></td></tr>
{/if}
<tr><td width="260" align="right">{if $lang.mxs_username}{$lang.mxs_username|escape}{else}Username{/if}</td><td><code>{$username|escape}</code></td></tr>
<tr><td width="260" align="right">{if $lang.mxs_password}{$lang.mxs_password|escape}{else}Password{/if}</td><td>{if $passwordSet}<a href="#" class="fs11" id="mxs-password-link-{$uid|escape}" onclick="document.getElementById('mxs-password-{$uid|escape}').style.display='inline';this.style.display='none';return false;">{if $lang.mxs_show_password}{$lang.mxs_show_password|escape}{else}click here to show password{/if}</a><span id="mxs-password-{$uid|escape}" style="display:none"><code>{$password|escape}</code></span>{else}{if $lang.mxs_password_not_set}{$lang.mxs_password_not_set|escape}{else}Password not set: contact support{/if}{/if}</td></tr>
</table>
{if $consoleUrl}
<p><a href="{$consoleUrl|escape}" target="_blank" rel="noopener" class="btn btn-primary btn-flat-primary">{if $lang.mxs_open_console}{$lang.mxs_open_console|escape}{else}Access the console{/if}</a></p>
{/if}
{/if}
</div>
</div>
</div>
