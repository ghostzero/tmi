# PHP Twitch Messaging Interface

<a href="https://packagist.org/packages/ghostzero/tmi"><img src="https://img.shields.io/packagist/dt/ghostzero/tmi" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/ghostzero/tmi"><img src="https://img.shields.io/packagist/v/ghostzero/tmi" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/ghostzero/tmi"><img src="https://img.shields.io/packagist/l/ghostzero/tmi" alt="License"></a>
<a href="https://ghostzero.dev/discord"><img src="https://discordapp.com/api/guilds/590942233126240261/embed.png?style=shield" alt="Discord"></a>

## Introduction

Inspired by [tmi.js](https://github.com/tmijs/tmi.js) and [php-irc-client](https://github.com/jerodev/php-irc-client) this package is a full featured, high performance Twitch IRC and EventSub client written in PHP.

Also have a look at [ghostzero/tmi-cluster](https://github.com/ghostzero/tmi-cluster). TMI Cluster is a Laravel package that makes the PHP TMI client scalable.

## Features

- Connecting to Twitch IRC with SSL
- Generic IRC Commands
- Supports Twitch IRC Tags (IRC v3)
- Supports Twitch IRC Membership
- Supports Twitch IRC Commands
- Supports Twitch EventSub chat events and commands over WebSocket

## Official Documentation

You can view our official documentation [here](https://tmiphp.com/docs/).

## Installation

This package requires PHP 8.2 or later.

```bash
composer require ghostzero/tmi
```

## Getting Started (w/o OAuth Token)

```php
use GhostZero\Tmi\Client;
use GhostZero\Tmi\ClientOptions;
use GhostZero\Tmi\Events\Twitch\MessageEvent;

$client = new Client(new ClientOptions([
    'connection' => [
        'secure' => true,
        'reconnect' => true,
        'rejoin' => true,
    ],
    'channels' => ['ghostzero']
]));

$client->on(MessageEvent::class, function (MessageEvent $e) {
    print "{$e->tags['display-name']}: {$e->message}";
});

$client->connect();
```

## Getting Started (w/ OAuth Token)

```php
use GhostZero\Tmi\Client;
use GhostZero\Tmi\ClientOptions;
use GhostZero\Tmi\Events\Twitch\MessageEvent;

$client = new Client(new ClientOptions([
    'options' => ['debug' => true],
    'connection' => [
        'secure' => true,
        'reconnect' => true,
        'rejoin' => true,
    ],
    'identity' => [
        'username' => 'ghostzero',
        'password' => 'oauth:...',
    ],
    'channels' => ['ghostzero']
]));

$client->on(MessageEvent::class, function (MessageEvent $e) use ($client) {
    if ($e->self) return;

    if (strtolower($e->message) === '!hello') {
        $client->say($e->channel->getName(), "@{$e->user}, heya!");
    }
});

$client->connect();
```

## Getting Started (EventSub)

Create an application in the [Twitch Developer Console](https://dev.twitch.tv/console/apps) and add `http://localhost:3000/callback` as an OAuth redirect URL. The first login needs a browser on the same machine.

```php
use GhostZero\Tmi\CommandContext;
use GhostZero\Tmi\EventSubClient;
use GhostZero\Tmi\EventSubOptions;
use GhostZero\Tmi\Events\EventSub\ErrorEvent;
use GhostZero\Tmi\OAuthHelper;

$oauth = new OAuthHelper(
    clientId: '...',
    clientSecret: '...',
    tokenFile: '/path/outside/your/project/twitch_token.json',
);

// Opens the browser on the first run, and reuses the stored token afterwards.
$oauth->getAccessToken(['user:read:chat', 'user:write:chat', 'user:bot']);

$client = new EventSubClient(new EventSubOptions([
    // A plain token string works too, but the client cannot refresh it when it expires.
    'access_token' => $oauth->tokenProvider(),
    'client_id' => '...',
    'subscriptions' => [
        [
            'type' => 'channel.chat.message',
            'condition' => [
                'broadcaster_user_id' => '...',
                'user_id' => $oauth->getUserId(),
            ],
        ],
    ],
    // Set 'allow_self_commands' to true if the bot shares your own Twitch account.
    'options' => ['debug' => false, 'allow_self_commands' => false],
]));

$client->command('!hello', function (CommandContext $ctx) {
    $ctx->reply("Hey {$ctx->event->chatterUserName}!");
});

$client->on(ErrorEvent::class, function (ErrorEvent $e) {
    fwrite(STDERR, "[{$e->context}] {$e->message}" . PHP_EOL);
});

$client->connect();
```

### Events

| Event class (`GhostZero\Tmi\Events\EventSub`) | Triggered by |
| --- | --- |
| `ChatMessageEvent` | `channel.chat.message` |
| `ChatNotificationEvent` | `channel.chat.notification`, e.g. subs, raids and announcements |
| `NotificationEvent` | Any other subscription type, with the raw data in `$payload` |
| `ErrorEvent` | Failed connections, subscriptions and messages, and revoked subscriptions |

Without an `ErrorEvent` handler, errors are written to the PHP error log.

### Options

| Option | Default | Description |
| --- | --- | --- |
| `access_token` | required | Token string, or a token provider such as `$oauth->tokenProvider()` |
| `client_id` | required | Client ID of your Twitch application |
| `subscriptions` | `[]` | List of subscriptions with `type`, `condition` and optionally `version` (default `1`) |
| `user_id` | first `user_id` in the subscription conditions | User ID of the bot, used to send messages and to detect its own |
| `connection.reconnect` | `true` | Reconnect when the connection is lost |
| `connection.reconnect_delay` | `3` | Seconds to wait before reconnecting |
| `options.debug` | `false` | Print all messages and errors |
| `options.allow_self_commands` | `false` | Handle commands sent by the bot's own account |

Dots mean nested arrays, e.g. `'options' => ['debug' => true]`.

`connect()` blocks until you call `$client->close()` or Twitch rejects all subscriptions, for example because of a missing scope.
