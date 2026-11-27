<?php

declare(strict_types=1);

namespace Pollora\Media\Infrastructure\WordPress;

use Pollora\Media\Infrastructure\Cast;

/**
 * Every file of a media on the disk: the original, each size, the original
 * image of a scaled one and the other companions WordPress records, what it keeps
 * of an image before its edit, and the files a plugin keeps next to it
 * (`pollora/media/attachment_files`). Paths are relative to the library.
 *
 * A media that is not an image (PDF, archive, video, audio) has no file in its
 * metadata: its original is the attached file.
 *
 * WordPress records the files of a site of a network relative to the folder of that site: its folder is put
 * back, except before what a plugin declares, which is relative to the library already.
 */
final class AttachmentFiles
{
    /** The metadata entries that name a file kept beside the original. */
    private const array COMPANIONS = ['original_image', 'source_image', 'animated_video', 'animated_video_poster', 'thumb'];

    /**
     * @param  (\Closure(array<string, mixed>, int): list<string>)|null  $declared  The files of the declared sizes that exist for an original, with its metadata and its id
     */
    public function __construct(private readonly ?\Closure $declared = null) {}

    /**
     * @param  array<array-key, mixed>|null  $metadata  The metadata to read the files from, when it is about to be saved. Default: the saved one
     * @return list<string>
     */
    public function for(int $attachmentId, ?array $metadata = null): array
    {
        $metadata ??= \wp_get_attachment_metadata($attachmentId);
        $metadata = $this->named(is_array($metadata) ? $metadata : []);
        $attached = $this->attachedFile($attachmentId);
        $file = Cast::text($metadata['file'] ?? '') ?: $attached;

        if ($file === '') {
            return $this->declaredBy($attachmentId, []);
        }

        $site = $this->siteFolder();
        $directory = $site.(dirname($file) === '.' ? '' : dirname($file).'/');
        $files = $attached === '' ? [$site.$file] : [$site.$file, $site.$attached];

        foreach ((array) ($metadata['sizes'] ?? []) as $size) {
            $name = $this->fileOf($size);

            if ($name !== null) {
                $files[] = $directory.$name;
            }
        }

        foreach (self::COMPANIONS as $companion) {
            $name = Cast::text($metadata[$companion] ?? '');

            if ($name !== '') {
                $files[] = $directory.$name;
            }
        }

        // The declared sizes are not made for a site of a network: their paths would be those of the main site
        if ($this->declared instanceof \Closure && $site === '') {
            $files = [...$files, ...($this->declared)($metadata, $attachmentId)];
        }

        $files = [...$files, ...$this->beforeEdit($attachmentId, $directory)];

        return $this->declaredBy($attachmentId, array_values(array_unique($files)));
    }

    /**
     * The folder of the current site of a network (`sites/2/`), empty for the main site and a single one.
     */
    private function siteFolder(): string
    {
        $base = Cast::text(\wp_get_upload_dir()['basedir'] ?? '');

        return str_starts_with($base, StreamWrapper::ROOT.'/') ? substr($base, strlen(StreamWrapper::ROOT) + 1).'/' : '';
    }

    /**
     * Attachment metadata, whose keys are names: the same array, typed as such.
     *
     * @param  array<array-key, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function named(array $metadata): array
    {
        $named = [];

        foreach ($metadata as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }

    /**
     * The attached file, when it is a path of the library: not one outside the uploads folder, nor a URL.
     */
    private function attachedFile(int $attachmentId): string
    {
        $file = Cast::text(\get_post_meta($attachmentId, '_wp_attached_file', true));

        return str_starts_with($file, '/') || str_contains($file, '://') ? '' : $file;
    }

    /**
     * What WordPress keeps to restore an edited image: the previous originals and sizes, and the declared
     * sizes that were made of those originals.
     *
     * @return list<string>
     */
    private function beforeEdit(int $attachmentId, string $directory): array
    {
        $backups = \get_post_meta($attachmentId, '_wp_attachment_backup_sizes', true);
        $files = [];

        foreach (is_array($backups) ? $backups : [] as $key => $backup) {
            $name = $this->fileOf($backup);

            if ($name === null) {
                continue;
            }

            $files[] = $directory.$name;

            // The entries of a previous original are `full-orig` and `full-{time of the edit}`
            if ($this->declared instanceof \Closure && $this->siteFolder() === '' && is_array($backup) && str_starts_with((string) $key, 'full-')) {
                $files = [...$files, ...($this->declared)(['file' => $directory.$name, 'width' => $backup['width'] ?? null, 'height' => $backup['height'] ?? null], $attachmentId)];
            }
        }

        return $files;
    }

    private function fileOf(mixed $size): ?string
    {
        return is_array($size) && is_string($size['file'] ?? null) ? $size['file'] : null;
    }

    /**
     * @param  list<string>  $files
     * @return list<string>
     */
    private function declaredBy(int $attachmentId, array $files): array
    {
        $extra = \apply_filters('pollora/media/attachment_files', [], $attachmentId);

        return array_values(array_unique([...$files, ...array_map(static fn (mixed $path): string => ltrim(Cast::text($path), '/'), is_array($extra) ? $extra : [])]));
    }
}
