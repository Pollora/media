<?php

declare(strict_types=1);

namespace Pollora\Media\Infrastructure\WordPress;

use Pollora\Media\Infrastructure\Cast;

/**
 * The folder of the library the current site writes in: `sites/2/` for a site of a network, empty for the main
 * site and for a single one.
 *
 * @internal
 */
final class SiteFolder
{
    public static function current(): string
    {
        $base = \function_exists('wp_get_upload_dir') ? Cast::text(\wp_get_upload_dir()['basedir'] ?? '') : '';

        return str_starts_with($base, StreamWrapper::ROOT.'/') ? substr($base, strlen(StreamWrapper::ROOT) + 1).'/' : '';
    }
}
