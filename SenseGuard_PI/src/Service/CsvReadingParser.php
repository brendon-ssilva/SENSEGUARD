<?php
declare(strict_types=1);

namespace SenseGuard\Service;

use SenseGuard\Http\ApiException;
use SenseGuard\Validation\Validator;

/**
 * Contrato de leituras tabulares; nenhuma fórmula ou conteúdo executável é aceito.
 *
 * @phpstan-type ReadingData array{sensorId:int, value:float, readAt:string}
 * @phpstan-type ReadingError array{linha:int, campo:string, codigo:string, mensagem:string}
 * @phpstan-type ReadingRow array{line:int, data:ReadingData|null, error:ReadingError|null}
 */
final class CsvReadingParser
{
    public const HEADER = ['sensorId', 'value', 'readAt'];
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 2097152;
    private const MAX_LINE = 4096;

    /** @return list<ReadingRow> */
    public static function parse(string $path, int $limit = self::MAX_ROWS, ?int $now = null): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ApiException(400, 'Não foi possível ler o arquivo.', 'arquivo');
        }
        try {
            $header = self::line($handle);
            if ($header === null) {
                throw new ApiException(422, 'Arquivo vazio.', 'arquivo');
            }
            $header = (string) preg_replace('/^\xEF\xBB\xBF/', '', $header);
            $delimiter = null;
            foreach ([',', ';'] as $candidate) {
                if (self::fields($header, $candidate) === self::HEADER) {
                    $delimiter = $candidate;
                    break;
                }
            }
            if ($delimiter === null) {
                throw new ApiException(422, 'Cabeçalho esperado: sensorId,value,readAt.', 'arquivo');
            }
            $rows = [];
            $line = 1;
            while (($raw = self::line($handle)) !== null) {
                ++$line;
                if (trim($raw) === '') {
                    continue;
                }
                if (count($rows) >= $limit) {
                    throw new ApiException(413, 'Limite de registros excedido.', 'arquivo');
                }
                try {
                    $fields = self::fields($raw, $delimiter);
                    if ($fields === null || count($fields) !== 3) {
                        throw new ApiException(422, 'A linha deve conter três colunas CSV válidas.', 'arquivo');
                    }
                    $rows[] = ['line' => $line, 'data' => self::normalize($fields, $now), 'error' => null];
                } catch (ApiException $e) {
                    $rows[] = ['line' => $line, 'data' => null, 'error' => self::error($line, $e->field() ?? 'arquivo', 'INVALID_VALUE', $e->getMessage())];
                }
            }
            if ($rows === []) {
                throw new ApiException(422, 'O arquivo não contém registros.', 'arquivo');
            }
            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $handle */
    private static function line($handle): ?string
    {
        $raw = fgets($handle, self::MAX_LINE + 2);
        if ($raw === false) {
            if (!feof($handle)) {
                throw new ApiException(400, 'Falha de leitura do CSV.', 'arquivo');
            }
            return null;
        }
        if (strlen($raw) > self::MAX_LINE || preg_match('//u', $raw) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw)) {
            throw new ApiException(422, 'CSV inválido: utilize UTF-8 e linhas de até 4096 bytes.', 'arquivo');
        }
        return rtrim($raw, "\r\n");
    }

    /**
     * CSV com aspas duplas escapadas, sem registros multilinha (campos escalares).
     * @return list<string|null>|null
     */
    private static function fields(string $line, string $delimiter): ?array
    {
        $d = preg_quote($delimiter, '~');
        $field = '(?:"(?:[^"]|"")*"|[^"' . $d . ']*)';
        if (preg_match('~\A' . $field . '(?:' . $d . $field . ')*\z~D', $line) !== 1) {
            return null;
        }
        return str_getcsv($line, $delimiter, '"', '');
    }

    /**
     * @param list<string|null> $fields
     * @return ReadingData
     */
    public static function normalize(array $fields, ?int $now = null): array
    {
        [$sensor, $value, $date] = array_map(static fn (?string $v): string => trim($v ?? ''), $fields);
        $id = Validator::id($sensor, 'sensorId', 'sensor');
        if ($id > 4294967295) {
            throw new ApiException(422, 'Identificador de sensor fora do intervalo.', 'sensorId');
        }
        // Mesma escala do valor atual do sensor; decimal sem milhares, sem expoentes.
        $value = str_replace(',', '.', $value);
        if (preg_match('/^[+-]?\d{1,10}(?:\.\d{1,4})?$/D', $value) !== 1) {
            throw new ApiException(422, 'Valor decimal com até quatro casas, sem separador de milhares.', 'value');
        }
        $number = Validator::number($value, 'value', 'valor da leitura', -1000000000, 1000000000);
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/D', $date) !== 1 || (int) substr($date, 0, 4) < 1000) {
            throw new ApiException(422, 'Informe data e hora no formato AAAA-MM-DD HH:MM:SS.', 'readAt');
        }
        $at = Validator::dateTime($date, 'readAt', 'data da leitura');
        if ($at === null || strtotime($at) === false || strtotime($at) > ($now ?? time()) + 300) {
            throw new ApiException(422, 'Data de leitura inválida ou no futuro.', 'readAt');
        }
        return ['sensorId' => $id, 'value' => $number, 'readAt' => $at];
    }

    /** @return ReadingError */
    public static function error(int $line, string $field, string $code, string $message): array
    {
        return ['linha' => $line, 'campo' => $field, 'codigo' => $code, 'mensagem' => $message];
    }
}
