<?php

declare(strict_types=1);

namespace SenseGuard\Service;

use PDO;
use SenseGuard\Core\Database;
use SenseGuard\Domain\CatalogCompleteness;
use SenseGuard\Http\ApiException;
use SenseGuard\Repository\MachineRepository;
use SenseGuard\Repository\SensorRepository;

/** Criação exclusivamente; não altera registros existentes por aproximação de nome. */
final class CatalogImport
{
    public function __construct(private PDO $pdo, private int $corporationId, private int $userId)
    {
    }

    /** @param list<array{line:int,data:array<string,mixed>|null,error:array<string,mixed>|null}> $rows
     * @return array<string,mixed>
     */
    public function process(string $kind, array $rows, bool $validateOnly, string $format): array
    {
        CatalogFields::columns($kind);
        return Database::transaction($this->pdo, function () use ($kind, $rows, $validateOnly, $format): array {
            // Serializa os lotes cadastrais da organização. O banco mantém a unicidade da série.
            $lock = $this->pdo->prepare('SELECT id_corporacao FROM corporacao WHERE id_corporacao = ? FOR UPDATE');
            $lock->execute([$this->corporationId]);
            if ($lock->fetchColumn() === false) {
                throw new ApiException(403, 'Organização indisponível.');
            }
            $lock->closeCursor();
            $machine = $kind === 'machines';
            $repo = $machine ? new MachineRepository($this->pdo, $this->corporationId) : new SensorRepository($this->pdo, $this->corporationId);
            $existing = $this->pdo->prepare($machine
                ? 'SELECT id_maquina FROM maquina WHERE id_corporacao = ? AND ((num_serial IS NOT NULL AND num_serial = ?) OR (nome = ? AND (num_serial IS NULL OR num_serial = \'\' OR ? IS NULL))) LIMIT 1 FOR UPDATE'
                : 'SELECT id_sensor FROM sensor WHERE id_corporacao = ? AND nome = ? AND (id_maquina = ? OR id_maquina IS NULL OR ? IS NULL) LIMIT 1 FOR UPDATE');
            $bySerial = $this->pdo->prepare('SELECT id_maquina FROM maquina WHERE id_corporacao = ? AND num_serial = ? FOR UPDATE');
            $byId = $this->pdo->prepare('SELECT id_maquina FROM maquina WHERE id_corporacao = ? AND id_maquina = ? FOR UPDATE');
            // Mesma collation da base; inclui equivalência de maiúsculas e acentos no próprio lote.
            $weight = $this->pdo->prepare('SELECT HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci))');
            $key = static function (string $value) use ($weight): string {
                $weight->execute([$value]);
                $out = (string) $weight->fetchColumn();
                $weight->closeCursor();
                return $out;
            };
            $seenSerial = [];
            $seenNames = [];
            $valid = [];
            $errors = [];
            $warnings = [];
            $pending = 0;
            $rejected = 0;
            $duplicates = 0;
            foreach ($rows as $row) {
                $data = $row['data'];
                $error = $row['error'];
                if ($data === null || $error !== null) {
                    ++$rejected;
                } else {
                    if (!$machine) {
                        $serial = $data['machineSerial'];
                        unset($data['machineSerial']);
                        $reference = $serial !== null ? $bySerial : $byId;
                        if ($serial !== null || $data['id_maquina'] !== null) {
                            $reference->execute([$this->corporationId, $serial ?? $data['id_maquina']]);
                            $found = $reference->fetchColumn();
                            $reference->closeCursor();
                            if ($found === false) {
                                ++$rejected;
                                $error = CsvReadingParser::error($row['line'], $serial !== null ? 'machineSerial' : 'machineId', 'UNKNOWN_MACHINE', 'Máquina não encontrada na organização atual.');
                            } else {
                                $data['id_maquina'] = (int) $found;
                            }
                        }
                    }
                    if ($error === null) {
                        $nameKey = $key((string) $data['nome']);
                        $identity = $machine ? $data['num_serial'] : $data['id_maquina'];
                        $identityKey = $identity === null ? null : ($machine ? $key((string) $identity) : (string) $identity);
                        $previous = $seenNames[$nameKey] ?? [];
                        $duplicate = $previous !== [] && ($identityKey === null || in_array(null, $previous, true) || (!$machine && in_array($identityKey, $previous, true)));
                        if ($machine && $identityKey !== null && isset($seenSerial[$identityKey])) {
                            $duplicate = true;
                        }
                        $existing->execute($machine
                            ? [$this->corporationId, $identity, $data['nome'], $identity]
                            : [$this->corporationId, $data['nome'], $identity, $identity]);
                        $duplicate = $existing->fetchColumn() !== false || $duplicate;
                        $existing->closeCursor();
                        $seenNames[$nameKey][] = $identityKey;
                        if ($machine && $identityKey !== null) {
                            $seenSerial[$identityKey] = true;
                        }
                        if ($duplicate) {
                            ++$duplicates;
                            $error = CsvReadingParser::error($row['line'], 'name', 'DUPLICATE', 'Cadastro existente ou repetido no lote. Revise o nome, série ou vínculo; nenhum registro existente será sobrescrito.');
                        } else {
                            $missing = CatalogCompleteness::missing($kind, $data);
                            if ($missing !== []) {
                                ++$pending;
                                if (count($warnings) < 100) {
                                    $warnings[] = ['linha'=>$row['line'], 'campos'=>$missing];
                                }
                            }
                            $valid[] = ['line'=>$row['line'], 'data'=>$data];
                        }
                    }
                }
                if ($error !== null && count($errors) < 100) {
                    $errors[] = $error;
                }
            }
            $ok = $rejected === 0 && $duplicates === 0;
            $result = [
                'success'=>$ok, 'entidade'=>$kind, 'formato'=>$format, 'importacao_id'=>null,
                'status'=>$validateOnly ? ($ok ? 'validado' : 'invalido') : ($ok ? ($pending > 0 ? 'concluido_com_pendencias' : 'concluido') : 'rejeitado'),
                'total_registros'=>count($rows), 'registros_validos'=>count($valid),
                'registros_importados'=>0, 'registros_validos_nao_importados'=>count($valid),
                'registros_rejeitados'=>$rejected, 'registros_duplicados'=>$duplicates,
                'registros_com_pendencias'=>$pending, 'pendencias'=>$warnings, 'pendencias_truncadas'=>$pending > count($warnings),
                'erros'=>$errors, 'erros_truncados'=>$rejected + $duplicates > count($errors), 'cadastros'=>[],
            ];
            if ($validateOnly) {
                return $result;
            }
            $stmt = $this->pdo->prepare('INSERT INTO importacao (id_corporacao, id_usuario, resultado) VALUES (?, ?, ?)');
            $stmt->execute([$this->corporationId, $this->userId, '{}']);
            $id = (int) $this->pdo->lastInsertId();
            $result['importacao_id'] = (string) $id;
            if ($ok) {
                foreach ($valid as $entry) {
                    $recordId = $repo->insert($entry['data']);
                    $result['cadastros'][] = ['linha'=>$entry['line'], 'id'=>(string) $recordId];
                }
                $result['registros_importados'] = count($valid);
                $result['registros_validos_nao_importados'] = 0;
            }
            $update = $this->pdo->prepare('UPDATE importacao SET resultado = ? WHERE id_importacao = ? AND id_corporacao = ?');
            $update->execute([json_encode($result, JSON_THROW_ON_ERROR), $id, $this->corporationId]);
            return $result;
        });
    }
}
