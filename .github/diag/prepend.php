<?php
// Temporary diagnostics for #2230; never merged.
$diagAutoload = getcwd().'/vendor/autoload.php';
if (is_file($diagAutoload) && str_contains(implode(' ', $_SERVER['argv'] ?? []), 'phpunit-wrapper')) {
    require_once $diagAutoload;
    spl_autoload_register(static function (string $class): void {
        if (!str_starts_with($class, 'Cois\\Plugin\\EdVisit\\Infrastructure\\Query\\MatchReviewQuery')) {
            return;
        }
        $frames = array_map(
            static fn (array $f): string => ($f['class'] ?? '').($f['type'] ?? '').$f['function'].' '.str_replace(getcwd().'/', '', $f['file'] ?? '').':'.($f['line'] ?? ''),
            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60),
        );
        file_put_contents(getenv('DIAG_LOG') ?: '/tmp/diag-2230.log', "TRACE pid=".getmypid()." $class\n  ".implode("\n  ", $frames)."\n", FILE_APPEND);
    }, true, true);
}
register_shutdown_function(static function (): void {
    $file = null;
    foreach (get_included_files() as $included) {
        if (str_ends_with($included, 'plugins/ed-visit/src/Infrastructure/Query/MatchReviewQuery.php')) {
            $file = $included;
        }
    }
    $waiting = function_exists('pcov\\waiting') ? \pcov\waiting() : [];
    $line = sprintf(
        "pid=%d argv=%s pcov=%s loaded=%s still_waiting=%s waiting_count=%d\n",
        getmypid(),
        implode(' ', array_slice($_SERVER['argv'] ?? [], 0, 3)),
        extension_loaded('pcov') ? (string) ini_get('pcov.enabled') : 'no',
        null === $file ? 'no' : 'yes',
        null !== $file && in_array($file, $waiting, true) ? 'yes' : 'no',
        count($waiting),
    );
    file_put_contents(getenv('DIAG_LOG') ?: '/tmp/diag-2230.log', $line, FILE_APPEND);
});
