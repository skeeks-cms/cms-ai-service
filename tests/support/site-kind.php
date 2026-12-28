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
            'state' => $site['state'] ?? self::READY, 'status' => $site['status'] ?? 'Работает', 'reason' => $site['reason'] ?? null] + array_intersect_key($site, ['development' => 1]);
    }

    /** Why a site does not answer when it is opened: number => a sentence; `asked` — how many times any was opened. */
    public static array $silent = [];
    public static int $asked = 0;

    /** Services of the sites: number => cms_deal. */
    public static array $services = [];

    public function links(int $id): array
    {
        return isset(self::$services[$id]) ? [['cms_deal', self::$services[$id]]] : [];
    }

    /** Sites the client has got; removals asked for: [site, employee, end]. */
    public static array $given = [];
    public static array $removed = [];

    public function given(int $id): void
    {
        self::$given[] = $id;
        unset(self::$sites[$id]['development']);
    }

    public function removal(int $id, int $user): ?array
    {
        $site = $this->site($id);
        return $site && in_array($user, $site['users'], true) ? ['what' => ['страницы и база', 'адрес сайта: ' . $site['name']], 'reason' => null] : null;
    }

    public function remove(int $id, int $user, int $end): void
    {
        self::$removed[] = [$id, $user, $end];
        unset(self::$sites[$id]);
    }

    public function open(int $id, bool $ask = false): array
    {
        $site = $this->site($id);
        if (!$site) {
            return ['url' => '', 'reason' => 'Сайт удалён.'];
        }
        self::$asked += (int)$ask;
        return ['url' => $site['url'], 'reason' => $site['reason'] ?? ($ask ? self::$silent[$id] ?? null : null)];
    }

    public function exists(int $id): bool
    {
        return $this->site($id) !== null;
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

    // ---------- new sites of clients (SiteOrders); `owner` of a site — ['company' => n] or ['user' => n], `site_code` — its code ----------

    /** Employees who may make sites. @var int[] */
    public static array $makers = [];
    /** Runs in make(): 'before' the site is there, 'after' it. @var array<string,callable> */
    public static array $break = [];

    public function makes(int $user): ?array
    {
        return in_array($user, self::$makers, true) ? ['domain' => 'sites.example.test'] : null;
    }

    public function codeFor(string $name): string
    {
        return 'site-' . substr(md5($name), 0, 6);
    }

    public function make(string $code, array $owner, int $user): int
    {
        if (!preg_match('/^[a-z0-9-]+$/D', $code) || in_array($code, array_column(self::$sites, 'site_code'), true)) {
            throw new RuntimeException('Адрес «' . $code . '» занят или написан неверно.');
        }
        isset(self::$break['before']) && (self::$break['before'])();
        $id = max(array_merge([700], array_keys(self::$sites))) + 1;
        self::$sites[$id] = ['name' => $code . '.sites.example.test', 'url' => 'https://' . $code . '.sites.example.test', 'address' => 'https://' . $code . '.sites.example.test', 'users' => [$user], 'owner' => $owner, 'site_code' => $code];
        isset(self::$break['after']) && (self::$break['after'])();
        return $id;
    }

    public function made(string $code, array $owner): ?int
    {
        foreach (self::$sites as $id => $site) {
            if (($site['site_code'] ?? null) === $code && array_diff_key($site['owner'], ['price' => 1]) === $owner) {
                return $id;
            }
        }
        return null;
    }

    public function forOwner(array $owner, int $user): array
    {
        return array_column(array_map(static fn(int $id, array $s): array => [$id, $s['name']], array_keys($own = array_filter(self::$sites, static fn(array $s): bool => array_diff_key($s['owner'] ?? [], ['price' => 1]) === $owner && in_array($user, $s['users'], true))), $own), 1, 0);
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
