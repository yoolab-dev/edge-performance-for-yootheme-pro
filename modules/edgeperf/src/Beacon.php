<?php

declare(strict_types=1);

namespace EdgePerf;

/** The inline measurement script: static code, with the endpoint and the open measurements as data attributes. */
final class Beacon
{
    /** @param list<string> $needs e.g. ['lcp:m', 'off:d'] */
    public static function tag(string $endpoint, array $needs): string
    {
        static $script = null;
        // Comments stripped and indentation collapsed: the script is inlined into every page that learns.
        $script ??= trim((string) preg_replace(
            ['#/\*.*?\*/#s', '#^\s*//[^\n]*\n#m', '#\n\s+#'],
            ['', '', "\n"],
            (string) file_get_contents(dirname(__DIR__) . '/assets/beacon.js'),
        ));

        return '<script id="edgeperf-beacon"' . Html::KEEP_SCRIPT . ' data-endpoint="' . htmlspecialchars($endpoint, ENT_QUOTES)
            . '" data-needs="' . htmlspecialchars(implode(' ', $needs), ENT_QUOTES) . '">' . $script . "</script>\n";
    }
}
