<?php

declare(strict_types=1);

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\Media\Application\Services\ImageSizes;
use Pollora\Media\Application\Services\SizePruner;
use Pollora\Media\Application\Services\ThumbnailExporter;
use Pollora\Media\Application\Services\ThumbnailLimits;
use Pollora\Media\Domain\Models\MediaConfig;
use Pollora\Media\Domain\Models\ThumbnailDriverSettings;
use Pollora\Media\Infrastructure\ThumbnailDrivers;
use Pollora\Media\Infrastructure\WordPress\AttachmentFiles;
use Pollora\Media\Infrastructure\WordPress\DeclaredSizes;
use Pollora\Media\Infrastructure\WordPress\PrivateMedia;
use Pollora\Media\Infrastructure\WordPress\SizeWarmer;
use Pollora\Media\Infrastructure\WordPress\StreamWrapper;
use Pollora\Media\Infrastructure\WordPress\ThumbsCommand;
use Pollora\Media\Infrastructure\WordPress\WordPressMedia;
use Pollora\Media\Tests\Fixtures\FakeImageProcessor;
use Pollora\Media\Tests\Fixtures\TemporaryStorage;

beforeEach(function (): void {
    $this->disk = new TemporaryStorage;
    $this->config = new MediaConfig('https://media.client.fr');
    $this->sizes = new ImageSizes(fn (): string => 'secret-key');
    $this->sizes->add('card')->cover(600, 400)->eager();
    $this->declared = new DeclaredSizes($this->sizes, $this->config, $this->disk->storage, new FakeImageProcessor($this->disk->storage));
    $this->metadata = ['file' => '2026/10/photo.jpg', 'width' => 3000, 'height' => 2000, 'sizes' => []];
    // The main site has an image of the same name, and its size
    $this->card = $this->declared->fileFor($this->metadata, $this->sizes->get('card'));
    $this->disk->storage->write('2026/10/photo.jpg', 'main');
    $this->disk->storage->write($this->card, 'main card');
    Functions\when('get_post_meta')->justReturn('');
    Functions\when('wp_get_attachment_metadata')->justReturn($this->metadata);
});

afterEach(function (): void {
    StreamWrapper::unregister();
});

it('leaves the declared sizes of the main site alone from a site of a network, whose sizes would have the same paths', function (): void {
    Functions\when('wp_get_upload_dir')->justReturn(['basedir' => 'pollora://uploads/sites/2']);

    expect($this->declared->existingFiles($this->metadata))->toBe([])
        ->and($this->declared->generate($this->metadata, 7))->toBe($this->metadata)
        ->and($this->declared->make($this->metadata, $this->sizes->get('card')))->toBeNull()
        ->and($this->declared->downsize(false, 7, 'card'))->toBeFalse()
        ->and($this->declared->srcset([1 => ['url' => 'x']], [], $this->card, $this->metadata, 7))->toBe([1 => ['url' => 'x']]);
});

it('makes and finds them on the main site', function (): void {
    expect($this->declared->existingFiles($this->metadata))->toBe([$this->card])
        ->and($this->declared->generate($this->metadata, 7)['sizes'])->toHaveKey('card');
});

it('serves no size on demand from a site of a network, whose database does not know the media of the others', function (): void {
    Functions\when('wp_get_upload_dir')->justReturn(['basedir' => 'pollora://uploads/sites/2']);
    $previous = $GLOBALS['wpdb'] ?? null;
    $GLOBALS['wpdb'] = new stdClass;

    try {
        expect((new PrivateMedia($this->disk->storage, $this->config, new AttachmentFiles))->isPrivateFile('2026/10/photo.jpg'))->toBeTrue();
    } finally {
        $GLOBALS['wpdb'] = $previous;
    }
});

it('does not let WordPress empty the whole library when it deletes a site whose uploads are its root', function (string $dir, string $given): void {
    $log = tempnam(sys_get_temp_dir(), 'media-log');
    $previous = ini_set('error_log', $log);

    try {
        expect((new WordPressMedia($this->disk->storage, $this->config, null, $this->sizes))->uploadDirToDelete($dir))->toBe($given);
    } finally {
        ini_set('error_log', (string) $previous);
    }

    expect(str_contains((string) file_get_contents($log), 'not deleted'))->toBe($given === '');
    unlink($log);
})->with([
    'the root' => ['pollora://uploads', ''],
    'the root, with a slash' => ['pollora://uploads/', ''],
    'the folder of a site' => ['pollora://uploads/sites/2', 'pollora://uploads/sites/2'],
    'a folder of the server' => ['/var/www/uploads', '/var/www/uploads'],
]);

it('hooks the folder WordPress empties when it deletes a site', function (): void {
    Functions\when('did_action')->justReturn(0);
    Filters\expectAdded('wpmu_delete_blog_upload_dir')->once()->with(Mockery::type('array'), PHP_INT_MAX);

    (new WordPressMedia($this->disk->storage, $this->config, null, $this->sizes))->register();
});

it('does not take a folder a plugin moves the uploads to for the folder of a site, which would leave files public', function (string $basedir): void {
    Functions\when('wp_get_upload_dir')->justReturn(['basedir' => $basedir]);
    $this->disk->storage->write('2026/10/secret.pdf', 'x');
    Functions\when('get_post_meta')->alias(static fn (int $id, string $key): mixed => $key === '_wp_attached_file' ? '2026/10/secret.pdf' : '');
    Functions\when('wp_get_attachment_metadata')->justReturn(false);

    expect((new AttachmentFiles)->for(7))->toBe(['2026/10/secret.pdf']);
})->with(['pollora://uploads/protected', 'pollora://uploads/sites', 'pollora://uploads/sites/two', 'pollora://uploads/my-sites/2']);

it('lets WordPress make its own sizes under the declared names on a site of a network, which gets no declared one', function (string $basedir, array $made): void {
    Functions\when('wp_get_upload_dir')->justReturn(['basedir' => $basedir]);

    expect($this->declared->withoutDeclared(['card' => [], 'medium' => []]))->toBe($made);
})->with([
    'the main site' => ['pollora://uploads', ['medium' => []]],
    'another site' => ['pollora://uploads/sites/2', ['card' => [], 'medium' => []]],
]);

it('refuses to prune from a site of a network, which would delete the sizes of the main one', function (): void {
    WP_CLI::reset();
    Functions\when('wp_get_upload_dir')->justReturn(['basedir' => 'pollora://uploads/sites/2']);
    // A size this site does not declare: the main one does
    $other = new ImageSizes(fn (): string => 'secret-key');
    $command = new ThumbsCommand(
        new SizeWarmer($this->declared, $this->disk->storage),
        new SizePruner($this->disk->storage, $other),
        ThumbnailDrivers::make(new ThumbnailDriverSettings, $other, $this->config),
        new ThumbnailExporter($other, new ThumbnailDriverSettings, new ThumbnailLimits, $this->config),
    );

    expect(fn () => $command->prune([], ['execute' => true]))->toThrow(RuntimeException::class, 'main site')
        ->and($this->disk->storage->exists($this->card))->toBeTrue();
});

it('forgets, on a site of a network, the declared size an earlier version recorded, whose file is not under its folder', function (string $basedir, array $kept): void {
    Functions\when('wp_get_upload_dir')->justReturn(['basedir' => $basedir]);
    $metadata = ['file' => '2026/10/photo.jpg', 'sizes' => ['card' => ['file' => basename($this->card)], 'medium' => ['file' => 'photo-300x200.jpg']]];

    expect(array_keys($this->declared->withoutForeignSizes($metadata)['sizes']))->toBe($kept)
        ->and($this->declared->withoutForeignSizes(false))->toBeFalse()
        ->and($this->declared->withoutForeignSizes(['file' => 'a.pdf']))->toBe(['file' => 'a.pdf']);
})->with([
    'the main site' => ['pollora://uploads', ['card', 'medium']],
    'another site' => ['pollora://uploads/sites/2', ['medium']],
]);
