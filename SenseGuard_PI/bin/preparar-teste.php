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

function sgConfig(string $db, string $key, string $outbox): string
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
        $guard .= "\nif (getenv(" . var_export($name, true) . ") !== " . var_export($value, true)
            . ") { throw new RuntimeException('Remova variaveis SetEnv conflitantes do Apache para este ambiente de teste.'); }";
    }
    return $guard . "\nreturn " . var_export([
        'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => $db, 'user' => 'root', 'pass' => ''],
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
    $state = $hasState ? json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR) : null;
    $allowed = ['senseguard_teste', 'senseguard_homologacao'];
    if ($hasState) {
        sgCheck(is_array($state) && in_array($state['db'] ?? '', $allowed, true)
            && is_string($state['key'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $state['key']) === 1,
            'Registro privado invalido. Nao sera recriado automaticamente.');
        $db = $state['db'];
        $key = $state['key'];
        $config = sgConfig($db, $key, $outbox);
        sgCheck(!file_exists($configFile) || hash_equals($config, (string) file_get_contents($configFile)),
            'Configuracao local ja existe e nao pertence a este assistente. Use uma copia limpa; nada sera sobrescrito.');
    } else {
        sgCheck(!file_exists($configFile), 'Configuracao local ja existe. Use uma copia limpa; nada sera sobrescrito.');
    }

    try {
        $server = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        throw new RuntimeException('MySQL nao acessivel com o padrao XAMPP (127.0.0.1:3306, root, senha vazia). Inicie o MySQL; se personalizou credenciais, use a instalacao manual.');
    }
    $exists = static function (string $name) use ($server): bool {
        $query = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $query->execute([$name]);
        return (int) $query->fetchColumn() !== 0;
    };

    if (!$hasState) {
        $db = '';
        foreach ($allowed as $candidate) {
            if (!$exists($candidate)) {
                $db = $candidate;
                break;
            }
        }
        sgCheck($db !== '', 'Os dois bancos de teste ja existem e nao pertencem ao assistente. Nenhum sera alterado.');
        $key = bin2hex(random_bytes(32));
        $config = sgConfig($db, $key, $outbox);
        echo "Novo banco isolado: {$db}\n";
    } else {
        sgCheck($exists($db), 'Banco gerenciado ausente. Nenhum banco sera recriado automaticamente.');
        echo "Banco de teste gerenciado: {$db}\n";
    }
    echo "Digite SIM e pressione Enter para preparar este ambiente local: ";
    sgCheck(strtoupper(trim((string) fgets(STDIN))) === 'SIM', 'Operacao cancelada.');

    if (!$hasState) {
        // Sem IF NOT EXISTS: falha se outra operacao criar o nome em paralelo.
        $server->exec('CREATE DATABASE ' . $db . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    $server->exec('USE ' . $db); // nome restrito a lista fixa acima
    $owner = hash('sha256', $key);
    if (!$hasState) {
        $server->exec("CREATE TABLE sg_local_install (owner CHAR(64) PRIMARY KEY, estado VARCHAR(16) NOT NULL) ENGINE=InnoDB");
        $insert = $server->prepare("INSERT INTO sg_local_install (owner, estado) VALUES (?, 'preparando')");
        $insert->execute([$owner]);
        sgWriteNew($stateFile, json_encode(['db' => $db, 'key' => $key], JSON_THROW_ON_ERROR));
    } else {
        sgCheck($server->query("SHOW TABLES LIKE 'sg_local_install'")->fetchColumn() !== false,
            'Banco sem marcador de propriedade. Nenhuma alteracao permitida.');
        $marker = $server->prepare('SELECT estado FROM sg_local_install WHERE owner = ?');
        $marker->execute([$owner]);
        sgCheck($marker->fetchColumn() === 'pronto',
            'Banco nao reconhecido ou instalacao anterior incompleta. Nao repita migracoes DDL; revise/restaure o backup.');
    }

    $pending = sgMigrations($server, $project);
    if ($hasState && $pending !== []) {
        $backup = $backups . '/' . $db . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sql';
        echo "Criando backup privado antes de atualizar...\n";
        sgRun([$xampp . '/mysql/bin/mysqldump.exe', '--no-defaults', '--host=127.0.0.1', '--port=3306', '--user=root',
            '--single-transaction', '--skip-lock-tables', '--result-file=' . $backup, $db]);
        sgCheck(is_file($backup) && filesize($backup) > 0, 'Backup nao foi criado; atualizacao cancelada.');
        echo "Backup: {$backup}\n";
    }
    if (!file_exists($configFile)) {
        sgWriteNew($configFile, $config);
    }
    if ($pending !== [] || !$hasState) {
        $server->exec("UPDATE sg_local_install SET estado = 'preparando'");
        sgRun([PHP_BINARY, $project . '/bin/migrate.php']);
        sgCheck(sgMigrations($server, $project) === [], 'Ainda existem migracoes pendentes.');
        if (!$hasState) {
            $seed = file_get_contents($project . '/database/seeds/dev_usuario_teste.sql');
            sgCheck(is_string($seed), 'Seed de demonstracao nao encontrado.');
            $server->exec($seed);
        }
        $server->exec("UPDATE sg_local_install SET estado = 'pronto'");
    }
    $relative = substr($project, strlen($htdocs) + 1);
    $url = 'http://localhost/' . implode('/', array_map('rawurlencode', explode('/', $relative))) . '/public/';
    echo "\nAmbiente pronto. Banco: {$db}\n";
    echo "Endereco (Apache na porta padrao): {$url}\n";
    if (!$hasState) {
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
