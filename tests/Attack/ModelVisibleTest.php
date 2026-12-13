<?php

declare(strict_types=1);

// Wrong results against a real engine (node 26) that a model would notice.

use CodeMode\ErrorType;

require_once __DIR__.'/fixtures/helpers.php';

it('[medium] returns a string that holds a lone surrogate, with U+FFFD as rule 5.6 says', function (string $variant) {
    // A model that cuts text with .slice() can split an emoji.
    $result = runner($variant)->run("return '😀x'.slice(0, 1);", attackBridge());

    expect($result->ok)->toBeTrue()->and($result->json)->toBe("\"\u{FFFD}\"");
})->with(attackVariants());

it('[medium] logs a string that holds a lone surrogate', function (string $variant) {
    $result = runner($variant)->run("console.log('😀x'.slice(0, 1)); return 1;", attackBridge());

    expect($result->ok)->toBeTrue()->and($result->logs)->toBe(["\u{FFFD}"]);
})->with(attackVariants());

it('[medium] calls an async arrow function that ends with a semicolon and a comment', function (string $variant) {
    $result = runner($variant)->run('async () => { return 42; }; // done', attackBridge());

    expect($result->json)->toBe('42');
})->with(attackVariants());

it('[medium] formats and compares ASCII strings as node does', function (string $variant) {
    $source = "return [(1234567.891).toLocaleString('en-US'), ['b', 'a', 'B', 'A', '_', 'e'].sort((x, y) => x.localeCompare(y))];";
    $result = runner($variant)->run($source, attackBridge());

    expect($result->json)->toBe('["1,234,567.891",["_","a","A","b","B","e"]]');
})->with(attackVariants());

it('[medium] never gives another value than node for text outside the Intl subset (rule 13.9)', function (string $variant, string $source) {
    // node: ["a","A","b","B","e","é"] and ["item2","item10"]. The engine has no data for these: unsupported, not a wrong order.
    $result = runner($variant)->run($source, attackBridge());

    expect($result->error?->type)->toBe(ErrorType::Unsupported);
})->with(attackVariants())->with([
    'non-ASCII' => "return ['b', 'a', 'é', 'e'].sort((x, y) => x.localeCompare(y));",
    'numeric option' => "return ['item10', 'item2'].sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));",
]);
