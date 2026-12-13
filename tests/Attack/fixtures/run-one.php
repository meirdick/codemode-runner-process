<?php

// Child PHP for the attack tests: run one program from stdin, print the RunResult as JSON.
declare(strict_types=1);

require dirname(__DIR__, 3).'/vendor/autoload.php';
require dirname(__DIR__, 2).'/Pest.php';
require __DIR__.'/helpers.php';

use CodeMode\Limits;

$source = stream_get_contents(STDIN);
$limits = new Limits(...(json_decode($argv[2] ?? '[]', true) ?: []));
try {
    $r = runner($argv[1])->run($source, attackBridge(), $limits);
    echo json_encode(['ok' => $r->ok, 'json' => $r->json, 'error' => $r->error?->type->value, 'message' => $r->error?->message]), "\n";
} catch (Throwable $e) {
    echo json_encode(['throw' => get_class($e), 'message' => $e->getMessage()]), "\n";
}
// The host frees the result and the exception, as an app does. A crash here has no DONE line.
unset($r, $e);
echo "DONE\n";
