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
        // As soon as the main query ran, not on `template_redirect`: that one does not fire without themes, and
        // feeds are printed all the same. It is also before `redirect_canonical()`
        \add_action('wp', [$this, 'attachmentPage'], 0);
        \add_filter('oembed_request_post_id', [$this, 'oembed'], PHP_INT_MAX);
        // Last: WordPress redirects to the slug of a media, or to its file, from what the request names
        \add_filter('redirect_canonical', [$this, 'canonical'], PHP_INT_MAX);
        \add_action('wp_ajax_parse-media-shortcode', [$this, 'mediaShortcode'], 0);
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
     *
     * Untyped: these two run on every query, and a plugin may apply their filters without the query.
     */
    public function where(mixed $where, mixed $query = null): mixed
    {
        /** @var \wpdb $wpdb The global WordPress sets, which has no declared type */
        global $wpdb;

        if (! $query instanceof \WP_Query || ! $query->get(self::GUARD) || \has_filter('pollora/media/is_private') !== false) {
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

        return Cast::text($where).Cast::text($clause);
    }

    /**
     * The authority on what a guarded collection returns: the filter included.
     */
    public function results(mixed $posts, mixed $query = null): mixed
    {
        if (! is_array($posts) || ! $query instanceof \WP_Query || ! $query->get(self::GUARD)) {
            return $posts;
        }

        return array_values(array_filter($posts, fn (mixed $post): bool => ! $post instanceof \WP_Post || $this->allows($post->ID)));
    }

    /**
     * A single page that is, or names, a private media is not found: the attachment page, its embed and its feed.
     *
     * Neither `is_attachment()` nor the queried object tell them all: `?post_type=attachment&p=N` is a single post
     * to WordPress, and with the posts page in the query the queried object is that page.
     */
    public function attachmentPage(): void
    {
        /** @var \WP_Query|null $wp_query The main query */
        global $wp_query;

        if (! $wp_query instanceof \WP_Query || (! $wp_query->is_singular && ! $wp_query->is_attachment) || ! $this->withholds($wp_query)) {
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
     * No redirection from a request that names a private media: the target is its slug or, when WordPress has no
     * attachment pages, its file, with a signed URL.
     */
    public function canonical(mixed $url): mixed
    {
        /** @var \WP_Query|null $wp_query The main query */
        global $wp_query;

        return $wp_query instanceof \WP_Query && $this->withholds($wp_query) ? false : $url;
    }

    /**
     * WordPress renders any shortcode a signed-in user sends it, `[gallery ids="N"]` included, whatever their
     * role. The editor sends the post it edits: without one they can edit, only users of the library are answered.
     */
    public function mediaShortcode(): void
    {
        $postId = Cast::integer($_POST['post_ID'] ?? 0);

        if (\current_user_can('upload_files') || ($postId > 0 && \current_user_can('edit_post', $postId))) {
            return;
        }

        \wp_send_json_error();
    }

    /**
     * Whether the query names a private media the user may not see, or is a single page that found one. What a
     * list shows is the choice of whoever lists it.
     */
    private function withholds(\WP_Query $query): bool
    {
        $ids = array_map(static fn (string $name): int => Cast::integer($query->get($name)), ['attachment_id', 'p', 'page_id']);

        foreach ($query->is_singular || $query->is_attachment ? (array) $query->posts : [] as $post) {
            $ids[] = $post instanceof \WP_Post ? $post->ID : 0;
        }

        foreach ($ids as $id) {
            if ($id > 0 && \get_post_type($id) === 'attachment' && ! $this->allows($id)) {
                return true;
            }
        }

        return false;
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
