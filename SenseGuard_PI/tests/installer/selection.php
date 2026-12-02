<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/bin/test-install-selection.php';
$allowed = ['senseguard_teste', 'senseguard_homologacao'];
$cases = [
    [[], null, 'absent', ['db'=>'senseguard_teste','mode'=>'new']],
    [['senseguard_teste'], null, 'absent', ['db'=>'senseguard_homologacao','mode'=>'new']],
    [[], 'senseguard_teste', 'absent', ['db'=>'senseguard_teste','mode'=>'recover']],
    [['senseguard_teste'], 'senseguard_homologacao', 'absent', ['db'=>'senseguard_homologacao','mode'=>'recover']],
    [['senseguard_teste'], 'senseguard_teste', 'foreign', ['db'=>'senseguard_homologacao','mode'=>'recover']],
    [$allowed, 'senseguard_teste', 'ready', ['db'=>'senseguard_teste','mode'=>'update']],
    [$allowed, 'senseguard_teste', 'foreign', null],
    [$allowed, null, 'absent', null],
    [['senseguard_teste'], 'senseguard_teste', 'incomplete', null],
];
foreach ($cases as $index => [$occupied,$previous,$ownership,$expected]) {
    try { $actual = sgSelectDatabase($allowed,$occupied,$previous,$ownership); }
    catch (RuntimeException $e) { $actual = null; }
    if ($actual !== $expected) { fwrite(STDERR,"Falha no caso " . ($index+1) . PHP_EOL); exit(1); }
}
echo count($cases) . " cenarios de selecao de banco passaram." . PHP_EOL;
