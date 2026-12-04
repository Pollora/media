<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Pollora\Media\Domain\Exceptions\BunnyRequestFailedException;
use Pollora\Media\Infrastructure\WordPress\WordPressBunnyPullZone;

/*
 * The stand-in for the HTTP API behaves as WordPress does with redirects: unless a request sets `redirection` to 0,
 * it follows them itself and sends the same headers to wherever they lead. `$sent` lists what left the server.
 */

beforeEach(function (): void {
    $this->sent = new ArrayObject;
    Functions\when('is_wp_error')->alias(fn (mixed $value): bool => $value instanceof WP_Error);
    Functions\when('wp_remote_retrieve_response_code')->alias(fn (array $response): int => $response['response']['code']);
    Functions\when('wp_remote_retrieve_body')->alias(fn (array $response): string => $response['body']);
    Functions\when('wp_remote_retrieve_header')->alias(fn (array $response, string $name): mixed => $response['headers'][$name] ?? '');
});

/**
 * @return array{response: array{code: int}, headers: array<string, mixed>, body: string}
 */
function bunnyAnswer(int $code, mixed $location = null): array
{
    return ['response' => ['code' => $code], 'headers' => $location === null ? [] : ['location' => $location], 'body' => '{}'];
}

/**
 * @param  list<array<string, mixed>|WP_Error>  $answers  In turn; the last one is repeated
 */
function redirecting(array $answers, ArrayObject $sent): void
{
    Functions\when('wp_remote_request')->alias(function (string $url, array $args) use (&$answers, $sent): mixed {
        for ($hop = 0; ; $hop++) {
            $sent->append(['url' => $url, 'args' => $args]);
            $answer = count($answers) > 1 ? array_shift($answers) : $answers[0];
            $location = $answer instanceof WP_Error ? null : ($answer['headers']['location'] ?? null);

            if (($args['redirection'] ?? 5) === 0 || ! is_string($location) || $hop === 5) {
                return $answer;
            }

            $url = $location;
        }
    });
}

function writeAClass(): void
{
    (new WordPressBunnyPullZone('the-access-key'))->saveClasses('1234', [['Name' => 'card', 'Properties' => ['width' => '600']]]);
}

it('never sends the access key or the classes to another origin', function (int $status, string $location): void {
    redirecting([bunnyAnswer($status, $location), bunnyAnswer(200)], $this->sent);

    expect(writeAClass(...))->toThrow(BunnyRequestFailedException::class, "Bunny answered {$status} to POST")
        ->and($this->sent)->toHaveCount(1)
        ->and($this->sent[0]['url'])->toBe('https://api.bunny.net/pullzone/1234')
        ->and($this->sent[0]['args']['redirection'])->toBe(0);
})->with([301, 302, 303, 307, 308])->with([
    'another host' => 'https://other.example/pullzone/1234',
    'a host that starts alike' => 'https://api.bunny.net.other.example/pullzone/1234',
    'the host as a user name' => 'https://api.bunny.net@other.example/',
    'another subdomain' => 'https://storage.bunny.net/',
    'another scheme' => 'http://api.bunny.net/pullzone/1234',
    'another port' => 'https://api.bunny.net:8443/pullzone/1234',
    'no scheme' => '//other.example/pullzone/1234',
    'a relative path' => 'pullzone/5678',
    'an empty value' => '',
]);

it('follows no redirect that names no single location', function (mixed $location): void {
    redirecting([bunnyAnswer(302, $location), bunnyAnswer(200)], $this->sent);

    expect(fn () => (new WordPressBunnyPullZone('k'))->classes('1234'))->toThrow(BunnyRequestFailedException::class, '302')
        ->and($this->sent)->toHaveCount(1);
})->with([
    'no header' => [null],
    'two headers' => [['https://api.bunny.net/a', 'https://other.example/b']],
]);

it('follows a redirect within the API, with the access key', function (int $status, string $location): void {
    redirecting([bunnyAnswer($status, $location), bunnyAnswer(200)], $this->sent);

    (new WordPressBunnyPullZone('the-access-key'))->classes('1234');

    expect($this->sent)->toHaveCount(2)
        ->and($this->sent[1]['url'])->toBe('https://api.bunny.net/pullzone/5678')
        ->and($this->sent[1]['args']['headers']['AccessKey'])->toBe('the-access-key')
        ->and($this->sent[1]['args']['redirection'])->toBe(0);
})->with([301, 302, 303, 307, 308])->with([
    'a full URL' => 'https://api.bunny.net/pullzone/5678',
    'a path' => '/pullzone/5678',
]);

it('writes again where a redirect that keeps the method leads', function (int $status): void {
    redirecting([bunnyAnswer($status, '/pullzone/5678'), bunnyAnswer(200)], $this->sent);

    writeAClass();

    expect($this->sent[1]['args']['method'])->toBe('POST')
        ->and($this->sent[1]['args']['headers']['Content-Type'])->toBe('application/json')
        ->and($this->sent[1]['args']['body'])->toBe($this->sent[0]['args']['body']);
})->with([301, 307, 308]);

it('does not take a write answered by a 302 or a 303 for done, even within the API', function (int $status, string $location): void {
    redirecting([bunnyAnswer($status, $location), bunnyAnswer(200)], $this->sent);

    expect(writeAClass(...))->toThrow(BunnyRequestFailedException::class, "Bunny answered {$status} to POST")
        ->and($this->sent)->toHaveCount(1)
        ->and($this->sent[0]['args']['redirection'])->toBe(0);
})->with([302, 303])->with([
    'a full URL' => 'https://api.bunny.net/pullzone/5678',
    'a path' => '/pullzone/5678',
]);

it('does not take such an answer for done either after a redirect it followed', function (int $status): void {
    redirecting([bunnyAnswer(307, '/pullzone/5678'), bunnyAnswer($status, '/pullzone/9'), bunnyAnswer(200)], $this->sent);

    expect(writeAClass(...))->toThrow(BunnyRequestFailedException::class, "Bunny answered {$status} to POST")
        ->and($this->sent)->toHaveCount(2);
})->with([302, 303]);

it('takes no other status for a redirect', function (int $status): void {
    redirecting([bunnyAnswer($status, '/pullzone/5678'), bunnyAnswer(200)], $this->sent);

    try {
        (new WordPressBunnyPullZone('k'))->classes('1234');
    } catch (BunnyRequestFailedException) {
        // A status that is not a success is a refusal.
    }

    expect($this->sent)->toHaveCount(1);
})->with([200, 201, 300, 304, 305, 306, 309, 404]);

it('follows five redirects and no more', function (int $redirects, int $requests, bool $accepted): void {
    redirecting([...array_fill(0, $redirects, bunnyAnswer(307, '/pullzone/1234')), bunnyAnswer(200)], $this->sent);
    $read = fn (): array => (new WordPressBunnyPullZone('k'))->classes('1234');

    $accepted ? expect($read())->toBe([]) : expect($read)->toThrow(BunnyRequestFailedException::class, '307');

    expect($this->sent)->toHaveCount($requests);
})->with([
    'five' => [5, 6, true],
    'six' => [6, 6, false],
]);

it('stops at a redirect that cannot be reached', function (): void {
    redirecting([bunnyAnswer(307, '/pullzone/5678'), new WP_Error('http_request_failed', 'timed out'), bunnyAnswer(200)], $this->sent);

    expect(fn () => (new WordPressBunnyPullZone('k'))->classes('1234'))->toThrow(BunnyRequestFailedException::class, 'timed out')
        ->and($this->sent)->toHaveCount(2);
});
