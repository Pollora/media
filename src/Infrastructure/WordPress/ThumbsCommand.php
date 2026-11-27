<?php

declare(strict_types=1);

namespace Pollora\Media\Infrastructure\WordPress;

use InvalidArgumentException;
use Pollora\Media\Application\Services\SizePruner;
use Pollora\Media\Application\Services\ThumbnailExporter;
use Pollora\Media\Domain\Contracts\ThumbnailDriver;
use Pollora\Media\Infrastructure\Cast;
use RuntimeException;
use WP_CLI;

/**
 * Manage the files of the declared image sizes.
 *
 * ## EXAMPLES
 *
 *     wp pollora media thumbs warm --size=card --since=2026-01-01
 *     wp pollora media thumbs prune
 *     wp pollora media thumbs prune --execute
 */
final readonly class ThumbsCommand
{
    public function __construct(
        private SizeWarmer $warmer,
        private SizePruner $pruner,
        private ThumbnailDriver $driver,
        private ThumbnailExporter $exporter,
    ) {}

    /**
     * Make the missing files of the declared sizes for the images already in the library.
     *
     * Adding or changing a size costs nothing until its files are needed: run this before a heavy page goes live.
     *
     * ## OPTIONS
     *
     * [--size=<name>]
     * : Only this declared size (and its extra widths).
     *
     * [--since=<date>]
     * : Only the images uploaded after this date.
     *
     * @when after_wp_load
     *
     * @param  array<int, string>  $args
     * @param  array<string, mixed>  $assoc
     */
    public function warm(array $args, array $assoc): void
    {
        if (! $this->driver->makesFiles()) {
            WP_CLI::warning(sprintf('The "%s" driver makes the sizes itself: there is nothing to warm.', $this->exporter->configuredDriver()));

            return;
        }

        try {
            $report = $this->warmer->warm(Cast::optionalText($assoc['size'] ?? null), Cast::optionalText($assoc['since'] ?? null));
        } catch (InvalidArgumentException $invalidArgumentException) {
            WP_CLI::error($invalidArgumentException->getMessage());

            return;
        }

        WP_CLI::log(sprintf('%d image(s) looked at; %d file(s) made; %d failed.', $report['checked'], $report['made'], $report['failed']));

        $report['failed'] === 0 ? WP_CLI::success('Done.') : WP_CLI::halt(1);
    }

    /**
     * Delete the sized files that no declared size stands for any more: a size that was changed or removed.
     *
     * Only files named the way the module names its sizes, next to an original that is still there. Nothing is deleted without --execute.
     * On a network, only from the main site: another one does not declare the sizes, nor know the media, of the whole library.
     *
     * ## OPTIONS
     *
     * [--execute]
     * : Delete the files. Without it, only list them.
     *
     * @when after_wp_load
     *
     * @param  array<int, string>  $args
     * @param  array<string, mixed>  $assoc
     */
    public function prune(array $args, array $assoc): void
    {
        if (SiteFolder::current() !== '') {
            WP_CLI::error('Run this on the main site of the network: the files it looks at are those of the whole library.');
        }

        $execute = isset($assoc['execute']);

        foreach ($this->pruner->prune(! $execute) as $path) {
            WP_CLI::log(($execute ? 'Deleted ' : 'Would delete ').$path);
        }

        if (! $execute) {
            WP_CLI::log('This was a dry run. Add --execute to apply it.');
        }
    }

    /**
     * Give the service that makes the sizes what it needs to serve the declared sizes: the image classes of a Bunny pull zone, the presets of imgproxy.
     *
     * Bunny: the classes are merged by name (the ones you made are kept, nothing is deleted) and written with --execute; the setting that forces classes is never changed.
     * imgproxy has no API for presets: the configuration to give it is printed, without the key or the salt.
     *
     * ## OPTIONS
     *
     * [--driver=<driver>]
     * : `bunny` or `imgproxy`. Defaults to the driver of the sizes.
     *
     * [--execute]
     * : Bunny only. Write the classes to the pull zone. Without it, only show what would change.
     *
     * @when after_wp_load
     *
     * @param  array<int, string>  $args
     * @param  array<string, mixed>  $assoc
     */
    public function export(array $args, array $assoc): void
    {
        $driver = Cast::text($assoc['driver'] ?? $this->exporter->configuredDriver());
        $execute = isset($assoc['execute']);

        try {
            $report = $this->exporter->export($driver, $execute);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            WP_CLI::error($exception->getMessage());

            return;
        }

        foreach ($report->lines as $line) {
            WP_CLI::line($line);
        }

        foreach (array_unique($report->warnings) as $warning) {
            WP_CLI::warning($warning);
        }

        if ($driver === 'bunny' && ! $execute && ($report->created !== [] || $report->updated !== [])) {
            WP_CLI::log('This was a dry run. Add --execute to write the classes.');
        }

        if ($report->applied) {
            WP_CLI::success(sprintf('%d class(es) created, %d updated.', count($report->created), count($report->updated)));
        }
    }
}
