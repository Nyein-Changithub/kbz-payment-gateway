<?php

$root = dirname(__DIR__);
$count = 0;
foreach (['src', 'config', 'tests'] as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php')
            continue;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $output, $status);
        if ($status !== 0) {
            fwrite(STDERR, implode(PHP_EOL, $output) . PHP_EOL);
            exit(1);
        }
        $output = [];
        $count++;
    }
}
echo "PHP " . PHP_VERSION . ": syntax passed for $count files.\n";
