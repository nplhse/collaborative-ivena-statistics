<?php

/**
 * Returns the importmap for this application.
 *
 * - "path" is a path inside the asset mapper system. Use the
 *     "debug:asset-map" command to see the full list of paths.
 *
 * - "entrypoint" (JavaScript only) set to true for any module that will
 *     be used as an "entrypoint" (and passed to the importmap() Twig function).
 *
 * The "importmap:require" command can be used to add new entries to this file.
 *
 * @return array<string, array{    // Import name as key, description of the imported file as value
 *     path: string,               // Logical, relative or absolute path to the file
 *     type?: 'js'|'css'|'json',   // Type of the file, defaults to 'js'
 *     entrypoint?: bool,          // Whether the file is an entrypoint, for 'js' only
 * }|array{
 *     version: string,            // Version of the remote package
 *     package_specifier?: string, // Remote "package-name/path" specifier, defaults to the import name
 *     type?: 'js'|'css'|'json',
 *     entrypoint?: bool,
 * }>
 */
return [
    'app' => ['path' => './assets/app.js', 'entrypoint' => true],
    'admin-kpi' => ['path' => './assets/admin-kpi.js', 'entrypoint' => true],
    'admin-page-form' => ['path' => './assets/admin-page-form.js', 'entrypoint' => true],
    'error_page' => ['path' => './assets/error-page.js', 'entrypoint' => true],
    // Shared chart loader for Stimulus controllers of plugins (plugins/*/assets), which cannot import it by a relative path.
    'app/lib/load-apexcharts' => ['path' => './assets/lib/load-apexcharts.js'],
    '@symfony/stimulus-bundle' => ['path' => './vendor/symfony/stimulus-bundle/assets/dist/loader.js'],
    '@symfony/ux-live-component' => ['path' => './vendor/symfony/ux-live-component/assets/dist/live_controller.js'],
    '@hotwired/stimulus' => ['version' => '3.2.2'],
    '@hotwired/turbo' => ['version' => '8.0.23'],
    'debounce' => ['version' => '3.0.0'],
    'apexcharts' => ['version' => '7.6.1'],
    'fslightbox' => ['version' => '3.7.5'],
    'leaflet' => ['version' => '1.9.4'],
    'leaflet/dist/leaflet.css' => ['version' => '1.9.4', 'type' => 'css'],
    'list.js' => ['version' => '2.3.1'],
    'string-natural-compare' => ['version' => '3.0.1'],
    'leaflet/dist/leaflet.min.css' => ['version' => '1.9.4', 'type' => 'css'],
    '@turf/intersect' => ['version' => '7.4.0'],
    '@turf/difference' => ['version' => '7.4.0'],
    '@turf/helpers' => ['version' => '7.4.0'],
    '@turf/invariant' => ['version' => '7.4.0'],
    '@turf/meta' => ['version' => '7.4.0'],
    'polyclip-ts' => ['version' => '0.16.8'],
    'bignumber.js' => ['version' => '9.1.2'],
    'splaytree-ts' => ['version' => '1.0.2'],
    'es-module-shims' => ['version' => '2.8.4'],
    '@tabler/core' => ['version' => '1.7.5'],
    '@tabler/core/dist/css/tabler.min.css' => ['version' => '1.7.5', 'type' => 'css'],
    'apexcharts/core' => ['version' => '7.6.1'],
    // Sentry browser SDK (#974): loaded with a dynamic import only for signed-in users with the performance consent
    // (assets/js/monitoring/sentry-browser.js). Added by hand with its dependencies; keep the versions in step.
    '@sentry/browser' => ['version' => '11.19.0'],
    '@sentry/browser-utils' => ['version' => '11.19.0'],
    '@sentry/core' => ['version' => '11.19.0'],
    '@sentry/core/browser' => ['version' => '11.19.0'],
    '@sentry/feedback' => ['version' => '11.19.0'],
    '@sentry/replay' => ['version' => '11.19.0'],
    '@sentry/replay-canvas' => ['version' => '11.19.0'],
    '@sentry/conventions/attributes' => ['version' => '0.36.0'],
    '@sentry/conventions/metrics' => ['version' => '0.36.0'],
    '@sentry/conventions/op' => ['version' => '0.36.0'],
    'web-vitals' => ['version' => '6.2.3'],
];
