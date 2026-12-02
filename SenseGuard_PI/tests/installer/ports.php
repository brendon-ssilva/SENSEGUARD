<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/bin/test-install-selection.php';
$cases = [
    [sgParsePort('3307'), 3307],
    [sgParsePort(' 3306 '), 3306],
    [sgParsePort('65535'), 65535],
    [sgParsePort('65536'), null],
    [sgParsePort('0'), null],
    [sgParsePort('3307;dbname=x'), null],
    [sgIniServerPort("[client]\nport=3306\n[mysqld]\nport=3307\n"), 3307],
    [sgIniServerPort("[mysqld]\r\nport = \"3307\" # local\r\n[client]\r\nport=3306"), 3307],
    [sgIniServerPort("[client]\nport=3307"), null],
    [sgIniServerPort("[mysqld]\nport=3306\nport=3307"), 3307],
];
foreach ($cases as $i => [$actual, $expected]) {
    if ($actual !== $expected) { fwrite(STDERR, "Falha no caso " . ($i+1) . PHP_EOL); exit(1); }
}
echo count($cases) . " verificacoes de porta passaram." . PHP_EOL;
