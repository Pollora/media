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
    Functions\when('current_user_can')->alias(fn (string $cap, ?int $id = null): bool => in_array($id === null ? $cap : $cap.':'.$id, $this->caps, true));
    Functions\when('rest_authorization_required_code')->justReturn(401);
    Functions\when('get_current_user_id')->alias(fn (): int => $this->user);
    $this->access = new PrivateMediaAccess(new PrivateMedia($this->disk->storage, new MediaConfig('https://media.client.fr'), new AttachmentFiles));
    $this->handler = ['callback' => [new WP_REST_Attachments_Controller, 'get_item']];
});

afterEach(function (): void {
    StreamWrapper::unregister();
    unset($GLOBALS['wp_query'], $GLOBALS['wpdb']);
});

it('is hooked by the module, before WordPress redirects the attachment page to the file', function (): void {
    Functions\when('did_action')->justReturn(0);
    Filters\expectAdded('rest_request_before_callbacks')->once()->with(Mockery::type('array'), 10, 3);
    Filters\expectAdded('rest_attachment_query')->once();
    Filters\expectAdded('posts_where')->once()->with(Mockery::type('array'), 10, 2);
    Filters\expectAdded('posts_results')->once()->with(Mockery::type('array'), 10, 2);
    Filters\expectAdded('oembed_request_post_id')->once();
    Actions\expectAdded('template_redirect')->once()->with(Mockery::type('array'), 0);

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

it('does not find the attachment page of a private media', function (bool $attachment, int $id, array $caps, bool $notFound): void {
    $this->caps = $caps;
    $GLOBALS['wp_query'] = $query = new WP_Query;
    $query->posts = [$post = new WP_Post($id)];
    $query->post_count = 1;
    $query->post = $GLOBALS['post'] = $query->queried_object = $post;
    Functions\when('is_attachment')->justReturn($attachment);
    Functions\when('get_queried_object_id')->justReturn($id);
    Functions\expect('status_header')->times($notFound ? 1 : 0)->with(404);
    Functions\expect('nocache_headers')->times($notFound ? 1 : 0);

    $this->access->attachmentPage();

    expect($query->notFound)->toBe($notFound)
        ->and($query->posts)->toBe($notFound ? [] : [$post])
        ->and($query->post_count)->toBe($notFound ? 0 : 1)
        ->and($query->post)->toBe($notFound ? null : $post)
        ->and($query->queried_object)->toBe($notFound ? null : $post)
        ->and($GLOBALS['post'])->toBe($notFound ? null : $post);
    unset($GLOBALS['post']);
})->with([
    'a private media' => [true, 7, [], true],
    'a public media' => [true, 8, [], false],
    'another page' => [false, 7, [], false],
    'an editor' => [true, 7, ['upload_files'], false],
]);

it('gives no oEmbed answer about a private media', function (mixed $id, string $type, mixed $answer): void {
    Functions\when('get_post_type')->justReturn($type);

    expect($this->access->oembed($id))->toBe($answer);
})->with([
    'a private media' => [7, 'attachment', -1],
    'a public media' => [8, 'attachment', 8],
    'a post with the same id' => [7, 'post', 7],
    'nothing found' => [0, 'attachment', 0],
]);
