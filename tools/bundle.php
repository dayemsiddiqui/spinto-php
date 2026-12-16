<?php

declare(strict_types=1);

// Composer artifact repositories require a version inside the archive's manifest.
$version = $argv[1] ?? '';
if (!preg_match('/^\d+\.\d+\.\d+$/D', $version)) {
    fwrite(STDERR, "Usage: composer bundle 0.3.0\n");
    exit(1);
}

chdir(dirname(__DIR__));
$manifest = json_decode(file_get_contents('composer.json'), true, flags: JSON_THROW_ON_ERROR);
unset($manifest['scripts'], $manifest['require-dev'], $manifest['autoload-dev']);
$manifest['version'] = $version;

if (!is_dir('build')) {
    mkdir('build', 0755);
}
$file = "build/spinto-php-$version.zip";
$zip = new ZipArchive();
if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException("Cannot open $file.");
}
$zip->addFromString('composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$files = [
    'config/spinto.php', 'resources/views/app.blade.php', 'dist/app.css', 'dist/app.js',
    'README.md', 'LICENSE.md', 'SPINTO-LICENSE.md', 'THIRD_PARTY_NOTICES.md', ...glob('src/*.php'), ...glob('dist/*.woff2'),
];
foreach ($files as $path) {
    if (!is_file($path) || !$zip->addFile($path, $path)) {
        throw new RuntimeException("Cannot package $path.");
    }
}
if (!$zip->close()) {
    throw new RuntimeException("Cannot write $file.");
}
echo realpath($file).PHP_EOL;
