<?php

declare(strict_types=1);

namespace SenseGuard\Domain;

/** Pendências são calculadas sobre o cadastro atual, não sobre o lote histórico. */
final class CatalogCompleteness
{
    public const MACHINE = [
        'num_serial' => 'Número de série', 'modelo' => 'Modelo', 'fabricante' => 'Fabricante',
        'localizacao' => 'Localização', 'departamento' => 'Departamento',
        'data_instalacao' => 'Data de instalação', 'ultima_manutencao' => 'Última manutenção',
        'proxima_manutencao' => 'Próxima manutenção',
    ];
    public const SENSOR = [
        'unidade' => 'Unidade de medida', 'localizacao' => 'Localização', 'id_maquina' => 'Máquina vinculada',
    ];

    /**
     * @param array<string,mixed> $row
     * @return list<string>
     */
    public static function missing(string $kind, array $row): array
    {
        $fields = $kind === 'machines' ? self::MACHINE : self::SENSOR;
        $out = [];
        foreach ($fields as $column => $label) {
            if (!isset($row[$column]) || trim((string) $row[$column]) === '') {
                $out[] = $label;
            }
        }
        return $out;
    }
}
