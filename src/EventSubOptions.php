<?php

namespace GhostZero\Tmi;

use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;

class EventSubOptions
{
    private array $options;

    public function __construct(array $options)
    {
        $this->options = $options;
    }

    /**
     * Resolves the 'access_token' option, which is either a string or a token provider:
     *
     *   function (bool $forceRefresh, LoopInterface $loop): string|PromiseInterface
     *
     * The provider is called before every request, and with $forceRefresh = true after Twitch rejected
     * the token it returned. See OAuthHelper::tokenProvider().
     */
    public function resolveAccessToken(LoopInterface $loop, bool $forceRefresh = false): PromiseInterface
    {
        $token = $this->options['access_token'];

        try {
            if ($this->canRefreshAccessToken()) {
                $token = $token($forceRefresh, $loop);
            }
        } catch (\Throwable $e) {
            return \React\Promise\reject($e);
        }

        return \React\Promise\resolve($token)
            ->then(fn (string $token) => preg_replace('/^oauth:/', '', $token));
    }

    public function canRefreshAccessToken(): bool
    {
        return !is_string($this->options['access_token']);
    }

    public function getClientId(): string
    {
        return $this->options['client_id'];
    }

    /**
     * Returns the list of EventSub subscriptions to register.
     *
     * Each entry must have:
     *   - type:      e.g. 'channel.chat.message'
     *   - version:   (optional, defaults to '1')
     *   - condition: associative array of condition fields
     *
     * Example:
     *   ['type' => 'channel.chat.message', 'condition' => ['broadcaster_user_id' => '123', 'user_id' => '456']]
     */
    public function getSubscriptions(): array
    {
        return $this->options['subscriptions'] ?? [];
    }

    /**
     * Returns the bot's Twitch user ID used as the sender when posting chat messages.
     * Reads from the top-level 'user_id' option, falling back to the first subscription's condition.
     */
    public function getBotUserId(): string
    {
        return $this->findBotUserId() ?? throw new \RuntimeException('Bot user ID not configured. Add "user_id" to EventSubOptions or include it in a subscription condition.');
    }

    /**
     * Same as getBotUserId(), but returns null if the ID is not configured.
     */
    public function findBotUserId(): ?string
    {
        if (isset($this->options['user_id'])) {
            return $this->options['user_id'];
        }

        foreach ($this->getSubscriptions() as $sub) {
            if (isset($sub['condition']['user_id'])) {
                return $sub['condition']['user_id'];
            }
        }

        return null;
    }

    /**
     * Whether commands sent by the bot's own account are handled. Useful if the bot runs on the
     * broadcaster's account, but a command that replies with a command can then loop.
     */
    public function shouldAllowSelfCommands(): bool
    {
        return $this->options['options']['allow_self_commands'] ?? false;
    }

    public function isDebug(): bool
    {
        return $this->options['options']['debug'] ?? false;
    }

    public function shouldReconnect(): bool
    {
        return $this->options['connection']['reconnect'] ?? true;
    }

    public function getReconnectDelay(): int
    {
        return $this->options['connection']['reconnect_delay'] ?? 3;
    }
}
