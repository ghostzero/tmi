# PHP Twitch Messaging Interface

<a href="https://packagist.org/packages/ghostzero/tmi"><img src="https://img.shields.io/packagist/dt/ghostzero/tmi" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/ghostzero/tmi"><img src="https://img.shields.io/packagist/v/ghostzero/tmi" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/ghostzero/tmi"><img src="https://img.shields.io/packagist/l/ghostzero/tmi" alt="License"></a>
<a href="https://ghostzero.dev/discord"><img src="https://discordapp.com/api/guilds/590942233126240261/embed.png?style=shield" alt="Discord"></a>

## Introduction

Inspired by [tmi.js](https://github.com/tmijs/tmi.js) and [php-irc-client](https://github.com/jerodev/php-irc-client) this package is a full featured, high performance Twitch IRC client written in PHP. It requires PHP 8.2 or later.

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
