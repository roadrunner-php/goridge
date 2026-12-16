<?php

declare(strict_types=1);

namespace Spiral\Goridge\Tests;

use Spiral\Goridge\Frame;
use Spiral\Goridge\RPC\AbstractRPC;
use Spiral\Goridge\RPC\Exception\RPCException;
use Spiral\Goridge\RPC\Exception\ServiceException;
use Spiral\Goridge\RPC\MultiRPC as GoridgeMultiRPC;
use Spiral\Goridge\StreamRelay;
use Spiral\Goridge\Tests\Stub\FakeRelay;
use Spiral\Goridge\Tests\Stub\SocketPeer;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * MultiRPC protocol handling against in-process relays; {@see MultiRPC} covers it against the Go server.
 */
#[Test]
#[Covers(GoridgeMultiRPC::class)]
#[Covers(AbstractRPC::class)]
final class MultiRPCTest
{
    public function testCallDecodesResponse(): void
    {
        $rpc = new GoridgeMultiRPC([FakeRelay::echo()]);

        Assert::same($rpc->call('Service.Echo', ['key' => 'value']), ['key' => 'value']);
    }

    public function testRejectsResponseWithoutOptions(): never
    {
        $rpc = new GoridgeMultiRPC([new FakeRelay(static fn(Frame $request): Frame => new Frame($request->payload))]);

        Expect::exception(RPCException::class)->withMessage('Invalid RPC frame, options missing');

        $rpc->call('Service.Echo', 'hi');
    }

    public function testRejectsResponseWithForeignSequence(): never
    {
        $rpc = new GoridgeMultiRPC([new FakeRelay(static fn(Frame $request): Frame => new Frame(
            $request->payload,
            [$request->options[0] + 1, $request->options[1]],
        ))]);

        Expect::exception(RPCException::class)->withMessage('Invalid RPC frame, sequence mismatch');

        $rpc->call('Service.Echo', 'hi');
    }

    public function testRelayStaysUsableAfterInvalidResponse(): void
    {
        $broken = true;
        $rpc = new GoridgeMultiRPC([new FakeRelay(static function (Frame $request) use (&$broken): Frame {
            return $broken ? new Frame($request->payload) : new Frame($request->payload, $request->options);
        })]);

        try {
            $rpc->call('Service.Echo', 'first');
        } catch (RPCException) {
        }
        $broken = false;

        Assert::same($rpc->call('Service.Echo', 'second'), 'second');
    }

    public function testErrorFrameNamesRelayClass(): never
    {
        $rpc = new GoridgeMultiRPC([new FakeRelay(static fn(Frame $request): Frame => new Frame(
            'Service.Echo' . 'boom',
            $request->options,
            Frame::ERROR,
        ))]);

        Expect::exception(ServiceException::class)
            ->withMessage(\sprintf("Error 'boom' on %s", FakeRelay::class));

        $rpc->call('Service.Echo', 'hi');
    }

    public function testGetResponsesWithoutSequencesYieldsNothing(): void
    {
        $rpc = new GoridgeMultiRPC([FakeRelay::echo()]);

        Assert::same(\iterator_to_array($rpc->getResponses([])), []);
    }

    public function testGetResponsesRejectsUnknownSequence(): never
    {
        $rpc = new GoridgeMultiRPC([FakeRelay::echo()]);

        Expect::exception(RPCException::class)->withMessage(GoridgeMultiRPC::ERR_INVALID_SEQ_NUMBER);

        \iterator_to_array($rpc->getResponses([\PHP_INT_MAX]));
    }

    public function testRejectsRelaysOfAnotherTypeWhileAllRelaysAreBusy(): never
    {
        $rpc = new GoridgeMultiRPC([FakeRelay::echo()]);
        $rpc->callIgnoreResponse('Service.Echo', 'busy');

        Expect::exception(RPCException::class)->withMessageContaining('all relays of the same type');

        new GoridgeMultiRPC([new StreamRelay(STDIN, STDOUT)]);
    }

    public function testNewRelaysJoinExistingPool(): void
    {
        $first = FakeRelay::echo();
        $second = FakeRelay::echo();
        new GoridgeMultiRPC([$first]);
        $rpc = new GoridgeMultiRPC([$second]);

        $rpc->callIgnoreResponse('Service.Echo', 'one');
        $rpc->callIgnoreResponse('Service.Echo', 'two');

        Assert::count($first->sent, 1);
        Assert::count($second->sent, 1);
    }

    public function testReusesExistingPoolWithoutNewRelays(): void
    {
        new GoridgeMultiRPC([FakeRelay::echo()]);

        $rpc = new GoridgeMultiRPC([]);

        Assert::same($rpc->call('Service.Echo', 'hi'), 'hi');
    }

    public function testCreateOnlyAddsMissingRelays(): void
    {
        $idle = SocketPeer::connected();
        $busy = SocketPeer::connected();
        $rpc = new GoridgeMultiRPC([$idle->relay, $busy->relay]);
        $rpc->callIgnoreResponse('Service.Echo', 'busy');

        GoridgeMultiRPC::create('tcp://127.0.0.1:6001', 4);

        Assert::count(self::pool('freeRelays'), 3);
        Assert::count(self::pool('occupiedRelays'), 1);
    }

    public function testCallDoesNotKeepResponse(): void
    {
        $relay = FakeRelay::echo();
        $rpc = new GoridgeMultiRPC([$relay]);

        $rpc->call('Service.Echo', 'hi');

        Assert::same($rpc->hasResponses([$relay->sent[0]->options[0]]), []);
    }

    public function testGetResponseDoesNotKeepResponse(): void
    {
        $rpc = new GoridgeMultiRPC([FakeRelay::echo()]);
        $seq = $rpc->callAsync('Service.Echo', 'hi');

        Assert::same($rpc->getResponse($seq), 'hi');
        Assert::same($rpc->hasResponses([$seq]), []);
    }

    public function testGetResponsesDoesNotKeepResponses(): void
    {
        $peer = SocketPeer::connected();
        $rpc = new GoridgeMultiRPC([$peer->relay]);
        $seq = $rpc->callAsync('Service.Echo', 'hi');
        $peer->echo();

        Assert::same(\iterator_to_array($rpc->getResponses([$seq])), [$seq => 'hi']);
        Assert::same($rpc->hasResponses([$seq]), []);
    }

    public function testKeepsResponsesUntilBufferExceedsThreshold(): void
    {
        $peer = SocketPeer::connected();
        $rpc = new GoridgeMultiRPC([$peer->relay], asyncBufferThreshold: 1);

        # There is one relay, so each call moves the previous response to the buffer.
        $first = $rpc->callAsync('Service.Echo', 'first');
        $peer->echo();
        $second = $rpc->callAsync('Service.Echo', 'second');
        $peer->echo();
        $rpc->callAsync('Service.Echo', 'third');

        Assert::same($rpc->hasResponses([$first, $second]), [$first, $second]);
        Assert::same($rpc->getResponse($first), 'first');
        Assert::same($rpc->hasResponses([$first, $second]), [$second]);
    }

    public function testFreesTenRelaysAtOnce(): void
    {
        $peers = [];
        for ($i = 0; $i < 11; ++$i) {
            $peers[] = SocketPeer::connected();
        }
        $rpc = new GoridgeMultiRPC(\array_map(static fn(SocketPeer $peer) => $peer->relay, $peers));
        foreach ($peers as $_) {
            $rpc->callAsync('Service.Echo', 'hi');
        }
        foreach ($peers as $peer) {
            $peer->echo();
        }

        $rpc->callAsync('Service.Echo', 'one more');

        Assert::count(self::pool('asyncResponseBuffer'), 10);
        Assert::count(self::pool('occupiedRelays'), 2);
    }

    public function testReconnectsDroppedRelayWhileFreeingAnother(): void
    {
        $dropped = SocketPeer::connected();
        $answered = SocketPeer::connected();
        $rpc = new GoridgeMultiRPC([$dropped->relay, $answered->relay]);
        $rpc->callIgnoreResponse('Service.Echo', 'one');
        $rpc->callIgnoreResponse('Service.Echo', 'two');
        $answered->echo();
        $dropped->relay->close();

        $rpc->callIgnoreResponse('Service.Echo', 'three');

        Assert::true($dropped->relay->isConnected());
    }

    public function testGetResponsesFailsWhenRelayWasDropped(): never
    {
        $peer = SocketPeer::connected();
        $rpc = new GoridgeMultiRPC([$peer->relay]);
        $seq = $rpc->callAsync('Service.Echo', 'hi');
        $peer->relay->close();

        Expect::exception(RPCException::class)->withMessage(GoridgeMultiRPC::ERR_INVALID_SEQ_NUMBER);

        \iterator_to_array($rpc->getResponses([$seq]));
    }

    public function testKeepsResponseThatBelongsToAnotherCall(): void
    {
        $relay = new FakeRelay(static fn(Frame $request): Frame => new Frame(
            $request->payload,
            [$request->options[0] + 1, 0],
        ));
        $rpc = new GoridgeMultiRPC([$relay]);

        try {
            $rpc->call('Service.Echo', 'hi');
        } catch (RPCException) {
        }

        Assert::true($rpc->hasResponse($relay->sent[0]->options[0] + 1));
    }

    /**
     * The relay pool is static and shared with the server-backed MultiRPC tests.
     */
    #[BeforeTest]
    #[AfterTest]
    public function resetRelayPool(): void
    {
        foreach (['freeRelays', 'occupiedRelays', 'seqToRelayMap', 'asyncResponseBuffer'] as $property) {
            (new \ReflectionProperty(GoridgeMultiRPC::class, $property))->setValue(null, []);
        }
    }

    private static function pool(string $property): array
    {
        return (new \ReflectionProperty(GoridgeMultiRPC::class, $property))->getValue();
    }
}
