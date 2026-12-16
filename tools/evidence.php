<?php

// Builds evidence/summary.json from the raw CI artifacts in evidence/ (JUnit, Clover,
// Infection JSON, conformance and smoke transcripts). The Pages site shows these numbers;
// nothing on the page is typed by hand. Usage: php tools/evidence.php [evidence-dir]
declare(strict_types=1);

$dir = $argv[1] ?? dirname(__DIR__) . '/evidence';
$read = static fn (string $f): ?string => is_file("$dir/$f") ? (string) file_get_contents("$dir/$f") : null;

$summary = [
    'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'commit' => getenv('GITHUB_SHA') ?: null,
    'run_url' => getenv('GITHUB_RUN_ID') ? sprintf('%s/%s/actions/runs/%s', getenv('GITHUB_SERVER_URL'), getenv('GITHUB_REPOSITORY'), getenv('GITHUB_RUN_ID')) : null,
    'php' => PHP_VERSION,
];

if (($junit = $read('junit.xml')) !== null) {
    $xml = new SimpleXMLElement($junit);
    $suite = $xml->testsuite[0] ?? $xml;
    $summary['phpunit'] = [
        'tests' => (int) $suite['tests'],
        'assertions' => (int) $suite['assertions'],
        'failures' => (int) $suite['failures'],
        'errors' => (int) $suite['errors'],
        'skipped' => (int) $suite['skipped'],
        'seconds' => round((float) $suite['time'], 2),
    ];
}
if (($clover = $read('clover.xml')) !== null) {
    $m = (new SimpleXMLElement($clover))->project->metrics;
    $pct = static fn (int $hit, int $all): float => $all === 0 ? 0.0 : round(100 * $hit / $all, 1);
    $summary['coverage'] = [
        'lines' => $pct((int) $m['coveredstatements'], (int) $m['statements']),
        'methods' => $pct((int) $m['coveredmethods'], (int) $m['methods']),
        'statements' => (int) $m['statements'],
    ];
}
if (($inf = $read('infection.json')) !== null) {
    $s = json_decode($inf, true)['stats'] ?? [];
    $summary['mutation'] = [
        'msi' => $s['msi'] ?? null,
        'covered_msi' => $s['coveredCodeMsi'] ?? null,
        'mutants' => $s['totalMutantsCount'] ?? null,
        'killed' => $s['killedCount'] ?? null,
        'escaped' => $s['escapedCount'] ?? null,
        'timed_out' => $s['timedOutCount'] ?? null,
    ];
}
if (($c = $read('conformance.txt')) !== null && preg_match('/(\d+)\/(\d+) conformance checks/', $c, $m) === 1) {
    $summary['conformance'] = ['matched' => (int) $m[1], 'total' => (int) $m[2]];
}
if (($s = $read('smoke.txt')) !== null && preg_match('/(\d+) passed, fail=(\d)/', $s, $m) === 1) {
    $summary['smoke'] = ['passed' => (int) $m[1], 'failed' => (int) $m[2]];
}
if (($w = $read('wordpress.txt')) !== null) {
    $summary['wordpress'] = [
        'passed' => preg_match_all('/^ok /m', $w),
        'failed' => preg_match_all('/^FAIL /m', $w),
        'versions' => preg_match('/^WP-CLI .*$/m', $w, $v) === 1 ? trim($v[0]) : null,
    ];
    if (preg_match('/^wordpress_version=(.+)$/m', $w, $v) === 1) {
        $summary['wordpress']['wordpress'] = trim($v[1]);
    }
}
foreach (['phpstan.neon' => 'src', 'phpstan-tests.neon' => 'tests', 'phpstan-wordpress.neon' => 'plugin'] as $file => $scope) {
    $neon = (string) @file_get_contents(dirname(__DIR__) . "/$file");
    if (preg_match('/level:\s*(\w+)/', $neon, $m) === 1) {
        $summary['phpstan'][$scope] = $m[1];
    }
}

file_put_contents("$dir/summary.json", json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
