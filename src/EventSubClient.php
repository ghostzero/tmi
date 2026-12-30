<?php

namespace GhostZero\Tmi;

use GhostZero\Tmi\Events\EventHandler;
use GhostZero\Tmi\Events\EventSub\ChatMessageEvent;
use GhostZero\Tmi\Events\EventSub\ChatNotificationEvent;
use GhostZero\Tmi\Events\EventSub\ErrorEvent;
use GhostZero\Tmi\Events\EventSub\NotificationEvent;
use Psr\Http\Message\ResponseInterface;
use Ratchet\Client\WebSocket;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;

class EventSubClient
{
    private const WEBSOCKET_URL = 'wss://eventsub.wss.twitch.tv/ws';
    private const API_SUBSCRIPTIONS_URL = 'https://api.twitch.tv/helix/eventsub/subscriptions';
    private const API_CHAT_MESSAGES_URL = 'https://api.twitch.tv/helix/chat/messages';

    /** Seconds to wait for the welcome message, which announces the real keepalive timeout. */
    private const WELCOME_TIMEOUT = 30;

    /** Extra seconds on top of the announced keepalive timeout, to allow for network latency. */
    private const KEEPALIVE_GRACE = 5;

    /** Number of notification IDs remembered to detect notifications that Twitch resends. */
    private const MAX_SEEN_MESSAGES = 1000;

    private EventSubOptions $options;
    private LoopInterface $loop;
    private EventHandler $eventHandler;
    private Browser $browser;
    private array $commands = [];

    /** @var WebSocket|null The connection that currently owns the EventSub session. */
    private $connection = null;

    /** Whether a connection to a Twitch-provided reconnect URL is waiting for its welcome message. */
    private bool $replacing = false;

    private bool $closed = false;
    private ?TimerInterface $reconnectTimer = null;

    /** @var array<string, true> */
    private array $seenMessages = [];

    public function __construct(EventSubOptions $options)
    {
        $this->options = $options;
        $this->loop = \React\EventLoop\Factory::create();
        $this->eventHandler = new EventHandler();
        $this->browser = new Browser($this->loop);
    }

    /**
     * Connects and blocks until close() is called or Twitch permanently rejects all subscriptions.
     */
    public function connect(): void
    {
        $this->closed = false;
        $this->replacing = false;
        $this->connectWebSocket(self::WEBSOCKET_URL);
        $this->loop->run();
    }

    /**
     * Closes the connection without reconnecting, which makes connect() return.
     */
    public function close(): void
    {
        $this->closed = true;

        if ($this->reconnectTimer !== null) {
            $this->loop->cancelTimer($this->reconnectTimer);
            $this->reconnectTimer = null;
        }

        if ($this->connection !== null) {
            $connection = $this->connection;
            $this->connection = null;
            $connection->close();
        }

        $this->loop->stop();
    }

    public function on(string $event, callable $closure): self
    {
        $this->eventHandler->addHandler($event, $closure);
        return $this;
    }

    public function any(callable $closure): self
    {
        return $this->on('*', $closure);
    }

    /**
     * Registers a chat command handler. The command name must include the prefix (e.g. '!hello').
     * The handler receives a CommandContext with reply() and say() helpers.
     *
     * Commands sent by the bot's own account are ignored unless the 'allow_self_commands' option is set.
     */
    public function command(string $name, callable $handler): self
    {
        $this->commands[strtolower($name)] = $handler;
        return $this;
    }

    /**
     * Sends a chat message via the Helix API. Pass a replyToMessageId to create a Twitch reply thread.
     * Failures are reported as an ErrorEvent.
     */
    public function sendMessage(string $broadcasterUserId, string $message, ?string $replyToMessageId = null): void
    {
        $body = [
            'broadcaster_id' => $broadcasterUserId,
            'sender_id' => $this->options->getBotUserId(),
            'message' => $message,
        ];

        if ($replyToMessageId !== null) {
            $body['reply_parent_message_id'] = $replyToMessageId;
        }

        $this->postToHelix(self::API_CHAT_MESSAGES_URL, $body)->then(
            function (ResponseInterface $response) {
                $this->debug("Chat message sent: HTTP {$response->getStatusCode()}");

                // Twitch answers 200 even if it dropped the message, e.g. because of AutoMod.
                $result = json_decode((string) $response->getBody(), true)['data'][0] ?? [];
                if (($result['is_sent'] ?? true) === false) {
                    $reason = $result['drop_reason']['message'] ?? 'unknown reason';
                    $this->reportError(ErrorEvent::SEND, "Chat message was dropped by Twitch: {$reason}");
                }
            },
            function (\Throwable $e) {
                $this->reportError(ErrorEvent::SEND, 'Failed to send chat message: ' . $e->getMessage(), $e->getCode());
            }
        );
    }

    public function getLoop(): LoopInterface
    {
        return $this->loop;
    }

    public function getEventHandler(): EventHandler
    {
        return $this->eventHandler;
    }

    /**
     * @return PromiseInterface Resolves with a WebSocket.
     */
    protected function openWebSocket(string $url): PromiseInterface
    {
        return \Ratchet\Client\connect($url, [], [], $this->loop);
    }

    /**
     * @return PromiseInterface Resolves with a ResponseInterface, rejects on 4xx and 5xx responses.
     */
    protected function post(string $url, array $headers, string $body): PromiseInterface
    {
        return $this->browser->post($url, $headers, $body);
    }

    /**
     * @param bool $isReplacement Whether this connection takes over the current session (session_reconnect).
     */
    private function connectWebSocket(string $url, bool $isReplacement = false): void
    {
        $this->openWebSocket($url)->then(
            fn ($conn) => $this->handleConnection($conn, $isReplacement),
            function (\Throwable $e) use ($isReplacement) {
                $this->reportError(ErrorEvent::CONNECT, 'Failed to connect: ' . $e->getMessage());
                $this->handleDisconnect($isReplacement);
            }
        );
    }

    /**
     * @param WebSocket $conn
     */
    private function handleConnection($conn, bool $isReplacement): void
    {
        if ($this->closed) {
            $conn->close();
            return;
        }

        $this->debug('Connected to EventSub WebSocket.');

        if (!$isReplacement) {
            $this->connection = $conn;
        }

        $timeout = self::WELCOME_TIMEOUT;
        $watchdog = null;

        // A connection can die without a close event, so close it when Twitch goes silent.
        $resetWatchdog = function () use ($conn, &$timeout, &$watchdog) {
            if ($watchdog !== null) {
                $this->loop->cancelTimer($watchdog);
            }
            $watchdog = $this->loop->addTimer($timeout, function () use ($conn, &$timeout) {
                $this->debug("No message received for {$timeout} seconds, closing connection.");
                $conn->close();
            });
        };

        $conn->on('close', function ($code = null, $reason = null) use ($conn, $isReplacement, &$watchdog) {
            $this->debug("WebSocket closed: {$code} {$reason}");

            if ($watchdog !== null) {
                $this->loop->cancelTimer($watchdog);
                $watchdog = null;
            }

            if ($conn === $this->connection) {
                $this->connection = null;
                $this->handleDisconnect(false);
            } elseif ($isReplacement && $this->replacing) {
                $this->handleDisconnect(true);
            }
        });

        $conn->on('error', function (\Throwable $e) {
            $this->reportError(ErrorEvent::CONNECT, 'WebSocket error: ' . $e->getMessage());
        });

        $conn->on('message', function ($msg) use ($conn, $isReplacement, $resetWatchdog, &$timeout) {
            if ($this->closed) {
                return;
            }

            $payload = json_decode((string) $msg, true);

            if (($payload['metadata']['message_type'] ?? null) === 'session_welcome') {
                $keepalive = $payload['payload']['session']['keepalive_timeout_seconds'] ?? null;
                $timeout = $keepalive === null ? self::WELCOME_TIMEOUT : $keepalive + self::KEEPALIVE_GRACE;
            }

            $resetWatchdog();

            if (is_array($payload)) {
                $this->handleMessage($payload, $conn, $isReplacement);
            }
        });

        $resetWatchdog();
    }

    /**
     * Decides whether a lost or failed connection requires a new session.
     */
    private function handleDisconnect(bool $wasReplacement): void
    {
        if ($wasReplacement) {
            $this->replacing = false;
        }

        // The other connection is still alive, or about to take over.
        if ($this->closed || $this->replacing || $this->connection !== null) {
            return;
        }

        if (!$this->options->shouldReconnect() || $this->reconnectTimer !== null) {
            return;
        }

        $this->reconnectTimer = $this->loop->addTimer($this->options->getReconnectDelay(), function () {
            $this->reconnectTimer = null;
            $this->connectWebSocket(self::WEBSOCKET_URL);
        });
    }

    /**
     * @param WebSocket $conn
     */
    private function handleMessage(array $payload, $conn, bool $isReplacement): void
    {
        $this->debug(json_encode($payload));

        switch ($payload['metadata']['message_type'] ?? null) {
            case 'session_welcome':
                if (!$isReplacement) {
                    $this->subscribeToEvents($payload['payload']['session']['id'], $conn);
                    break;
                }

                // Subscriptions carry over to the new connection, so only the old one has to go.
                $previous = $this->connection;
                $this->connection = $conn;
                $this->replacing = false;
                if ($previous !== null) {
                    $previous->close();
                }
                break;

            case 'notification':
                if (!$this->isDuplicate($payload['metadata']['message_id'] ?? null)) {
                    $this->handleNotification($payload['payload']);
                }
                break;

            case 'session_reconnect':
                if ($conn !== $this->connection || $this->replacing) {
                    break;
                }
                $reconnectUrl = $payload['payload']['session']['reconnect_url'];
                $this->debug("Reconnecting to: {$reconnectUrl}");
                $this->replacing = true;
                $this->connectWebSocket($reconnectUrl, true);
                break;

            case 'revocation':
                $type = $payload['payload']['subscription']['type'] ?? 'unknown';
                $status = $payload['payload']['subscription']['status'] ?? 'unknown';
                $this->reportError(ErrorEvent::REVOCATION, "Subscription to {$type} was revoked: {$status}", 0, $type);
                break;
        }
    }

    /**
     * Twitch delivers notifications at least once and reuses the message ID when it resends one.
     */
    private function isDuplicate(?string $messageId): bool
    {
        if ($messageId === null) {
            return false;
        }

        if (isset($this->seenMessages[$messageId])) {
            return true;
        }

        $this->seenMessages[$messageId] = true;
        if (count($this->seenMessages) > self::MAX_SEEN_MESSAGES) {
            unset($this->seenMessages[array_key_first($this->seenMessages)]);
        }

        return false;
    }

    /**
     * @param WebSocket $conn
     */
    private function subscribeToEvents(string $sessionId, $conn): void
    {
        $subscriptions = $this->options->getSubscriptions();
        $rejected = 0;

        foreach ($subscriptions as $subscription) {
            $type = $subscription['type'];

            $this->postToHelix(self::API_SUBSCRIPTIONS_URL, [
                'type' => $type,
                'version' => $subscription['version'] ?? '1',
                'condition' => $subscription['condition'],
                'transport' => [
                    'method' => 'websocket',
                    'session_id' => $sessionId,
                ],
            ])->then(
                function (ResponseInterface $response) use ($type) {
                    $this->debug("Subscribed to {$type}: HTTP {$response->getStatusCode()}");
                },
                function (\Throwable $e) use ($type, $conn, $subscriptions, &$rejected) {
                    // The session is gone, so the failure says nothing about the subscription itself.
                    if ($conn !== $this->connection) {
                        $this->debug("Failed to subscribe to {$type} on a closed session: " . $e->getMessage());
                        return;
                    }

                    $this->reportError(
                        ErrorEvent::SUBSCRIBE,
                        "Failed to subscribe to {$type}: " . $e->getMessage(),
                        $e->getCode(),
                        $type
                    );

                    if (in_array($e->getCode(), [400, 401, 403], true) && ++$rejected === count($subscriptions)) {
                        $this->reportError(
                            ErrorEvent::SUBSCRIBE,
                            'Twitch rejected all subscriptions, giving up. Check the access token, scopes and conditions.',
                            $e->getCode()
                        );
                        $this->close();
                    }
                }
            );
        }
    }

    /**
     * Sends an authorized request, and repeats it once with a new token if Twitch rejects the current one.
     */
    private function postToHelix(string $url, array $body): PromiseInterface
    {
        try {
            $json = json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return \React\Promise\reject($e);
        }

        $send = fn (string $token) => $this->post($url, [
            'Authorization' => 'Bearer ' . $token,
            'Client-Id' => $this->options->getClientId(),
            'Content-Type' => 'application/json',
        ], $json);

        return $this->options->resolveAccessToken($this->loop)->then(
            fn (string $token) => $send($token)->then(null, function (\Throwable $e) use ($token, $send) {
                if ($e->getCode() !== 401 || !$this->options->canRefreshAccessToken()) {
                    throw $e;
                }

                // Another request may have refreshed the token in the meantime.
                return $this->options->resolveAccessToken($this->loop)
                    ->then(fn (string $current) => $current !== $token
                        ? $current
                        : $this->options->resolveAccessToken($this->loop, true))
                    ->then($send);
            })
        );
    }

    private function handleNotification(array $payload): void
    {
        $subscriptionType = $payload['subscription']['type'] ?? '';
        $eventData = $payload['event'] ?? [];

        $event = match ($subscriptionType) {
            'channel.chat.message' => new ChatMessageEvent($eventData),
            'channel.chat.notification' => new ChatNotificationEvent($eventData),
            default => new NotificationEvent($subscriptionType, $eventData, $payload['subscription'] ?? []),
        };

        $event->client = $this;

        if ($event instanceof ChatMessageEvent) {
            $event->self = $event->chatterUserId === $this->options->findBotUserId();
        }

        $this->eventHandler->invoke($event);

        if ($event instanceof ChatMessageEvent && (!$event->self || $this->options->shouldAllowSelfCommands())) {
            $this->parseCommand($event);
        }
    }

    private function parseCommand(ChatMessageEvent $event): void
    {
        $args = preg_split('/\s+/u', $event->messageText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $name = strtolower(array_shift($args) ?? '');

        if ($name === '' || $name[0] !== '!' || !isset($this->commands[$name])) {
            return;
        }

        ($this->commands[$name])(new CommandContext($event, $name, $args, $this));
    }

    /**
     * Emits an ErrorEvent, or writes to the PHP error log if nobody listens for it.
     */
    private function reportError(string $context, string $message, int $code = 0, ?string $subscriptionType = null): void
    {
        $this->debug($message);

        if (!$this->eventHandler->hasHandlers(ErrorEvent::class)) {
            error_log("[tmi] {$message}");
        }

        $event = new ErrorEvent($context, $message, $code, $subscriptionType);
        $event->client = $this;
        $this->eventHandler->invoke($event);
    }

    private function debug(string $message): void
    {
        if ($this->options->isDebug()) {
            print $message . PHP_EOL;
        }
    }
}
