<?php

declare(strict_types=1);

use Pollora\Media\Tests\Integration\Support\Library;

/*
 * Private media on a real WordPress: what core writes, and when. The disk is a local one, where a private file
 * is one the others cannot read.
 */

function publicFiles(string $stem): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(Library::root(), FilesystemIterator::SKIP_DOTS)) as $file) {
        clearstatcache(true, $file->getPathname());

        if (str_starts_with($file->getFilename(), $stem) && ($file->getPerms() & 0004) !== 0) {
            $files[] = $file->getFilename();
        }
    }

    return $files;
}

function uploadMedia(string $name, string $bytes, string $mime): int
{
    $upload = wp_upload_bits($name, null, $bytes);
    $id = wp_insert_attachment(['post_mime_type' => $mime, 'post_title' => $name, 'post_status' => 'inherit'], $upload['file']);
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $upload['file']));

    return $id;
}

function photo(): string
{
    $image = imagecreatetruecolor(2000, 1500);
    ob_start();
    imagejpeg($image);

    return (string) ob_get_clean();
}

beforeEach(function (): void {
    $this->media = Library::boot();

    foreach (['image', 'image-edit', 'file', 'media'] as $file) {
        require_once ABSPATH.'wp-admin/includes/'.$file.'.php';
    }

    wp_set_current_user(1);
    $this->stem = 'private'.bin2hex(random_bytes(4));
    $this->edit = function (int $id): void {
        $_REQUEST['history'] = wp_slash((string) wp_json_encode([['r' => 90]]));
        $_REQUEST['target'] = 'all';
        $_REQUEST['do'] = 'save';
        wp_save_image($id);
        unset($_REQUEST['history'], $_REQUEST['target'], $_REQUEST['do']);
    };
});

it('makes private a PDF, an archive, a video and an audio file created private', function (string $extension, string $mime): void {
    add_filter('pollora/media/is_private', $all = static fn (): bool => true);

    try {
        uploadMedia($this->stem.'.'.$extension, 'secret', $mime);
    } finally {
        remove_filter('pollora/media/is_private', $all);
    }

    expect(publicFiles($this->stem))->toBe([]);
})->with([['pdf', 'application/pdf'], ['zip', 'application/zip'], ['mp4', 'video/mp4'], ['mp3', 'audio/mpeg']]);

it('keeps private what an edit, a later making of the sizes and a copy of the editor write', function (): void {
    add_filter('intermediate_image_sizes_advanced', $none = static fn (): array => [], 200);
    $id = uploadMedia($this->stem.'.jpg', photo(), 'image/jpeg');
    remove_filter('intermediate_image_sizes_advanced', $none, 200);
    $this->media->privateMedia()->setPrivate($id, true);

    wp_update_image_subsizes($id);
    expect(publicFiles($this->stem))->toBe([]);

    ($this->edit)($id);
    expect(get_post_meta($id, '_wp_attached_file', true))->toContain('-e')
        ->and(publicFiles($this->stem))->toBe([]);

    $request = new WP_REST_Request('POST', "/wp/v2/media/{$id}/edit");
    $request->set_body_params(['src' => Library::URL.'/'.get_post_meta($id, '_wp_attached_file', true), 'rotation' => 90]);
    $response = rest_do_request($request);

    expect($response->get_status())->toBe(201)
        ->and($this->media->privateMedia()->isPrivate($response->get_data()['id']))->toBeTrue()
        ->and(publicFiles($this->stem))->toBe([]);
});

it('does not serve through the fallback route the sizes of the original a private image had before its edit', function (): void {
    $id = uploadMedia($this->stem.'.jpg', photo(), 'image/jpeg');
    $this->media->privateMedia()->setPrivate($id, true);
    $sizes = $this->media->declaredSizes();
    $metadata = wp_get_attachment_metadata($id);
    $square = $sizes->fileFor($metadata, $sizes->specs()['square']);
    $card = $sizes->fileFor($metadata, $sizes->specs()['card']);
    expect($this->media->thumbnailService()->serve($square)->status)->toBe(404);

    ($this->edit)($id);

    expect($this->media->thumbnailService()->serve($square)->status)->toBe(404)
        ->and($this->media->thumbnailService()->serve($card)->status)->toBe(404)
        ->and(publicFiles($this->stem))->toBe([]);
});

it('repairs the files left public of a media edited before it was made private', function (): void {
    $id = uploadMedia($this->stem.'.jpg', photo(), 'image/jpeg');
    ($this->edit)($id);
    // Flagged without a change on the disk, as the files left by an earlier version are
    update_post_meta($id, '_pollora_media_private', '1');
    expect(publicFiles($this->stem))->toContain($this->stem.'.jpg');

    $report = $this->media->privateMedia()->setPrivate($id, true);

    expect($report['failed'])->toBe([])->and(publicFiles($this->stem))->toBe([]);
});
