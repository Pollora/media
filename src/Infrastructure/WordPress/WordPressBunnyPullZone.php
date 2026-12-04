<?php

declare(strict_types=1);

namespace Pollora\Media\Infrastructure\WordPress;

use InvalidArgumentException;
use Pollora\Media\Domain\Contracts\BunnyPullZone;
use Pollora\Media\Domain\Exceptions\BunnyRequestFailedException;
use Pollora\Media\Infrastructure\Cast;
use SensitiveParameter;

/**
 * The pull zone API of Bunny, called with the HTTP API of WordPress. The access key is sent in the
 * `AccessKey` header and nowhere else: not in a URL, not in a message, not to another origin.
 *
 * @see https://bunny.net/docs/reference/pullzonepublic_updatepullzone
 */
final readonly class WordPressBunnyPullZone implements BunnyPullZone
{
    private const string ORIGIN = 'https://api.bunny.net';

    private const string ENDPOINT = self::ORIGIN.'/pullzone/';

    private const int MAX_REDIRECTS = 5;

    public function __construct(#[SensitiveParameter] private string $accessKey) {}

    public function classes(string $pullZone): array
    {
        $body = $this->request('GET', $pullZone);
        $classes = [];

        foreach (is_array($body['OptimizerClasses'] ?? null) ? $body['OptimizerClasses'] : [] as $class) {
            if (is_array($class) && is_string($class['Name'] ?? null)) {
                $properties = [];

                foreach ((array) ($class['Properties'] ?? []) as $property => $value) {
                    $properties[(string) $property] = Cast::text($value);
                }

                $classes[] = ['Name' => $class['Name'], 'Properties' => $properties];
            }
        }

        return $classes;
    }

    public function saveClasses(string $pullZone, array $classes): void
    {
        $this->request('POST', $pullZone, ['OptimizerClasses' => array_map(
            static fn (array $class): array => ['Name' => $class['Name'], 'Properties' => (object) $class['Properties']],
            $classes,
        )]);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<array-key, mixed>
     */
    private function request(string $method, string $pullZone, ?array $payload = null): array
    {
        if (preg_match('/^\d+$/D', $pullZone) !== 1) {
            throw new InvalidArgumentException('The id of a Bunny pull zone is a number.');
        }

        $args = [
            'method' => $method,
            'timeout' => 20,
            'headers' => ['AccessKey' => $this->accessKey, 'Accept' => 'application/json'],
        ];

        if ($payload !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        }

        $response = $this->send(self::ENDPOINT.$pullZone, $args);

        if (\is_wp_error($response)) {
            throw BunnyRequestFailedException::unreachable($response->get_error_message());
        }

        $status = (int) \wp_remote_retrieve_response_code($response);

        if ($status < 200 || $status >= 300) {
            throw BunnyRequestFailedException::refused($status, $method, $pullZone);
        }

        $decoded = json_decode((string) \wp_remote_retrieve_body($response), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * WordPress sends the headers of a request again to wherever a redirect leads, the access key included. Its
     * redirects are therefore turned off and followed here, within the origin of the API. As WordPress does, a 302
     * or a 303 is followed with a GET; the payload is then left out.
     *
     * @param  array{method: string, timeout: int, headers: array<string, string>, body?: string}  $args
     * @return array<array-key, mixed>|\WP_Error The last answer: a redirect that is not followed is returned as is
     */
    private function send(string $url, #[SensitiveParameter] array $args): array|\WP_Error
    {
        $args['redirection'] = 0;
        $response = \wp_remote_request($url, $args);

        for ($followed = 0; $followed < self::MAX_REDIRECTS; $followed++) {
            if (\is_wp_error($response)) {
                break;
            }

            $status = (int) \wp_remote_retrieve_response_code($response);
            $target = in_array($status, [301, 302, 303, 307, 308], true)
                ? $this->withinOrigin(\wp_remote_retrieve_header($response, 'location'))
                : null;

            if ($target === null) {
                break;
            }

            if ($status === 302 || $status === 303) {
                $args['method'] = 'GET';
                unset($args['body'], $args['headers']['Content-Type']);
            }

            $response = \wp_remote_request($target, $args);
        }

        return $response;
    }

    /**
     * The URL a `Location` leads to when it stays on the API: written under its origin, or a path from its root.
     * The comparison is textual: nothing depends on how the transport would read a URL written another way.
     *
     * @param  mixed  $location  A list when the answer has several `Location` headers
     */
    private function withinOrigin(mixed $location): ?string
    {
        if (! is_string($location)) {
            return null;
        }

        if (str_starts_with($location, '/') && ! str_starts_with($location, '//')) {
            return self::ORIGIN.$location;
        }

        return str_starts_with($location, self::ORIGIN.'/') ? $location : null;
    }
}
