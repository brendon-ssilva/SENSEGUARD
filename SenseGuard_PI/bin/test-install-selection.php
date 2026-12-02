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

/** Valida apenas portas TCP; nao aceita DSN, opcoes ou nomes de host. */
function sgParsePort(string $value): ?int
{
    $value = trim($value);
    if (!preg_match('/^[0-9]{1,5}$/D', $value)) {
        return null;
    }
    $port = (int) $value;
    return $port >= 1 && $port <= 65535 ? $port : null;
}

/** Le somente a secao de servidor, nao a porta do cliente. */
function sgIniServerPort(string $contents): ?int
{
    $server = false;
    $port = null;
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        $line = trim($line);
        if (preg_match('/^\[([^\]]+)\]\s*(?:[;#].*)?$/D', $line, $m)) {
            $server = strtolower(trim($m[1])) === 'mysqld';
        } elseif ($server && preg_match('/^port\s*=\s*["\x27]?([0-9]+)["\x27]?\s*(?:[;#].*)?$/iD', $line, $m)) {
            $port = sgParsePort($m[1]);
        }
    }
    return $port;
}
