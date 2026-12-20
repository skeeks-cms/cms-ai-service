<?php
/**
 * Which executor addresses may receive the bridge key (AiAccess::executorTransportProblem): HTTPS anywhere, plain
 * http only to this machine, Docker's host and private networks. Pure PHP, no application and no network:
 *
 *   php tests/executor-transport.php
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/AiAccess.php';

use skeeks\cms\ai\service\AiAccess;

$checks = 0;
$failures = [];
$cases = [
    // [url, allowed]
    ['https://ai.edge.example.com:18765', true],
    ['https://203.0.113.10:18765', true],
    ['http://127.0.0.1:18764', true],
    ['http://localhost:18764', true],
    ['http://host.docker.internal:28764', true],
    ['http://[::1]:18764', true],
    ['http://10.0.10.62:18764', true],
    ['http://192.168.1.5:18764/agent-turn', true],
    ['http://172.17.0.1:18764', true],
    ['http://203.0.113.10:18764', false],
    ['http://ai.edge.example.com:18764', false],
    ['HTTP://AI.EDGE.EXAMPLE.COM:18764', false],
    ['ftp://ai.edge.example.com', false],
    ['ai.edge.example.com:18765', false],
    ['https://', false],
];
foreach ($cases as [$url, $allowed]) {
    $checks++;
    $problem = AiAccess::executorTransportProblem($url);
    if (($problem === null) !== $allowed) {
        $failures[] = $url . ' — ожидалось ' . ($allowed ? 'можно' : 'нельзя') . ', получено ' . ($problem ?? 'можно');
    }
}
$checks++;
$text = (string)AiAccess::executorTransportProblem('http://203.0.113.10:18764');
if (!str_contains($text, 'https://') || !str_contains($text, '203.0.113.10')) {
    $failures[] = 'текст отказа называет адрес и https://';
}

if ($failures) {
    echo 'FAILED ' . count($failures) . ' of ' . $checks . ":\n  " . implode("\n  ", $failures) . "\n";
    exit(1);
}
echo 'OK: ' . $checks . " checks — executor transport (https anywhere, http only local and private)\n";
