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
    '@hotwired/stimulus' => ['version' => '3.2.2'],
    '@symfony/stimulus-bundle' => ['path' => './vendor/symfony/stimulus-bundle/assets/dist/loader.js'],
    '@hotwired/turbo' => ['version' => '8.0.23'],
    'bootstrap' => ['version' => '5.3.9'],
    '@popperjs/core' => ['version' => '2.11.8'],
    'katex' => ['version' => '0.19.1'],
    '@symfony/ux-live-component' => ['path' => './vendor/symfony/ux-live-component/assets/dist/live_controller.js'],
    'bootswatch/dist/minty/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/brite/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/cerulean/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/cosmo/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/cyborg/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/darkly/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/flatly/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/journal/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/litera/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/lumen/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/lux/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/materia/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/morph/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/pulse/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/quartz/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/sandstone/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/simplex/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/sketchy/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/slate/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/solar/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/spacelab/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/superhero/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/united/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/vapor/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/yeti/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'bootswatch/dist/zephyr/bootstrap.min.css' => ['version' => '5.3.8', 'type' => 'css'],
    'three' => ['version' => '0.187.0'],
    'three/addons/controls/OrbitControls.js' => ['version' => '0.187.0'],
    'three/addons/renderers/CSS2DRenderer.js' => ['version' => '0.187.0'],
];
