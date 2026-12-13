<?php

declare(strict_types=1);

// Fail when a test that must run on a release leg was skipped, failed, or is not there. For
// .github/workflows/engine.yml: Pest exits 0 when tests are skipped, and a test that skips on a
// runner (for example the seccomp fail-closed test without a systemd user manager) proves nothing.
//
// Usage: php ci/require-run.php <junit.xml> <pattern>...
// A pattern is a text that the test name or the test file contains. Each pattern must match at
// least one test, and each test that a pattern matches must have passed.

if ($argc < 3) {
    fwrite(STDERR, "Usage: php ci/require-run.php <junit.xml> <pattern>...\n");
    exit(2);
}

$xml = @simplexml_load_file($argv[1]);
if ($xml === false) {
    fwrite(STDERR, "require-run: cannot read the JUnit file {$argv[1]}.\n");
    exit(1);
}

$problems = [];
$ran = [];
foreach (array_slice($argv, 2) as $pattern) {
    $matched = 0;
    foreach ($xml->xpath('//testcase') ?: [] as $case) {
        $name = (string) $case['name'];
        $file = (string) $case['file'];
        if (! str_contains($name, $pattern) && ! str_contains($file, $pattern)) {
            continue;
        }
        $matched++;
        if (isset($case->skipped)) {
            $problems[] = "skipped: {$name} ({$file})";
        } elseif (isset($case->failure) || isset($case->error)) {
            $problems[] = "failed: {$name} ({$file})";
        } else {
            $ran[$file."\n".$name] = true;
        }
    }
    if ($matched === 0) {
        $problems[] = "no test matches {$pattern}";
    }
}

if ($problems !== []) {
    fwrite(STDERR, "require-run: these tests must run and pass on this leg:\n  ".implode("\n  ", array_unique($problems))."\n");
    exit(1);
}
echo 'require-run: '.count($ran)." required tests ran and passed.\n";
