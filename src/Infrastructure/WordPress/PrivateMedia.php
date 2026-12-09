<?php

declare(strict_types=1);

namespace Pollora\Media\Infrastructure\WordPress;

use DateTimeImmutable;
use Pollora\Media\Domain\Contracts\MediaStorage;
use Pollora\Media\Domain\Models\MediaConfig;
use Pollora\Media\Infrastructure\Cast;
use Throwable;

/**
 * Private media: a media flagged private is served through a signed URL that
 * expires, and every other media keeps the plain public URL.
 *
 * Nothing is asked of the disk to know: the flag is a post meta, read with the
 * attachment, and asked once per media in a request. The signature is
 * computed for private media only. The module gives no screen to mark a media
 * private: the `pollora/media/is_private` filter, the `visibility` command, or a
 * plugin calling setPrivate().
 */
final class PrivateMedia
{
    /** The post meta that flags a private media. */
    public const string META = '_pollora_media_private';

    /** @var array<int, bool> */
    private array $known = [];

    /** Set while WordPress works out the URL of a size: it builds it from the URL of the media. */
    private bool $downsizing = false;

    public function __construct(
        private readonly MediaStorage $storage,
        private readonly MediaConfig $config,
        private readonly AttachmentFiles $files,
    ) {}

    public function register(): void
    {
        \add_filter('image_downsize', [$this, 'startDownsize'], 0, 1);
        \add_filter('wp_get_attachment_url', [$this, 'url'], 10, 2);
        \add_filter('wp_get_attachment_image_src', [$this, 'imageSrc'], 10, 2);
        \add_filter('wp_calculate_image_srcset', [$this, 'srcset'], 10, 5);
        \add_filter('wp_generate_attachment_metadata', [$this, 'generated'], 5, 3);
        // Last: what the other callbacks added to the metadata is made private too
        \add_filter('wp_update_attachment_metadata', [$this, 'saving'], PHP_INT_MAX, 2);
        \add_filter('wp_edited_image_metadata', [$this, 'edited'], 10, 3);
    }

    public function isPrivate(int $attachmentId): bool
    {
        return $this->known[$attachmentId] ??= (bool) \apply_filters(
            'pollora/media/is_private',
            Cast::text(\get_post_meta($attachmentId, self::META, true)) === '1',
            $attachmentId,
        );
    }

    /**
     * WordPress builds the URL of a size by replacing the file name in the URL of the media: that
     * one must still be the plain URL, and the size is signed when `wp_get_attachment_image_src` has it.
     */
    public function startDownsize(mixed $short): mixed
    {
        $this->downsizing = true;

        return $short;
    }

    public function url(string|false $url, int $attachmentId): string|false
    {
        if ($this->downsizing || ! is_string($url)) {
            return $url;
        }

        return $this->isPrivate($attachmentId) ? $this->sign($url, $attachmentId) : $url;
    }

    /**
     * @param  array{0: string, 1: int, 2: int, 3: bool}|false  $image
     * @return array{0: string, 1: int, 2: int, 3: bool}|false
     */
    public function imageSrc(array|false $image, int $attachmentId): array|false
    {
        $this->downsizing = false;

        if (! is_array($image) || ! $this->isPrivate($attachmentId)) {
            return $image;
        }

        $image[0] = $this->sign($image[0], $attachmentId);

        return $image;
    }

    /**
     * @param  array<int, array<string, mixed>>|false  $sources
     * @param  array<int, int>  $sizeArray
     * @param  array<string, mixed>  $imageMeta
     * @return array<int, array<string, mixed>>|false
     */
    public function srcset(array|false $sources, array $sizeArray, string $imageSrc, array $imageMeta, int $attachmentId): array|false
    {
        if (! is_array($sources) || ! $this->isPrivate($attachmentId)) {
            return $sources;
        }

        foreach ($sources as $width => $source) {
            $sources[$width]['url'] = $this->sign(Cast::text($source['url']), $attachmentId);
        }

        return $sources;
    }

    /**
     * Whether the media a file belongs to is private, for a request that has only the path of the original.
     * When WordPress cannot say, the file is treated as private: no public size is made of what may not be public.
     */
    public function isPrivateFile(string $file): bool
    {
        /** @var \wpdb|null $wpdb The global WordPress sets, which has no declared type */
        global $wpdb;

        // On a site of a network, the database does not know the media of the other sites, whose files the path may be
        if (! function_exists('get_post_meta') || ! is_object($wpdb) || SiteFolder::current() !== '') {
            return true;
        }

        $id = $wpdb->get_var($wpdb->prepare("SELECT post_id FROM %i WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $wpdb->postmeta, $file));

        // No row and a failed query both read as null: only the first one means the file is not private
        if ($id !== null) {
            return $this->isPrivate((int) $id);
        }

        return $wpdb->last_error !== '' || $this->wasPrivateFile($file);
    }

    /**
     * Whether the file is one a private image had before its edit, which WordPress keeps to restore it: the
     * attached file of that media is another one now.
     */
    private function wasPrivateFile(string $file): bool
    {
        /** @var \wpdb $wpdb The global WordPress sets, which has no declared type */
        global $wpdb;

        $directory = dirname($file) === '.' ? '' : addcslashes(dirname($file), '_%\\').'/';

        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT b.post_id FROM %i b INNER JOIN %i a ON a.post_id = b.post_id AND a.meta_key = '_wp_attached_file' WHERE b.meta_key = '_wp_attachment_backup_sizes' AND b.meta_value LIKE %s AND a.meta_value LIKE %s LIMIT 1",
            $wpdb->postmeta,
            $wpdb->postmeta,
            '%"'.addcslashes(basename($file), '_%\\').'"%',
            $directory.'%',
        ));

        return $id === null ? $wpdb->last_error !== '' : $this->isPrivate((int) $id);
    }

    /**
     * A media created private is private on the disk too, from the start.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function generated(array $metadata, int $attachmentId, string $context = 'create'): array
    {
        if ($context === 'create' && $this->isPrivate($attachmentId)) {
            foreach ($this->setPrivate($attachmentId, true)['failed'] as $file) {
                $this->report($file);
            }
        }

        return $metadata;
    }

    /**
     * WordPress and the module write files of a media after it was made private: an edit, a size made later,
     * a plugin. They are written with the visibility the disk gives every file, and made private when the
     * metadata that tells of them is saved.
     *
     * @internal Callback of `wp_update_attachment_metadata`
     *
     * @param  mixed  $metadata  What is about to be saved
     */
    public function saving(mixed $metadata, int $attachmentId): mixed
    {
        if (! $this->isPrivate($attachmentId)) {
            return $metadata;
        }

        foreach ($this->files->for($attachmentId, is_array($metadata) ? $metadata : null) as $file) {
            try {
                $this->storage->setVisibility($file, 'private');
            } catch (Throwable) {
                $this->report($file);
            }
        }

        return $metadata;
    }

    /**
     * The editor saves an edit of an image as a new media: the one made of a private media is private.
     *
     * @internal Callback of `wp_edited_image_metadata`
     *
     * @param  mixed  $metadata  The metadata of the new media
     */
    public function edited(mixed $metadata, int $newAttachmentId, int $attachmentId): mixed
    {
        if ($this->isPrivate($attachmentId)) {
            $this->setPrivate($newAttachmentId, true);
        }

        return $metadata;
    }

    /**
     * Changes the visibility of every file of a media on the disk, then of the media itself.
     *
     * @return array{changed: list<string>, failed: list<string>}
     */
    public function setPrivate(int $attachmentId, bool $private): array
    {
        $changed = [];
        $failed = [];
        foreach ($this->files->for($attachmentId) as $file) {
            try {
                $this->storage->setVisibility($file, $private ? 'private' : 'public');
                $changed[] = $file;
            } catch (Throwable) {
                $failed[] = $file;
            }
        }

        // WordPress takes the absolute value of the id: a negative one would change the flag of
        // another attachment, and zero is refused. Neither is an attachment, so the flag is left alone.
        if ($attachmentId > 0) {
            $private ? \update_post_meta($attachmentId, self::META, '1') : \delete_post_meta($attachmentId, self::META);
        }

        $this->known[$attachmentId] = $private;

        \do_action('pollora/media/visibility_changed', $attachmentId, $private);

        return ['changed' => $changed, 'failed' => $failed];
    }

    private function report(string $file): void
    {
        \error_log(sprintf('pollora/media: %s of a private media was not made private', $file));
    }

    private function sign(string $url, int $attachmentId): string
    {
        $prefix = $this->config->url.'/';

        if (! str_starts_with($url, $prefix)) {
            return $url;
        }

        $signed = $this->storage->temporaryUrl(substr($url, strlen($prefix)), new DateTimeImmutable($this->config->privateExpiry)) ?? $url;

        return Cast::text(\apply_filters('pollora/media/signed_url', $signed, $attachmentId));
    }
}
