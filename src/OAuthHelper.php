<?php

namespace GhostZero\Tmi;

use React\Http\HttpServer;
use React\Http\Browser;
use React\Http\Message\Response;
use React\Socket\Server as SocketServer;
use React\EventLoop\Factory;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use Psr\Http\Message\ServerRequestInterface;

class OAuthHelper
{
    private const AUTH_URL = 'https://id.twitch.tv/oauth2/authorize';
    private const TOKEN_URL = 'https://id.twitch.tv/oauth2/token';
    private const VALIDATE_URL = 'https://id.twitch.tv/oauth2/validate';

    private string $clientId;
    private string $clientSecret;
    private int $port;
    private string $tokenFile;
    private int $loginTimeout;
    private ?PromiseInterface $pendingRefresh = null;

    /**
     * @param string $tokenFile Keep this outside of public web directories, since it grants access to the account.
     * @param int $loginTimeout Seconds to wait for the user to authorize the app in the browser.
     */
    public function __construct(
        string $clientId,
        string $clientSecret,
        int $port = 3000,
        string $tokenFile = '.twitch_token.json',
        int $loginTimeout = 300
    ) {
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->port = $port;
        $this->tokenFile = $tokenFile;
        $this->loginTimeout = $loginTimeout;
    }

    /**
     * Returns a valid access token, running the OAuth flow when needed.
     *
     * @param string[] $scopes Required OAuth scopes.
     * @throws \RuntimeException If Twitch cannot be reached to refresh the token, or the OAuth flow fails.
     */
    public function getAccessToken(array $scopes = ['user:read:chat']): string
    {
        $token = $this->loadToken();

        if ($token !== null && ($this->isForeignToken($token) || $this->isMissingScopes($token, $scopes))) {
            $token = null;
        }

        if ($token !== null) {
            $token = $this->reuseToken($token);
        }

        if ($token === null) {
            $token = array_merge($this->runOAuthFlow($scopes), ['client_id' => $this->clientId]);
            $this->saveToken($token);
        }

        return $token['access_token'];
    }

    /**
     * Returns a token provider for the 'access_token' option of EventSubOptions. It refreshes the stored
     * token when needed, so long-running bots keep working. Call getAccessToken() first to authorize.
     */
    public function tokenProvider(): callable
    {
        return function (bool $forceRefresh, LoopInterface $loop) {
            $token = $this->loadToken();

            if ($token === null) {
                throw new \RuntimeException('No stored token found. Call getAccessToken() first.', 401);
            }

            if (!$forceRefresh && !$this->isTokenExpired($token)) {
                return $token['access_token'];
            }

            // Requests that fail at the same time share one refresh.
            if ($this->pendingRefresh === null) {
                $done = false;
                $clear = function () use (&$done) {
                    $done = true;
                    $this->pendingRefresh = null;
                };
                $refresh = $this->refreshToken($token, $loop);
                $refresh->then($clear, $clear);
                if ($done) {
                    return $refresh->then(fn (array $token) => $token['access_token']);
                }
                $this->pendingRefresh = $refresh;
            }

            return $this->pendingRefresh->then(fn (array $token) => $token['access_token']);
        };
    }

    /**
     * Returns the Twitch user ID for the authenticated account, or null if not yet authorized.
     */
    public function getUserId(): ?string
    {
        return $this->loadToken()['user_id'] ?? null;
    }

    /**
     * Returns the Twitch login name for the authenticated account, or null if not yet authorized.
     */
    public function getLogin(): ?string
    {
        return $this->loadToken()['login'] ?? null;
    }

    protected function runOAuthFlow(array $scopes): array
    {
        $loop = Factory::create();
        $state = bin2hex(random_bytes(16));
        $redirectUri = "http://localhost:{$this->port}/callback";

        $authUrl = self::AUTH_URL . '?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', $scopes),
            'state' => $state,
            'force_verify' => 'true',
        ]);

        $browser = new Browser($loop);
        $socket = new SocketServer("127.0.0.1:{$this->port}", $loop);

        $tokenData = null;
        $flowError = null;

        $httpServer = new HttpServer(
            function (ServerRequestInterface $request) use (
                $state, $redirectUri, $browser, $socket, $loop, &$tokenData, &$flowError
            ) {
                parse_str($request->getUri()->getQuery(), $params);

                if (($params['state'] ?? '') !== $state) {
                    return new Response(400, ['Content-Type' => 'text/plain'], 'Invalid state parameter.');
                }

                if (isset($params['error'])) {
                    $flowError = $params['error_description'] ?? $params['error'];
                    $socket->close();
                    $loop->stop();
                    return new Response(400, ['Content-Type' => 'text/plain'], "Authorization denied: {$flowError}");
                }

                $browser->post(self::TOKEN_URL, [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ], http_build_query([
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'code' => $params['code'],
                    'grant_type' => 'authorization_code',
                    'redirect_uri' => $redirectUri,
                ]))->then(
                    function ($response) use ($browser, $socket, $loop, &$tokenData, &$flowError) {
                        $data = json_decode((string) $response->getBody(), true);

                        if (!isset($data['access_token'])) {
                            $flowError = 'Token exchange failed: ' . (string) $response->getBody();
                            $socket->close();
                            $loop->stop();
                            return;
                        }

                        // Fetch user info so caller knows broadcaster_user_id / user_id
                        $browser->get(self::VALIDATE_URL, [
                            'Authorization' => 'OAuth ' . $data['access_token'],
                        ])->then(
                            function ($vResponse) use ($data, $socket, $loop, &$tokenData) {
                                $userInfo = json_decode((string) $vResponse->getBody(), true);
                                $tokenData = array_merge($data, [
                                    'expires_at' => time() + ($data['expires_in'] ?? 3600),
                                    'user_id' => $userInfo['user_id'] ?? null,
                                    'login' => $userInfo['login'] ?? null,
                                ]);
                                $socket->close();
                                $loop->stop();
                            },
                            function () use ($data, $socket, $loop, &$tokenData) {
                                $tokenData = array_merge($data, [
                                    'expires_at' => time() + ($data['expires_in'] ?? 3600),
                                ]);
                                $socket->close();
                                $loop->stop();
                            }
                        );
                    },
                    function (\Exception $e) use ($socket, $loop, &$flowError) {
                        $flowError = $e->getMessage();
                        $socket->close();
                        $loop->stop();
                    }
                );

                return new Response(
                    200,
                    ['Content-Type' => 'text/html'],
                    '<!DOCTYPE html><html><body>' .
                    '<h1>Authorization successful!</h1>' .
                    '<p>You can close this window and return to the terminal.</p>' .
                    '</body></html>'
                );
            }
        );

        $httpServer->listen($socket);

        echo PHP_EOL . "Opening Twitch authorization page in your browser..." . PHP_EOL;
        echo "If it does not open automatically, visit:" . PHP_EOL . PHP_EOL;
        echo "  {$authUrl}" . PHP_EOL . PHP_EOL;
        echo "Waiting for authorization on http://localhost:{$this->port}/callback ..." . PHP_EOL;

        $this->openBrowser($authUrl);

        $loop->addTimer($this->loginTimeout, function () use ($socket, $loop, &$flowError) {
            $flowError = "No authorization received within {$this->loginTimeout} seconds.";
            $socket->close();
            $loop->stop();
        });

        $loop->run();

        if ($flowError !== null) {
            throw new \RuntimeException("OAuth flow failed: {$flowError}");
        }

        if (!isset($tokenData['access_token'])) {
            throw new \RuntimeException('OAuth flow failed: no access token received.');
        }

        echo "Authorized as: " . ($tokenData['login'] ?? 'unknown') .
            " (user_id: " . ($tokenData['user_id'] ?? 'unknown') . ")" . PHP_EOL . PHP_EOL;

        return $tokenData;
    }

    /**
     * Returns the stored token if it still works, refreshing it if needed, or null if the user must log in again.
     */
    private function reuseToken(array $token): ?array
    {
        if (!$this->isTokenExpired($token)) {
            try {
                $info = $this->await(fn (LoopInterface $loop) => $this->validateToken($token['access_token'], $loop));
            } catch (\Exception $e) {
                if ($e->getCode() !== 401) {
                    return $token; // Twitch is unreachable, but the token has not expired yet
                }
                $info = null;
            }

            if ($info !== null) {
                if (($info['client_id'] ?? $this->clientId) !== $this->clientId) {
                    return null;
                }

                $token = $this->withUserInfo($token, $info);
                $this->saveToken($token);
                return $token;
            }
        }

        if (!isset($token['refresh_token'])) {
            return null;
        }

        try {
            return $this->await(fn (LoopInterface $loop) => $this->refreshToken($token, $loop));
        } catch (\Exception $e) {
            if (in_array($e->getCode(), [400, 401], true)) {
                return null;
            }
            throw new \RuntimeException('Token refresh failed: ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Refreshes and stores the token.
     *
     * @return PromiseInterface Resolves with the new token data.
     */
    private function refreshToken(array $token, LoopInterface $loop): PromiseInterface
    {
        if (!isset($token['refresh_token'])) {
            return \React\Promise\reject(new \RuntimeException('The stored token has no refresh token.', 401));
        }

        return $this->request('POST', self::TOKEN_URL, [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ], http_build_query([
            'grant_type' => 'refresh_token',
            'refresh_token' => $token['refresh_token'],
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ]), $loop)->then(function ($response) use ($token, $loop) {
            $data = json_decode((string) $response->getBody(), true);
            if (!isset($data['access_token'])) {
                throw new \RuntimeException('Twitch returned no access token.');
            }

            // The response has no user info, so keep what is already stored.
            $token = array_merge($token, $data, [
                'expires_at' => time() + ($data['expires_in'] ?? 3600),
                'client_id' => $this->clientId,
            ]);
            $this->saveToken($token);

            if (isset($token['user_id'])) {
                return $token;
            }

            return $this->validateToken($token['access_token'], $loop)->then(
                function (array $info) use ($token) {
                    $token = $this->withUserInfo($token, $info);
                    $this->saveToken($token);
                    return $token;
                },
                fn () => $token
            );
        });
    }

    /**
     * @return PromiseInterface Resolves with the token info, rejects with code 401 if the token is invalid.
     */
    private function validateToken(string $accessToken, LoopInterface $loop): PromiseInterface
    {
        return $this->request('GET', self::VALIDATE_URL, [
            'Authorization' => 'OAuth ' . $accessToken,
        ], '', $loop)->then(fn ($response) => json_decode((string) $response->getBody(), true) ?? []);
    }

    private function withUserInfo(array $token, array $info): array
    {
        return array_merge($token, [
            'client_id' => $this->clientId,
            'user_id' => $info['user_id'] ?? $token['user_id'] ?? null,
            'login' => $info['login'] ?? $token['login'] ?? null,
        ]);
    }

    /**
     * @return PromiseInterface Resolves with a ResponseInterface, rejects on 4xx and 5xx responses.
     */
    protected function request(string $method, string $url, array $headers, string $body, LoopInterface $loop): PromiseInterface
    {
        return (new Browser($loop))->request($method, $url, $headers, $body);
    }

    /**
     * Runs an asynchronous operation on its own event loop and returns its result.
     *
     * @param callable $operation Receives the loop and returns a promise.
     */
    private function await(callable $operation): array
    {
        $loop = Factory::create();
        $result = null;
        $error = null;
        $settled = false;

        $operation($loop)->then(
            function (array $value) use (&$result, &$settled, $loop) {
                $result = $value;
                $settled = true;
                $loop->stop();
            },
            function (\Throwable $e) use (&$error, &$settled, $loop) {
                $error = $e;
                $settled = true;
                $loop->stop();
            }
        );

        if (!$settled) {
            $loop->run();
        }

        if ($error !== null) {
            throw $error;
        }

        return $result ?? throw new \RuntimeException('The request did not complete.');
    }

    protected function openBrowser(string $url): void
    {
        // All output must be redirected, otherwise exec() waits until the browser is closed.
        match (PHP_OS_FAMILY) {
            // The first quoted argument is the window title. escapeshellarg() would replace the "%"
            // characters, and the URL is already encoded by http_build_query().
            'Windows' => exec("start \"\" \"{$url}\" >NUL 2>&1"),
            'Darwin'  => exec('open ' . escapeshellarg($url) . ' >/dev/null 2>&1 &'),
            default   => exec('xdg-open ' . escapeshellarg($url) . ' >/dev/null 2>&1 &'),
        };
    }

    private function loadToken(): ?array
    {
        if (!file_exists($this->tokenFile)) {
            return null;
        }

        $data = json_decode(file_get_contents($this->tokenFile), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Stores the token so that only the current user can read it.
     */
    private function saveToken(array $tokenData): void
    {
        $umask = umask(0077);
        try {
            if (file_exists($this->tokenFile)) {
                @chmod($this->tokenFile, 0600);
            }
            $written = file_put_contents($this->tokenFile, json_encode($tokenData, JSON_PRETTY_PRINT), LOCK_EX);
        } finally {
            umask($umask);
        }

        if ($written === false) {
            throw new \RuntimeException("Could not write token file: {$this->tokenFile}");
        }
    }

    private function isTokenExpired(array $tokenData): bool
    {
        if (!isset($tokenData['expires_at'])) {
            return false;
        }
        return time() >= ($tokenData['expires_at'] - 60);
    }

    private function isForeignToken(array $token): bool
    {
        return isset($token['client_id']) && $token['client_id'] !== $this->clientId;
    }

    private function isMissingScopes(array $token, array $requestedScopes): bool
    {
        $stored = $token['scope'] ?? [];
        if (is_string($stored)) {
            $stored = explode(' ', $stored);
        }
        return array_diff($requestedScopes, $stored) !== [];
    }
}
