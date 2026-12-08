<?php
// Temporary diagnostics for #2230; never merged.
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
