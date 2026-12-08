<?php

declare(strict_types=1);

namespace SenseGuard\Repository;

final class SensorRepository extends TenantRepository
{
    protected function table(): string
    {
        return 'sensor';
    }

    protected function primaryKey(): string
    {
        return 'id_sensor';
    }

    protected function columns(): string
    {
        return 'id_sensor, nome, tipo, unidade, localizacao, min_limite, max_limite, valor_atual, status, ultima_leitura, id_maquina, id_corporacao';
    }

    /** Projeção da última leitura válida por sensor, inclusive inserções diretas no histórico. */
    public function operationalRows(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.*, d.valor AS history_value, d.data_hora AS history_at
             FROM sensor s LEFT JOIN dados d ON d.id_medida = (
                SELECT h.id_medida FROM dados h WHERE h.id_sensor = s.id_sensor
                  AND h.id_corporacao = s.id_corporacao AND h.anulada_em IS NULL
                ORDER BY h.data_hora DESC, h.id_medida DESC LIMIT 1
             ) WHERE s.id_corporacao = ? ORDER BY s.id_sensor'
        );
        $stmt->execute([$this->corporationId]);
        return $stmt->fetchAll();
    }

    /** Atualiza a leitura atual somente quando não é anterior ao estado persistido. */
    public function applyReading(int $sensorId, float $value, string $status, string $readAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sensor SET valor_atual = ?, status = ?, ultima_leitura = ? WHERE id_sensor = ? AND id_corporacao = ? AND (ultima_leitura IS NULL OR ultima_leitura <= ?)'
        );
        $stmt->execute([$value, $status, $readAt, $sensorId, $this->corporationId, $readAt]);
    }
}
