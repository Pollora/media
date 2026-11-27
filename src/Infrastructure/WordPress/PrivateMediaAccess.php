<?php

declare(strict_types=1);

namespace Pollora\Media\Infrastructure\WordPress;

use Pollora\Media\Infrastructure\Cast;

/**
 * Who WordPress itself tells about a private media. It shows an attachment that is not attached to a post to
 * anyone, with its URL, which is signed for whoever asks: over REST, on the attachment page and its embed,
 * and in the oEmbed answer.
 *
 * Those are kept to the users the media library of WordPress shows every media to (`upload_files`), and to
 * whoever can edit the media. A page that displays a private media still hands its signed URL to its visitors:
 * this does not decide who may read that page.
 *
 * @internal
 */
final readonly class PrivateMediaAccess
{
    /** The query variable that marks a REST collection to filter. */
    private const string GUARD = 'pollora_media_guard';

    public function __construct(private PrivateMedia $private) {}

    public function register(): void
    {
        \add_filter('rest_request_before_callbacks', [$this, 'restItem'], 10, 3);
        \add_filter('rest_attachment_query', [$this, 'restQuery'], PHP_INT_MAX);
        \add_filter('posts_where', [$this, 'where'], 10, 2);
        \add_filter('posts_results', [$this, 'results'], 10, 2);
        // Before `redirect_canonical()`, which sends the attachment page to the URL of the file
        \add_action('template_redirect', [$this, 'attachmentPage'], 0);
        \add_filter('oembed_request_post_id', [$this, 'oembed'], PHP_INT_MAX);
    }

    public function allows(int $attachmentId): bool
    {
        return ! $this->private->isPrivate($attachmentId)
            || \current_user_can('upload_files')
            || \current_user_can('edit_post', $attachmentId);
    }

    /**
     * Every route of one media: `/wp/v2/media/{id}`, and what is asked of it. The handler and the id are the
     * ones WordPress is about to use, so no spelling of the path goes around.
     */
    public function restItem(mixed $response, mixed $handler, mixed $request): mixed
    {
        $callback = is_array($handler) ? ($handler['callback'] ?? null) : null;

        if (! is_array($callback) || ! ($callback[0] ?? null) instanceof \WP_REST_Attachments_Controller || ! $request instanceof \WP_REST_Request) {
            return $response;
        }

        $id = Cast::integer($request['id']);

        if ($id <= 0 || $this->allows($id)) {
            return $response;
        }

        return new \WP_Error('rest_forbidden', 'Sorry, you are not allowed to view this media.', ['status' => \rest_authorization_required_code()]);
    }

    /**
     * Marks the query of a REST collection of media, for a user who does not see every media.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function restQuery(array $args): array
    {
        if (\current_user_can('upload_files')) {
            unset($args[self::GUARD]);

            return $args;
        }

        $args[self::GUARD] = true;

        return $args;
    }

    /**
     * Leaves the flagged media out in the database, so the totals of the collection do not count them: a search
     * would tell that a private media matches. A `pollora/media/is_private` rule cannot be written in SQL, and may
     * make a flagged media public: with one, the results alone are filtered.
     */
    public function where(string $where, \WP_Query $query): string
    {
        /** @var \wpdb $wpdb The global WordPress sets, which has no declared type */
        global $wpdb;

        if (! $query->get(self::GUARD) || \has_filter('pollora/media/is_private') !== false) {
            return $where;
        }

        $clause = $wpdb->prepare(
            ' AND (%i.ID NOT IN (SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s) OR %i.post_author = %d)',
            $wpdb->posts,
            $wpdb->postmeta,
            PrivateMedia::META,
            '1',
            $wpdb->posts,
            // No post has this author: an anonymous request (user 0) must not match the media without one
            \get_current_user_id() ?: -1,
        );

        return $where.Cast::text($clause);
    }

    /**
     * The authority on what a guarded collection returns: the filter included.
     *
     * @param  array<int, mixed>  $posts
     * @return array<int, mixed>
     */
    public function results(array $posts, \WP_Query $query): array
    {
        if (! $query->get(self::GUARD)) {
            return $posts;
        }

        return array_values(array_filter($posts, fn (mixed $post): bool => ! $post instanceof \WP_Post || $this->allows($post->ID)));
    }

    /**
     * The attachment page of a private media, its embed and its feed are not found.
     */
    public function attachmentPage(): void
    {
        /** @var \WP_Query $wp_query The main query */
        global $wp_query;

        if (! \is_attachment() || $this->allows((int) \get_queried_object_id())) {
            return;
        }

        // `set_404()` keeps what the query found, which the feed and the embed would still print
        $wp_query->set_404();
        $wp_query->posts = [];
        $wp_query->post_count = 0;
        $wp_query->found_posts = 0;
        $wp_query->post = null;
        $wp_query->queried_object = null;
        $wp_query->queried_object_id = null;
        $GLOBALS['post'] = null;
        \status_header(404);
        \nocache_headers();
    }

    /**
     * The oEmbed answer for an image gives the URL of a thumbnail of it. Not 0 for no post: WordPress would take
     * the current one.
     */
    public function oembed(mixed $postId): mixed
    {
        $id = Cast::integer($postId);

        return $id > 0 && \get_post_type($id) === 'attachment' && ! $this->allows($id) ? -1 : $postId;
    }
}
