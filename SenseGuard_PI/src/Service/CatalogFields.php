<?php

declare(strict_types=1);

namespace SenseGuard\Service;

use SenseGuard\Domain\Specs;
use SenseGuard\Http\ApiException;
use SenseGuard\Validation\Fields;
use SenseGuard\Validation\Validator;

/** Contrato de importação: reutiliza os tipos, limites e enums do CRUD. */
final class CatalogFields
{
    public const MACHINE = [
        'name'=>'Nome', 'serialNumber'=>'Número de série', 'model'=>'Modelo',
        'manufacturer'=>'Fabricante', 'location'=>'Localização', 'department'=>'Departamento',
        'status'=>'Status', 'installDate'=>'Data de instalação',
        'lastMaintenance'=>'Última manutenção', 'nextMaintenance'=>'Próxima manutenção',
    ];
    public const SENSOR = [
        'name'=>'Nome', 'type'=>'Tipo', 'unit'=>'Unidade', 'location'=>'Localização',
        'minThreshold'=>'Limite mínimo', 'maxThreshold'=>'Limite máximo',
        'machineId'=>'ID da máquina', 'machineSerial'=>'Número de série da máquina',
    ];
    public const REQUIRED = ['machines'=>['name'], 'sensors'=>['name','type','minThreshold','maxThreshold']];

    /** @return array<string,string> */
    public static function columns(string $kind): array
    {
        return match ($kind) {
            'machines' => self::MACHINE,
            'sensors' => self::SENSOR,
            default => throw new ApiException(400, 'Tipo de importação inválido.', 'tipo'),
        };
    }

    /** Aceita chaves da API e os rótulos em português; ordem livre, sem campos desconhecidos.
     * @param list<string|null> $header
     * @return list<string>
     */
    public static function header(string $kind, array $header): array
    {
        $map = [];
        foreach (self::columns($kind) as $key => $label) {
            $map[mb_strtolower($key)] = $key;
            $map[mb_strtolower($label)] = $key;
        }
        $out = [];
        foreach ($header as $cell) {
            $key = $map[mb_strtolower(trim($cell ?? ''))] ?? null;
            if ($key === null || in_array($key, $out, true)) {
                throw new ApiException(422, 'Cabeçalho contém coluna desconhecida, vazia ou repetida.', 'arquivo');
            }
            $out[] = $key;
        }
        if (array_diff(self::REQUIRED[$kind], $out) !== []) {
            throw new ApiException(422, 'Faltam colunas obrigatórias: ' . implode(', ', array_diff(self::REQUIRED[$kind], $out)) . '.', 'arquivo');
        }
        return $out;
    }

    /**
     * @param list<string> $header
     * @param list<string|null> $cells
     * @return array<string,mixed>
     */
    public static function normalize(string $kind, array $header, array $cells): array
    {
        $input = [];
        foreach ($header as $i => $key) {
            $value = trim($cells[$i] ?? '');
            if ($value === '') {
                continue;
            }
            if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new ApiException(422, 'Caracteres de controle não permitidos.', $key);
            }
            $input[$key] = $value;
        }
        foreach (self::REQUIRED[$kind] as $key) {
            if (!isset($input[$key])) {
                throw new ApiException(422, 'Campo obrigatório não preenchido.', $key);
            }
        }
        $spec = $kind === 'machines' ? Specs::MACHINE : Specs::SENSOR;
        foreach ($input as $key => $value) {
            if (($spec[$key]['type'] ?? '') === 'text' || $key === 'machineSerial') {
                if (preg_match('/^[=+@-]/', $value)) {
                    throw new ApiException(422, 'Texto com prefixo de fórmula não permitido.', $key);
                }
            }
            if (in_array($key, ['type','status'], true)) {
                $input[$key] = strtr(mb_strtolower($value), ['ã'=>'a','ç'=>'c','í'=>'i','ú'=>'u','ó'=>'o','é'=>'e','ê'=>'e','á'=>'a','â'=>'a']);
                if ($input[$key] === 'em manutencao') {
                    $input[$key] = 'manutencao';
                }
            }
            if (in_array($key, ['minThreshold','maxThreshold'], true)) {
                $value = str_replace(',', '.', $value);
                if (preg_match('/^[+-]?\d{1,10}(?:\.\d{1,4})?$/D', $value) !== 1) {
                    throw new ApiException(422, 'Informe um decimal de até quatro casas, sem milhares.', $key);
                }
                $input[$key] = $value;
            }
            if (($spec[$key]['type'] ?? '') === 'date' && (int) substr($value, 0, 4) < 1000) {
                throw new ApiException(422, 'Data fora do intervalo permitido. Use AAAA-MM-DD.', $key);
            }
        }
        if ($kind === 'machines') {
            // Não declarar equipamento em operação quando o status não veio da fonte.
            $input['status'] ??= 'inativo';
            $data = Fields::validate($input, Specs::MACHINE);
            foreach ([['data_instalacao','ultima_manutencao','lastMaintenance'],['data_instalacao','proxima_manutencao','nextMaintenance'],['ultima_manutencao','proxima_manutencao','nextMaintenance']] as [$a,$b,$field]) {
                if ($data[$a] !== null && $data[$b] !== null && $data[$a] > $data[$b]) {
                    throw new ApiException(422, 'Datas de instalação/manutenção em ordem incompatível.', $field);
                }
            }
            return $data;
        }
        $data = Fields::validate($input, Specs::SENSOR);
        if ($data['min_limite'] > $data['max_limite']) {
            throw new ApiException(422, 'Limite mínimo maior que o máximo.', 'minThreshold');
        }
        if (isset($input['machineId'], $input['machineSerial'])) {
            throw new ApiException(422, 'Informe ID ou número de série da máquina, não ambos.', 'machineId');
        }
        $id = isset($input['machineId']) ? Validator::id($input['machineId'], 'machineId', 'máquina') : null;
        if ($id !== null && $id > 4294967295) {
            throw new ApiException(422, 'ID da máquina inválido.', 'machineId');
        }
        $data['id_maquina'] = $id;
        $data['machineSerial'] = Validator::text($input['machineSerial'] ?? null, 'machineSerial', 'número de série da máquina', 50);
        $data['status'] = 'offline';
        $data['valor_atual'] = 0;
        $data['ultima_leitura'] = null;
        return $data;
    }
}
