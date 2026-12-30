<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;

/**
 * Requests of the service to its executor (skeeks-ai-runner) outside a run: file operations of working folders and
 * the store of attachments (README of the executor, «Файловые операции»). Every request carries the bridge key;
 * the employee's rights are checked by the caller before. The executor is addressed by project and chat only —
 * the service never sends nor learns a path of the machine.
 *
 * $server — which executor it is (Servers): whatever has files is asked only at the server of its project. Not given — the first one, the studio's: what belongs to no
 * project (limits of connections, talks with guests). With several servers a request for files without a server is a mistake of the code and is not sent.
 *
 * Tests replace the transport with `ExecutorClient::$transport = fn(string $method, string $path, array $headers,
 * ?string $body, ?string $sink, string $server): array` returning [status, headers (lower-case names), body].
 */
final class ExecutorClient
{
    /** @var callable|null */
    public static $transport = null;

    /** @return array{0:int,1:?array} HTTP status (0 — no answer) and the decoded JSON answer. */
    public static function json(string $method, string $path, ?array $body = null, array $headers = [], int $wait = 120, ?string $server = null): array
    {
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        [$status, , $text] = self::send($method, $path, $headers, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), null, null, $wait, $server);
        return [$status, is_string($text) ? (json_decode($text, true) ?: null) : null];
    }

    /** @return array{0:int,1:?array} an upload of bytes (PUT) and the decoded answer. */
    public static function put(string $path, string $bytes, array $headers = [], ?string $server = null): array
    {
        [$status, , $text] = self::send('PUT', $path, $headers + ['Content-Type' => 'application/octet-stream'], $bytes, null, null, 120, $server);
        return [$status, is_string($text) ? (json_decode($text, true) ?: null) : null];
    }

    /** The same of a local file, read as it goes: a large one is never in memory. @return array{0:int,1:?array} */
    public static function putFile(string $path, string $file, array $headers = [], ?string $server = null): array
    {
        [$status, , $text] = self::send('PUT', $path, $headers + ['Content-Type' => 'application/octet-stream'], null, null, $file, 120, $server);
        return [$status, is_string($text) ? (json_decode($text, true) ?: null) : null];
    }

    /**
     * A file or an archive: [status, headers, body] — the body is the bytes, or '' when $sink (a local file the
     * answer is written to) is given; a JSON error answer is returned as the body either way.
     *
     * @return array{0:int,1:array,2:string}
     */
    public static function fetch(string $path, ?string $sink = null, ?string $server = null): array
    {
        return self::send('GET', $path, [], null, $sink, null, 120, $server);
    }

    /** @return array{0:int,1:array,2:?string} */
    private static function send(string $method, string $path, array $headers, ?string $body, ?string $sink = null, ?string $source = null, int $wait = 120, ?string $server = null): array
    {
        if ($server === null && Servers::many() && preg_match('~^/(workspaces|store|spaces|trash)(/|\?|$)~', $path)) {
            throw new \LogicException('A request for files names the server they are on: ' . $path);
        }
        // Guest conversations have no project. Their provider can stay on a dedicated server.
        if ($server === null && preg_match('~^/talk(?:/|\?|$)~', $path)) {
            $server = Yii::$app->params['cmsAi']['talkServer'] ?? null;
        }
        $server ??= Servers::MAIN;
        if ($server === Servers::NOWHERE || Servers::base($server) === '' && $server !== Servers::MAIN) {
            return [0, [], null];
        }
        if ($method === 'POST' && in_array($path, ['/talk', '/talk/look'], true) && ($guest = Gateway::guestPass($server)) !== null) {
            $headers['X-Skeeks-AI-Pass'] = $guest;
        }
        $lines = ['X-Skeeks-AI-Bridge' => Servers::key($server)] + $headers;
        if (self::$transport !== null) {
            return (self::$transport)($method, $path, $lines, $source !== null ? (string)file_get_contents($source) : $body, $sink, $server);
        }
        $base = Servers::base($server);
        if ($base === '' || Servers::silent($server)) {
            return [0, [], null];
        }
        $curl = curl_init($base . $path);
        $received = [];
        $file = null;
        $options = [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $sink !== null ? 300 : $wait,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_RETURNTRANSFER => $sink === null,
            CURLOPT_HTTPHEADER => array_map(static fn($k, $v) => $k . ': ' . $v, array_keys($lines), $lines),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $received[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        $in = null;
        if ($source !== null) {
            $in = fopen($source, 'rb');
            $options += [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $in, CURLOPT_INFILESIZE => (int)filesize($source)];
        }
        if ($sink !== null) {
            $file = fopen($sink, 'wb');
            $options[CURLOPT_FILE] = $file;
        }
        curl_setopt_array($curl, $options);
        $text = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $failed = $text === false;
        $failed && !Servers::reached($curl) && Servers::failed($server);
        curl_close($curl);
        $in && fclose($in);
        if ($file) {
            fclose($file);
            // An error answer (JSON) went into the sink: give it back as the body.
            if ($status !== 200 && is_file($sink) && filesize($sink) < 65536) {
                $text = (string)file_get_contents($sink);
                @unlink($sink);
                return [$status, $received, $text];
            }
            return [$failed ? 0 : $status, $received, ''];
        }
        if ($failed) {
            Yii::warning('Executor request failed: ' . $method . ' ' . preg_replace('~\?.*$~', '', $path), __METHOD__);
            return [0, [], null];
        }
        return [$status, $received, (string)$text];
    }
}
