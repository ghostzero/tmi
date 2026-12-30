<?php

namespace Tests\Unit;

use GhostZero\Tmi\OAuthHelper;
use React\EventLoop\Factory;
use React\EventLoop\LoopInterface;
use React\Http\Message\Response;
use React\Http\Message\ResponseException;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Tests\TestCase;

class OAuthHelperTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/tmi-token-' . bin2hex(random_bytes(8)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testRefreshKeepsTheUserAndRestrictsTheFile(): void
    {
        $this->store(['expires_at' => 1]);
        chmod($this->file, 0644);
        $helper = $this->helper(['token' => [200, ['access_token' => 'new', 'refresh_token' => 'r2', 'expires_in' => 3600]]]);

        self::assertSame('new', $helper->getAccessToken(['a']));
        self::assertSame('42', $helper->getUserId());
        self::assertSame('bot', $helper->getLogin());
        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache();
            self::assertSame(0600, fileperms($this->file) & 0777);
        }
    }

    public function testMissingUserIsRestoredFromValidation(): void
    {
        $this->store(['user_id' => null, 'login' => null]);
        $helper = $this->helper(['validate' => [200, ['client_id' => 'client', 'user_id' => '42', 'login' => 'bot']]]);

        self::assertSame('old', $helper->getAccessToken(['a']));
        self::assertSame('42', $helper->getUserId());
    }

    public function testTemporaryRefreshErrorDoesNotStartTheLogin(): void
    {
        $this->store(['expires_at' => 1]);
        $helper = $this->helper(['token' => [503, []]]);

        try {
            $helper->getAccessToken(['a']);
            self::fail('Expected an exception.');
        } catch (\RuntimeException $e) {
            self::assertSame(503, $e->getCode());
        }
        self::assertSame(0, $helper->logins);
    }

    public function testRejectedRefreshTokenStartsTheLogin(): void
    {
        $this->store(['expires_at' => 1]);
        $helper = $this->helper(['token' => [400, []]]);

        self::assertSame('login', $helper->getAccessToken(['a']));
    }

    public function testRevokedTokenIsNotReused(): void
    {
        $this->store();
        $helper = $this->helper(['validate' => [401, []], 'token' => [200, ['access_token' => 'new']]]);

        self::assertSame('new', $helper->getAccessToken(['a']));
    }

    public function testTokenOfAnotherClientIsNotReused(): void
    {
        $this->store();
        $helper = $this->helper(['validate' => [200, ['client_id' => 'other']]]);

        self::assertSame('login', $helper->getAccessToken(['a']));
    }

    public function testTokenIsReusedWhenTwitchIsUnreachable(): void
    {
        $this->store();
        self::assertSame('old', $this->helper(['validate' => [503, []]])->getAccessToken(['a']));
    }

    public function testScopes(): void
    {
        $this->store();
        $helper = $this->helper(['validate' => [200, ['client_id' => 'client']]]);

        self::assertSame('old', $helper->getAccessToken(['a', 'a']));
        self::assertSame('login', $helper->getAccessToken(['a', 'c']));
    }

    public function testTokenProviderSharesConcurrentRefreshes(): void
    {
        $this->store();
        $helper = $this->helper([]);
        $helper->deferred = new Deferred();
        $loop = Factory::create();
        $provider = $helper->tokenProvider();
        $tokens = [];

        self::assertSame('old', $provider(false, $loop));
        foreach ([1, 2] as $_) {
            $provider(true, $loop)->then(function (string $token) use (&$tokens) {
                $tokens[] = $token;
            });
        }
        $helper->deferred->resolve(new Response(200, [], '{"access_token":"new","expires_in":3600}'));

        self::assertSame(['new', 'new'], $tokens);
        self::assertSame(1, $helper->requests);
        self::assertSame('new', $provider(false, $loop));
    }

    /**
     * @medium
     */
    public function testLoginTimesOut(): void
    {
        $helper = new class('client', 'secret', 0, $this->file, 1) extends OAuthHelper {
            protected function openBrowser(string $url): void
            {
            }
        };

        $this->expectExceptionMessage('No authorization received within 1 seconds.');
        $this->setOutputCallback(fn () => '');
        $helper->getAccessToken();
    }

    private function store(array $token = []): void
    {
        file_put_contents($this->file, json_encode($token + [
            'access_token' => 'old', 'refresh_token' => 'r1', 'expires_at' => time() + 3600,
            'scope' => ['a', 'b'], 'user_id' => '42', 'login' => 'bot',
        ]));
    }

    private function helper(array $responses): FakeOAuthHelper
    {
        $helper = new FakeOAuthHelper('client', 'secret', 3000, $this->file);
        $helper->responses = $responses;
        return $helper;
    }
}

class FakeOAuthHelper extends OAuthHelper
{
    public array $responses = [];
    public int $logins = 0;
    public int $requests = 0;
    public ?Deferred $deferred = null;

    protected function runOAuthFlow(array $scopes): array
    {
        $this->logins++;
        return ['access_token' => 'login', 'expires_at' => time() + 3600, 'scope' => $scopes];
    }

    protected function request(string $method, string $url, array $headers, string $body, LoopInterface $loop): PromiseInterface
    {
        $this->requests++;
        if ($this->deferred !== null) {
            return $this->deferred->promise();
        }

        [$status, $data] = $this->responses[basename($url)];
        $response = new Response($status, [], json_encode($data));

        return $status < 400 ? \React\Promise\resolve($response) : \React\Promise\reject(new ResponseException($response));
    }
}
