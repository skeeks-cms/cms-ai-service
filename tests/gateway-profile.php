<?php
declare(strict_types=1);

namespace {
    final class Yii
    {
        public static $app;
        public static function getAlias($alias, $throw) { return $alias; }
    }
}

namespace skeeks\cms\ai\service {
    use Yii;
    final class Servers
    {
        public static function ofRun(array $run): string { return 'node'; }
    }
    require __DIR__ . '/../src/Space.php';
    require __DIR__ . '/../src/Gateway.php';

    $path = tempnam(sys_get_temp_dir(), 'skai-');
    try {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export_to_file($key, $path);
        Yii::$app = (object)['params' => ['cmsAi' => ['gateway' => ['signKeyFile' => $path,
            'subscriptions' => ['studio' => [7 => ['codex' => 'studio-a']], 55 => [8 => ['codex' => 'own-b']]]]]]];
        foreach ([[7, null, 'studio-a'], [8, 55, 'own-b'], [7, 55, null], [8, null, null], [8, 56, null]] as [$owner, $service, $expected]) {
            $run = ['id' => 1, 'engine' => 'codex', 'created_by' => $owner, 'space_deal_id' => $service, 'chat_id' => 9];
            [$body, $signature] = explode('.', Gateway::pass($run, time() + 10));
            $decode = static fn($value) => base64_decode(strtr($value, '-_', '+/'));
            $claims = json_decode($decode($body), true);
            if (($claims['profile'] ?? null) !== $expected || $claims['service'] !== $service
                || openssl_verify($body, $decode($signature), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256) !== 1) {
                throw new \RuntimeException('Incorrect signed profile');
            }
        }
        echo "OK: signed subscriber profiles\n";
    } finally {
        unlink($path);
    }
}
