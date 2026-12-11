<?php
declare(strict_types=1);

/*
 * LAB matrix of the three global roles (<prefix>-console, <prefix>-credentials-archive, <prefix>-credentials-app),
 * verified by real S3 calls (aws-cli in Docker; SigV4 in PHP where the exact header matters). Never COMPLIANCE;
 * GOVERNANCE retentions last one day at most.
 *
 *  - console, Object Lock {none, GOVERNANCE:1}, with the S3 key the customer creates in the console:
 *    accepted: create/delete own buckets, objects, CORS, versioning, lifecycle, bucket and object tags, encryption,
 *    notification read, own Object Lock bucket (GOVERNANCE 1 day), object retention, Legal Hold, GOVERNANCE bypass
 *    (lowercase "true" header: the only value MaxIOFS honors); refused (AccessDenied), on the managed bucket and on a
 *    bucket the customer created: bucket policy, bucket and object ACL, website, replication, access logging, public access block;
 *    TenantAdmin ceiling: a user created with a role holding more than the customer is refused.
 *  - credentials-archive (GOVERNANCE:1, key and console password kept by the module): objects, Legal Hold ON/OFF, lifecycle accepted;
 *    deleting a legally held version refused; bucket creation/deletion, Object Lock configuration, object retention,
 *    GOVERNANCE bypass, bucket policy refused. Console: login with the module password, then through the console API
 *    (customer JWT) bucket list, upload, download, versions, Legal Hold ON/OFF, lifecycle accepted; deleting a held version,
 *    bypass, bucket creation/deletion, Object Lock configuration, versioning, bucket policy, user and key creation refused.
 *  - credentials-app (APP): object retention (GOVERNANCE, one day at most) and Legal Hold accepted; lifecycle,
 *    bucket creation/deletion, Object Lock configuration, console login refused.
 *  - console also turns Object Lock on for an existing versioned bucket (allowed by its default role); a canned ACL at
 *    bucket creation is refused on MaxIOFS 1.12 and later.
 *  - end of each combo: terminate(). With a legal hold active (archive) MaxIOFS refuses it and nothing is deleted;
 *    the service is reactivated, the holds lifted, and terminate() deletes the tenant (GOVERNANCE retention included).
 * Other checks (life cycle, quotas, bandwidth): tests/Integration/.
 * Usage: bin/php-docker tests/lab-matrix.php [console|archive|app]   (local LAB only, tenants hbtest-*)
 */

require __DIR__ . '/../vendor/autoload.php';

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\ServiceManager;
use Tests\Support\LabEnv;

const AWS_IMAGE = 'amazon/aws-cli:2.22.35';
define('S3', 'http://' . LabEnv::s3Host());
$fail = 0;
$total = 0;

function aws(string $credFile, string $args): array
{
    $cmd = sprintf('docker run --rm --network host --env-file %s %s --endpoint-url %s %s 2>&1',
        escapeshellarg($credFile), AWS_IMAGE, S3, $args);
    exec($cmd, $out, $rc);
    return [$rc, implode("\n", $out)];
}

/** By default, only AccessDenied counts as a refusal: another failure reason must not mask a wrongly granted right. */
function check(string $combo, string $what, bool $expectOk, array $res, string $refusal = 'AccessDenied'): void
{
    global $fail, $total;
    $total++;
    [$rc, $out] = $res;
    $refused = $rc !== 0 && preg_match('/' . $refusal . '/', $out) === 1;
    $ok = $expectOk ? $rc === 0 : $refused;
    if (!$ok) {
        $fail++;
    }
    printf("%s  %s %s expected=%-7s got=%s\n", $ok ? 'OK    ' : 'FAIL  ', mb_str_pad($combo, 26), mb_str_pad($what, 38),
        $expectOk ? 'success' : 'refusal', $rc === 0 ? 'success' : (preg_match('/\(([A-Za-z]+)\)/', $out, $m) ? $m[1] : 'error'));
    if (!$ok && $rc !== 0) {
        echo '        ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $out)), 0, 220) . "\n";
    }
}

function note(bool $ok, string $msg): void
{
    global $fail, $total;
    $total++;
    if (!$ok) {
        $fail++;
    }
    echo ($ok ? 'OK      ' : 'FAIL    ') . $msg . "\n";
}

/** Runs an aws-cli command and checks it is accepted or refused (AccessDenied only, unless $refusal says otherwise). */
function ck(string $combo, string $cred, string $what, bool $expectOk, string $args, string $refusal = 'AccessDenied'): array
{
    $res = aws($cred, $args);
    check($combo, $what, $expectOk, $res, $refusal);
    return $res;
}

/** Writes the S3 credentials of a key into an env file readable by the aws-cli container only through --env-file. */
function writeCred(string $file, string $ak, #[\SensitiveParameter] string $sk): void
{
    touch($file);
    chmod($file, 0600);
    file_put_contents($file, "AWS_ACCESS_KEY_ID=$ak\nAWS_SECRET_ACCESS_KEY=$sk\nAWS_DEFAULT_REGION=us-east-1\n");
}

const NS = ' xmlns="http://s3.amazonaws.com/doc/2006-03-01/"';

if (empty(LabEnv::secrets()['svc_password']) || !@fsockopen((string) parse_url(LabEnv::consoleUrl(), PHP_URL_HOST), (int) (parse_url(LabEnv::consoleUrl(), PHP_URL_PORT) ?: 80))) {
    fwrite(STDERR, "Lab not running: cd lab && docker compose up -d && python3 -I lab/bootstrap.py\n");
    exit(2);
}
$only = $argv[1] ?? '';
// MaxIOFS 1.12 reads x-amz-acl at bucket creation and asks s3:PutBucketAcl for it; earlier versions ignore it.
$lab112 = version_compare((string) preg_replace('/[^0-9.].*$/', '', LabEnv::adminClient()->serverVersion()), '1.12.0', '>=');
$aclAtCreation = version_compare((string) preg_replace('/[^0-9.].*$/', '', LabEnv::adminClient()->serverVersion()), '1.12.0', '>=');
$c = new Config(prefix: 'hbtest');
$m = LabEnv::manager($c);
$admin = LabEnv::adminClient();
$tmpDir = dirname(__DIR__) . '/.matrix-tmp';
@mkdir($tmpDir, 0700, true);
$tmp = $tmpDir . '/hbmx-cred-' . bin2hex(random_bytes(4));
$wideRole = 'hbtest-labwide';
$until = static fn (): string => gmdate('Y-m-d\TH:i:s\Z', time() + 86000);   // GOVERNANCE, less than a day
$json = static fn (array $a): string => escapeshellarg((string) json_encode($a, JSON_UNESCAPED_SLASHES));
$cors = $json(['CORSRules' => [['AllowedMethods' => ['GET'], 'AllowedOrigins' => ['*']]]]);
$lifecycle = $json(['Rules' => [['ID' => 'lab-expire', 'Status' => 'Enabled', 'Filter' => ['Prefix' => 'tmp/'],
    'Expiration' => ['Days' => 1]]]]);
// Rule of the customer-facing lifecycle article, N = 1: current versions expire after N days, previous versions one day
// later; orphan delete markers are cleaned up by a separate rule.
$kbLifecycle = $json(['Rules' => [
    ['ID' => 'expire-current', 'Status' => 'Enabled', 'Filter' => ['Prefix' => ''], 'Expiration' => ['Days' => 1],
        'NoncurrentVersionExpiration' => ['NoncurrentDays' => 1]],
    ['ID' => 'clean-delete-markers', 'Status' => 'Enabled', 'Filter' => ['Prefix' => ''],
        'Expiration' => ['ExpiredObjectDeleteMarker' => true]]]]);
$policy = static fn (string $b): string => $json(['Version' => '2012-10-17', 'Statement' => [[
    'Effect' => 'Allow', 'Principal' => '*', 'Action' => 's3:GetObject', 'Resource' => "arn:aws:s3:::$b/*"]]]);
$lockConf = $json(['ObjectLockEnabled' => 'Enabled', 'Rule' => ['DefaultRetention' => ['Mode' => 'GOVERNANCE', 'Days' => 1]]]);
$website = $json(['IndexDocument' => ['Suffix' => 'index.html']]);
$logging = $json(['LoggingEnabled' => ['TargetBucket' => 'another-tenant-bucket', 'TargetPrefix' => 'logs/']]);
$replication = static fn (string $b): string => $json(['Role' => 'arn:aws:iam::000000000000:role/none', 'Rules' => [[
    'Status' => 'Enabled', 'Priority' => 1, 'Filter' => new stdClass(), 'DeleteMarkerReplication' => ['Status' => 'Disabled'],
    'Destination' => ['Bucket' => "arn:aws:s3:::$b-dst"]]]]);
$pab = $json(['BlockPublicAcls' => false, 'IgnorePublicAcls' => false, 'BlockPublicPolicy' => false, 'RestrictPublicBuckets' => false]);
$encryption = $json(['Rules' => [['ApplyServerSideEncryptionByDefault' => ['SSEAlgorithm' => 'AES256']]]]);
$notification = $json(['TopicConfigurations' => [['Id' => 'lab', 'TopicArn' => 'https://hooks.example.org/lab',
    'Events' => ['s3:ObjectCreated:*']]]]);
$tagging = $json(['TagSet' => [['Key' => 'lab', 'Value' => '1']]]);

try {
    // ------------------------------------------------------------------ console profile
    foreach ($only === '' || $only === 'console' ? ['0', 'GOVERNANCE:1'] : [] as $lock) {
        $combo = "console lock=$lock";
        $sid = LabEnv::uniqueServiceId();
        $s = DesiredState::fromOptions(['storage' => '1', 'buckets' => '6', 'keys' => '1', 'objectlock' => $lock], $c);
        [$b, $cb, $ol] = ["hbtest-$sid-1", "hbtest-$sid-c", "hbtest-$sid-l"];
        $wide = false;
        try {
            $pw = Names::consolePassword();
            $r = $m->provision($sid, $s, $b, $pw);
            $client = LabEnv::console($r['user'], $pw);
            $k = $client->request('POST', '/users/' . rawurlencode((string) LabEnv::userId($r['user'])) . '/access-keys');
            $ak = (string) ($k['accessKey'] ?? '');
            $sk = (string) ($k['secretKey'] ?? '');
            note($ak !== '' && $sk !== '', "$combo  S3 key created by the customer in the console");
            writeCred($tmp, $ak, $sk);

            // Objects and own buckets.
            $put = ck($combo, $tmp, 'put-object', true, "s3api put-object --bucket $b --key a.txt --body /etc/hostname");
            ck($combo, $tmp, 'get-object', true, "s3api get-object --bucket $b --key a.txt /tmp/a.txt");
            ck($combo, $tmp, 'list-objects-v2', true, "s3api list-objects-v2 --bucket $b");
            ck($combo, $tmp, 'create-bucket (own)', true, "s3api create-bucket --bucket $cb");

            // Configuration, on the managed bucket and on the customer's own bucket.
            foreach (['managed' => $b, 'own' => $cb] as $who => $bk) {
                ck($combo, $tmp, "put-bucket-cors ($who)", true, "s3api put-bucket-cors --bucket $bk --cors-configuration $cors");
                ck($combo, $tmp, "get-bucket-cors ($who)", true, "s3api get-bucket-cors --bucket $bk");
                ck($combo, $tmp, "delete-bucket-cors ($who)", true, "s3api delete-bucket-cors --bucket $bk");
                ck($combo, $tmp, "put-bucket-lifecycle ($who)", true,
                    "s3api put-bucket-lifecycle-configuration --bucket $bk --lifecycle-configuration $lifecycle");
                ck($combo, $tmp, "get-bucket-lifecycle ($who)", true, "s3api get-bucket-lifecycle-configuration --bucket $bk");
                ck($combo, $tmp, "delete-bucket-lifecycle ($who)", true, "s3api delete-bucket-lifecycle --bucket $bk");
                ck($combo, $tmp, "put-bucket-tagging ($who)", true, "s3api put-bucket-tagging --bucket $bk --tagging $tagging");
                ck($combo, $tmp, "get-bucket-tagging ($who)", true, "s3api get-bucket-tagging --bucket $bk");
                ck($combo, $tmp, "delete-bucket-tagging ($who)", true, "s3api delete-bucket-tagging --bucket $bk");
                ck($combo, $tmp, "put-bucket-encryption ($who)", true,
                    "s3api put-bucket-encryption --bucket $bk --server-side-encryption-configuration $encryption");
                ck($combo, $tmp, "get-bucket-encryption ($who)", true, "s3api get-bucket-encryption --bucket $bk");
                ck($combo, $tmp, "get-bucket-notification ($who)", true, "s3api get-bucket-notification-configuration --bucket $bk");
                // The endpoint is validated statically (scheme, loopback/private literals); nothing is called.
                ck($combo, $tmp, "put-bucket-notification ($who)", true,
                    "s3api put-bucket-notification-configuration --bucket $bk --notification-configuration $notification");
                ck($combo, $tmp, "clear-bucket-notification ($who)", true,
                    "s3api put-bucket-notification-configuration --bucket $bk --notification-configuration '{}'");
                ck($combo, $tmp, "put-bucket-versioning Enabled ($who)", true,
                    "s3api put-bucket-versioning --bucket $bk --versioning-configuration Status=Enabled");
            }
            // Object Lock turned on for an existing versioned bucket: the console role holds the right; MaxIOFS 1.12 and
            // later allow it, earlier versions only at bucket creation.
            $xb = "hbtest-$sid-x";
            ck($combo, $tmp, 'create-bucket (own, for Object Lock later)', true, "s3api create-bucket --bucket $xb");
            ck($combo, $tmp, 'put-bucket-versioning Enabled (later Object Lock)', true,
                "s3api put-bucket-versioning --bucket $xb --versioning-configuration Status=Enabled");
            ck($combo, $tmp, 'put-object-lock-configuration on an existing bucket', $lab112,
                "s3api put-object-lock-configuration --bucket $xb --object-lock-configuration $lockConf", 'InvalidBucketState');
            // A canned ACL at creation, even private, asks s3:PutBucketAcl on MaxIOFS 1.12.
            ck($combo, $tmp, 'create-bucket with x-amz-acl private', !$aclAtCreation,
                "s3api create-bucket --bucket hbtest-$sid-a --acl private");
            ck($combo, $tmp, 'put-bucket-versioning Suspended (own)', true,
                "s3api put-bucket-versioning --bucket $cb --versioning-configuration Status=Suspended");
            ck($combo, $tmp, 'put-object-tagging', true, "s3api put-object-tagging --bucket $b --key a.txt --tagging $tagging");
            ck($combo, $tmp, 'get-object-tagging', true, "s3api get-object-tagging --bucket $b --key a.txt");
            ck($combo, $tmp, 'delete-object-tagging', true, "s3api delete-object-tagging --bucket $b --key a.txt");

            // Refused: everything that can open a bucket to the public or leave the platform.
            ck($combo, $tmp, 'put-object (own bucket)', true, "s3api put-object --bucket $cb --key a.txt --body /etc/hostname");
            foreach (['managed' => $b, 'own' => $cb] as $who => $bk) {
                ck($combo, $tmp, "put-bucket-policy ($who)", false, "s3api put-bucket-policy --bucket $bk --policy " . $policy($bk));
                ck($combo, $tmp, "put-bucket-acl ($who)", false, "s3api put-bucket-acl --bucket $bk --acl public-read");
                ck($combo, $tmp, "put-object-acl ($who)", false, "s3api put-object-acl --bucket $bk --key a.txt --acl public-read");
                ck($combo, $tmp, "put-bucket-website ($who)", false,
                    "s3api put-bucket-website --bucket $bk --website-configuration $website");
                ck($combo, $tmp, "put-bucket-logging ($who)", false,
                    "s3api put-bucket-logging --bucket $bk --bucket-logging-status $logging");
                ck($combo, $tmp, "put-bucket-replication ($who)", false,
                    "s3api put-bucket-replication --bucket $bk --replication-configuration " . $replication($bk));
                ck($combo, $tmp, "put-public-access-block ($who)", false,
                    "s3api put-public-access-block --bucket $bk --public-access-block-configuration $pab");
            }
            ck($combo, $tmp, 'delete-bucket-policy (managed)', false, "s3api delete-bucket-policy --bucket $b");

            // Own Object Lock bucket (GOVERNANCE, one day), retention, Legal Hold, bypass. The default retention is set after
            // the explicit retention: shortening a GOVERNANCE retention in force needs the bypass.
            ck($combo, $tmp, 'create-bucket Object Lock (own)', true,
                "s3api create-bucket --bucket $ol --object-lock-enabled-for-bucket");
            $o = ck($combo, $tmp, 'put-object (Object Lock bucket)', true, "s3api put-object --bucket $ol --key r.txt --body /etc/hostname");
            $vid = (string) (json_decode($o[1], true)['VersionId'] ?? '');
            ck($combo, $tmp, 'put-object-retention GOVERNANCE', true, "s3api put-object-retention --bucket $ol --key r.txt"
                . ' --retention Mode=GOVERNANCE,RetainUntilDate=' . $until());
            ck($combo, $tmp, 'get-object-retention', true, "s3api get-object-retention --bucket $ol --key r.txt");
            ck($combo, $tmp, 'put-object-legal-hold ON', true, "s3api put-object-legal-hold --bucket $ol --key r.txt --legal-hold Status=ON");
            ck($combo, $tmp, 'get-object-legal-hold', true, "s3api get-object-legal-hold --bucket $ol --key r.txt");
            ck($combo, $tmp, 'put-object-legal-hold OFF', true, "s3api put-object-legal-hold --bucket $ol --key r.txt --legal-hold Status=OFF");
            ck($combo, $tmp, 'put-object-lock-configuration GOVERNANCE 1d', true,
                "s3api put-object-lock-configuration --bucket $ol --object-lock-configuration $lockConf");
            ck($combo, $tmp, 'get-object-lock-configuration', true, "s3api get-object-lock-configuration --bucket $ol");
            ck($combo, $tmp, 'delete version without bypass', false, "s3api delete-object --bucket $ol --key r.txt --version-id $vid",
                'AccessDenied|ObjectLocked|locked|retention');
            if ($vid === '') {
                note(false, "$combo  bypass: VersionId missing from the put-object response");
            } else {
                [$st] = LabEnv::s3($ak, $sk, 'DELETE', "/$ol/r.txt", ['versionId' => $vid],
                    ['x-amz-bypass-governance-retention' => 'true']);
                note($st === 204, "$combo  delete with GOVERNANCE bypass on own object: HTTP $st (expected 204)");
            }
            // TenantAdmin ceiling: a role wider than the customer's.
            $admin->request('POST', '/iam/roles', ['name' => $wideRole, 'description' => 'LAB test role, removed after the run',
                'permissions' => json_encode(['Version' => '2012-10-17', 'Statement' => [['Effect' => 'Allow',
                    'Action' => ['s3:PutBucketPolicy', 's3:GetObject'], 'Resource' => '*']]])]);
            $wide = true;
            foreach ([$wideRole, 'admin', 'tenant-admin'] as $role) {
                $u2 = "hbtest-$sid-x";
                try {
                    $client->request('POST', '/users', ['username' => $u2, 'password' => Names::consolePassword(),
                        'email' => "$u2@lab.invalid", 'roles' => [$role]]);
                    note(false, "$combo  customer creates a user with role $role: accepted");
                    try {
                        $admin->request('DELETE', '/users/' . rawurlencode((string) LabEnv::userId($u2)));
                    } catch (\Throwable) {
                    }
                } catch (MaxiofsError $e) {
                    note($e->httpStatus === 403, "$combo  customer creates a user with role $role: HTTP {$e->httpStatus}");
                }
            }
            try {
                $client->request('POST', '/iam/roles', ['name' => 'hbtest-evil', 'permissions' => '{}']);
                note(false, "$combo  customer creates a role: accepted");
                $admin->request('DELETE', '/iam/roles/hbtest-evil');
            } catch (MaxiofsError $e) {
                note($e->httpStatus === 403, "$combo  customer creates a role: HTTP {$e->httpStatus}");
            }

            // The own bucket is versioned: remove every version and delete marker before deleting it.
            $vs = aws($tmp, "s3api list-object-versions --bucket $cb --output json");
            $all = json_decode($vs[1], true) ?: [];
            foreach (array_merge($all['Versions'] ?? [], $all['DeleteMarkers'] ?? []) as $v) {
                ck($combo, $tmp, 'delete-object version (own)', true,
                    "s3api delete-object --bucket $cb --key {$v['Key']} --version-id {$v['VersionId']}");
            }
            ck($combo, $tmp, 'delete-bucket (own)', true, "s3api delete-bucket --bucket $cb");
            ck($combo, $tmp, 'delete-bucket (own Object Lock)', true, "s3api delete-bucket --bucket $ol");
        } catch (\Throwable $e) {
            $fail++;
            echo "FAIL    $combo  exception: " . get_class($e) . ': ' . $e->getMessage() . "\n";
        } finally {
            @unlink($tmp);
            try {
                $t = $m->terminate($sid);
                note($t['deleted'] && $m->findTenant($sid) === null, "$combo  terminate: {$t['report']}");
            } catch (\Throwable $e) {
                note(false, "$combo  terminate: exception " . $e->getMessage());
            }
            if ($wide) {
                try {
                    $admin->request('DELETE', '/iam/roles/' . $wideRole);
                } catch (\Throwable) {
                }
            }
        }
    }

    // ------------------------------------------------------------------ credentials profiles
    $keyServices = [];
    if ($only === '' || $only === 'archive') {
        $keyServices['archive'] = ['GOVERNANCE:1', 'S3 Archive'];
    }
    if ($only === '' || $only === 'app') {
        $keyServices['app'] = ['APP', 'Backup Veeam'];
    }
    foreach ($keyServices as $kind => [$lock, $suffix]) {
        $combo = "credentials-$kind";
        $archive = $kind === 'archive';
        $sid = LabEnv::uniqueServiceId();
        $km = new ServiceManager($admin, $c, new NullLogger(), null, 60,
            ClientProfile::fromHostbill(['companyname' => 'Labo Test', 'email' => 'labo@lab.invalid'],
                ['id' => $sid, 'client_id' => LabEnv::CLIENT_ID], '', $suffix));
        $s = DesiredState::fromOptions(['storage' => '1', 'objectlock' => $lock, 'profile' => 'credentials'], $c);
        $b = "hbtest-$sid-1";
        $token = '';
        try {
            // Archive (retention) has a console: the password kept by the module (option2) is given at creation.
            $pw = Names::consolePassword();
            $r = $km->provision($sid, $s, $b, $archive ? $pw : '');
            $key = $km->ensureKey($sid, null, false);
            note(is_array($key), "$combo  S3 key created by the module");
            if ($archive) {
                try {
                    $token = LabEnv::consoleToken($r['user'], $pw);
                    note($token !== '', "$combo  console login accepted with the module password");
                } catch (\Throwable $e) {
                    $token = '';
                    note(false, "$combo  console login accepted with the module password: " . $e->getMessage());
                }
            } else {
                $km->changePassword($sid, $pw);
                $refusal = LabEnv::loginRefusal($r['user'], $pw);
                note($refusal === MaxiofsError::ACCESS_DENIED, "$combo  console login refused: " . ($refusal ?? 'accepted'));
            }
            writeCred($tmp, $key['accessKey'], $key['secretKey']);

            $put = ck($combo, $tmp, 'put-object', true, "s3api put-object --bucket $b --key a.txt --body /etc/hostname");
            $vid = (string) (json_decode($put[1], true)['VersionId'] ?? '');
            ck($combo, $tmp, 'get-object', true, "s3api get-object --bucket $b --key a.txt /tmp/a.txt");
            ck($combo, $tmp, 'list-objects-v2', true, "s3api list-objects-v2 --bucket $b");
            ck($combo, $tmp, 'create-bucket', false, "s3api create-bucket --bucket hbtest-$sid-n");
            ck($combo, $tmp, 'delete-bucket (managed)', false, "s3api delete-bucket --bucket $b");
            ck($combo, $tmp, 'put-object-lock-configuration', false,
                "s3api put-object-lock-configuration --bucket $b --object-lock-configuration $lockConf");
            ck($combo, $tmp, 'put-bucket-policy', false, "s3api put-bucket-policy --bucket $b --policy " . $policy($b));

            // Lifecycle: archive only.
            ck($combo, $tmp, 'put-bucket-lifecycle', $archive,
                "s3api put-bucket-lifecycle-configuration --bucket $b --lifecycle-configuration " . ($archive ? $kbLifecycle : $lifecycle));
            if ($archive) {
                ck($combo, $tmp, 'get-bucket-lifecycle', true, "s3api get-bucket-lifecycle-configuration --bucket $b");
                ck($combo, $tmp, 'delete-bucket-lifecycle', true, "s3api delete-bucket-lifecycle --bucket $b");
            }

            if ($archive) {
                ck($combo, $tmp, 'put-object-retention', false, "s3api put-object-retention --bucket $b --key a.txt"
                    . ' --retention Mode=GOVERNANCE,RetainUntilDate=' . $until());
            } else {
                ck($combo, $tmp, 'put-object-retention GOVERNANCE', true, "s3api put-object-retention --bucket $b --key a.txt"
                    . ' --retention Mode=GOVERNANCE,RetainUntilDate=' . $until());
            }
            ck($combo, $tmp, 'put-object-legal-hold ON', true, "s3api put-object-legal-hold --bucket $b --key a.txt --legal-hold Status=ON");
            ck($combo, $tmp, 'get-object-legal-hold', true, "s3api get-object-legal-hold --bucket $b --key a.txt");
            if ($archive) {
                // The version also carries the bucket default retention: the refusal text tells which protection applies.
                ck($combo, $tmp, 'delete held version: legal hold', false,
                    "s3api delete-object --bucket $b --key a.txt --version-id $vid", 'under legal hold');
            }
            ck($combo, $tmp, 'put-object-legal-hold OFF', true, "s3api put-object-legal-hold --bucket $b --key a.txt --legal-hold Status=OFF");
            if ($archive) {
                ck($combo, $tmp, 'delete version, hold OFF: retention', false,
                    "s3api delete-object --bucket $b --key a.txt --version-id $vid", 'protected by GOVERNANCE');
            }
            // Object Lock headers on a write: s3:PutObjectRetention for a mode / date, s3:PutObjectLegalHold for a hold.
            ck($combo, $tmp, 'put-object + lock GOVERNANCE', !$archive, "s3api put-object --bucket $b --key g.txt"
                . ' --body /etc/hostname --object-lock-mode GOVERNANCE --object-lock-retain-until-date ' . $until());
            ck($combo, $tmp, 'put-object + legal-hold ON', true, "s3api put-object --bucket $b --key lh.txt --body /etc/hostname"
                . ' --object-lock-legal-hold-status ON');
            if ($vid === '') {
                note(false, "$combo  bypass: VersionId missing from the put-object response");
            } else {
                [$st, $body] = LabEnv::s3($key['accessKey'], $key['secretKey'], 'DELETE', "/$b/a.txt", ['versionId' => $vid],
                    ['x-amz-bypass-governance-retention' => 'true']);
                note($st === 403 && str_contains(LabEnv::s3Error($body), 'permission to bypass governance'),
                    "$combo  GOVERNANCE bypass refused: $st " . LabEnv::s3Error($body));
            }
            if ($archive && $token !== '') {
                // Console API as the customer (JWT): allowed = 200/204, refused = 403.
                $con = static fn (string $method, string $path, ?string $raw = null, string $ct = 'application/json'): array =>
                    LabEnv::consoleCall($token, $method, $path, $raw, $ct);
                // $text: substring the 403 body must contain (the body itself is never printed).
                $cc = static function (string $what, bool $ok, array $res, string $text = '') use ($combo): void {
                    $good = $ok ? in_array($res[0], [200, 204], true)
                        : $res[0] === 403 && ($text === '' || str_contains($res[1], $text));
                    note($good, sprintf('%s  console %s: HTTP %d (expected %s%s)', $combo, $what, $res[0], $ok ? '2xx' : '403',
                        !$ok && $text !== '' ? ' + refusal text' : ''));
                };
                $enc = rawurlencode((string) LabEnv::userId($r['user']));
                $list = $con('GET', '/buckets');
                $names = array_column((array) (json_decode($list[1], true)['data'] ?? []), 'name');
                $cc('list buckets', true, $list);
                note(in_array($b, $names, true), "$combo  console: managed bucket listed");
                $cc('upload', true, $con('PUT', "/buckets/$b/objects/c.txt", 'console upload', 'text/plain'));
                $cc('download', true, $con('GET', "/buckets/$b/objects/c.txt"));
                $cc('list versions (bucket)', true, $con('GET', "/buckets/$b/versions"));
                $ov = $con('GET', "/buckets/$b/objects/c.txt/versions");
                $cc('list versions (object)', true, $ov);
                $ovd = json_decode($ov[1], true)['data'] ?? [];
                $cvid = '';
                foreach ((array) ($ovd['versions'] ?? $ovd) as $v) {
                    $cvid = (string) ($v['versionId'] ?? $v['version_id'] ?? '');
                    if ($cvid !== '') {
                        break;
                    }
                }
                $cc('legal hold ON', true, $con('PUT', "/buckets/$b/objects/c.txt/legal-hold", '{"status":"ON"}'));
                $cc('legal hold get', true, $con('GET', "/buckets/$b/objects/c.txt/legal-hold"));
                if ($cvid === '') {
                    note(false, "$combo  console: VersionId missing from the versions list");
                } else {
                    $cc('delete held version', false, $con('DELETE', "/buckets/$b/objects/c.txt?versionId=" . rawurlencode($cvid)),
                        'under legal hold');
                    $cc('legal hold OFF', true, $con('PUT', "/buckets/$b/objects/c.txt/legal-hold", '{"status":"OFF"}'));
                    $cc('delete version with bypass', false, $con('DELETE',
                        "/buckets/$b/objects/c.txt?versionId=" . rawurlencode($cvid) . '&bypassGovernanceRetention=true'), 'protected by GOVERNANCE');
                    $cc('legal hold ON (before terminate)', true, $con('PUT', "/buckets/$b/objects/c.txt/legal-hold", '{"status":"ON"}'));
                }
                $lc = '<LifecycleConfiguration><Rule><ID>r1</ID><Status>Enabled</Status><Filter><Prefix></Prefix></Filter>'
                    . '<Expiration><Days>400</Days></Expiration></Rule></LifecycleConfiguration>';
                $cc('lifecycle put', true, $con('PUT', "/buckets/$b/lifecycle", $lc, 'application/xml'));
                $cc('lifecycle get', true, $con('GET', "/buckets/$b/lifecycle"));
                $cc('lifecycle delete', true, $con('DELETE', "/buckets/$b/lifecycle"));
                $cc('create bucket', false, $con('POST', '/buckets', (string) json_encode(['name' => "hbtest-$sid-n"])));
                $cc('delete bucket', false, $con('DELETE', "/buckets/$b"));
                $cc('object lock config', false, $con('PUT', "/buckets/$b/object-lock", '{"enabled":true,"mode":"GOVERNANCE","days":1}'));
                $cc('versioning', false, $con('PUT', "/buckets/$b/versioning", '{"status":"Suspended"}'));
                $cc('bucket policy', false, $con('PUT', "/buckets/$b/policy", '{"Version":"2012-10-17","Statement":[]}'));
                $cc('create user', false, $con('POST', '/users', (string) json_encode(['username' => $r['user'] . 'z',
                    'password' => Names::consolePassword(), 'email' => 'z@lab.invalid', 'roles' => ['hbtest-credentials-archive']])));
                $cc('create access key', false, $con('POST', "/users/$enc/access-keys"), 'manage API keys');
            }
            // Leave the Legal Hold ON before terminate (archive: MaxIOFS refuses the deletion) / the retention in place (app).
            if ($archive) {
                ck($combo, $tmp, 'put-object-legal-hold ON (before terminate)', true,
                    "s3api put-object-legal-hold --bucket $b --key a.txt --legal-hold Status=ON");
            }
        } catch (\Throwable $e) {
            $fail++;
            echo "FAIL    $combo  exception: " . get_class($e) . ': ' . $e->getMessage() . "\n";
        } finally {
            try {
                $t = $km->terminate($sid);
                if (!$t['deleted']) {
                    // MaxIOFS keeps a tenant while a legal hold remains: reactivate, lift every hold, terminate again.
                    note(str_starts_with($t['report'], 'Nothing was deleted and the tenant is suspended'),
                        "$combo  terminate refused while a legal hold is active: {$t['report']}");
                    $km->unsuspend($sid, []);
                    LabEnv::waitStatus(static fn (): int => aws($tmp, "s3api list-objects-v2 --bucket $b")[0] === 0 ? 200 : 0, 200);
                    $versions = json_decode(aws($tmp, "s3api list-object-versions --bucket $b --output json")[1], true) ?: [];
                    $lifted = true;
                    foreach ($versions['Versions'] ?? [] as $v) {
                        $lifted = aws($tmp, "s3api put-object-legal-hold --bucket $b --key {$v['Key']} --version-id {$v['VersionId']}"
                            . ' --legal-hold Status=OFF')[0] === 0 && $lifted;
                    }
                    note($lifted, "$combo  legal holds lifted on every version after reactivation");
                    $t = $km->terminate($sid);
                } elseif ($archive) {
                    note(false, "$combo  terminate with a legal hold active was not refused");
                }
                note($t['deleted'] && $km->findTenant($sid) === null, "$combo  terminate: {$t['report']}");
            } catch (\Throwable $e) {
                note(false, "$combo  terminate: exception " . $e->getMessage());
            }
            @unlink($tmp);
        }
    }
} finally {
    @unlink($tmp);
    @rmdir($tmpDir);
}
printf("\n%d checks, %d failure(s)\n", $total, $fail);
exit($fail > 0 ? 1 : 0);
