<?php

declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\Media\Domain\Models\MediaConfig;
use Pollora\Media\Infrastructure\WordPress\AttachmentFiles;
use Pollora\Media\Infrastructure\WordPress\PrivateMedia;
use Pollora\Media\Infrastructure\WordPress\PrivateMediaAccess;
use Pollora\Media\Infrastructure\WordPress\StreamWrapper;
use Pollora\Media\Infrastructure\WordPress\WordPressMedia;
use Pollora\Media\Tests\Fixtures\TemporaryStorage;

// 7 is private, 8 is public
beforeEach(function (): void {
    $this->disk = new TemporaryStorage;
    $this->caps = [];
    $this->user = 0;
    Functions\when('get_post_meta')->alias(static fn (int $id): string => $id === 7 ? '1' : '');
    // 7 and 8 are media, the others are pages
    Functions\when('get_post_type')->alias(static fn (int $id): string => in_array($id, [7, 8], true) ? 'attachment' : 'page');
    Functions\when('current_user_can')->alias(fn (string $cap, ?int $id = null): bool => in_array($id === null ? $cap : $cap.':'.$id, $this->caps, true));
    Functions\when('rest_authorization_required_code')->justReturn(401);
    Functions\when('get_current_user_id')->alias(fn (): int => $this->user);
    $this->access = new PrivateMediaAccess(new PrivateMedia($this->disk->storage, new MediaConfig('https://media.client.fr'), new AttachmentFiles));
    $this->handler = ['callback' => [new WP_REST_Attachments_Controller, 'get_item']];
});

afterEach(function (): void {
    StreamWrapper::unregister();
    unset($GLOBALS['wp_query'], $GLOBALS['wpdb'], $GLOBALS['post'], $_POST['post_ID']);
});

it('is hooked by the module, before WordPress redirects the attachment page to the file', function (): void {
    Functions\when('did_action')->justReturn(0);
    Filters\expectAdded('rest_request_before_callbacks')->once()->with(Mockery::type('array'), 10, 3);
    Filters\expectAdded('rest_attachment_query')->once();
    Filters\expectAdded('posts_where')->once()->with(Mockery::type('array'), 10, 2);
    Filters\expectAdded('posts_results')->once()->with(Mockery::type('array'), 10, 2);
    Filters\expectAdded('oembed_request_post_id')->once();
    Actions\expectAdded('template_redirect')->once()->with(Mockery::type('array'), 0);
    Filters\expectAdded('redirect_canonical')->once()->with(Mockery::type('array'), PHP_INT_MAX);
    Actions\expectAdded('wp_ajax_parse-media-shortcode')->once()->with(Mockery::type('array'), 0);

    (new WordPressMedia($this->disk->storage, new MediaConfig('https://media.client.fr')))->register();
});

it('shows a media to anyone when it is public, and a private one to whoever sees the library or edits it', function (int $id, array $caps, bool $allowed): void {
    $this->caps = $caps;

    expect($this->access->allows($id))->toBe($allowed);
})->with([
    'a public media, anonymously' => [8, [], true],
    'a private media, anonymously' => [7, [], false],
    'a private media, someone who sees the library' => [7, ['upload_files'], true],
    'a private media, someone who can edit it' => [7, ['edit_post:7'], true],
    'a private media, someone who can edit another one' => [7, ['edit_post:8'], false],
]);

it('refuses the REST routes of a private media with the status WordPress uses', function (mixed $id): void {
    $result = $this->access->restItem(null, $this->handler, new WP_REST_Request(['id' => $id]));

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->code)->toBe('rest_forbidden')
        ->and($result->data)->toBe(['status' => 401]);
})->with(['a number' => [7], 'a string' => ['7']]);

it('leaves alone a public media, a route with no media, another controller and whoever may see it', function (mixed $handler, mixed $request, array $caps): void {
    $this->caps = $caps;

    expect($this->access->restItem('untouched', $handler ?? $this->handler, $request))->toBe('untouched');
})->with(fn (): array => [
    'a public media' => [null, new WP_REST_Request(['id' => 8]), []],
    'a collection' => [null, new WP_REST_Request, []],
    'another controller' => [['callback' => [new stdClass, 'get_item']], new WP_REST_Request(['id' => 7]), []],
    'a closure' => [['callback' => static fn () => null], new WP_REST_Request(['id' => 7]), []],
    'no handler' => ['nothing', new WP_REST_Request(['id' => 7]), []],
    'no request' => [null, null, []],
    'an editor' => [null, new WP_REST_Request(['id' => 7]), ['upload_files']],
]);

it('marks the collections of whoever does not see the library, whatever the request already says', function (): void {
    expect($this->access->restQuery(['a' => 1]))->toBe(['a' => 1, 'pollora_media_guard' => true]);

    $this->caps = ['upload_files'];
    expect($this->access->restQuery(['a' => 1, 'pollora_media_guard' => true]))->toBe(['a' => 1]);
});

it('takes the private media out of a marked collection only', function (): void {
    $posts = [new WP_Post(7), new WP_Post(8)];

    expect($this->access->results($posts, new WP_Query))->toBe($posts)
        ->and($this->access->results($posts, new WP_Query(['pollora_media_guard' => true])))->toEqual([new WP_Post(8)]);
});

it('leaves the flagged media out in the database too, for the totals, unless a rule decides who is private', function (int $user, int $author): void {
    $this->user = $user;
    $GLOBALS['wpdb'] = $database = new class
    {
        public string $posts = 'wp_posts';

        public string $postmeta = 'wp_postmeta';

        /** @var list<mixed> */
        public array $values = [];

        public function prepare(string $query, mixed ...$values): string
        {
            $this->values = $values;

            return $query;
        }
    };
    $marked = new WP_Query(['pollora_media_guard' => true]);
    Functions\when('has_filter')->justReturn(false);

    expect($this->access->where(' WHERE 1', new WP_Query))->toBe(' WHERE 1')
        ->and($this->access->where(' WHERE 1', $marked))->toStartWith(' WHERE 1 AND (%i.ID NOT IN (SELECT post_id FROM %i')
        ->and($database->values)->toBe(['wp_posts', 'wp_postmeta', '_pollora_media_private', '1', 'wp_posts', $author]);

    Functions\when('has_filter')->justReturn(true);
    expect($this->access->where(' WHERE 1', $marked))->toBe(' WHERE 1');
})->with(['anonymous, never the media without an author' => [0, -1], 'a user, whose own media stay' => [5, 5]]);

it('does not find a single page that is, or names, a private media', function (array $flags, array $vars, array $posts, array $caps, bool $notFound): void {
    $this->caps = $caps;
    $GLOBALS['wp_query'] = $query = new WP_Query($vars);
    foreach ($flags as $flag) {
        $query->{$flag} = true;
    }
    $query->posts = $found = array_map(static fn (int $id): WP_Post => new WP_Post($id), $posts);
    $query->post_count = count($found);
    $query->post = $GLOBALS['post'] = $query->queried_object = $found[0] ?? null;
    Functions\expect('status_header')->times($notFound ? 1 : 0)->with(404);
    Functions\expect('nocache_headers')->times($notFound ? 1 : 0);

    $this->access->attachmentPage();

    expect($query->notFound)->toBe($notFound)
        ->and($query->posts)->toBe($notFound ? [] : $found)
        ->and($query->post_count)->toBe($notFound ? 0 : count($found))
        ->and($query->post)->toBe($notFound ? null : ($found[0] ?? null))
        ->and($query->queried_object)->toBe($notFound ? null : ($found[0] ?? null))
        ->and($GLOBALS['post'])->toBe($notFound ? null : ($found[0] ?? null));
})->with([
    'its attachment page' => [['is_singular', 'is_attachment'], [], [7], [], true],
    'a single post to WordPress, as `?post_type=attachment&p=7` is' => [['is_singular'], ['p' => 7], [7], [], true],
    'found by its name only' => [['is_singular'], [], [7], [], true],
    'asked for with the posts page, which found nothing' => [['is_singular', 'is_attachment'], ['attachment_id' => 7, 'page_id' => 3], [], [], true],
    'a public media' => [['is_singular', 'is_attachment'], ['attachment_id' => 8], [8], [], false],
    'a page' => [['is_singular'], ['page_id' => 3], [3], [], false],
    'a list a theme puts media in' => [[], [], [7], [], false],
    'a list that names it' => [[], ['p' => 7], [7], [], false],
    'an editor' => [['is_singular', 'is_attachment'], ['attachment_id' => 7], [7], ['upload_files'], false],
]);

it('redirects nobody to a private media, its slug or its file', function (array $vars, array $caps, bool $kept): void {
    $this->caps = $caps;
    // As on the 404 WordPress redirects to the permalink of the id asked for
    $GLOBALS['wp_query'] = new WP_Query($vars);

    expect($this->access->canonical('https://client.fr/there'))->toBe($kept ? 'https://client.fr/there' : false);
})->with([
    'p' => [['p' => 7], [], false],
    'page_id' => [['page_id' => '7'], [], false],
    'attachment_id, with a page' => [['attachment_id' => 7, 'page_id' => 3], [], false],
    'a public media' => [['attachment_id' => 8], [], true],
    'a page' => [['page_id' => 3], [], true],
    'nothing asked' => [[], [], true],
    'an editor' => [['p' => 7], ['upload_files'], true],
]);

it('redirects as WordPress says when there is no main query', function (): void {
    expect($this->access->canonical('https://client.fr/there'))->toBe('https://client.fr/there');
});

it('does nothing when `template_redirect` runs with no main query', function (): void {
    Functions\expect('status_header')->never();

    $this->access->attachmentPage();
});

it('renders no media shortcode for a signed-in user who writes nothing', function (?int $post, array $caps, bool $refused): void {
    $this->caps = $caps;
    if ($post !== null) {
        $_POST['post_ID'] = (string) $post;
    }
    Functions\expect('wp_send_json_error')->times($refused ? 1 : 0);

    $this->access->mediaShortcode();
})->with([
    'a subscriber' => [null, [], true],
    'a subscriber naming a post of someone else' => [3, [], true],
    'no post, a capability on post 0' => [0, ['edit_post:0'], true],
    'whoever edits the post' => [3, ['edit_post:3'], false],
    'whoever sees the library' => [null, ['upload_files'], false],
]);

it('leaves alone a query filter another plugin applies without its query', function (): void {
    expect($this->access->where(' WHERE 1'))->toBe(' WHERE 1')
        ->and($this->access->results(null))->toBeNull()
        ->and($this->access->where(null, new WP_Query))->toBeNull();
});

it('gives no oEmbed answer about a private media', function (mixed $id, string $type, mixed $answer): void {
    Functions\when('get_post_type')->justReturn($type);

    expect($this->access->oembed($id))->toBe($answer);
})->with([
    'a private media' => [7, 'attachment', -1],
    'a public media' => [8, 'attachment', 8],
    'a post with the same id' => [7, 'post', 7],
    'nothing found' => [0, 'attachment', 0],
]);

it('keeps a private media whose id is the first of the library', function (): void {
    Functions\when('get_post_meta')->alias(static fn (int $id): string => $id === 1 ? '1' : '');
    Functions\when('get_post_type')->justReturn('attachment');
    $GLOBALS['wp_query'] = new WP_Query(['p' => 1]);

    expect($this->access->restItem(null, $this->handler, new WP_REST_Request(['id' => 1])))->toBeInstanceOf(WP_Error::class)
        ->and($this->access->canonical('https://client.fr/there'))->toBeFalse()
        ->and($this->access->oembed(1))->toBe(-1);
});
