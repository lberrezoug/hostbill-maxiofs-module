<?php
/**
 * "Dashboard" widget of the HostBill customer area, display only, all profiles.
 * Shows the buckets used / maximum and the storage used / purchased (product unit) with a consumption ring, read from
 * the module's public method dashboard(). A read error hides only the figures. Inactive service: nothing is read.
 */
class widget_mxs_dashboard extends HostingWidget
{
    protected $description = 'Usage overview: number of buckets and storage consumption';
    protected $widgetfullname = 'Dashboard';
    protected $config = [
        'smallimg' => 'includes/modules/Hosting/maxiofs/widgets/mxs_dashboard/small.png',
        'bigimg' => 'includes/modules/Hosting/maxiofs/widgets/mxs_dashboard/big.png',
    ];

    /**
     * @param HostingModule $module module of the visited account
     * @return array{0:string,1:array<string,mixed>}
     */
    public function clientFunction(&$module)
    {
        $uid = self::uid($module);
        $d = $module->dashboard();
        if (!$d['active']) {
            return ['mxs_dashboard.tpl', ['uid' => $uid, 'state' => 'inactive']];
        }
        $f = $d['data'];
        if ($f === null) {
            return ['mxs_dashboard.tpl', ['uid' => $uid, 'state' => 'ok', 'figures' => false]];
        }
        $unit = max(1, (int) $d['unitBytes']);
        $unlimited = $f['total'] === 0;
        return ['mxs_dashboard.tpl', ['uid' => $uid, 'state' => 'ok', 'figures' => true,
            'buckets' => $f['buckets'], 'maxBuckets' => $f['maxBuckets'],
            'used' => self::gigabytes($f['used'], $unit),
            'total' => $unlimited ? null : self::gigabytes($f['total'], $unit),
            // Ring hidden when the storage is unlimited (explicit boolean: 0 % must still show the ring).
            'percent' => $unlimited ? null : min(100, (int) round($f['used'] * 100 / $f['total'])),
            'ring' => !$unlimited]];
    }

    /** Suffix of the HTML ids of one widget instance: the service id restricted to letters and digits. */
    private static function uid($module): string
    {
        static $n = 0;
        $id = preg_replace('/[^A-Za-z0-9]/', '', (string) $module->serviceId());
        return $id !== '' ? $id : 'n' . (++$n);
    }

    /** Bytes in the product unit (10^9 or 2^30 bytes, shown as "GB"), two decimals at most, English number format. */
    private static function gigabytes(int $bytes, int $unit): string
    {
        $s = number_format($bytes / $unit, 2, '.', ',');
        return rtrim(rtrim($s, '0'), '.') . ' GB';
    }
}
