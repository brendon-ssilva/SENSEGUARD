<?php
declare(strict_types=1);

// Assistente local, explicitamente iniciado pelo operador. Nunca execute via HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, "PHP 8.1 ou superior necessario.\n");
    exit(1);
}

require __DIR__ . '/test-install-selection.php';

function sgCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function sgWriteNew(string $path, string $content): void
{
    $handle = @fopen($path, 'xb');
    sgCheck($handle !== false, 'Nao foi possivel criar arquivo privado/configuracao sem sobrescrever.');
    try {
        sgCheck(fwrite($handle, $content) === strlen($content), 'Falha ao gravar arquivo.');
    } finally {
        fclose($handle);
    }
    @chmod($path, 0600);
}

function sgRun(array $command): void
{
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, dirname(__DIR__));
    sgCheck(is_resource($process), 'Nao foi possivel iniciar processo auxiliar.');
    sgCheck(proc_close($process) === 0, 'Processo auxiliar falhou. Leia a mensagem acima.');
}

function sgConfig(string $db, string $key, string $outbox, int $port = 3306, bool $legacy = false): string
{
    // Configuracao gerada somente para o ambiente isolado. A restricao de Host
    // tambem evita aceitar um hostname externo resolvido para loopback.
    $guard = <<<'GUARD'
<?php
// Gerado por preparar-teste.php; ambiente exclusivamente local.
if (PHP_SAPI !== 'cli') {
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    $host = preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$/iD', $_SERVER['HTTP_HOST'] ?? '');
    if (!$local || !$host) {
        throw new RuntimeException('Ambiente de teste restrito ao computador local.');
    }
}
GUARD;
    $vars = [
        'SENSEGUARD_SECURITY_KEY' => $key,
        'SENSEGUARD_SECURITY_TRANSPORT' => 'file',
        'SENSEGUARD_DEV_OUTBOX' => $outbox,
    ];
    foreach ($vars as $name => $value) {
        $guard .= "\nputenv(" . var_export($name . '=' . $value, true) . ");";
        if (!$legacy) {
            $guard .= "\nif (getenv(" . var_export($name, true) . ") !== " . var_export($value, true)
                . ") { throw new RuntimeException('Remova variaveis SetEnv conflitantes do Apache para este ambiente de teste.'); }";
        }
    }
    return $guard . "\nreturn " . var_export([
        'db' => ['host' => '127.0.0.1', 'port' => $port, 'name' => $db, 'user' => 'root', 'pass' => ''],
        'app' => ['env' => 'development', 'timezone' => 'America/Sao_Paulo'],
    ], true) . ";\n";
}

function sgMigrations(PDO $pdo, string $project): array
{
    $files = glob($project . '/database/migrations/*.sql') ?: [];
    sort($files);
    $expected = array_map(static fn(string $file): string => basename($file, '.sql'), $files);
    sgCheck($expected !== [], 'Nenhuma migracao encontrada.');
    $applied = $pdo->query("SHOW TABLES LIKE 'migracao'")->fetchColumn() === false
        ? [] : $pdo->query('SELECT versao FROM migracao')->fetchAll(PDO::FETCH_COLUMN);
    sgCheck(array_diff($applied, $expected) === [], 'Banco contem migracoes mais novas/desconhecidas. Nao use uma versao antiga.');
    return array_values(array_diff($expected, $applied));
}

try {
    $project = str_replace('\\', '/', (string) realpath(dirname(__DIR__)));
    $xampp = str_replace('\\', '/', (string) realpath($argv[1] ?? ''));
    $htdocs = str_replace('\\', '/', (string) realpath($xampp . '/htdocs'));
    sgCheck($xampp !== '' && $htdocs !== '' && is_file($xampp . '/php/php.exe')
        && is_file($xampp . '/mysql/bin/mysqldump.exe')
        && str_starts_with(strtolower($project), strtolower($htdocs . '/')), 'Extraia o projeto dentro do htdocs do XAMPP.');
    sgCheck(extension_loaded('pdo_mysql'), 'Ative a extensao pdo_mysql no PHP do XAMPP.');
    sgCheck(function_exists('proc_open'), 'O PHP precisa permitir proc_open para executar o migrador.');
    $private = $xampp . '/senseguard-local-test';
    if (!is_dir($private)) {
        sgCheck(@mkdir($private, 0700), 'Nao foi possivel criar a pasta privada fora de htdocs.');
    }
    // Recusa redirecionamentos da pasta privada para dentro de htdocs.
    $resolvedPrivate = str_replace('\\', '/', (string) realpath($private));
    sgCheck(strcasecmp($resolvedPrivate, $private) === 0, 'Pasta privada redirecionada; interrompido.');
    $lock = fopen($private . '/install.lock', 'c');
    sgCheck($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'Outro instalador esta em execucao.');
    $outbox = $private . '/mensagens';
    $backups = $private . '/backups';
    foreach ([$outbox, $backups] as $dir) {
        if (!is_dir($dir)) {
            sgCheck(@mkdir($dir, 0700), 'Nao foi possivel criar pasta privada.');
        }
        sgCheck(strcasecmp(str_replace('\\', '/', (string) realpath($dir)), $dir) === 0 && is_writable($dir),
            'Pasta privada invalida ou sem permissao de escrita.');
    }

    $stateFile = $private . '/instalacao.json';
    $configFile = $project . '/config/config.local.php';
    $hasState = is_file($stateFile);
    $previousDb = null;
    $previousPort = null;
    $existingConfig = null;
    $state = $hasState ? json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR) : null;
    $allowed = ['senseguard_teste', 'senseguard_homologacao'];
    if ($hasState) {
        sgCheck(is_array($state) && in_array($state['db'] ?? '', $allowed, true)
            && is_string($state['key'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $state['key']) === 1,
            'Registro privado invalido. Nao sera recriado automaticamente.');
        $db = $state['db'];
        $previousDb = $db;
        $key = $state['key'];
        $previousPort = $state['port'] ?? null;
        sgCheck($previousPort === null || (is_int($previousPort) && sgParsePort((string) $previousPort) !== null),
            'Porta invalida no registro privado.');
        if (file_exists($configFile)) {
            $existingConfig = file_get_contents($configFile);
            sgCheck(is_string($existingConfig), 'Nao foi possivel ler configuracao local.');
        }
    } else {
        sgCheck(!file_exists($configFile), 'Configuracao local ja existe. Use uma copia limpa; nada sera sobrescrito.');
    }

    $detected = null;
    foreach ([$xampp . '/mysql/bin/my.ini', $xampp . '/mysql/my.ini'] as $ini) {
        if (is_readable($ini)) {
            $detected = sgIniServerPort((string) file_get_contents($ini));
            if ($detected !== null) break;
        }
    }
    $suggested = $detected ?? $previousPort ?? 3306;
    echo "Porta MySQL sugerida: {$suggested}" . ($detected !== null ? " (my.ini)" : "") . "\n";
    $server = null;
    while ($server === null) {
        echo "Porta MySQL [{$suggested}] (Enter confirma; Q cancela): ";
        $line = fgets(STDIN);
        sgCheck($line !== false && strtoupper(trim($line)) !== 'Q', 'Operacao cancelada.');
        $port = trim($line) === '' ? $suggested : sgParsePort($line);
        if ($port === null) {
            echo "Informe uma porta entre 1 e 65535.\n";
            continue;
        }
        try {
            $candidate = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 3,
            ]);
            sgCheck((int) $candidate->query('SELECT @@port')->fetchColumn() === $port,
                'O servidor respondeu com uma porta diferente. Confira o XAMPP.');
            $server = $candidate;
        } catch (PDOException $e) {
            echo "MySQL nao acessivel em 127.0.0.1:{$port} com root e senha vazia. Confira o servico e a porta ou digite Q.\n";
        }
    }
    // Reconhece apenas configuracoes geradas byte a byte, sem executar PHP existente.
    // Registros anteriores a este ajuste nao gravavam a porta.
    if ($hasState && $existingConfig !== null) {
        $recognized = false;
        foreach (array_unique([$previousPort ?? 3306, $port, 3306, 3307]) as $oldPort) {
            foreach ([false, true] as $legacy) {
                if (hash_equals(sgConfig($db, $key, $outbox, $oldPort, $legacy), $existingConfig)) {
                    $recognized = true;
                }
            }
        }
        sgCheck($recognized, 'Configuracao local manual ou modificada. Preserve-a fora de htdocs e execute o assistente em uma copia limpa; nada sera sobrescrito.');
    }
    $config = $hasState ? sgConfig($db, $key, $outbox, $port) : '';
    echo "Conexao MySQL confirmada na porta {$port}.\n";
    $exists = static function (string $name) use ($server): bool {
        $query = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $query->execute([$name]);
        return (int) $query->fetchColumn() !== 0;
    };

    $occupied = array_values(array_filter($allowed, $exists));
    $ownership = 'absent';
    if ($previousDb !== null && in_array($previousDb, $occupied, true)) {
        $server->exec('USE ' . $previousDb);
        $ownership = 'foreign';
        if ($server->query("SHOW TABLES LIKE 'sg_local_install'")->fetchColumn() !== false) {
            $marker = $server->prepare('SELECT estado FROM sg_local_install WHERE owner = ?');
            $marker->execute([hash('sha256', $state['key'])]);
            $status = $marker->fetchColumn();
            if ($status !== false) {
                $ownership = $status === 'pronto' ? 'ready' : 'incomplete';
            }
        }
    }
    $selection = sgSelectDatabase($allowed, $occupied, $previousDb, $ownership);
    $db = $selection['db'];
    $mode = $selection['mode'];
    $fresh = $mode !== 'update';
    if ($fresh) {
        $key = bin2hex(random_bytes(32));
        $config = sgConfig($db, $key, $outbox, $port);
        if ($mode === 'recover') {
            echo "Banco anterior ausente ou sem marcador correspondente: {$previousDb}\n";
            echo "Novo banco isolado: {$db}. Nenhum banco existente sera alterado.\n";
            echo "O registro anterior sera arquivado. A nova instalacao tera novas credenciais de seguranca.\n";
            echo "Feche as versoes antigas e limpe os cookies do SenseGuard antes de entrar.\n";
        } else {
            echo "Novo banco isolado: {$db}\n";
        }
    } else {
        echo "Banco de teste gerenciado: {$db}\n";
        if ($previousPort !== null && $previousPort !== $port) {
            echo "Marcador do banco confirmado na nova porta. O registro local sera atualizado.\n";
        }
    }
    $replaceConfig = $existingConfig !== null && !hash_equals($config, $existingConfig);
    if ($replaceConfig) {
        echo "A configuracao gerada anterior sera arquivada antes de atualizar.\n";
    }
    $confirmation = $mode === 'recover' ? 'REINSTALAR' : 'SIM';
    echo "Digite {$confirmation} e pressione Enter para preparar este ambiente local: ";
    sgCheck(strtoupper(trim((string) fgets(STDIN))) === $confirmation, 'Operacao cancelada.');

    if ($fresh) {
        // Sem IF NOT EXISTS: nunca adota banco criado em paralelo.
        $server->exec('CREATE DATABASE ' . $db . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    $server->exec('USE ' . $db);
    $owner = hash('sha256', $key);
    if ($fresh) {
        $server->exec("CREATE TABLE sg_local_install (owner CHAR(64) PRIMARY KEY, estado VARCHAR(16) NOT NULL) ENGINE=InnoDB");
        $insert = $server->prepare("INSERT INTO sg_local_install (owner, estado) VALUES (?, 'preparando')");
        $insert->execute([$owner]);
        if ($mode === 'recover') {
            // Apenas arquivos reconhecidos pelo assistente. Arquivos de recuperacao
            // ficam fora da raiz web; nunca remove banco ou backup anterior.
            $suffix = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
            sgCheck(rename($stateFile, $backups . '/instalacao-' . $suffix . '.json'),
                'Nao foi possivel arquivar o registro anterior.');
        }
        sgWriteNew($stateFile, json_encode(['db' => $db, 'key' => $key, 'port' => $port], JSON_THROW_ON_ERROR));
    } elseif ($previousPort !== $port) {
        $suffix = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        sgCheck(rename($stateFile, $backups . '/instalacao-' . $suffix . '.json'),
            'Nao foi possivel arquivar o registro anterior.');
        sgWriteNew($stateFile, json_encode(['db' => $db, 'key' => $key, 'port' => $port], JSON_THROW_ON_ERROR));
    }

    $pending = sgMigrations($server, $project);
    if (!$fresh && $pending !== []) {
        $backup = $backups . '/' . $db . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sql';
        echo "Criando backup privado antes de atualizar...\n";
        sgRun([$xampp . '/mysql/bin/mysqldump.exe', '--no-defaults', '--host=127.0.0.1', '--port=' . $port, '--user=root',
            '--single-transaction', '--skip-lock-tables', '--result-file=' . $backup, $db]);
        sgCheck(is_file($backup) && filesize($backup) > 0, 'Backup nao foi criado; atualizacao cancelada.');
        echo "Backup: {$backup}\n";
    }
    if ($replaceConfig) {
        sgCheck(is_file($configFile) && hash_equals($existingConfig, (string) file_get_contents($configFile)),
            'Configuracao alterada durante a preparacao. Nenhuma configuracao sera sobrescrita.');
        $suffix = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        sgCheck(rename($configFile, $backups . '/config-' . $suffix . '.php'),
            'Nao foi possivel arquivar a configuracao anterior.');
    }
    if (!file_exists($configFile)) {
        sgWriteNew($configFile, $config);
    }
    sgCheck(hash_equals($config, (string) file_get_contents($configFile)), 'Configuracao nao corresponde ao banco selecionado.');
    if ($pending !== [] || $fresh) {
        $server->exec("UPDATE sg_local_install SET estado = 'preparando'");
        sgRun([PHP_BINARY, $project . '/bin/migrate.php']);
        sgCheck(sgMigrations($server, $project) === [], 'Ainda existem migracoes pendentes.');
        if ($fresh) {
            $seed = file_get_contents($project . '/database/seeds/dev_usuario_teste.sql');
            sgCheck(is_string($seed), 'Seed de demonstracao nao encontrado.');
            $server->exec($seed);
            $admin = $server->query("SELECT senha FROM usuario WHERE email = 'admin.teste@senseguard.local' AND role = 'admin' AND status = 'ativo'")->fetchColumn();
            sgCheck(is_string($admin) && password_verify('SenseGuard@123', $admin), 'Administrador inicial nao foi criado corretamente.');
            // Evita reutilizar uma sessao antiga do administrador apos recriar o banco.
            $version = $server->prepare("UPDATE usuario SET versao_sessao = ? WHERE email = 'admin.teste@senseguard.local'");
            $version->execute([random_int(1, 2147483647)]);
        }
        sgCheck(sgMigrations($server, $project) === [], 'Migracoes pendentes.');
        foreach (['vw_sg_maquinas_sensores','vw_sg_ordens_detalhadas','vw_sg_indicadores'] as $view) {
            $server->query('SELECT * FROM ' . $view . ' LIMIT 0');
        }
        $server->exec("UPDATE sg_local_install SET estado = 'pronto'");
    }
    $relative = substr($project, strlen($htdocs) + 1);
    $url = 'http://localhost/' . implode('/', array_map('rawurlencode', explode('/', $relative))) . '/public/';
    echo "\nAmbiente pronto. Banco: {$db}\nPorta MySQL: {$port}\n";
    echo "Endereco (Apache na porta padrao): {$url}\n";
    if ($fresh) {
        echo "Usuario inicial: admin.teste@senseguard.local\nSenha inicial: SenseGuard@123\n";
    } else {
        echo "Contas e senhas existentes foram preservadas.\n";
    }
    echo "Codigos simulados de email/SMS: {$outbox}\n";
    echo "Use somente dados ficticios. Nao exponha o ambiente a rede ou a proxies.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nPreparacao interrompida: " . $e->getMessage() . "\n");
    exit(1);
}
