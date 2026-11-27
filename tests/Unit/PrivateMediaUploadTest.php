<?php

declare(strict_types=1);

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\Media\Application\Services\ImageSizes;
use Pollora\Media\Domain\Models\FocalPoint;
use Pollora\Media\Domain\Models\MediaConfig;
use Pollora\Media\Infrastructure\WordPress\DeclaredSizes;
use Pollora\Media\Infrastructure\WordPress\FocalPoints;
use Pollora\Media\Infrastructure\WordPress\SizeWarmer;
use Pollora\Media\Infrastructure\WordPress\StreamWrapper;
use Pollora\Media\Infrastructure\WordPress\WordPressMedia;
use Pollora\Media\Tests\Fixtures\FakeImageProcessor;
use Pollora\Media\Tests\Fixtures\SigningStorage;
use Pollora\Media\Tests\Fixtures\TemporaryStorage;

/*
 * An upload, as WordPress runs it: every callback of `wp_generate_attachment_metadata` the module added,
 * in the order of their priorities, each receiving what the previous one returned.
 */

afterEach(function (): void {
    StreamWrapper::unregister();
});

it('leaves no file of a media created private readable by the public, the sizes made at upload included', function (): void {
    $disk = new TemporaryStorage;
    $storage = new SigningStorage($disk->storage);
    $disk->storage->write('2026/10/photo.jpg', 'original');
    $sizes = new ImageSizes(fn (): string => 'secret-key');
    $sizes->add('card')->cover(600, 400)->eager();
    $metadata = ['file' => '2026/10/photo.jpg', 'width' => 3000, 'height' => 2000, 'sizes' => []];
    Functions\when('did_action')->justReturn(0);
    Functions\when('get_post_meta')->justReturn('');
    Functions\when('update_post_meta')->justReturn(true);
    // As during an upload: what the filter returns is not saved yet
    Functions\when('wp_get_attachment_metadata')->justReturn($metadata);
    Filters\expectApplied('pollora/media/is_private')->andReturn(true);
    $callbacks = [];
    Filters\expectAdded('wp_generate_attachment_metadata')->zeroOrMoreTimes()->whenHappen(function (callable $callback, int $priority = 10) use (&$callbacks): void {
        $callbacks[$priority][] = $callback;
    });

    (new WordPressMedia($storage, new MediaConfig('https://media.client.fr'), null, $sizes, new FakeImageProcessor($storage)))->register();
    ksort($callbacks);

    foreach (array_merge(...$callbacks) as $callback) {
        $metadata = $callback($metadata, 7, 'create');
    }

    $files = array_column(array_filter($disk->storage->list('', true), static fn (array $entry): bool => $entry['type'] === 'file'), 'path');

    expect($files)->toHaveCount(2);

    foreach ($files as $file) {
        expect($storage->visibility($file))->toBe('private', $file);
    }
});

describe('the sizes made after the upload of a private media', function (): void {
    beforeEach(function (): void {
        $this->disk = new TemporaryStorage;
        $this->storage = new SigningStorage($this->disk->storage);
        $this->disk->storage->write('2026/10/photo.jpg', 'original');
        $this->sizes = new ImageSizes(fn (): string => 'secret-key');
        $this->sizes->add('card')->cover(600, 400)->eager();
        $this->metadata = ['file' => '2026/10/photo.jpg', 'width' => 3000, 'height' => 2000, 'sizes' => []];
        $this->private = true;
        $this->postMeta = '';
        Functions\when('get_post_meta')->alias(fn (): mixed => $this->postMeta);
        Functions\when('wp_get_attachment_metadata')->justReturn($this->metadata);
        Functions\when('wp_update_attachment_metadata')->justReturn(true);
        $this->declared = new DeclaredSizes($this->sizes, new MediaConfig('https://m.test'), $this->storage, new FakeImageProcessor($this->storage), null, fn (int $id): bool => $this->private, new FocalPoints);
        $this->card = $this->declared->fileFor($this->metadata, $this->sizes->get('card'));
    });

    it('are private when its image is edited', function (): void {
        $edited = ['file' => '2026/10/photo-e1.jpg', 'width' => 2000, 'height' => 2000, 'sizes' => []];
        $this->disk->storage->write('2026/10/photo-e1.jpg', 'edited');

        $this->declared->remake($edited, 7);

        expect($this->storage->visibility($this->declared->fileFor($edited, $this->sizes->get('card'))))->toBe('private');
    });

    it('are private when its focal point moves', function (): void {
        $this->postMeta = ['x' => 0.25, 'y' => 0.75];

        $this->declared->focalChanged(1, 7, '_pollora_focal_point');

        expect($this->storage->visibility($this->declared->fileFor($this->metadata, $this->sizes->get('card'), new FocalPoint(0.25, 0.75))))->toBe('private');
    });

    it('are private when the library is warmed', function (): void {
        Functions\when('get_posts')->justReturn([7]);

        (new SizeWarmer($this->declared, $this->storage))->warm();

        expect($this->storage->visibility($this->card))->toBe('private');
    });

    it('are left as the disk makes them for a public media', function (): void {
        $this->private = false;

        $this->declared->generate($this->metadata, 7);

        expect($this->storage->visibilities)->toBe([]);
    });

    it('do not fail the upload when the disk refuses the visibility, and the log says so', function (): void {
        // This storage refuses the visibility of a file it does not hold, as a disk without access lists would
        $storage = new SigningStorage((new TemporaryStorage)->storage);
        $declared = new DeclaredSizes($this->sizes, new MediaConfig('https://m.test'), $storage, new FakeImageProcessor($this->disk->storage), null, static fn (int $id): bool => true);
        $log = tempnam(sys_get_temp_dir(), 'media-log');
        $previous = ini_set('error_log', $log);

        try {
            $metadata = $declared->generate($this->metadata, 7);
        } finally {
            ini_set('error_log', (string) $previous);
        }

        expect($metadata['sizes'])->toHaveKey('card')
            ->and(file_get_contents($log))->toContain($this->card, 'not made private');
        unlink($log);
    });
});
