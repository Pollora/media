<?php

declare(strict_types=1);

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\Media\Application\Services\ImageSizes;
use Pollora\Media\Application\Services\ThumbnailLimits;
use Pollora\Media\Application\Services\ThumbnailService;
use Pollora\Media\Domain\Models\MediaConfig;
use Pollora\Media\Infrastructure\Locking\FlockGenerationLock;
use Pollora\Media\Infrastructure\WordPress\AttachmentFiles;
use Pollora\Media\Infrastructure\WordPress\DeclaredSizes;
use Pollora\Media\Infrastructure\WordPress\MediaCommand;
use Pollora\Media\Infrastructure\WordPress\PrivateMedia;
use Pollora\Media\Infrastructure\WordPress\SizeWarmer;
use Pollora\Media\Tests\Fixtures\FakeImageProcessor;
use Pollora\Media\Tests\Fixtures\SigningStorage;
use Pollora\Media\Tests\Fixtures\TemporaryStorage;

beforeEach(function (): void {
    WP_CLI::reset();
    $this->disk = new TemporaryStorage;
    $this->storage = new SigningStorage($this->disk->storage);
    $this->config = new MediaConfig('https://media.client.fr');
    $this->meta = [];
    $this->metadata = [];
    Functions\when('get_post_meta')->alias(fn (int $id, string $key): mixed => $this->meta[$id][$key] ?? '');
    Functions\when('update_post_meta')->alias(function (int $id, string $key, mixed $value): bool {
        $this->meta[$id][$key] = $value;

        return true;
    });
    Functions\when('delete_post_meta')->justReturn(true);
    Functions\when('wp_get_attachment_metadata')->alias(fn (int $id): mixed => $this->metadata[$id] ?? false);
    $this->private = new PrivateMedia($this->storage, $this->config, new AttachmentFiles);
    $this->put = function (string ...$files): void {
        foreach ($files as $file) {
            $this->disk->storage->write($file, 'x');
        }
    };
});

it('makes private the file of a media that has no file in its metadata', function (mixed $metadata): void {
    $this->meta[7]['_wp_attached_file'] = '2026/10/secret.bin';
    $this->metadata[7] = $metadata;
    ($this->put)('2026/10/secret.bin');

    $report = $this->private->setPrivate(7, true);

    expect($report['changed'])->toBe(['2026/10/secret.bin'])
        ->and($this->storage->visibility('2026/10/secret.bin'))->toBe('private');
})->with([
    'a zip, a video or an audio file' => [['filesize' => 4]],
    'no metadata at all' => [false],
]);

it('makes private the preview images of a PDF beside the PDF', function (): void {
    $this->meta[7]['_wp_attached_file'] = '2026/10/doc.pdf';
    $this->metadata[7] = ['sizes' => ['full' => ['file' => 'doc-pdf.jpg'], 'thumbnail' => ['file' => 'doc-pdf-106x150.jpg']]];
    ($this->put)('2026/10/doc.pdf', '2026/10/doc-pdf.jpg', '2026/10/doc-pdf-106x150.jpg');

    $this->private->setPrivate(7, true);

    expect($this->storage->visibilities)->toHaveCount(3)->each->toBe('private');
});

it('lists the files WordPress keeps of an image before its edit, and the companions it keeps beside it', function (): void {
    $this->meta[7] = [
        '_wp_attached_file' => '2026/10/photo-e1.jpg',
        '_wp_attachment_backup_sizes' => [
            'full-orig' => ['file' => 'photo.jpg', 'width' => 3000, 'height' => 2000],
            'thumbnail-orig' => ['file' => 'photo-150x150.jpg'],
            'broken' => 'not a size',
        ],
    ];
    $this->metadata[7] = ['file' => '2026/10/photo-e1.jpg', 'source_image' => 'photo.heic', 'animated_video' => 'photo.mp4', 'animated_video_poster' => 'photo-poster.jpg', 'thumb' => 'photo-thumb.jpg'];
    $declared = static fn (array $metadata): array => [$metadata['file'].'.card'];

    expect((new AttachmentFiles($declared))->for(7))->toEqualCanonicalizing([
        '2026/10/photo-e1.jpg',
        '2026/10/photo.heic',
        '2026/10/photo.mp4',
        '2026/10/photo-poster.jpg',
        '2026/10/photo-thumb.jpg',
        '2026/10/photo.jpg',
        '2026/10/photo-150x150.jpg',
        '2026/10/photo-e1.jpg.card',
        // the declared sizes of the original as it was before the edit
        '2026/10/photo.jpg.card',
    ]);
});

it('lists once each file of the metadata and of the attached file when they differ, as during an edit', function (): void {
    $this->meta[7]['_wp_attached_file'] = '2026/10/photo-e1.jpg';
    $this->metadata[7] = ['file' => '2026/10/photo.jpg', 'sizes' => ['a' => ['file' => 'photo.jpg']]];

    expect((new AttachmentFiles)->for(7))->toBe(['2026/10/photo.jpg', '2026/10/photo-e1.jpg']);
});

it('asks for the declared sizes of each original kept before an edit, with its dimensions, past a broken entry', function (): void {
    $this->meta[7] = [
        '_wp_attached_file' => '2026/10/photo-e2.jpg',
        '_wp_attachment_backup_sizes' => [
            'broken' => 'not a size',
            'full-orig' => ['file' => 'photo.jpg', 'width' => 3000, 'height' => 2000],
            'full-1700000000000' => ['file' => 'photo-e1.jpg', 'width' => 2000, 'height' => 3000],
            'medium-orig' => ['file' => 'photo-300x200.jpg', 'width' => 300, 'height' => 200],
            12 => ['file' => 'photo-12.jpg'],
        ],
    ];
    $asked = [];
    $declared = function (array $metadata) use (&$asked): array {
        $asked[] = $metadata;

        return [];
    };

    (new AttachmentFiles($declared))->for(7);

    expect($asked)->toBe([
        [],
        ['file' => '2026/10/photo.jpg', 'width' => 3000, 'height' => 2000],
        ['file' => '2026/10/photo-e1.jpg', 'width' => 2000, 'height' => 3000],
    ]);
});

it('leaves out an attached file that is not a path of the library', function (string $attached): void {
    $this->meta[7]['_wp_attached_file'] = $attached;

    expect((new AttachmentFiles)->for(7))->toBe([]);
})->with(['/var/www/outside.pdf', 'https://elsewhere.test/outside.pdf']);

it('finds the files of a media of a site of a network in the folder of that site', function (): void {
    Functions\when('wp_get_upload_dir')->justReturn(['basedir' => 'pollora://uploads/sites/2']);
    $this->meta[7] = [
        '_wp_attached_file' => '2026/10/photo.jpg',
        '_wp_attachment_backup_sizes' => ['full-orig' => ['file' => 'old.jpg', 'width' => 3000, 'height' => 2000]],
    ];
    $this->metadata[7] = ['file' => '2026/10/photo.jpg', 'sizes' => ['thumbnail' => ['file' => 'photo-150x150.jpg']]];
    Filters\expectApplied('pollora/media/attachment_files')->andReturn(['sites/2/2026/10/photo.webp']);
    // A declared size would be looked for in the folder of the main site: none is
    $declared = static fn (): array => ['2026/10/the-main-site.webp'];

    expect((new AttachmentFiles($declared))->for(7))->toBe([
        'sites/2/2026/10/photo.jpg',
        'sites/2/2026/10/photo-150x150.jpg',
        'sites/2/2026/10/old.jpg',
        'sites/2/2026/10/photo.webp',
    ]);
});

it('makes private the files a save of the metadata of a private media tells of', function (): void {
    $this->meta[7] = [PrivateMedia::META => '1', '_wp_attached_file' => '2026/10/photo-e1.jpg'];
    $saved = ['file' => '2026/10/photo-e1.jpg', 'sizes' => ['thumbnail' => ['file' => 'photo-e1-150x150.jpg']]];
    ($this->put)('2026/10/photo-e1.jpg', '2026/10/photo-e1-150x150.jpg', '2026/10/photo-e1.webp');
    Filters\expectApplied('pollora/media/attachment_files')->andReturn(['2026/10/photo-e1.webp']);

    // The metadata is not saved yet: what the filter receives says which files there are
    expect($this->private->saving($saved, 7))->toBe($saved)
        ->and($this->storage->visibilities)->toBe([
            '2026/10/photo-e1.jpg' => 'private',
            '2026/10/photo-e1-150x150.jpg' => 'private',
            '2026/10/photo-e1.webp' => 'private',
        ]);
});

it('touches nothing when the metadata of a public media is saved', function (): void {
    $this->meta[7]['_wp_attached_file'] = '2026/10/photo.jpg';
    ($this->put)('2026/10/photo.jpg');

    $this->private->saving(['file' => '2026/10/photo.jpg'], 7);

    expect($this->storage->visibilities)->toBe([]);
});

it('logs a file the disk refuses to make private, and lets the metadata be saved', function (string $method): void {
    $this->meta[7] = [PrivateMedia::META => '1', '_wp_attached_file' => '2026/10/gone.jpg'];
    $log = tempnam(sys_get_temp_dir(), 'media-log');
    $previous = ini_set('error_log', $log);

    try {
        $method === 'saving' ? $this->private->saving(false, 7) : $this->private->generated([], 7, 'create');
    } finally {
        ini_set('error_log', (string) $previous);
    }

    expect(file_get_contents($log))->toContain('2026/10/gone.jpg', 'not made private');
    unlink($log);
})->with(['saving', 'generated']);

it('hooks the saves of the metadata after the sizes are made, and the copies the editor makes', function (): void {
    Filters\expectAdded('wp_update_attachment_metadata')->once()->with(Mockery::type('array'), PHP_INT_MAX, 2);
    Filters\expectAdded('wp_edited_image_metadata')->once()->with(Mockery::type('array'), 10, 3);

    $this->private->register();
});

it('lists each file once, and as a list, when the metadata and the attached file name the same one', function (): void {
    $this->meta[7]['_wp_attached_file'] = '2026/10/photo.jpg';
    $this->metadata[7] = ['file' => '2026/10/photo.jpg', 'sizes' => ['thumbnail' => ['file' => 'photo-150x150.jpg']]];

    expect((new AttachmentFiles)->for(7))->toBe(['2026/10/photo.jpg', '2026/10/photo-150x150.jpg']);
});

it('makes private the new media the editor saves an edit of a private one as', function (): void {
    $this->meta[7][PrivateMedia::META] = '1';
    $this->meta[8]['_wp_attached_file'] = '2026/10/photo-edited.jpg';
    ($this->put)('2026/10/photo-edited.jpg');
    // Asked while WordPress makes the sizes of the copy, before it is known to come from a private media
    expect($this->private->isPrivate(8))->toBeFalse();

    $this->private->edited(['file' => '2026/10/photo-edited.jpg'], 8, 7);

    expect($this->private->isPrivate(8))->toBeTrue()
        ->and($this->meta[8][PrivateMedia::META])->toBe('1')
        ->and($this->storage->visibility('2026/10/photo-edited.jpg'))->toBe('private');
});

it('leaves the copy of a public media public', function (): void {
    $this->private->edited([], 8, 7);

    expect($this->meta)->toBe([]);
});

it('makes private the sizes of a private media that are there already when the library is warmed', function (): void {
    $sizes = new ImageSizes(fn (): string => 'secret-key');
    $sizes->add('card')->cover(600, 400);
    $metadata = ['file' => '2026/10/photo.jpg', 'width' => 3000, 'height' => 2000, 'sizes' => []];
    $this->metadata[7] = $metadata;
    $declared = new DeclaredSizes($sizes, $this->config, $this->storage, new FakeImageProcessor($this->disk->storage), null, static fn (): bool => true);
    $card = $declared->fileFor($metadata, $sizes->get('card'));
    ($this->put)('2026/10/photo.jpg', $card);
    Functions\when('get_posts')->justReturn([7]);

    $report = (new SizeWarmer($declared, $this->storage))->warm();

    expect($report['made'])->toBe(0)->and($this->storage->visibility($card))->toBe('private');
});

it('repairs a private media left public with the visibility command', function (): void {
    $this->meta[7] = [PrivateMedia::META => '1', '_wp_attached_file' => '2026/10/doc.pdf'];
    $this->metadata[7] = ['filesize' => 1];
    ($this->put)('2026/10/doc.pdf');
    $command = new MediaCommand($this->storage, $this->config, '/nowhere', 'https://nowhere.test', $this->private, new AttachmentFiles);

    $command->visibility(['7'], ['private' => true]);

    expect($this->storage->visibility('2026/10/doc.pdf'))->toBe('private');
});

it('warms the sizes that follow one that is there already', function (): void {
    $sizes = new ImageSizes(fn (): string => 'secret-key');
    $sizes->add('card')->cover(600, 400);
    $sizes->add('wide')->scale(width: 1600);
    $metadata = ['file' => '2026/10/photo.jpg', 'width' => 3000, 'height' => 2000, 'sizes' => []];
    $this->metadata[7] = $metadata;
    $declared = new DeclaredSizes($sizes, $this->config, $this->storage, new FakeImageProcessor($this->disk->storage));
    ($this->put)('2026/10/photo.jpg', $declared->fileFor($metadata, $sizes->get('card')));
    Functions\when('get_posts')->justReturn([7]);
    Functions\when('wp_update_attachment_metadata')->justReturn(true);

    expect((new SizeWarmer($declared, $this->storage))->warm()['made'])->toBe(1);
});

describe('the fallback route', function (): void {
    beforeEach(function (): void {
        $this->sizes = new ImageSizes(fn (): string => 'secret-key');
        $this->sizes->add('card')->cover(600, 400);
        $this->key = $this->sizes->names()->for('2026/10/photo.jpg', $this->sizes->get('card'), 3000, 2000);
        $this->lockDir = sys_get_temp_dir().'/pollora-media-gaps-'.bin2hex(random_bytes(4));
        $this->service = fn (bool $private): ThumbnailService => new ThumbnailService(
            $this->disk->storage,
            $this->sizes,
            new FakeImageProcessor($this->disk->storage),
            new FlockGenerationLock($this->lockDir),
            new ThumbnailLimits(concurrency: 1, wait: 0),
            static fn (string $original): bool => $private,
        );
    });

    afterEach(function (): void {
        array_map(unlink(...), glob($this->lockDir.'/*') ?: []);
        is_dir($this->lockDir) && rmdir($this->lockDir);
    });

    it('serves the file of a size that is there as it is, without making it again', function (): void {
        $this->disk->storage->write('2026/10/photo.jpg', 'original');
        $this->disk->storage->write($this->key, 'made before');

        expect(stream_get_contents(($this->service)(false)->serve($this->key)->body))->toBe('made before');
    });

    it('does not serve the file of a size that is there when the media is private', function (): void {
        ($this->put)('2026/10/photo.jpg', $this->key);

        expect(($this->service)(true)->serve($this->key)->status)->toBe(404)
            ->and(($this->service)(false)->serve($this->key)->status)->toBe(200);
    });

    it('still stands in for a size with another size of the module of the same image', function (string $candidate): void {
        $this->disk->storage->write('2026/10/photo.jpg', 'original');
        $this->disk->storage->write('2026/10/'.$candidate, 'another size');
        $busy = (new FlockGenerationLock($this->lockDir))->slot(1, 0);

        $result = ($this->service)(false)->serve($this->key);

        expect(stream_get_contents($result->body))->toBe('another size');
        $busy?->release();
    })->with(['photo-wide-1600x1067-0123456789ab.jpg', 'photo-hero-640w-640x427-0123456789ab.webp', 'photo-card-600x400-f0250_0750-0123456789ab.webp']);

    it('does not stand in for a size with the file of another media whose name starts the same', function (): void {
        $this->disk->storage->write('2026/10/photo.jpg', 'original');
        $this->disk->storage->write('2026/10/photo-secret-1024x683.jpg', 'another media');
        $busy = (new FlockGenerationLock($this->lockDir))->slot(1, 0);

        $result = ($this->service)(false)->serve($this->key);

        expect(stream_get_contents($result->body))->toBe('original');
        $busy?->release();
    });
});

describe('the media a file belongs to', function (): void {
    beforeEach(function (): void {
        $this->previous = $GLOBALS['wpdb'] ?? null;
        $this->meta[7][PrivateMedia::META] = '1';
        // Answers the query on the attached file with nothing, and the one on the files before an edit with a media
        $GLOBALS['wpdb'] = new class
        {
            public string $postmeta = 'wp_postmeta';

            public string $last_error = '';

            public ?string $attached = null;

            public ?string $beforeEdit = '7';

            public string $failure = '';

            /** @var array<int, mixed> */
            public array $values = [];

            public function prepare(string $query, mixed ...$values): string
            {
                $this->values = $values;

                return $query;
            }

            public function get_var(string $query): ?string
            {
                if (! str_contains($query, '_wp_attachment_backup_sizes')) {
                    return $this->attached;
                }

                $this->last_error = $this->failure;

                return $this->beforeEdit;
            }
        };
    });

    afterEach(function (): void {
        $GLOBALS['wpdb'] = $this->previous;
    });

    it('is private when the file is the one a private image had before its edit', function (): void {
        expect($this->private->isPrivateFile('2026/10/my_photo.jpg'))->toBeTrue()
            ->and($GLOBALS['wpdb']->values)->toBe(['wp_postmeta', 'wp_postmeta', '%"my\\_photo.jpg"%', '2026/10/%']);
    });

    it('is not looked for among the files before an edit when it is the attached file of a media', function (): void {
        $GLOBALS['wpdb']->attached = '8';

        expect($this->private->isPrivateFile('2026/10/photo.jpg'))->toBeFalse();
    });

    it('is public when no media had the file', function (): void {
        $GLOBALS['wpdb']->beforeEdit = null;

        expect($this->private->isPrivateFile('photo.jpg'))->toBeFalse()
            ->and($GLOBALS['wpdb']->values[3])->toBe('%');
    });

    it('is treated as private when that query fails', function (): void {
        $GLOBALS['wpdb']->beforeEdit = null;
        $GLOBALS['wpdb']->failure = 'gone';

        expect($this->private->isPrivateFile('2026/10/photo.jpg'))->toBeTrue();
    });
});
