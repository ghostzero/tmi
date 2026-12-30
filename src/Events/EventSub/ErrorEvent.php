<?php

namespace GhostZero\Tmi\Events\EventSub;

use GhostZero\Tmi\Events\Event;

/**
 * This event is triggered when the EventSub client fails to connect, subscribe or send a message,
 * or when Twitch revokes a subscription.
 */
class ErrorEvent extends Event
{
    public const CONNECT = 'connect';
    public const SUBSCRIBE = 'subscribe';
    public const SEND = 'send';
    public const REVOCATION = 'revocation';

    /**
     * One of the constants above.
     */
    public string $context;

    public string $message;

    /**
     * HTTP status code returned by Twitch, or 0 if there is none.
     */
    public int $code;

    public ?string $subscriptionType;

    public function __construct(string $context, string $message, int $code = 0, ?string $subscriptionType = null)
    {
        $this->context = $context;
        $this->message = $message;
        $this->code = $code;
        $this->subscriptionType = $subscriptionType;
    }
}
