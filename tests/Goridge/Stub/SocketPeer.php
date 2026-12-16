<?php

declare(strict_types=1);

namespace Spiral\Goridge\Tests\Stub;

use Spiral\Goridge\Frame;
use Spiral\Goridge\SocketRelay;
use Spiral\Goridge\StreamRelay;

/**
 * The other end of a real {@see SocketRelay}, driven by the test: a response arrives exactly when the test sends it.
 *
 * The listening socket stays open, so the relay can reconnect. Keep the peer in a variable: both its sockets close
 * with it, and the relay loses the connection.
 */
final class SocketPeer
{
    public readonly SocketRelay $relay;

    /** @var resource */
    private $server;

    private ?StreamRelay $connection = null;

    /**
     * The relay is not connected yet.
     */
    public function __construct()
    {
        $this->server = \stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) \substr(\strrchr(\stream_socket_get_name($this->server, false), ':'), 1);

        $this->relay = new SocketRelay('127.0.0.1', $port);
    }

    public static function connected(): self
    {
        $self = new self();
        $self->relay->connect();
        $stream = \stream_socket_accept($self->server, 5);
        $self->connection = new StreamRelay($stream, $stream);

        return $self;
    }

    /**
     * Answers the next request with its own body.
     */
    public function echo(): void
    {
        $this->send($this->connection->waitFrame());
    }

    /**
     * Returns when the relay can read the frame.
     */
    public function send(Frame $frame): void
    {
        $this->connection->send($frame);

        $read = [$this->relay->socket];
        $write = $except = null;
        \socket_select($read, $write, $except, 5);
    }
}
