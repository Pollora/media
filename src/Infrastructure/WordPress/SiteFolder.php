<?php

declare(strict_types=1);

namespace Pollora\Media\Infrastructure\WordPress;

use Pollora\Media\Infrastructure\Cast;

/**
 * The folder of the library the current site writes in: `sites/2/` for a site of a network, empty for the main
 * site and for a single one. Only `sites/N` counts: a plugin that moves the uploads of a site to a folder of
 * its own does not make it a site of a network.
 *
 * @internal
 */
final class SiteFolder
{
    public static function current(): string
    {
        $base = \function_exists('wp_get_upload_dir') ? Cast::text(\wp_get_upload_dir()['basedir'] ?? '') : '';

        return preg_match('#^'.preg_quote(StreamWrapper::ROOT, '#').'/(sites/\d+)(?:/|$)#D', $base, $match) === 1 ? $match[1].'/' : '';
    }
}
