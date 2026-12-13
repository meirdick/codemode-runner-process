<?php

// The process runner for the corpus diff tool of the code mode project
// (SPEC.md rule 16.5), one variant for each engine build. The tool and the
// corpus are not in this repository. The tool loads this file with
// --runner=<this file>.

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    fwrite(STDERR, basename(__FILE__).": a runner file for the corpus diff tool of the code mode project. The tool and the corpus are not in this repository. This file does nothing alone.\n");
    exit(1);
}

use CodeMode\Process\ProcessRunner;

require dirname(__DIR__).'/vendor/autoload.php';

return [
    'glibc' => fn () => new ProcessRunner(binary: dirname(__DIR__).'/bin/codemode-engine'),
    'musl' => fn () => new ProcessRunner(binary: dirname(__DIR__).'/bin/codemode-engine-musl'),
];
