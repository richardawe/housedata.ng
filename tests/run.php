<?php
/**
 * Runs every tests/*_test.php in its own PHP process and totals the results.
 *
 *   php tests/run.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$totals = ['passed' => 0, 'failed' => 0, 'skipped' => 0];
$exit = 0;
foreach (glob(__DIR__ . '/*_test.php') as $file) {
    echo basename($file) . "\n";
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $code);
    echo implode("\n", $output) . "\n";
    $last = end($output);
    if ($code !== 0) $exit = 1;
    if (is_string($last) && preg_match('/^RESULT passed=(\d+) failed=(\d+) skipped=(\d+)$/', $last, $m)) {
        $totals['passed'] += (int) $m[1];
        $totals['failed'] += (int) $m[2];
        $totals['skipped'] += (int) $m[3];
    } else {
        $totals['failed']++;
        $exit = 1;
        echo "  FAIL  " . basename($file) . " did not finish (exit $code)\n";
    }
}
echo "\nTOTAL passed={$totals['passed']} failed={$totals['failed']} skipped={$totals['skipped']}\n";
exit($exit);
