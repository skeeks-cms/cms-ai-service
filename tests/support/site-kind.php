<?php
/**
 * A kind of targets for the checks: sites from a list, keys from the test double of the platform (skeeks-ai-runner
 * tests/fake-site.mjs, POST /__platform) or, without its address, made right here. Never a real site.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\TargetClosed;
use skeeks\cms\ai\service\TargetKind;

final class TestSiteTarget extends TargetKind
{
    public string $title = 'Быстрый сайт';
    /** number => [code, name, url, address, users, state, status, reason] */
    public static array $sites = [];
    /** A JSON file with the same list, read anew each time: for the containers of a stand. */
    public ?string $file = null;
    public ?string $platform = null;
    public string $secret = '';
    /** What the next calls do without a platform: 'ok', 'silent' (an exception, no key), 'late' (the key is made, the answer lost), 'closed'. */
    public static string $issue = 'ok';
    public static string $revoke = 'ok';
    /** ref => [site, key, until]; refs of the calls in their order. */
    public static array $keys = [];
    public static array $calls = [];
    /** Runs in the middle of issue(), before the answer. @var callable|null */
    public static $during = null;

    private function site(int $id): ?array
    {
        $sites = $this->file !== null ? (json_decode((string)file_get_contents($this->file), true) ?: []) : self::$sites;
        return $sites[$id] ?? null;
    }

    public function describe(int $id, int $user): ?array
    {
        $site = $this->site($id);
        if (!$site || !in_array($user, $site['users'], true)) {
            return null;
        }
        if (($site['state'] ?? '') === 'broken') {
            throw new RuntimeException('the table of sites is not there');
        }
        return ['name' => $site['name'], 'url' => $site['url'], 'address' => $site['address'], 'card' => $site['card'] ?? null,
            'state' => $site['state'] ?? self::READY, 'status' => $site['status'] ?? 'Работает', 'reason' => $site['reason'] ?? null];
    }

    public function issue(int $id, int $seconds, string $ref): array
    {
        self::$calls[] = ['issue', $id, $ref, $seconds];
        if ($this->platform !== null) {
            $answer = $this->ask(['op' => 'issue', 'site' => $this->site($id)['code'], 'ref' => $ref, 'seconds' => $seconds]);
            if (isset($answer['closed'])) {
                throw new TargetClosed($answer['closed']);
            }
            return $answer;
        }
        if (self::$issue === 'closed') {
            throw new TargetClosed('Сайт отключён за неуплату.');
        }
        self::$during && (self::$during)();
        if (self::$issue !== 'silent') {
            self::$keys[$ref] = [$id, $key = 'key' . bin2hex(random_bytes(20)), time() + $seconds];
        }
        if (self::$issue !== 'ok') {
            throw new RuntimeException('the platform did not answer; Bearer ' . ($key ?? 'none'));
        }
        return ['key' => $key, 'expires_at' => time() + $seconds];
    }

    /** What the kind says of an action in the mode «Подтверждать за меня»; null — no list, as every kind without one. @var callable|null */
    public static $judge = null;

    public function judge(array $action, array $context): array
    {
        return self::$judge ? (self::$judge)($action, $context) : parent::judge($action, $context);
    }

    public function revoke(int $id, string $ref): void
    {
        self::$calls[] = ['revoke', $id, $ref];
        if ($this->platform !== null) {
            $this->ask(['op' => 'revoke', 'site' => $this->site($id)['code'] ?? '', 'ref' => $ref]);
            return;
        }
        if (self::$revoke !== 'ok') {
            throw new RuntimeException('the platform did not answer');
        }
        unset(self::$keys[$ref]);
    }

    private function ask(array $data): array
    {
        $curl = curl_init($this->platform . '/__platform');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($data + ['secret' => $this->secret]), CURLOPT_TIMEOUT => 4]);
        $text = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($text === false || $status !== 200) {
            throw new RuntimeException('the platform did not answer (' . $status . ')');
        }
        return json_decode($text, true) ?: [];
    }
}
