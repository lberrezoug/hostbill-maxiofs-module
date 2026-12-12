<?php
/**
 * "Console Access" widget of the HostBill customer area, display only. Services with a console: console profile,
 * or credentials profile with a default retention. Shows the console URL, username and masked password; data from the module's public method consoleAccess(),
 * no request. Other services: "Not available for this service". Inactive service: no password passed to the template.
 *
 * Mechanisms taken from the EasyDCIM widgets: class widget_<name> extends HostingWidget, $widgetfullname, $config
 * (smallimg/bigimg) and clientFunction(&$module) which returns array('<template>.tpl', $variables).
 */
class widget_mxs_access extends HostingWidget
{
    protected $description = 'Access to the web console: URL, username and password';
    protected $widgetfullname = 'Console Access';
    protected $config = [
        'smallimg' => 'includes/modules/Hosting/maxiofs/widgets/mxs_access/small.png',
        'bigimg' => 'includes/modules/Hosting/maxiofs/widgets/mxs_access/big.png',
    ];

    /**
     * @param HostingModule $module module of the visited account
     * @return array{0:string,1:array<string,mixed>}
     */
    public function clientFunction(&$module)
    {
        $uid = self::uid($module);
        if (!$module->hasConsole()) {
            return ['mxs_access.tpl', ['uid' => $uid, 'state' => 'other']];
        }
        $a = $module->consoleAccess();
        if (!$a['active']) {
            return ['mxs_access.tpl', ['uid' => $uid, 'state' => 'inactive']];
        }
        // An empty stored password (service created before the console existed for it) is flagged, never revealed.
        $vars = ['uid' => $uid, 'state' => 'ok', 'consoleUrl' => $a['consoleUrl'], 'username' => $a['username'],
            'passwordSet' => ($a['password'] ?? '') !== ''];
        if ($vars['passwordSet']) {
            $vars['password'] = $a['password'];
        }
        return ['mxs_access.tpl', $vars];
    }

    /** Suffix of the HTML ids of one widget instance: the service id restricted to letters and digits. */
    private static function uid($module): string
    {
        static $n = 0;
        $id = preg_replace('/[^A-Za-z0-9]/', '', (string) $module->serviceId());
        return $id !== '' ? $id : 'n' . (++$n);
    }
}
