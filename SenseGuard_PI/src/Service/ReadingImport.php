<?php
declare(strict_types=1);

namespace SenseGuard\Service;

use PDO;
use SenseGuard\Core\Database;
use SenseGuard\Domain\ReadingOrigin;
use SenseGuard\Domain\SensorStatusRules;
use SenseGuard\Http\ApiException;
use SenseGuard\Repository\ReadingRepository;
use SenseGuard\Repository\SensorRepository;

/**
 * Lote atômico; a organização e o operador nunca vêm do arquivo.
 * @phpstan-import-type ReadingRow from CsvReadingParser
 */
final class ReadingImport
{
    public function __construct(private PDO $pdo, private int $corporationId, private int $userId)
    {
    }

    /**
     * @param list<ReadingRow> $rows
     * @return array<string,mixed>
     */
    public function process(array $rows, bool $validateOnly, string $format = 'csv'): array
    {
        return Database::transaction($this->pdo, function () use ($rows, $validateOnly, $format): array {
            $ids = [];
            foreach ($rows as $row) {
                if ($row['data'] !== null) {
                    $ids[$row['data']['sensorId']] = true;
                }
            }
            $ids = array_keys($ids);
            sort($ids, SORT_NUMERIC);
            $lookup = $this->pdo->prepare(
                'SELECT id_sensor, tipo, id_maquina, min_limite, max_limite, ultima_leitura FROM sensor WHERE id_sensor = ? AND id_corporacao = ? FOR UPDATE'
            );
            $latestHistory = $this->pdo->prepare('SELECT data_hora FROM dados WHERE id_sensor = ? AND id_corporacao = ? AND anulada_em IS NULL ORDER BY data_hora DESC, id_medida DESC LIMIT 1 FOR UPDATE');
            $sensors = [];
            foreach ($ids as $id) {
                $lookup->execute([$id, $this->corporationId]);
                $sensors[$id] = $lookup->fetch();
                $lookup->closeCursor();
                if ($sensors[$id]) {
                    $latestHistory->execute([$id, $this->corporationId]);
                    $at = $latestHistory->fetchColumn();
                    $latestHistory->closeCursor();
                    if ($at !== false && ($sensors[$id]['ultima_leitura'] === null || $at > $sensors[$id]['ultima_leitura'])) {
                        $sensors[$id]['ultima_leitura'] = $at;
                    }
                }
            }
            // As importações concorrentes do mesmo sensor são serializadas pelo lock.
            $exists = $this->pdo->prepare('SELECT id_medida FROM dados WHERE id_sensor = ? AND id_corporacao = ? AND data_hora = ? LIMIT 1 FOR UPDATE');
            $valid = [];
            $seen = [];
            $errors = [];
            $rejected = 0;
            $duplicates = 0;
            foreach ($rows as $row) {
                $data = $row['data'];
                $error = $row['error'];
                if ($error !== null || $data === null) {
                    ++$rejected;
                    $error ??= CsvReadingParser::error($row['line'], 'arquivo', 'INVALID_VALUE', 'Registro inválido.');
                } elseif (!$sensors[$data['sensorId']]) {
                    ++$rejected;
                    $error = CsvReadingParser::error($row['line'], 'sensorId', 'UNKNOWN_SENSOR', 'Sensor não disponível na organização atual.');
                } else {
                    $key = $data['sensorId'] . '|' . $data['readAt'];
                    $exists->execute([$data['sensorId'], $this->corporationId, $data['readAt']]);
                    $duplicate = $exists->fetchColumn() !== false || isset($seen[$key]);
                    $exists->closeCursor();
                    $seen[$key] = true;
                    if ($duplicate) {
                        ++$duplicates;
                        $error = CsvReadingParser::error($row['line'], 'readAt', 'DUPLICATE', 'Já existe leitura nesse horário para o sensor.');
                    } else {
                        $valid[] = $data;
                    }
                }
                if ($error !== null && count($errors) < 100) {
                    $errors[] = $error;
                }
            }
            $ok = $rejected === 0 && $duplicates === 0;
            $result = [
                'success' => $ok,
                'status' => $validateOnly ? ($ok ? 'validado' : 'invalido') : ($ok ? 'concluido' : 'rejeitado'),
                'importacao_id' => null, 'formato' => $format,
                'total_registros' => count($rows), 'registros_validos' => count($valid),
                'registros_importados' => !$validateOnly && $ok ? count($valid) : 0,
                'registros_rejeitados' => $rejected, 'registros_duplicados' => $duplicates,
                'registros_validos_nao_importados' => !$validateOnly && $ok ? 0 : count($valid),
                'erros' => $errors, 'erros_truncados' => $rejected + $duplicates > count($errors),
            ];
            if ($validateOnly) {
                return $result;
            }
            $stmt = $this->pdo->prepare('INSERT INTO importacao (id_corporacao, id_usuario, resultado) VALUES (?, ?, ?)');
            $stmt->execute([$this->corporationId, $this->userId, json_encode($result, JSON_THROW_ON_ERROR)]);
            $id = (int) $this->pdo->lastInsertId();
            $result['importacao_id'] = (string) $id;
            if ($ok) {
                usort($valid, static fn (array $a, array $b): int => [$a['sensorId'], $a['readAt']] <=> [$b['sensorId'], $b['readAt']]);
                $history = new ReadingRepository($this->pdo, $this->corporationId);
                $repo = new SensorRepository($this->pdo, $this->corporationId);
                foreach ($valid as $data) {
                    $sensorId = $data['sensorId'];
                    $sensor = $sensors[$sensorId];
                    $history->insert((string) $sensor['tipo'], $data['value'], $data['readAt'],
                        $sensor['id_maquina'] === null ? null : (int) $sensor['id_maquina'],
                        $sensorId, ReadingOrigin::Importacao, $this->userId, $id);
                    if ($sensor['ultima_leitura'] === null || $data['readAt'] >= $sensor['ultima_leitura']) {
                        $status = SensorStatusRules::fromValue($data['value'], (float) $sensor['min_limite'], (float) $sensor['max_limite']);
                        $repo->applyReading($sensorId, $data['value'], $status->value, $data['readAt']);
                        $sensors[$sensorId]['ultima_leitura'] = $data['readAt'];
                    }
                }
            }
            // Metadados e medições têm o mesmo commit. Não armazenamos o arquivo nem seu nome.
            $update = $this->pdo->prepare('UPDATE importacao SET resultado = ? WHERE id_importacao = ? AND id_corporacao = ?');
            $update->execute([json_encode($result, JSON_THROW_ON_ERROR), $id, $this->corporationId]);
            return $result;
        });
    }

    /** @return array<string,mixed> */
    public function find(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT resultado, criado_em, id_usuario FROM importacao WHERE id_importacao = ? AND id_corporacao = ?');
        $stmt->execute([$id, $this->corporationId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException(404, 'Importação não encontrada.');
        }
        return json_decode($row['resultado'], true, 32, JSON_THROW_ON_ERROR)
            + ['criado_em' => $row['criado_em'], 'id_usuario' => (string) $row['id_usuario']];
    }
}
