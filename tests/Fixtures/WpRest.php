<?php

declare(strict_types=1);

namespace {
    // The classes of WordPress the access to private media looks at: only what it reads of them.
    if (! class_exists('WP_Post', false)) {
        final class WP_Post
        {
            public function __construct(public int $ID = 0) {}
        }
    }

    if (! class_exists('WP_Query', false)) {
        class WP_Query
        {
            /** @var array<string, mixed> */
            public array $vars = [];

            public bool $notFound = false;

            public bool $is_singular = false;

            public bool $is_attachment = false;

            /** @var array<int, mixed> */
            public array $posts = [];

            public int $post_count = 0;

            public int $found_posts = 0;

            public mixed $post = null;

            public mixed $queried_object = null;

            public mixed $queried_object_id = null;

            /** @param array<string, mixed> $vars */
            public function __construct(array $vars = [])
            {
                $this->vars = $vars;
            }

            public function get(string $name): mixed
            {
                return $this->vars[$name] ?? '';
            }

            public function set_404(): void
            {
                $this->notFound = true;
            }
        }
    }

    if (! class_exists('WP_Error', false)) {
        final class WP_Error
        {
            /** @param array<string, mixed> $data */
            public function __construct(public string $code = '', public string $message = '', public array $data = []) {}

            public function get_error_message(): string
            {
                return $this->message;
            }
        }
    }

    if (! class_exists('WP_REST_Request', false)) {
        /** @implements ArrayAccess<string, mixed> */
        final class WP_REST_Request implements ArrayAccess
        {
            /** @param array<string, mixed> $params */
            public function __construct(private array $params = []) {}

            public function offsetExists(mixed $offset): bool
            {
                return isset($this->params[$offset]);
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $this->params[$offset] ?? null;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                $this->params[$offset] = $value;
            }

            public function offsetUnset(mixed $offset): void
            {
                unset($this->params[$offset]);
            }
        }
    }

    if (! class_exists('WP_REST_Attachments_Controller', false)) {
        class WP_REST_Attachments_Controller
        {
            public function get_item(): void {}
        }
    }
}
