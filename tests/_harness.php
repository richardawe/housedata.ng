<?php
/**
 * Minimal test harness: plain PHP, no composer. Each *_test.php file
 * calls test('name', fn) and finishes with test_summary().
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$GLOBALS['__tests'] = ['passed' => 0, 'failed' => 0, 'skipped' => 0];

final class SkipTest extends Exception {}

function test(string $name, callable $fn): void {
    try {
        $fn();
        $GLOBALS['__tests']['passed']++;
        echo "  PASS  $name\n";
    } catch (SkipTest $e) {
        $GLOBALS['__tests']['skipped']++;
        echo "  SKIP  $name (" . $e->getMessage() . ")\n";
    } catch (Throwable $e) {
        $GLOBALS['__tests']['failed']++;
        echo "  FAIL  $name\n        " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}

function assert_same($expected, $actual, string $message = ''): void {
    if ($expected !== $actual) {
        throw new Exception(($message ? "$message: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assert_true($value, string $message = 'expected true'): void {
    if ($value !== true) throw new Exception($message);
}

function test_summary(): void {
    $t = $GLOBALS['__tests'];
    echo "RESULT passed={$t['passed']} failed={$t['failed']} skipped={$t['skipped']}\n";
    exit($t['failed'] > 0 ? 1 : 0);
}
