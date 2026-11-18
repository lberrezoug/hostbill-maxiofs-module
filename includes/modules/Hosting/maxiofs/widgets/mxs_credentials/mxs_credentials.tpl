<div class="widget widget-append">
<div class="wbox">
<div class="wbox_header">{if $lang.mxs_s3_credentials}{$lang.mxs_s3_credentials|escape}{else}S3 Credentials{/if}</div>
<div class="wbox_content">
{if $state == 'inactive'}
<p>{if $lang.mxs_suspended}{$lang.mxs_suspended|escape}{else}Service suspended or inactive{/if}</p>
{elseif $state == 'other'}
<p>{if $lang.mxs_not_available}{$lang.mxs_not_available|escape}{else}Not available for this service{/if}</p>
{else}
<table class="checker table table-striped">
{if $s3Url}
<tr><td width="260" align="right">{if $lang.mxs_s3_endpoint}{$lang.mxs_s3_endpoint|escape}{else}S3 Endpoint{/if}</td><td><code>{$s3Url|escape}</code></td></tr>
{/if}
<tr><td width="260" align="right">{if $lang.mxs_bucket}{$lang.mxs_bucket|escape}{else}Bucket{/if}</td><td><code>{$bucket|escape}</code></td></tr>
{if $state == 'missing'}
<tr><td colspan="2">{if $lang.mxs_credentials_missing}{$lang.mxs_credentials_missing|escape}{else}Credentials not available, please contact support{/if}</td></tr>
{else}
<tr><td width="260" align="right">{if $lang.mxs_access_key_id}{$lang.mxs_access_key_id|escape}{else}Access Key ID{/if}</td><td><code>{$accessKey|escape}</code></td></tr>
<tr><td width="260" align="right">{if $lang.mxs_secret_access_key}{$lang.mxs_secret_access_key|escape}{else}Secret Access Key{/if}</td><td><a href="#" class="fs11" id="mxs-secret-link-{$uid|escape}" onclick="document.getElementById('mxs-secret-{$uid|escape}').style.display='inline';this.style.display='none';return false;">{if $lang.mxs_show_secret}{$lang.mxs_show_secret|escape}{else}click here to show secret{/if}</a><span id="mxs-secret-{$uid|escape}" style="display:none"><code>{$secretKey|escape}</code></span></td></tr>
{/if}
</table>
{/if}
</div>
</div>
</div>
