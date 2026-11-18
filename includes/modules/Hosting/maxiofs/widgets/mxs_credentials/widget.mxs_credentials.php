<?php
/**
 * "S3 Credentials" widget of the HostBill customer area, display only (credentials profile).
 * Shows the S3 endpoint, bucket, Access Key ID and masked Secret Access Key; data from the module's public method
 * keyAccess(), no request. Another profile: "Not available for this service". Inactive service: no secret passed to the
 * template. Without a stored key, a support message replaces the key fields.
 */
class widget_mxs_credentials extends HostingWidget
{
    protected $description = 'S3 connection settings: endpoint, bucket, Access Key ID and Secret Access Key';
    protected $widgetfullname = 'S3 Credentials';
    protected $config = [
        'smallimg' => 'includes/modules/Hosting/maxiofs/widgets/mxs_credentials/small.png',
        'bigimg' => 'includes/modules/Hosting/maxiofs/widgets/mxs_credentials/big.png',
    ];

    /**
     * @param HostingModule $module module of the visited account
     * @return array{0:string,1:array<string,mixed>}
     */
    public function clientFunction(&$module)
    {
        $uid = self::uid($module);
        if (!$module->isCredentialsProfile()) {
            return ['mxs_credentials.tpl', ['uid' => $uid, 'state' => 'other']];
        }
        $a = $module->keyAccess();
        if (!$a['active']) {
            return ['mxs_credentials.tpl', ['uid' => $uid, 'state' => 'inactive']];
        }
        $view = ['uid' => $uid, 'state' => 'ok', 's3Url' => $a['s3Url'], 'bucket' => $a['bucket']];
        if ($a['accessKey'] === '' || ($a['secretKey'] ?? '') === '') {
            // No empty key value is ever shown: the key is repaired by the next synchronization or by the admin.
            $view['state'] = 'missing';
            return ['mxs_credentials.tpl', $view];
        }
        return ['mxs_credentials.tpl', $view + ['accessKey' => $a['accessKey'], 'secretKey' => $a['secretKey']]];
    }

    /** Suffix of the HTML ids of one widget instance: the service id restricted to letters and digits. */
    private static function uid($module): string
    {
        static $n = 0;
        $id = preg_replace('/[^A-Za-z0-9]/', '', (string) $module->serviceId());
        return $id !== '' ? $id : 'n' . (++$n);
    }
}
