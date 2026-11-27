<?php

declare(strict_types=1);

use Pollora\Media\Infrastructure\WordPress\PrivateMediaAccess;
use Pollora\Media\Tests\Integration\Support\Library;

/*
 * Who a real WordPress tells about a private media attached to no post: over REST and over oEmbed.
 */

beforeEach(function (): void {
    $this->media = Library::boot();
    $this->word = 'access'.bin2hex(random_bytes(4));
    wp_set_current_user(1);

    $this->upload = function (string $suffix, int $parent = 0): int {
        $upload = wp_upload_bits($this->word.$suffix.'.pdf', null, '%PDF-1.4');

        return wp_insert_attachment(['post_mime_type' => 'application/pdf', 'post_title' => $this->word.$suffix, 'post_status' => 'inherit'], $upload['file'], $parent);
    };
    $this->secret = ($this->upload)('secret');
    $this->open = ($this->upload)('open');
    $this->media->privateMedia()->setPrivate($this->secret, true);

    $this->rest = static function (string $route, array $params = [], string $method = 'GET'): WP_REST_Response {
        $request = new WP_REST_Request($method, $route);
        $request->set_query_params($params);

        // As the server does for a request over HTTP
        return rest_get_server()->dispatch($request);
    };
    $this->listed = fn (array $params = []): WP_REST_Response => ($this->rest)('/wp/v2/media', ['search' => $this->word] + $params);

    $this->role = static function (string $role): int {
        $id = wp_insert_user(['user_login' => $role.bin2hex(random_bytes(4)), 'user_pass' => wp_generate_password(), 'role' => $role]);
        wp_set_current_user($id);

        return $id;
    };
});

afterEach(function (): void {
    wp_set_current_user(0);
});

it('gives neither a private media nor its count to a visitor or a user who does not see the library', function (?string $role, int $status): void {
    $role === null ? wp_set_current_user(0) : ($this->role)($role);

    foreach (['/wp/v2/media/'.$this->secret, '/WP/V2/MEDIA/'.$this->secret] as $route) {
        expect(($this->rest)($route)->get_status())->toBe($status);
    }

    // The id of the query string is the one WordPress reads
    expect(($this->rest)('/wp/v2/media/'.$this->open, ['id' => $this->secret])->get_status())->toBe($status)
        ->and(($this->rest)('/wp/v2/media/'.$this->open)->get_status())->toBe(200);

    $list = ($this->listed)();
    expect(array_column($list->get_data(), 'id'))->toBe([$this->open])
        ->and((int) $list->get_headers()['X-WP-Total'])->toBe(1);

    expect(($this->listed)(['include' => [$this->secret]])->get_data())->toBe([]);
})->with([
    'a visitor' => [null, 401],
    'a subscriber' => ['subscriber', 403],
    'a contributor' => ['contributor', 403],
]);

it('keeps the media library and the block editor working for whoever can upload', function (string $role): void {
    ($this->role)($role);

    expect(($this->rest)('/wp/v2/media/'.$this->secret)->get_status())->toBe(200)
        ->and(array_column(($this->listed)()->get_data(), 'id'))->toContain($this->secret, $this->open);
})->with(['author', 'editor', 'administrator']);

it('filters the collection when a rule makes a media private', function (): void {
    add_filter('pollora/media/is_private', $rule = fn (bool $private, int $id): bool => $private || $id === $this->open, 10, 2);
    // The flag is asked once per media in a request
    $other = ($this->upload)('ruled');
    remove_filter('pollora/media/is_private', $rule, 10);
    add_filter('pollora/media/is_private', $rule = static fn (bool $private, int $id): bool => $private || $id === $other, 10, 2);
    wp_set_current_user(0);

    try {
        expect(array_column(($this->listed)()->get_data(), 'id'))->toBe([$this->open])
            ->and(($this->rest)('/wp/v2/media/'.$other)->get_status())->toBe(401);
    } finally {
        remove_filter('pollora/media/is_private', $rule, 10);
    }
});

it('does not embed a private media in a post that anyone reads', function (): void {
    require_once ABSPATH.'wp-admin/includes/image.php';
    $post = wp_insert_post(['post_title' => $this->word, 'post_status' => 'publish', 'post_content' => 'x']);
    $upload = wp_upload_bits($this->word.'attached.jpg', null, (string) file_get_contents(Library::jpeg()));
    $attached = wp_insert_attachment(['post_mime_type' => 'image/jpeg', 'post_title' => 'attached', 'post_status' => 'inherit'], $upload['file'], $post);
    wp_update_attachment_metadata($attached, wp_generate_attachment_metadata($attached, $upload['file']));
    $this->media->privateMedia()->setPrivate($attached, true);
    set_post_thumbnail($post, $attached);
    wp_set_current_user(0);

    $response = ($this->rest)('/wp/v2/posts/'.$post);
    $embedded = (string) wp_json_encode(rest_get_server()->response_to_data($response, true)['_embedded'] ?? []);

    expect($embedded)->not->toContain($this->word.'attached')->toContain('rest_forbidden');
});

it('answers no oEmbed request about a private media', function (): void {
    wp_set_current_user(0);
    $ask = fn (int $id): int => ($this->rest)('/oembed/1.0/embed', ['url' => home_url('/?attachment_id='.$id)])->get_status();

    expect($ask($this->secret))->toBe(404)->and($ask($this->open))->toBe(200);
});

it('does not find a private media however the main query reaches it', function (Closure $vars, bool $postsPage): void {
    $page = wp_insert_post(['post_type' => 'page', 'post_title' => 'blog'.$this->word, 'post_status' => 'publish']);
    $parent = wp_insert_post(['post_title' => $this->word, 'post_status' => 'publish', 'post_content' => 'x']);
    $attached = ($this->upload)('attached', $parent);
    $this->media->privateMedia()->setPrivate($attached, true);
    if ($postsPage) {
        add_filter('pre_option_show_on_front', $front = static fn (): string => 'page');
        add_filter('pre_option_page_for_posts', $posts = static fn (): int => $page);
    }
    wp_set_current_user(0);
    $previous = $GLOBALS['wp_query'];

    try {
        $GLOBALS['wp_query'] = $query = new WP_Query;
        $query->query($vars($this->secret, $attached, $page));
        $access = new PrivateMediaAccess($this->media->privateMedia());

        // Both before and after the page is refused: WordPress then redirects a 404 to the media asked for
        expect($access->canonical('https://example.test/there'))->toBeFalse();
        $access->attachmentPage();
        expect($query->is_404())->toBeTrue()->and($query->posts)->toBe([]);
    } finally {
        $GLOBALS['wp_query'] = $previous;
        if ($postsPage) {
            remove_filter('pre_option_show_on_front', $front);
            remove_filter('pre_option_page_for_posts', $posts);
        }
    }
})->with([
    'the type and the id of an attached media' => [static fn (int $secret, int $attached): array => ['post_type' => 'attachment', 'p' => $attached], false],
    'with the posts page' => [static fn (int $secret, int $attached, int $page): array => ['attachment_id' => $secret, 'page_id' => $page], true],
]);

// The suite runs without themes, as a request that does: `template_redirect` never fires then, and feeds are still printed
it('holds no private media in the main query of a feed asked for without themes', function (): void {
    global $wp, $wp_query, $wp_the_query;

    wp_set_current_user(0);
    $previous = [$wp_query, $wp_the_query];

    try {
        $wp_query = $wp_the_query = new WP_Query;
        $wp->main(['attachment_id' => $this->secret, 'feed' => 'rss2', 'withoutcomments' => 1]);

        expect(wp_using_themes())->toBeFalse()
            ->and($wp_query->is_404())->toBeTrue()
            ->and($wp_query->posts)->toBe([]);
    } finally {
        [$wp_query, $wp_the_query] = $previous;
        $wp->query_vars = [];
    }
});
