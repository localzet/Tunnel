<?php declare(strict_types=1);

/**
 * @package     Localzet Tunnel
 * @link        https://github.com/localzet/Tunnel
 *
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use localzet\Tunnel\Server;
use localzet\Server\Connection\TcpConnection;

class CapacityTestConnection extends TcpConnection
{
    public int $id = 1;
    public bool $json = true;
    public array $watchs = [];
    public bool $allowSend = true;
    public bool $closed = false;
    public array $sent = [];

    public function __construct() {}

    public function send(mixed $data, bool $raw = false): ?bool
    {
        if (!$this->allowSend) {
            return false;
        }

        $this->sent[] = $data;

        return true;
    }

    public function close(mixed $data = null, bool $raw = false): void
    {
        $this->closed = true;
    }

    public function __destruct() {}
}

function expectCapacity(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$server = new Server();
$queuesProperty = new ReflectionProperty(Server::class, 'queues');
$connection = new CapacityTestConnection();
$messageLimit = (new ReflectionClass(Server::class))->getReflectionConstant('MAX_MESSAGE_BYTES')->getValue();
$deepJson = str_repeat('[', 65) . '0' . str_repeat(']', 65);
$server->onMessage($connection, json_encode([
    'type' => 'enqueue', 'channels' => ['oversized'], 'data' => str_repeat('x', $messageLimit),
], JSON_THROW_ON_ERROR));
$server->onMessage(
    $connection,
    '{"type":"enqueue","channels":["too-deep-json"],"data":' . $deepJson . '}',
);
$deepSerializedValue = 'leaf';
for ($i = 0; $i < 65; $i++) {
    $deepSerializedValue = [$deepSerializedValue];
}
$server->onMessage($connection, serialize([
    'type' => 'enqueue', 'channels' => ['too-deep-serialized'], 'data' => $deepSerializedValue,
]));
$queues = $queuesProperty->getValue($server);
expectCapacity(
    !isset($queues['oversized'])
        && !isset($queues['too-deep-json'])
        && !isset($queues['too-deep-serialized']),
    'Oversized and excessively nested requests must be rejected before they can create queues.',
);

$connection = new CapacityTestConnection();
$connection->id = 1;

for ($i = 0; $i < 10_000; $i++) {
    $server->onMessage($connection, json_encode([
        'type' => 'enqueue',
        'channels' => ['jobs'],
        'data' => $i,
    ], JSON_THROW_ON_ERROR));
}

$queues = $queuesProperty->getValue($server);
$jobs = $queues['jobs'];
expectCapacity($jobs->pendingCount() === 10_000, 'The queue should accept exactly 10,000 pending messages; got ' . $jobs->pendingCount() . '.');
$server->onMessage($connection, json_encode([
    'type' => 'enqueue',
    'channels' => ['audit'],
    'data' => 'overflow',
], JSON_THROW_ON_ERROR));
$queues = $queuesProperty->getValue($server);
expectCapacity(!isset($queues['audit']), 'The process-wide limit must reject an enqueue on another channel.');

$byteLimit = (new ReflectionClass(Server::class))->getReflectionConstant('MAX_QUEUED_BYTES')->getValue();
$byteLimitServer = new Server();
$byteQueue = new localzet\Tunnel\Queue('byte-limit');
$byteQueue->enqueue('existing', $byteLimit - 1);
$queuesProperty->setValue($byteLimitServer, ['byte-limit' => $byteQueue]);
$byteLimitServer->onMessage($connection, json_encode([
    'type' => 'enqueue',
    'channels' => ['byte-limit'],
    'data' => 'overflow',
], JSON_THROW_ON_ERROR));
$queues = $queuesProperty->getValue($byteLimitServer);
expectCapacity($queues['byte-limit']->pendingCount() === 1, 'The process-wide byte limit must reject an enqueue that exceeds 32 MiB.');

$server->onMessage($connection, json_encode([
    'type' => 'watch',
    'channels' => ['jobs'],
], JSON_THROW_ON_ERROR));
for ($i = 0; $i < 10_000; $i++) {
    $server->onMessage($connection, json_encode(['type' => 'reserve'], JSON_THROW_ON_ERROR));
}
expectCapacity($jobs->pendingCount() === 0, 'Reserving should drain queued messages and release capacity.');
expectCapacity($jobs->pendingBytes() === 0, 'Dispatch must release queued bytes.');

$server->onMessage($connection, json_encode([
    'type' => 'unwatch',
    'channels' => ['jobs'],
], JSON_THROW_ON_ERROR));
$queues = $queuesProperty->getValue($server);
expectCapacity(!isset($queues['jobs']), 'An empty unwatched queue should be removed.');

$server->onMessage($connection, json_encode([
    'type' => 'enqueue',
    'channels' => ['audit'],
    'data' => 'after-removal',
], JSON_THROW_ON_ERROR));
$queues = $queuesProperty->getValue($server);
expectCapacity($queues['audit']->pendingCount() === 1, 'Removing a queue must release capacity for a later enqueue.');

$backpressureQueue = new localzet\Tunnel\Queue('backpressure');
$blockedConsumer = new CapacityTestConnection();
$blockedConsumer->id = 10;
$blockedConsumer->allowSend = false;
$backpressureQueue->addWatch($blockedConsumer);
$backpressureQueue->addConsumer($blockedConsumer);
$backpressureQueue->enqueue('retry-after-reconnect', 27);
expectCapacity($blockedConsumer->closed, 'A consumer that rejects a queue write must be closed.');
expectCapacity(
    $backpressureQueue->pendingCount() === 1 && $backpressureQueue->pendingBytes() === 27,
    'A failed socket write must retain the queue item and its capacity accounting.',
);

$reconnectedConsumer = new CapacityTestConnection();
$reconnectedConsumer->id = 11;
$backpressureQueue->addWatch($reconnectedConsumer);
$backpressureQueue->addConsumer($reconnectedConsumer);
expectCapacity(
    $backpressureQueue->pendingCount() === 0
        && $backpressureQueue->pendingBytes() === 0
        && count($reconnectedConsumer->sent) === 1
        && json_decode($reconnectedConsumer->sent[0], true)['data'] === 'retry-after-reconnect',
    'A later consumer reservation must deliver the retained queue item.',
);

echo "Tunnel queue capacity checks passed.\n";
