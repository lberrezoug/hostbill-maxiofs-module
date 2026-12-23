<?php
/**
 * HostBill provisioning module for MaxIOFS (v2: the customer manages buckets and keys in the MaxIOFS web console).
 * Thin adapter: all the logic is in lib/ (Maxiofs\ServiceManager).
 */
require_once __DIR__ . '/lib/autoload.php';

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\DesiredState;
use Maxiofs\FileLogger;
use Maxiofs\Http\CurlTransport;
use Maxiofs\Http\HttpTransport;
use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use Maxiofs\ModuleLogger;
use Maxiofs\Profile;
use Maxiofs\Redactor;
use Maxiofs\S3Client;
use Maxiofs\ServiceManager;

class maxiofs extends HostingModule
{
    protected $modname = 'MaxIOFS';
    protected $description = 'MaxIOFS S3 object storage: tenant, quotas, console access, options by role';
    protected $version = '2.6.0';

    /** Admin actions of the service (EasyDCIM form: method => label). */
    protected $commands = [
        'adminRevokeKeys' => 'Revoke access keys',
        'getSynchInfo' => 'Synchronize',
        'adminRegenerateKey' => 'Regenerate key',
        'adminReleaseLegalHolds' => 'Release legal holds',
    ];

    protected $serverFields = [
        'hostname' => true, 'username' => true, 'password' => true, 'field1' => true, 'field2' => true,
        'ip' => false, 'maxaccounts' => false, 'status_url' => false, 'hash' => false, 'ssl' => false, 'nameservers' => false,
    ];
    protected $serverFieldsDescription = [
        'hostname' => 'Console API URL (e.g. https://s3-console.example)',
        'username' => 'MaxIOFS service account (global admin, without 2FA)',
        'password' => 'Service account password',
        'field1' => 'Web console URL shown to the customer',
        'field2' => 'Public S3 URL: shown to the customer (credentials profile), used by Release legal holds',
    ];

    /**
     * Product parameters. Configurable options are bound by their variable (maxiofs_storage, ...);
     * HostBill provides them in $this->account_config, indexed by that variable.
     */
    protected $options = [
        'Storage' => ['value' => '', 'type' => 'input', 'default' => '', 'forms' => 'input', 'variable' => 'maxiofs_storage', 'description' => 'Storage quota, in the chosen unit (0 = unlimited)'],
        'Buckets' => ['value' => '', 'type' => 'input', 'default' => '', 'forms' => 'input', 'variable' => 'maxiofs_buckets', 'description' => 'Maximum number of buckets'],
        'Keys' => ['value' => '', 'type' => 'input', 'default' => '', 'forms' => 'input', 'variable' => 'maxiofs_keys', 'description' => 'Maximum number of access keys'],
        'Bandwidth' => ['value' => '', 'type' => 'input', 'default' => '', 'forms' => 'input', 'variable' => 'maxiofs_bandwidth', 'description' => 'Mbit/s, 0 = unlimited'],
        'ObjectLock' => ['value' => '', 'type' => 'input', 'default' => '', 'forms' => 'input', 'variable' => 'maxiofs_objectlock', 'description' => '0, N, GOVERNANCE:N, COMPLIANCE:N or APP (no default retention, managed by the application)'],
        'BucketName' => ['value' => '', 'type' => 'input', 'default' => '', 'forms' => 'input', 'variable' => 'maxiofs_bucket_name', 'description' => 'Name of the first bucket, entered by the customer at order time (empty = no bucket is created)'],
        'Prefix' => ['value' => 'hb', 'type' => 'input', 'default' => 'hb', 'description' => 'Prefix of the MaxIOFS names'],
        'Unit' => ['value' => '1000000000', 'type' => 'select', 'default' => ['1000000000', '1073741824'], 'description' => 'Bytes per storage unit (10^9 or 2^30)'],
        'Profile' => ['value' => 'console', 'type' => 'select', 'default' => ['console', 'credentials'], 'description' => 'console = web console access; credentials = one S3 key kept by the module, no console'],
        'TenantDescription' => ['value' => '', 'type' => 'input', 'default' => '', 'description' => 'Tenant description; variables {client_id}, {service_id}, {company} (empty = HostBill service {service_id})'],
        'NameSuffix' => ['value' => '', 'type' => 'input', 'default' => '', 'description' => 'Suffix of the tenant display name (e.g. S3 Storage)'],
        'RoleAdd' => ['value' => '', 'type' => 'input', 'default' => '', 'description' => 'Actions added to the default role of the profile, separated by commas (e.g. s3:PutBucketWebsite)'],
        'RoleRemove' => ['value' => '', 'type' => 'input', 'default' => '', 'description' => 'Actions removed from the default role of the profile, separated by commas (e.g. s3:PutObjectRetention)'],
        'LogFile' => ['value' => '/home/hostbill/templates_c/maxiofs.log', 'type' => 'input', 'default' => '/home/hostbill/templates_c/maxiofs.log', 'description' => 'Path of the module log file (Monolog format)'],
    ];

    protected $details = [
        'option1' => ['name' => 'username', 'value' => false, 'type' => 'input', 'default' => false],
        'option2' => ['name' => 'password', 'value' => false, 'type' => 'hidden', 'default' => false],
        'option3' => ['name' => 'domain', 'value' => false, 'type' => 'hidden', 'default' => false],
        'option4' => ['name' => 'Tenant', 'value' => false, 'type' => 'input', 'default' => false],
        // Credentials profile: kept access key, its secret (hidden detail, like option2) and the single bucket.
        'option5' => ['name' => 'access_key', 'value' => false, 'type' => 'input', 'default' => false],
        // Users disabled by the Suspend of an earlier module version ("u1,u2"), re-enabled by Unsuspend.
        'option6' => ['name' => 'suspended_users', 'value' => false, 'type' => 'hidden', 'default' => false],
        'option7' => ['name' => 'secret_key', 'value' => false, 'type' => 'hidden', 'default' => false],
        'option8' => ['name' => 'bucket', 'value' => false, 'type' => 'input', 'default' => false],
        // Release legal holds: where the next click resumes (JSON), empty when nothing is in progress.
        'option9' => ['name' => 'legal_hold_state', 'value' => false, 'type' => 'hidden', 'default' => false],
    ];

    /** Internal DesiredState key => HostBill variable of the configurable option. */
    private const COMPONENTS = [
        'storage' => 'maxiofs_storage', 'buckets' => 'maxiofs_buckets', 'keys' => 'maxiofs_keys',
        'bandwidth' => 'maxiofs_bandwidth', 'objectlock' => 'maxiofs_objectlock',
    ];

    /** Actions also logged in the HostBill account log (short messages, never a secret). */
    private const ACCOUNT_EVENTS = [
        'Create' => 'MaxIOFS service creation', 'ChangePackage' => 'MaxIOFS options synchronization',
        'getSynchInfo.sync' => 'MaxIOFS periodic synchronization',
        'Suspend' => 'MaxIOFS service suspension', 'Unsuspend' => 'MaxIOFS service reactivation',
        'Terminate' => 'MaxIOFS service termination', 'adminRevokeKeys' => 'MaxIOFS access keys revocation',
        'ChangePassword' => 'MaxIOFS console password change',
        'adminRegenerateKey' => 'MaxIOFS access key regeneration',
    ];

    private $conn = ['url' => '', 'user' => '', 'pass' => '', 'console' => '', 's3' => ''];
    private $transport = null;
    private $fileLogger = null;
    private $journalWarned = false;
    /** @var list<string> console password(s) and Secret Key(s) of the current action, replaced by "***" in every message */
    private $hidden = [];
    /** True once ChangePassword reached the password check (distinguishes it from an invalid configuration). */
    private $passwordPhase = false;

    public function connect($connect)
    {
        $url = (string) ($connect['host'] ?? $connect['hostname'] ?? '');
        // Console URL shown as a link to the customer: field1 if http(s), else the API URL if http(s), else none.
        $console = trim((string) ($connect['field1'] ?? ''));
        if (!self::isHttpUrl($console)) {
            $console = self::isHttpUrl($url) ? $url : '';
        }
        $this->conn = [
            'url' => $url,
            'user' => (string) ($connect['username'] ?? ''),
            'pass' => (string) ($connect['password'] ?? ''),
            'console' => $console,
            // Public S3 URL shown to credentials-profile customers: field2 if http(s), else none.
            's3' => self::isHttpUrl(trim((string) ($connect['field2'] ?? ''))) ? trim((string) $connect['field2']) : '',
        ];
    }

    private static function isHttpUrl(string $url): bool
    {
        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /**
     * Console access shown by the widget: URL, username and, only if the service is active, password.
     * @return array{active:bool,consoleUrl:string,username:string,password?:string}
     */
    public function consoleAccess()
    {
        $active = strtolower(trim((string) ($this->account_details['status'] ?? ''))) === 'active';
        $out = ['active' => $active, 'consoleUrl' => $this->conn['console'],
            'username' => (string) ($this->details['option1']['value'] ?? '')];
        if ($active) {
            $out['password'] = (string) ($this->details['option2']['value'] ?? '');
        }
        return $out;
    }

    /** HostBill service identifier ('' if unknown), read by the widget instead of account_details. */
    public function serviceId()
    {
        return (string) ($this->account_details['id'] ?? '');
    }

    /**
     * Whether the service has a web console (see DesiredState::hasConsole()). An invalid product configuration
     * falls back on the profile: a credentials service counts as having no console, any other one as having one.
     */
    public function hasConsole()
    {
        try {
            return $this->consoleEnabled();
        } catch (\InvalidArgumentException $e) {
            return !$this->isCredentialsProfile();
        }
    }

    /** Same as hasConsole() but lets an invalid configuration throw InvalidArgumentException. */
    private function consoleEnabled(): bool
    {
        return !$this->profile()->isCredentials() || $this->desired()->hasConsole();
    }

    /** Whether the product uses the credentials profile; an invalid Profile value counts as console here. */
    public function isCredentialsProfile()
    {
        try {
            return $this->profile()->isCredentials();
        } catch (\InvalidArgumentException $e) {
            return false;
        }
    }

    /**
     * S3 access shown by the S3 Credentials widget. The Secret Key only if the service is active; no request to the API.
     * @return array{s3Url:string,bucket:string,accessKey:string,active:bool,secretKey?:string}
     */
    public function keyAccess()
    {
        $active = strtolower(trim((string) ($this->account_details['status'] ?? ''))) === 'active';
        $out = ['s3Url' => $this->conn['s3'], 'bucket' => (string) ($this->details['option8']['value'] ?? ''),
            'accessKey' => (string) ($this->details['option5']['value'] ?? ''), 'active' => $active];
        if ($active) {
            $out['secretKey'] = (string) ($this->details['option7']['value'] ?? '');
        }
        return $out;
    }

    /**
     * Figures shown by the Dashboard widget, read-only (GET /tenants/{id}), only if the service is active. data is null
     * when that read fails (logged without any secret): the widget then shows "unavailable" for the figures only.
     * unitBytes: product storage unit.
     * @return array{active:bool,unitBytes:int,data:?array{buckets:int,maxBuckets:int,used:int,total:int}}
     */
    public function dashboard()
    {
        $active = strtolower(trim((string) ($this->account_details['status'] ?? ''))) === 'active';
        $out = ['active' => $active, 'unitBytes' => 1000000000, 'data' => null];
        if (!$active) {
            return $out;
        }
        try {
            $out['unitBytes'] = $this->config()->unitBytes;
        } catch (\InvalidArgumentException $e) {
            // Invalid product configuration: a widget never throws, the decimal unit is the fallback.
        }
        // The dashboard needs no secret, but the stored ones stay masked in anything logged here.
        $this->hidden = [];
        $this->hide((string) ($this->details['option7']['value'] ?? ''));
        $this->hide((string) ($this->details['option2']['value'] ?? ''));
        try {
            $out['data'] = $this->manager()->dashboard($this->sid());
        } catch (\Throwable $e) {
            $this->moduleLog('widget.dashboard', ['result' => 'error',
                'type' => $e instanceof MaxiofsError ? $e->type : get_class($e), 'message' => $e->getMessage()]);
        } finally {
            $this->hidden = [];
        }
        return $out;
    }

    /**
     * Final values of the configurable options, by DesiredState internal key.
     * Read from account_config (input/select: ['value']; checkbox: list of entries),
     * falling back to resource() only if account_config is not an array.
     */
    public function optionValues()
    {
        $out = [];
        foreach (self::COMPONENTS as $key => $variable) {
            if (is_array($this->account_config)) {
                $out[$key] = self::optionValue($this->account_config[$variable] ?? null);
                continue;
            }
            $out[$key] = self::optionValue($this->resource($variable));
        }
        // Product profile: a module option (Profile), not a configurable option.
        $out['profile'] = (string) ($this->options['Profile']['value'] ?? '');
        return $out;
    }

    /** Name of the first bucket entered at order time, as is (validation decides); null = none entered. */
    public function firstBucketName()
    {
        $raw = is_array($this->account_config)
            ? ($this->account_config['maxiofs_bucket_name'] ?? null)
            : $this->resource('maxiofs_bucket_name');
        $v = self::optionValue($raw);
        $v = is_scalar($v) ? trim((string) $v) : '';
        return $v === '' ? null : $v;
    }

    /**
     * Actual name of the first bucket: "<customer id>-<entered name>"; null when the option
     * is empty: the module then creates no bucket.
     */
    private function firstBucketFullName()
    {
        $typed = $this->firstBucketName();
        return $typed === null ? null : Names::clientBucket($this->clientId(), $typed);
    }

    /** Refuses a missing or non-numeric HostBill client id (InvalidArgumentException: "Invalid configuration"), before any request. */
    private function assertClientId(): void
    {
        if (preg_match('/^[0-9]+\z/', $this->clientId()) !== 1) {
            throw new \InvalidArgumentException('Non-numeric or missing HostBill client id');
        }
    }

    private function clientId()
    {
        return (string) (($this->account_details['client_id'] ?? null) ?: (is_array($this->client_data) ? ($this->client_data['id'] ?? '') : ''));
    }

    private static function optionValue($raw)
    {
        if (is_array($raw)) {
            if (array_key_exists('value', $raw)) { // input / select: one entry
                $raw = $raw['value'];
            } else { // checkbox: list of entries, checked = 1
                foreach ($raw as $entry) {
                    $v = is_array($entry) ? ($entry['value'] ?? null) : $entry;
                    if (!empty($v)) {
                        return 1;
                    }
                }
                return 0;
            }
        }
        return ($raw === false || $raw === '' || $raw === null) ? null : $raw;
    }

    public function useTransport(HttpTransport $t)
    {
        $this->transport = $t;
    }

    public function testConnectionWith(HttpTransport $t)
    {
        $this->useTransport($t);
        return $this->testConnection();
    }

    public function testConnection()
    {
        return $this->guard('testConnection', function () {
            $admin = $this->adminClient();
            $me = $admin->request('GET', '/auth/me');
            if (!in_array('admin', (array) ($me['roles'] ?? []), true) || isset($me['tenantId'])) {
                throw new MaxiofsError(MaxiofsError::ACCESS_DENIED, 'The service account must be a global admin (admin role, no tenant)');
            }
            if (!empty($me['twoFactorEnabled'])) {
                throw new MaxiofsError(MaxiofsError::AUTH, 'The service account has 2FA enabled: use a service account without 2FA');
            }
            if ($admin->mustChangePassword()) {
                throw new MaxiofsError(MaxiofsError::AUTH,
                    'The service account must change its password: change it in the MaxIOFS console, then update the HostBill server');
            }
            $admin->request('GET', '/tenants');
            $version = $admin->serverVersion();
            ServiceManager::assertSupportedVersion($version);
            $this->info("MaxIOFS connection OK (MaxIOFS $version): global admin service account, without 2FA, password up to date");
            return true;
        });
    }

    public function Create()
    {
        return $this->guard('Create', function () {
            $desired = $this->desired();
            $this->assertClientId();
            $password = '';
            if ($desired->hasConsole()) {
                // Customer console password: taken from option2 if it exists (retry), otherwise generated.
                // Never logged nor passed to addInfo/addError (masked in every message, see hide()).
                $password = (string) ($this->details['option2']['value'] ?? '');
                if ($password === '') {
                    $password = Names::consolePassword();
                }
                $this->hide($password);
                $this->details['option2']['value'] = $password;
            }
            if ($desired->profile->isCredentials()) {
                return $this->createKeyService($desired, $password);
            }
            // No key at creation: the customer creates their own in the MaxIOFS console.
            $manager = $this->manager();
            $r = $manager->provision($this->sid(), $desired, $this->firstBucketFullName(), $password);
            if (!$r['created']) {
                // Replay: the user already existed, its password may differ; align it with option2.
                $manager->changePassword($this->sid(), $password);
            }
            $this->details['option1']['value'] = $r['user'];
            $this->details['option4']['value'] = $r['tenantId'];
            $this->info(sprintf('MaxIOFS console: %s; username: %s; bucket: %s',
                $this->conn['console'], $r['user'], $r['bucket'] ?? 'none'));
            return true;
        }, 'plain');
    }

    /**
     * Create of a credentials-profile service: tenant, roles, user (console password given by Create when the
     * service has a console, otherwise random and never stored), single bucket, then the kept key. Details are
     * written only once the key is ensured; the Secret Key is masked in every message.
     */
    private function createKeyService(DesiredState $desired, #[\SensitiveParameter] string $password)
    {
        $sid = $this->sid();
        $storedSecret = (string) ($this->details['option7']['value'] ?? '');
        $this->hide($storedSecret);
        $storedAccess = (string) ($this->details['option5']['value'] ?? '');
        $manager = $this->manager();
        $r = $manager->provision($sid, $desired, $this->firstBucketFullName(), $password);
        if (!$r['created'] && $password !== '') {
            // Replay: the user already existed, its password may differ; align it with option2.
            $manager->changePassword($sid, $password);
        }
        $pair = $manager->ensureKey($sid, $storedAccess !== '' ? $storedAccess : null, $storedSecret !== '');
        if ($pair !== null) {
            $this->hide($pair['secretKey']);
            $this->details['option5']['value'] = $pair['accessKey'];
            $this->details['option7']['value'] = $pair['secretKey'];
        }
        $this->details['option1']['value'] = $r['user'];
        $this->details['option4']['value'] = $r['tenantId'];
        $this->details['option8']['value'] = (string) $r['bucket'];
        $this->info(sprintf('MaxIOFS service (credentials profile): username: %s; bucket: %s; Access Key: %s',
            $r['user'], (string) $r['bucket'], (string) $this->details['option5']['value']));
        return true;
    }

    /**
     * Admin command "Regenerate key", credentials profile only: deletes every key of the customer user,
     * creates one and stores both values. The new secret is masked in every message.
     */
    public function adminRegenerateKey()
    {
        return $this->guard('adminRegenerateKey', function () {
            if (!$this->profile()->isCredentials()) {
                $this->fail('Not applicable to this service');
                return false;
            }
            $this->hide((string) ($this->details['option7']['value'] ?? ''));
            try {
                $pair = $this->manager()->regenerateKey($this->sid());
            } catch (\Throwable $e) {
                // regenerateKey deletes before creating: the stored key may no longer exist. Forget it, the next
                // Regenerate key creates a new one.
                $this->details['option5']['value'] = '';
                $this->details['option7']['value'] = '';
                throw $e;
            }
            $this->hide($pair['secretKey']);
            $this->details['option5']['value'] = $pair['accessKey'];
            $this->details['option7']['value'] = $pair['secretKey'];
            $this->info('Key regenerated: update the application configuration of the customer');
            return true;
        });
    }

    /**
     * Admin command "Release legal holds", suspended services only: releases every legal hold of the tenant, on every
     * object version, so that Terminate can delete it (see Maxiofs\LegalHoldRelease). When holds exist, every access
     * of the customer is cut first: the stored console password and key no longer work and are cleared.
     */
    public function adminReleaseLegalHolds()
    {
        return $this->guard('adminReleaseLegalHolds', function () {
            if (strtolower(trim((string) ($this->account_details['status'] ?? ''))) !== 'suspended') {
                $this->fail('Suspend the service first');
                return false;
            }
            if ($this->conn['s3'] === '') {
                $this->fail('Set the public S3 URL of the server (Settings, Apps) first');
                return false;
            }
            $stored = json_decode((string) ($this->details['option9']['value'] ?? ''), true);
            $r = $this->releaseRun(is_array($stored) ? $stored : null);
            if ($r['cut']) {
                foreach (['option2', 'option5', 'option7'] as $detail) {
                    $this->details[$detail]['value'] = '';
                }
            }
            $this->details['option9']['value'] = $r['done'] || $r['state'] === null ? '' : json_encode($r['state']);
            if (!$r['done']) {
                $message = sprintf('%d legal holds released, %d object versions checked so far: run Release legal holds again',
                    $r['released'], $r['checked']);
            } else {
                $message = $r['released'] === 0 ? 'No legal hold found: run Terminate'
                    : sprintf('%d legal holds released: run Terminate', $r['released']);
                if ($r['compliance']['count'] > 0) {
                    $until = strtotime((string) $r['compliance']['until']);
                    $message .= sprintf('. %d object versions stay under COMPLIANCE retention until %s: Terminate is refused until then.',
                        $r['compliance']['count'], $until === false ? 'unknown' : gmdate('Y-m-d', $until));
                }
            }
            $this->info($message);
            return true;
        });
    }

    /**
     * One click of the release, with S3 clients on the public S3 URL of the server; every temporary secret is masked
     * in the messages of the action.
     * @param array<string,mixed>|null $state
     * @return array{state: ?array<string,mixed>, cut: bool, released: int, checked: int, done: bool,
     *               compliance: array{count:int, until:?string}}
     */
    protected function releaseRun(?array $state): array
    {
        $endpoint = $this->conn['s3'];
        $s3 = function (string $accessKey, string $secretKey) use ($endpoint): S3Client {
            $this->hide($secretKey);
            return new S3Client($this->transport(), $endpoint, $accessKey, $secretKey);
        };
        return $this->manager()->releaseLegalHolds($this->sid(), $state, $s3);
    }

    public function ChangePackage()
    {
        return $this->guard('ChangePackage', function () {
            $manager = $this->manager();
            $desired = $this->desired();
            $sync = $manager->sync($this->sid(), $desired, $this->storedPassword());
            foreach ($sync as $alert) {
                $this->info($alert);
            }
            if ($desired->profile->isCredentials()) {
                $this->checkKey($manager);
            }
            return true;
        });
    }

    /**
     * Credentials profile, after a synchronization: read-only check of the stored access key. A missing key is
     * reported, never recreated: the operator uses "Regenerate key". Nothing is written or deleted.
     */
    private function checkKey(ServiceManager $manager)
    {
        $access = (string) ($this->details['option5']['value'] ?? '');
        if ($access === '' || !$manager->hasKey($this->sid(), $access)) {
            $this->info('S3 access key missing: use Regenerate key');
        }
    }

    /**
     * Stored console password (option2), masked in every message of the current action; null if empty.
     * Used to recreate the vanished customer user with the password the customer knows.
     */
    private function storedPassword()
    {
        $password = (string) ($this->details['option2']['value'] ?? '');
        if ($password === '') {
            return null;
        }
        $this->hide($password);
        return $password;
    }

    /** New customer console password (signature from the official kit, advancedexample:216), then option2. */
    public function ChangePassword(#[\SensitiveParameter] $newpassword)
    {
        return $this->guard('ChangePassword', function () use ($newpassword) {
            $password = (string) $newpassword;
            $this->hide($password);
            if (!$this->consoleEnabled()) {
                $this->fail('Not applicable to this service (no console)');
                return false;
            }
            $manager = $this->manager();
            // Only from here an InvalidArgumentException concerns the password, not the product configuration.
            $this->passwordPhase = true;
            $manager->changePassword($this->sid(), $password);
            $this->details['option2']['value'] = $password;
            $this->info('MaxIOFS console password changed');
            return true;
        });
    }

    /** HostBill passes the NEW values; $this->account_config still holds the old ones. */
    public function changeFormsFields($account_config)
    {
        $old = (array) $this->account_config;
        $new = (array) $account_config;
        // An unchecked checkbox is ABSENT from the parameter: remove it from the old config.
        foreach ($old as $variable => $entry) {
            if (!array_key_exists($variable, $new) && self::isCheckbox($entry)) {
                unset($old[$variable]);
            }
        }
        $merged = array_merge($old, $new);
        if (method_exists($this, 'setAccountConfig')) {
            $this->setAccountConfig($merged);
        } else {
            $this->account_config = $merged;
        }
        return $this->ChangePackage();
    }

    private static function isCheckbox($entry)
    {
        if (!is_array($entry) || array_key_exists('value', $entry)) {
            return false;
        }
        foreach ($entry as $e) {
            if (is_array($e) && ($e['type'] ?? null) === 'checkbox') {
                return true;
            }
        }
        return false;
    }

    public function Suspend()
    {
        return $this->guard('Suspend', function () {
            // The tenant status stops every user of the tenant; no user is changed.
            $this->manager()->suspend($this->sid());
            $this->details['option9']['value'] = ''; // each suspension starts a new release
            return true;
        });
    }

    /** @return list<string> users disabled by an earlier module version, kept in option6 */
    private function suspendedUsers()
    {
        $stored = (string) ($this->details['option6']['value'] ?? '');
        return array_values(array_filter(array_map('trim', explode(',', $stored)), static fn ($u) => $u !== ''));
    }

    /** Re-enables the tenant, then the users kept in option6 (empty: the customer user, if it is inactive). */
    public function Unsuspend()
    {
        return $this->guard('Unsuspend', function () {
            $this->manager()->unsuspend($this->sid(), $this->suspendedUsers());
            $this->details['option6']['value'] = '';
            $this->details['option9']['value'] = ''; // a release in progress is void once the customer is back
            return true;
        });
    }

    public function Terminate()
    {
        return $this->guard('Terminate', function () {
            $r = $this->manager()->terminate($this->sid());
            if (!$r['deleted']) {
                $this->addError(self::escape($r['report']));
                return false;
            }
            // Tenant deleted: the console password and the key no longer exist, their secrets are not kept.
            foreach (['option2', 'option5', 'option7'] as $detail) {
                $this->details[$detail]['value'] = '';
            }
            return true;
        });
    }

    /**
     * Reapplies the config stored by HostBill (sync, errors logged without failing),
     * then returns the usage and writes it to the log.
     */
    public function getSynchInfo()
    {
        $out = [];
        $this->guard('getSynchInfo', function () use (&$out) {
            $manager = $this->manager();
            try {
                $desired = $this->desired();
                $sync = $manager->sync($this->sid(), $desired, $this->storedPassword());
                foreach ($sync as $alert) {
                    $this->info($alert);
                }
                if ($desired->profile->isCredentials()) {
                    $this->checkKey($manager);
                }
            } catch (\Throwable $e) {
                $this->moduleLog('getSynchInfo.sync', ['result' => 'error',
                    'type' => $e instanceof MaxiofsError ? $e->type : get_class($e), 'message' => $e->getMessage()]);
                $this->info('MaxIOFS synchronization not applied: see the module log');
            }
            $u = $manager->usage($this->sid());
            $out = ['disk_usage' => (int) round($u['storageBytes'] / 1048576), 'buckets' => $u['buckets'], 'access_keys' => $u['keys']];
            $this->moduleLog('getSynchInfo.usage', $out);
            return true;
        });
        return $out;
    }

    /**
     * Revokes all access keys of the customer user; creates none and displays no secret.
     * The customer creates a new key in the MaxIOFS console.
     */
    public function adminRevokeKeys()
    {
        return $this->guard('adminRevokeKeys', function () {
            if ($this->profile()->isCredentials()) {
                // The kept key (option5/option7) would become invalid: the credentials profile regenerates instead.
                $this->fail('Use Regenerate key');
                return false;
            }
            $n = $this->manager()->deleteAllKeys($this->sid());
            $this->info(sprintf('%d key(s) revoked; the customer creates a new key in the MaxIOFS console', $n));
            return true;
        });
    }

    /**
     * Module log: Monolog file (FileLogger, context always masked) and, for account events,
     * the HostBill account log (accountLog, a short string without secret).
     */
    public function moduleLog($action, array $ctx)
    {
        $ctx = $this->scrub($ctx);
        $sid = $this->account_details['id'] ?? null;
        if ($sid !== null && $sid !== '' && !isset($ctx['account_id'])) {
            $ctx = ['account_id' => (string) $sid] + $ctx;
        }
        $logger = $this->journal();
        $logger->log((string) $action, $ctx);
        if ($logger->failed() && !$this->journalWarned) {
            $this->journalWarned = true;
            $this->info('MaxIOFS log not writable: ' . $logger->path());
        }
        if (isset(self::ACCOUNT_EVENTS[$action]) && isset($ctx['result']) && method_exists($this, 'accountLog')) {
            // Escaped text (HTML): the MaxIOFS message or a name entered by the customer never reaches HostBill raw.
            $this->accountLog(self::escape(self::ACCOUNT_EVENTS[$action] . ': ' . match ($ctx['result']) {
                'ok' => 'succeeded',
                'refused' => 'refused',
                default => 'failed' . (isset($ctx['type']) ? ' (' . $ctx['type'] . ')' : '')
                    . (in_array($ctx['type'] ?? null, [MaxiofsError::CONFLICT, MaxiofsError::INVALID], true)
                        ? ': ' . Redactor::redact((string) ($ctx['message'] ?? '')) : ''),
            }));
        }
    }

    // ---- internal ----

    private function journal()
    {
        if ($this->fileLogger === null) {
            $path = (string) ($this->options['LogFile']['value'] ?? '');
            if ($path === '') {
                $path = FileLogger::DEFAULT_PATH;
            } elseif (!self::acceptableJournalPath($path)) {
                $this->fileLogger = new FileLogger(FileLogger::DEFAULT_PATH);
                $this->info('Log path refused (absolute path, no "..", .log extension): log written to '
                    . FileLogger::DEFAULT_PATH);
                return $this->fileLogger;
            }
            $this->fileLogger = new FileLogger($path);
        }
        return $this->fileLogger;
    }

    /** Service lock folder: the log folder (validated path), shared by web requests and cron. */
    public function lockDirectory()
    {
        return dirname($this->journal()->path());
    }

    private static function acceptableJournalPath(string $path): bool
    {
        return str_starts_with($path, '/') && !str_contains($path, '..') && str_ends_with($path, '.log')
            && !str_contains($path, "\0");
    }

    /**
     * $mode: 'admin' (default) = full message; 'plain' = same, but a bucket name error (conflict,
     * invalid) is shown without prefix.
     */
    private function guard($action, callable $fn, $mode = 'admin')
    {
        $this->hidden = [];
        $this->passwordPhase = false;
        try {
            $r = $fn();
            $this->moduleLog($action, ['result' => $r === false ? 'refused' : 'ok']);
            return $r;
        } catch (MaxiofsError $e) {
            $this->moduleLog($action, ['result' => 'error', 'type' => $e->type, 'http' => $e->httpStatus, 'message' => $e->getMessage()]);
            $this->fail($mode === 'plain' && in_array($e->type, [MaxiofsError::CONFLICT, MaxiofsError::INVALID], true)
                ? $e->getMessage() : $e->userMessage());
            return false;
        } catch (\InvalidArgumentException $e) {
            $this->moduleLog($action, ['result' => 'refused', 'message' => $e->getMessage()]);
            $this->fail(($action === 'ChangePassword' && $this->passwordPhase ? 'Invalid password: ' : 'Invalid configuration: ')
                . Redactor::redact($this->scrub($e->getMessage())));
            return false;
        } catch (\Throwable $e) {
            $this->moduleLog($action, ['result' => 'error', 'type' => get_class($e), 'message' => $e->getMessage()]);
            $this->fail('MaxIOFS module internal error: ' . Redactor::redact($this->scrub($e->getMessage())));
            return false;
        } finally {
            $this->hidden = [];
        }
    }

    /** Console password of the current action: masked in the log, accountLog, addInfo and addError. */
    private function hide(#[\SensitiveParameter] string $secret)
    {
        if ($secret !== '') {
            $this->hidden[] = $secret;
        }
    }

    /** Replaces the passwords of the current action by "***" (text or array, recursively). */
    private function scrub($value)
    {
        if ($this->hidden === []) {
            return $value;
        }
        if (is_array($value)) {
            return array_map(fn ($v) => $this->scrub($v), $value);
        }
        return is_string($value) ? str_replace($this->hidden, '***', $value) : $value;
    }

    /** addError with the text masked then escaped (HTML). */
    private function fail($message)
    {
        $this->addError(self::escape((string) $this->scrub((string) $message)));
    }

    /** addInfo with the text masked then escaped (HTML): no text from MaxIOFS or entered by the customer reaches HostBill raw. */
    private function info($message)
    {
        $this->addInfo(self::escape((string) $this->scrub((string) $message)));
    }

    private static function escape(string $m): string
    {
        return htmlspecialchars($m, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    }

    private function libLogger()
    {
        $module = $this;
        return new class($module) implements ModuleLogger {
            public function __construct(private $module) {}
            public function log(string $action, array $context = []): void { $this->module->moduleLog($action, $context); }
        };
    }

    private function config()
    {
        $o = fn ($k) => $this->options[$k]['value'] ?? null;
        return Config::fromArray(['prefix' => $o('Prefix') ?: 'hb', 'unit_bytes' => (int) ($o('Unit') ?: 1000000000),
            'role_add' => (string) ($o('RoleAdd') ?? ''), 'role_remove' => (string) ($o('RoleRemove') ?? '')]);
    }

    private function desired() { return DesiredState::fromOptions($this->optionValues(), $this->config()); }

    /** Product profile (Profile option); an invalid value throws InvalidArgumentException ("Invalid configuration"). */
    private function profile() { return Profile::parse((string) ($this->options['Profile']['value'] ?? '')); }

    private function sid()
    {
        $id = $this->serviceId();
        if ($id === '') {
            throw new MaxiofsError(MaxiofsError::INVALID, 'HostBill service id missing');
        }
        return $id;
    }

    /** Customer data for MaxIOFS: displayed tenant name, HostBill identifier and already retained name (option1). */
    private function clientProfile()
    {
        return ClientProfile::fromHostbill(is_array($this->client_data) ? $this->client_data : [],
            is_array($this->account_details) ? $this->account_details : [], $this->details['option1']['value'] ?? '',
            (string) ($this->options['NameSuffix']['value'] ?? ''), (string) ($this->options['TenantDescription']['value'] ?? ''));
    }

    private function transport() { return $this->transport ?? new CurlTransport(30, true); }

    private function adminClient()
    {
        return new ConsoleClient($this->transport(), $this->conn['url'], $this->conn['user'], $this->conn['pass'], $this->libLogger(), 3);
    }

    private function manager()
    {
        return new ServiceManager($this->adminClient(), $this->config(), $this->libLogger(),
            lockDir: $this->lockDirectory(), profile: $this->clientProfile());
    }
}
