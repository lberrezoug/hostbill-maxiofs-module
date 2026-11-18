<div class="widget widget-append">
<div class="wbox">
<div class="wbox_header">{if $lang.mxs_dashboard}{$lang.mxs_dashboard|escape}{else}Dashboard{/if}</div>
<div class="wbox_content">
{if $state == 'inactive'}
<p>{if $lang.mxs_suspended}{$lang.mxs_suspended|escape}{else}Service suspended or inactive{/if}</p>
{else}
<table class="checker table table-striped">
{if $figures}
<tr><td width="260" align="right">{if $lang.mxs_total_buckets}{$lang.mxs_total_buckets|escape}{else}Total Buckets{/if}</td><td>{$buckets|escape} / {if $maxBuckets}{$maxBuckets|escape}{else}{if $lang.mxs_unlimited}{$lang.mxs_unlimited|escape}{else}unlimited{/if}{/if}</td></tr>
<tr><td width="260" align="right">{if $lang.mxs_storage_used}{$lang.mxs_storage_used|escape}{else}Storage Used{/if}</td><td>{$used|escape} / {if $total}{$total|escape}{else}{if $lang.mxs_unlimited}{$lang.mxs_unlimited|escape}{else}unlimited{/if}{/if}</td></tr>
{else}
<tr><td width="260" align="right">{if $lang.mxs_total_buckets}{$lang.mxs_total_buckets|escape}{else}Total Buckets{/if}</td><td>{if $lang.mxs_unavailable}{$lang.mxs_unavailable|escape}{else}unavailable{/if}</td></tr>
<tr><td width="260" align="right">{if $lang.mxs_storage_used}{$lang.mxs_storage_used|escape}{else}Storage Used{/if}</td><td>{if $lang.mxs_unavailable}{$lang.mxs_unavailable|escape}{else}unavailable{/if}</td></tr>
{/if}
</table>
{if $figures}
{if $ring}
<div style="width:90px;height:90px;border-radius:50%;background:conic-gradient(#337ab7 {$percent|escape}%,#e5e5e5 0);display:flex;align-items:center;justify-content:center;margin:10px auto"><span style="width:66px;height:66px;border-radius:50%;background:#fff;display:flex;align-items:center;justify-content:center;font-weight:bold">{$percent|escape}%</span></div>
{/if}
{/if}
{/if}
</div>
</div>
</div>
