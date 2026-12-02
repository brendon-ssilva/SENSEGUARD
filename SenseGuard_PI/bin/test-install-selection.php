<?php
declare(strict_types=1);

/** Seleciona somente bancos permitidos; jamais adota banco sem marcador. */
function sgSelectDatabase(array $allowed, array $occupied, ?string $previous, string $ownership): array
{
    if ($previous !== null && $ownership === 'ready') {
        return ['db' => $previous, 'mode' => 'update'];
    }
    if ($previous !== null && $ownership === 'incomplete') {
        throw new RuntimeException('Instalacao gerenciada incompleta. Revise/restaure o backup antes de repetir DDL.');
    }
    $candidates = $previous === null ? $allowed : array_unique(array_merge([$previous], $allowed));
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $allowed, true) && !in_array($candidate, $occupied, true)) {
            return ['db' => $candidate, 'mode' => $previous === null ? 'new' : 'recover'];
        }
    }
    throw new RuntimeException('Nenhum nome de banco de teste livre (senseguard_teste ou senseguard_homologacao). Bancos existentes foram preservados. Confira o phpMyAdmin; nao importe schema.sql para usar o assistente.');
}
