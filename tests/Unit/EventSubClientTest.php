<?php

namespace Tests\Unit;

use Evenement\EventEmitter;
use GhostZero\Tmi\CommandContext;
use GhostZero\Tmi\Events\EventSub\ChatMessageEvent;
use GhostZero\Tmi\Events\EventSub\ErrorEvent;
use GhostZero\Tmi\Events\EventSub\NotificationEvent;
use GhostZero\Tmi\EventSubClient;
use GhostZero\Tmi\EventSubOptions;
use React\Http\Message\Response;
use React\Http\Message\ResponseException;
use React\Promise\PromiseInterface;
use Tests\TestCase;

class EventSubClientTest extends TestCase
{
    /**
     * @dataProvider tokens
     */
    public function testOnlyTheOauthPrefixIsRemovedFromTheToken(string $token, string $expected): void
    {
        $client = $this->client(['access_token' => $token]);
        $client->sendMessage('1', 'hi');

        self::assertSame("Bearer {$expected}", $client->requests[0]['headers']['Authorization']);
    }

    public static function tokens(): array
    {
        return [['abc123', 'abc123'], ['oauth:abc123', 'abc123'], ['oauth:oauth1', 'oauth1'], ['xyz', 'xyz']];
    }

    public function testReconnectReplacesTheConnectionWithoutSubscribingAgain(): void
    {
        $client = $this->client();
        $client->script = function () use ($client) {
            $old = $client->sockets[0];
            $old->receive('session_welcome', ['session' => ['id' => 's1']]);
            $old->receive('session_reconnect', ['session' => ['reconnect_url' => 'wss://new']]);
            self::assertFalse($old->isClosed);

            $client->sockets[1]->receive('session_welcome', ['session' => ['id' => 's1']]);
            self::assertTrue($old->isClosed);
        };
        $client->runFor(0.2);

        self::assertCount(2, $client->urls);
        self::assertSame('wss://new', $client->urls[1]);
        self::assertCount(1, $client->requests);
    }

    public function testOldConnectionClosingEarlyDoesNotOpenAnExtraSession(): void
    {
        $client = $this->client();
        $client->script = function () use ($client) {
            $client->sockets[0]->receive('session_welcome', ['session' => ['id' => 's1']]);
            $client->sockets[0]->receive('session_reconnect', ['session' => ['reconnect_url' => 'wss://new']]);
            $client->sockets[0]->close();
            $client->sockets[1]->receive('session_welcome', ['session' => ['id' => 's1']]);
        };
        $client->runFor(0.2);

        self::assertCount(2, $client->urls);
    }

    public function testFailedReplacementFallsBackToANewSession(): void
    {
        $client = $this->client();
        $client->script = function () use ($client) {
            $client->sockets[0]->receive('session_welcome', ['session' => ['id' => 's1']]);
            $client->sockets[0]->receive('session_reconnect', ['session' => ['reconnect_url' => 'wss://new']]);
            $client->sockets[1]->close();
            $client->sockets[0]->close();
        };
        $client->runFor(0.2);

        self::assertCount(3, $client->urls);
        self::assertSame($client->urls[0], $client->urls[2]);
    }

    /**
     * @medium
     */
    public function testSilentConnectionIsClosedAndReplaced(): void
    {
        $client = $this->client();
        $client->script = function () use ($client) {
            // -4.9 + 5 seconds grace = 0.1 seconds
            $client->sockets[0]->receive('session_welcome', [
                'session' => ['id' => 's1', 'keepalive_timeout_seconds' => -4.9],
            ]);
        };
        $client->runFor(0.4);

        self::assertTrue($client->sockets[0]->isClosed);
        self::assertCount(2, $client->urls);
    }

    public function testRejectedTokenIsRefreshedAndTheRequestRepeated(): void
    {
        $token = 'old';
        $client = $this->client(['access_token' => function (bool $forceRefresh) use (&$token) {
            return $forceRefresh ? $token = 'new' : $token;
        }]);
        $client->respond = fn (array $request) => $request['headers']['Authorization'] === 'Bearer new' ? 200 : 401;
        $errors = $this->collect($client, ErrorEvent::class);

        $client->sendMessage('1', 'hi');

        self::assertCount(2, $client->requests);
        self::assertCount(0, $errors);
    }

    public function testClientStopsWhenAllSubscriptionsAreRejected(): void
    {
        $client = $this->client();
        $client->respond = fn () => 403;
        $errors = $this->collect($client, ErrorEvent::class);
        $client->script = fn () => $client->sockets[0]->receive('session_welcome', ['session' => ['id' => 's1']]);
        $client->runFor(2);

        self::assertTrue($client->sockets[0]->isClosed);
        self::assertFalse($client->timedOut);
        self::assertCount(1, $client->urls);
        self::assertSame([ErrorEvent::SUBSCRIBE, 403], [$errors[0]->context, $errors[0]->code]);
    }

    public function testTemporarySubscriptionFailureDoesNotStopTheClient(): void
    {
        $client = $this->client();
        $client->respond = fn () => 503;
        $errors = $this->collect($client, ErrorEvent::class);
        $client->script = fn () => $client->sockets[0]->receive('session_welcome', ['session' => ['id' => 's1']]);
        $client->runFor(0.2);

        self::assertTrue($client->timedOut);
        self::assertCount(1, $errors);
    }

    public function testRevocationIsReported(): void
    {
        $client = $this->client();
        $errors = $this->collect($client, ErrorEvent::class);
        $client->receive('revocation', ['subscription' => ['type' => 'channel.chat.message', 'status' => 'user_removed']]);

        self::assertSame(ErrorEvent::REVOCATION, $errors[0]->context);
    }

    public function testInvalidUtf8IsSentWithSubstitutes(): void
    {
        $client = $this->client();
        $client->sendMessage('1', substr('é', 0, 1));

        self::assertSame("\u{FFFD}", json_decode($client->requests[0]['body'], true)['message']);
    }

    public function testDroppedMessageIsReported(): void
    {
        $client = $this->client();
        $client->responseBody = '{"data":[{"is_sent":false,"drop_reason":{"message":"AutoMod"}}]}';
        $errors = $this->collect($client, ErrorEvent::class);
        $client->sendMessage('1', 'hi');

        self::assertStringContainsString('AutoMod', $errors[0]->message);
    }

    public function testResentNotificationIsHandledOnce(): void
    {
        $client = $this->client();
        $events = $this->collect($client, ChatMessageEvent::class);
        $client->receive('notification', $this->chat('hi'), 'm1');
        $client->receive('notification', $this->chat('hi'), 'm1');
        $client->receive('notification', $this->chat('hi'), 'm2');

        self::assertCount(2, $events);
        self::assertSame($client, $events[0]->client);
        self::assertSame('chat-id', $events[0]->signature());
    }

    public function testUnmappedNotificationIsForwarded(): void
    {
        $client = $this->client();
        $events = $this->collect($client, NotificationEvent::class);
        $client->receive('notification', [
            'subscription' => ['type' => 'channel.follow'],
            'event' => ['user_id' => '7'],
        ]);

        self::assertSame('channel.follow', $events[0]->type);
        self::assertSame(['user_id' => '7'], $events[0]->payload);
    }

    public function testCommandArgumentsIgnoreExtraSpaces(): void
    {
        $client = $this->client();
        $args = null;
        $client->command('!give', function (CommandContext $ctx) use (&$args) {
            $args = $ctx->args;
        });
        $client->receive('notification', $this->chat('!GIVE  alice   50 '));

        self::assertSame(['alice', '50'], $args);
    }

    /**
     * @dataProvider selfCommands
     */
    public function testCommandsFromTheBotItself(bool $allowed): void
    {
        $client = $this->client(['options' => ['allow_self_commands' => $allowed]]);
        $calls = 0;
        $client->command('!hello', function () use (&$calls) {
            $calls++;
        });
        $client->receive('notification', $this->chat('!hello', 'bot'));

        self::assertSame($allowed ? 1 : 0, $calls);
    }

    public static function selfCommands(): array
    {
        return [[false], [true]];
    }

    private function chat(string $text, string $chatterId = '2'): array
    {
        return [
            'subscription' => ['type' => 'channel.chat.message'],
            'event' => [
                'broadcaster_user_id' => '1', 'broadcaster_user_login' => 'b', 'broadcaster_user_name' => 'B',
                'chatter_user_id' => $chatterId, 'chatter_user_login' => 'c', 'chatter_user_name' => 'C',
                'message_id' => 'chat-id', 'message' => ['text' => $text], 'message_type' => 'text',
            ],
        ];
    }

    private function collect(EventSubClient $client, string $class): \ArrayObject
    {
        $events = new \ArrayObject();
        $client->on($class, fn ($event) => $events->append($event));
        return $events;
    }

    private function client(array $options = []): FakeEventSubClient
    {
        return new FakeEventSubClient(new EventSubOptions($options + [
            'access_token' => 'xyz',
            'client_id' => 'client',
            'subscriptions' => [
                ['type' => 'channel.chat.message', 'condition' => ['broadcaster_user_id' => '1', 'user_id' => 'bot']],
            ],
            'connection' => ['reconnect_delay' => 0],
        ]));
    }
}

class FakeEventSubClient extends EventSubClient
{
    public array $urls = [];
    /** @var FakeWebSocket[] */
    public array $sockets = [];
    public array $requests = [];
    public string $responseBody = '{}';
    public bool $timedOut = false;
    public ?\Closure $script = null;
    public ?\Closure $respond = null;

    public function runFor(float $seconds): void
    {
        $this->getLoop()->futureTick($this->script);
        $timer = $this->getLoop()->addTimer($seconds, function () {
            $this->timedOut = true;
            $this->close();
        });
        $this->connect();
        $this->getLoop()->cancelTimer($timer);
    }

    /**
     * Delivers a single message on a fresh connection.
     */
    public function receive(string $type, array $payload, ?string $id = null): void
    {
        if ($this->sockets === []) {
            $this->getLoop()->futureTick(fn () => $this->getLoop()->stop());
            $this->connect();
        }
        $this->sockets[0]->receive($type, $payload, $id);
    }

    protected function openWebSocket(string $url): PromiseInterface
    {
        $this->urls[] = $url;
        return \React\Promise\resolve($this->sockets[] = new FakeWebSocket());
    }

    protected function post(string $url, array $headers, string $body): PromiseInterface
    {
        $this->requests[] = $request = compact('url', 'headers', 'body');
        $response = new Response($this->respond ? ($this->respond)($request) : 200, [], $this->responseBody);

        return $response->getStatusCode() < 400
            ? \React\Promise\resolve($response)
            : \React\Promise\reject(new ResponseException($response));
    }
}

class FakeWebSocket extends EventEmitter
{
    public bool $isClosed = false;

    public function receive(string $type, array $payload, ?string $id = null): void
    {
        $this->emit('message', [json_encode([
            'metadata' => ['message_type' => $type, 'message_id' => $id],
            'payload' => $payload,
        ])]);
    }

    public function close(): void
    {
        if (!$this->isClosed) {
            $this->isClosed = true;
            $this->emit('close', [1000, '']);
        }
    }
}
