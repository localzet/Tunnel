<?php declare(strict_types=1);

/**
 * @package     Localzet Tunnel
 * @link        https://github.com/localzet/Tunnel
 *
 * @author      Ivan Zorin <creator@localzet.com>
 * @copyright   Copyright © 2016-2026 Localzet Group. All rights reserved.
 * @license     https://www.gnu.org/licenses/agpl-3.0 GNU Affero General Public License v3.0
 *
 *              This program is free software: you can redistribute it and/or modify
 *              it under the terms of the GNU Affero General Public License as published
 *              by the Free Software Foundation, either version 3 of the License, or
 *              (at your option) any later version.
 *
 *              This program is distributed in the hope that it will be useful,
 *              but WITHOUT ANY WARRANTY; without even the implied warranty of
 *              MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 *              GNU Affero General Public License for more details.
 *
 *              You should have received a copy of the GNU Affero General Public License
 *              along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 *              For any questions, please contact <creator@localzet.com>
*/

namespace localzet\Tunnel;

use localzet\Server as LocalzetServer;
use localzet\Server\Connection\ConnectionInterface;
use localzet\Server\Connection\TcpConnection;
use localzet\ServerAbstract;
use Throwable;

class Server extends ServerAbstract
{
    private const MAX_MESSAGE_BYTES = 1024 * 1024;
    private const MAX_MESSAGE_DEPTH = 64;
    private const MAX_QUEUED_MESSAGES = 10_000;
    private const MAX_QUEUED_BYTES = 32 * 1024 * 1024;

    private bool $allowObjectSerialization = false;
    /** @var LocalzetServer */
    private LocalzetServer $server;

    /** @var Queue[] */
    protected array $queues = [];

    /**
     * @param string|null $socketName
     * @param bool $debug
     */
    public function __construct(?string $socketName = null, protected bool $debug = false, bool $allowObjectSerialization = false)
    {
        $this->allowObjectSerialization = $allowObjectSerialization;
        if ($socketName) {
            localzet_start(
                name: 'Tunnel',
                count: 1,
                listen: $socketName,
                reloadable: false,
                handler: $this::class,
            );
        }
    }

    public function onServerStart(LocalzetServer &$server): void
    {
        $this->server = $server;
        $this->server->channels = [];
    }

    /**
     * @param TcpConnection $connection
     * @return void
     */
    public function onClose(ConnectionInterface &$connection): void
    {
        $this->debug && LocalzetServer::log('onClose');
        if (!empty($connection->channels)) {
            foreach ($connection->channels as $channel) {
                unset($this->server->channels[$channel][$connection->id]);
                if (empty($this->server->channels[$channel])) {
                    unset($this->server->channels[$channel]);
                }
            }
        }

        if (!empty($connection->watchs)) {
            foreach ($connection->watchs as $watch) {
                if (isset($this->queues[$watch])) {
                    $this->queues[$watch]->removeWatch($connection);
                    if ($this->queues[$watch]->isEmpty()) {
                        unset($this->queues[$watch]);
                    }
                }
            }
        }
    }

    /**
     * @param TcpConnection $connection
     * @param mixed $request
     * @return void
     */
    public function onMessage(ConnectionInterface &$connection, mixed $request): void
    {
        $this->debug && LocalzetServer::log('onMessage: received request.');
        if (!is_string($request) || $request === '' || strlen($request) > self::MAX_MESSAGE_BYTES) {
            return;
        }

        try {
            $data = json_decode($request, true, self::MAX_MESSAGE_DEPTH, JSON_THROW_ON_ERROR);
            $connection->json = true;
        } catch (Throwable $exception) {
            $data = null;
        }

        if (!is_array($data)) {
            try {
                $data = @unserialize($request, [
                    'allowed_classes' => $this->allowObjectSerialization,
                    'max_depth' => self::MAX_MESSAGE_DEPTH,
                ]);
                $connection->json = false;
            } catch (Throwable $exception) {
                $this->debug && LocalzetServer::log('Malformed serialized request; ignored.');
                return;
            }
        }

        if (!is_array($data) || !isset($data['type']) || !is_string($data['type'])) {
            return;
        }
        if (!$this->allowObjectSerialization && !SerializationGuard::supports($data)) {
            return;
        }

        $type = $data['type'];
        $channels = $data['channels'] ?? [];
        if (!is_array($channels) || ($type !== 'reserve' && !isset($data['channels']))) {
            return;
        }
        foreach ($channels as $channel) {
            if (!is_string($channel) || $channel === '') {
                return;
            }
        }
        $event_data = $data['data'] ?? null;

        switch ($type) {
            case 'subscribe':
                $this->debug && LocalzetServer::log('onMessage <<< subscribe');
                foreach ($channels as $channel) {
                    $connection->channels[$channel] = $channel;
                    $this->server->channels[$channel][$connection->id] = $connection;
                }
                break;
            case 'unsubscribe':
                $this->debug && LocalzetServer::log('onMessage <<< unsubscribe');
                foreach ($channels as $channel) {
                    if (isset($connection->channels[$channel])) {
                        unset($connection->channels[$channel]);
                    }
                    if (isset($this->server->channels[$channel][$connection->id])) {
                        unset($this->server->channels[$channel][$connection->id]);
                        if (empty($this->server->channels[$channel])) {
                            unset($this->server->channels[$channel]);
                        }
                    }
                }
                break;
            case 'publish':
                $this->debug && LocalzetServer::log('onMessage <<< publish');
                foreach ($channels as $channel) {
                    if (empty($this->server->channels[$channel])) {
                        continue;
                    }
                    $buffer = ['type' => 'event', 'channel' => $channel, 'data' => $event_data];
                    foreach ($this->server->channels[$channel] as $connection) {
                        $message = $connection->json ? json_encode($buffer) : serialize($buffer);
                        $this->debug && LocalzetServer::log("Published message to connection {$connection->id}.");
                        $connection->send($message);
                    }
                }
                break;
            case 'publishLoop':
                $this->debug && LocalzetServer::log('onMessage <<< publishLoop');
                foreach ($channels as $channel) {
                    if (empty($this->server->channels[$channel])) {
                        continue;
                    }
                    $buffer = ['type' => 'event', 'channel' => $channel, 'data' => $event_data];

                    $connection = next($this->server->channels[$channel]);
                    if (!$connection) {
                        $connection = reset($this->server->channels[$channel]);
                    }
                    $buffer = $connection->json ? json_encode($buffer) : serialize($buffer);
                    $this->debug && LocalzetServer::log("Published message to connection {$connection->id}.");
                    $connection->send($buffer);
                }
                break;

            case 'watch':
                $this->debug && LocalzetServer::log('onMessage <<< watch');
                foreach ($channels as $channel) {
                    if (isset($this->queues[$channel])) {
                        $this->queues[$channel]->addWatch($connection);
                    } else {
                        ($this->queues[$channel] = new Queue($channel))->addWatch($connection);
                    }
                }
                break;
            case 'unwatch':
                $this->debug && LocalzetServer::log('onMessage <<< unwatch');
                foreach ($channels as $channel) {
                    if (isset($this->queues[$channel])) {
                        $this->queues[$channel]->removeWatch($connection);
                        if ($this->queues[$channel]->isEmpty()) {
                            unset($this->queues[$channel]);
                        }
                    }
                }
                break;
            case 'enqueue':
                $this->debug && LocalzetServer::log('onMessage <<< enqueue');
                if ($this->wouldExceedQueueCapacity($channels, strlen($request))) {
                    $this->debug && LocalzetServer::log('Queue capacity reached; rejecting enqueue.');
                    break;
                }

                foreach ($channels as $channel) {
                    if (isset($this->queues[$channel])) {
                        $this->queues[$channel]->enqueue($event_data, strlen($request));
                    } else {
                        $this->debug && LocalzetServer::log('Queued message.');
                        ($this->queues[$channel] = new Queue($channel))->enqueue($event_data, strlen($request));
                    }
                }
                break;
            case 'reserve':
                $this->debug && LocalzetServer::log('onMessage <<< reserve');
                if (isset($connection->watchs)) {
                    foreach ($connection->watchs as $watch) {
                        if (isset($this->queues[$watch])) {
                            $this->queues[$watch]->addConsumer($connection);
                        }
                    }
                }
                break;
        }
    }

    private function wouldExceedQueueCapacity(array $channels, int $messageBytes): bool
    {
        $pendingCount = 0;
        $pendingBytes = 0;
        foreach ($this->queues as $queue) {
            $pendingCount += $queue->pendingCount();
            $pendingBytes += $queue->pendingBytes();
        }

        $messagesPerChannel = array_count_values($channels);
        $newPendingMessages = 0;
        foreach ($messagesPerChannel as $channel => $messageCount) {
            $queue = $this->queues[$channel] ?? null;
            $queuedBefore = $queue?->pendingCount() ?? 0;
            $consumers = $queue?->availableConsumerCount() ?? 0;
            $queuedAfter = max(0, $queuedBefore + $messageCount - $consumers);
            $pendingCount += $queuedAfter - $queuedBefore;
            $newPendingMessages += max(0, $queuedAfter - $queuedBefore);
        }

        return $pendingCount > self::MAX_QUEUED_MESSAGES
            || $pendingBytes + $newPendingMessages * $messageBytes > self::MAX_QUEUED_BYTES;
    }
}
