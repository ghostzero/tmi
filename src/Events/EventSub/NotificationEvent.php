<?php

namespace GhostZero\Tmi\Events\EventSub;

use GhostZero\Tmi\Events\Event;

/**
 * This event is triggered for subscription types that have no event class of their own.
 */
class NotificationEvent extends Event
{
    /**
     * Subscription type, e.g. 'channel.follow'.
     */
    public string $type;

    /**
     * Raw event payload.
     */
    public array $payload;

    /**
     * Raw subscription this notification belongs to.
     */
    public array $subscription;

    public function __construct(string $type, array $payload, array $subscription = [])
    {
        $this->type = $type;
        $this->payload = $payload;
        $this->subscription = $subscription;
    }
}
