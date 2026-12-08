<?php
declare(strict_types=1);

namespace SenseGuard\Service;

use DOMDocument;
use DOMElement;
use DOMXPath;
use SenseGuard\Http\ApiException;
use ZipArchive;

/**
 * Leitor OOXML restrito a uma planilha tabular; não executa fórmulas nem extrai arquivos.
 * @phpstan-import-type ReadingRow from CsvReadingParser
 */
final class XlsxReadingParser
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const MAX_EXPANDED = 16777216;

    public static function available(): bool
    {
        return class_exists(ZipArchive::class) && class_exists(DOMDocument::class);
    }

    private static function invalid(string $message = 'Estrutura XLSX inválida ou não suportada.'): never
    {
        throw new ApiException(422, $message, 'arquivo');
    }

    /** @return list<array{line:int,data:array<string,mixed>|null,error:array{linha:int,campo:string,codigo:string,mensagem:string}|null}> */
    public static function parse(string $path, int $limit = CsvReadingParser::MAX_ROWS, ?int $now = null, string $kind = 'readings'): array
    {
        if (!self::available()) {
            throw new ApiException(415, 'XLSX indisponível: habilite as extensões PHP zip e dom.', 'arquivo');
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            self::invalid('Arquivo XLSX corrompido.');
        }
        try {
            $names = self::checkArchive($zip);
            if (!isset($names['[Content_Types].xml'], $names['xl/workbook.xml'], $names['xl/_rels/workbook.xml.rels'])) {
                self::invalid();
            }
            $types = self::xml($zip, '[Content_Types].xml');
            $mainType = (new DOMXPath($types))->query('//*[local-name()="Override" and @PartName="/xl/workbook.xml"]');
            $main = $mainType === false ? null : $mainType->item(0);
            if ($mainType === false || $mainType->length !== 1 || !$main instanceof DOMElement || $main->getAttribute('ContentType') !== 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml') {
                self::invalid('Somente arquivos XLSX sem macros são aceitos.');
            }
            $relations = [];
            foreach (array_keys($names) as $name) {
                if (!str_ends_with($name, '.rels')) {
                    continue;
                }
                $doc = self::xml($zip, $name);
                foreach ((new DOMXPath($doc))->query('//*[local-name()="Relationship"]') as $rel) {
                    if (!$rel instanceof DOMElement) {
                        self::invalid();
                    }
                    $target = $rel->getAttribute('Target');
                    if (strcasecmp($rel->getAttribute('TargetMode'), 'External') === 0 || preg_match('~^[a-z][a-z0-9+.-]*:|^//~i', $target)) {
                        self::invalid('Relacionamentos externos não são aceitos.');
                    }
                    if ($name === 'xl/_rels/workbook.xml.rels') {
                        $id = $rel->getAttribute('Id');
                        if (isset($relations[$id])) {
                            self::invalid();
                        }
                        $relations[$id] = [$target, $rel->getAttribute('Type')];
                    }
                }
            }
            $book = self::xml($zip, 'xl/workbook.xml');
            $sheets = $book->getElementsByTagNameNS(self::NS, 'sheet');
            if ($sheets->length !== 1) {
                self::invalid('Utilize uma única planilha de leituras no XLSX.');
            }
            $sheet = $sheets->item(0);
            if (!$sheet instanceof DOMElement) {
                self::invalid();
            }
            [$target, $type] = $relations[$sheet->getAttributeNS(self::REL, 'id')] ?? ['', ''];
            $target = str_starts_with($target, '/xl/') ? substr($target, 1) : 'xl/' . $target;
            if ($type !== self::REL . '/worksheet' || !preg_match('~^xl/worksheets/[a-zA-Z0-9_-]+\.xml$~D', $target) || !isset($names[$target])) {
                self::invalid();
            }
            $props = $book->getElementsByTagNameNS(self::NS, 'workbookPr')->item(0);
            $date1904 = $props instanceof DOMElement && in_array($props->getAttribute('date1904'), ['1', 'true'], true);
            $shared = [];
            if (isset($names['xl/sharedStrings.xml'])) {
                $doc = self::xml($zip, 'xl/sharedStrings.xml');
                foreach ($doc->getElementsByTagNameNS(self::NS, 'si') as $item) {
                    if (count($shared) >= 20000) {
                        self::invalid('Tabela de textos XLSX muito grande.');
                    }
                    $shared[] = self::text($item);
                }
                unset($doc);
            }
            $doc = self::xml($zip, $target);
            if ($doc->getElementsByTagNameNS(self::NS, 'f')->length > 0 || $doc->getElementsByTagNameNS(self::NS, 'mergeCell')->length > 0) {
                self::invalid('Fórmulas e células mescladas não são aceitas. Cole somente valores.');
            }
            return self::rows($doc, $shared, $date1904, $limit, $now, $kind);
        } finally {
            $zip->close();
        }
    }

    /** @return array<string, true> */
    private static function checkArchive(ZipArchive $zip): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > 128) {
            self::invalid('Quantidade de partes XLSX inválida.');
        }
        $names = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                self::invalid();
            }
            $name = $stat['name'];
            $size = $stat['size'];
            $compressed = $stat['comp_size'];
            if (isset($names[$name]) || !preg_match('~^[A-Za-z0-9_.\[\]/-]+$~D', $name)
                || str_starts_with($name, '/') || preg_match('~(?:^|/)\.\.?(?:/|$)~', $name)
                || preg_match('~(?:vbaProject|externalLinks|embeddings|activeX|connections|macrosheets|customXml)~i', $name)
                || $stat['encryption_method'] !== 0
                || $size > 8388608 || ($size > 0 && ($compressed < 1 || $size > 250 * $compressed))) {
                self::invalid('Parte XLSX proibida ou limite de expansão excedido.');
            }
            $total += $size;
            if ($total > self::MAX_EXPANDED) {
                self::invalid('Limite total de expansão XLSX excedido.');
            }
            $names[$name] = true;
        }
        return $names;
    }

    private static function xml(ZipArchive $zip, string $name): DOMDocument
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            self::invalid();
        }
        // Solicita no máximo o tamanho declarado + 1; nunca extrai ZIP em disco.
        $raw = $zip->getFromName($name, $stat['size'] + 1);
        if ($raw === false || $raw === '' || strlen($raw) !== $stat['size'] || preg_match('//u', $raw) !== 1
            || str_contains($raw, "\0") || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $raw)
            || preg_match('/<\?xml[^?]*encoding\s*=\s*["\'](?!utf-8["\'])/i', $raw)) {
            self::invalid('XML interno inválido; DTDs e entidades não são aceitos.');
        }
        $doc = new DOMDocument();
        $doc->resolveExternals = false;
        $doc->substituteEntities = false;
        $old = libxml_use_internal_errors(true);
        try {
            if (!$doc->loadXML($raw, LIBXML_NONET | LIBXML_COMPACT) || $doc->doctype !== null) {
                self::invalid('XML interno corrompido.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
        return $doc;
    }

    private static function text(DOMElement $item): string
    {
        $value = '';
        foreach ($item->getElementsByTagNameNS(self::NS, 't') as $node) {
            $value .= $node->textContent;
            if (strlen($value) > 4096) {
                self::invalid('Célula XLSX muito extensa.');
            }
        }
        return $value;
    }

    /**
     * @param list<string> $shared
     * @return list<array{line:int,data:array<string,mixed>|null,error:array{linha:int,campo:string,codigo:string,mensagem:string}|null}>
     */
    private static function rows(DOMDocument $doc, array $shared, bool $date1904, int $limit, ?int $now, string $entity): array
    {
        $rows = [];
        $previous = 0;
        $header = false;
        $columns = CsvReadingParser::HEADER;
        $maxColumns = $entity === 'readings' ? 3 : count(CatalogFields::columns($entity));
        foreach ($doc->getElementsByTagNameNS(self::NS, 'row') as $row) {
            $number = $row->getAttribute('r');
            if (!ctype_digit($number) || (int) $number <= $previous || (int) $number > 1048576) {
                self::invalid('Numeração de linhas XLSX inválida.');
            }
            $line = $previous = (int) $number;
            $cells = array_fill(0, $header ? count($columns) : $maxColumns, '');
            $seen = [];
            foreach ($row->getElementsByTagNameNS(self::NS, 'c') as $cell) {
                $ref = $cell->getAttribute('r');
                if (!preg_match('/^([A-J])' . $line . '$/D', $ref, $m) || isset($seen[$ref]) || ord($m[1]) - 65 >= count($cells)) {
                    self::invalid('Coluna fora do cabeçalho ou referência XLSX inválida.');
                }
                $seen[$ref] = true;
                $i = ord($m[1]) - 65;
                $kind = $cell->getAttribute('t');
                $v = $cell->getElementsByTagNameNS(self::NS, 'v')->item(0);
                $value = $v === null ? '' : $v->textContent;
                if ($kind === 'inlineStr') {
                    $value = self::text($cell);
                } elseif ($kind === 's') {
                    if (!ctype_digit($value) || !isset($shared[(int) $value])) {
                        self::invalid('Referência de texto XLSX inválida.');
                    }
                    $value = $shared[(int) $value];
                } elseif (!in_array($kind, ['', 'n', 'd', 'str'], true)) {
                    if ($entity !== 'readings') {
                        self::invalid('Tipo de célula incompatível com o cadastro.');
                    }
                    $value = '!TIPO_INVALIDO';
                 } elseif ($line > 1 && in_array($kind, ['', 'n'], true) && $value !== '') {
                    $column = $columns[$i] ?? '';
                    if ($column === 'readAt') {
                        $value = self::serialDate($value, $date1904);
                    } elseif (in_array($column, ['installDate','lastMaintenance','nextMaintenance'], true)) {
                        $dateValue = self::serialDate($value, $date1904);
                        $value = $dateValue !== '' && str_ends_with($dateValue, ' 00:00:00') ? substr($dateValue, 0, 10) : '!DATA_INVALIDA';
                    }
                }
                if (strlen($value) > 4096) {
                    self::invalid('Célula XLSX muito extensa.');
                }
                $cells[$i] = $value;
            }
            if (!$header) {
                if ($line !== 1) {
                    self::invalid('O cabeçalho deve estar na primeira linha.');
                }
                if ($entity === 'readings') {
                    if ($cells !== CsvReadingParser::HEADER) {
                        self::invalid('Cabeçalho esperado na linha 1: sensorId,value,readAt.');
                    }
                } else {
                    while ($cells !== [] && end($cells) === '') {
                        array_pop($cells);
                    }
                    $columns = CatalogFields::header($entity, $cells);
                }
                $header = true;
                continue;
            }
            if (count(array_filter($cells, static fn (string $v): bool => trim($v) !== '')) === 0) {
                continue;
            }
            if (count($rows) >= $limit) {
                throw new ApiException(413, 'Limite de registros excedido.', 'arquivo');
            }
            try {
                $rows[] = ['line' => $line, 'data' => $entity === 'readings' ? CsvReadingParser::normalize($cells, $now) : CatalogFields::normalize($entity, $columns, $cells), 'error' => null];
            } catch (ApiException $e) {
                $rows[] = ['line' => $line, 'data' => null, 'error' => CsvReadingParser::error($line, $e->field() ?? 'arquivo', 'INVALID_VALUE', $e->getMessage())];
            }
        }
        if (!$header || $rows === []) {
            self::invalid('A planilha não contém registros.');
        }
        return $rows;
    }

    private static function serialDate(string $value, bool $date1904): string
    {
        if (!is_numeric($value)) {
            return '';
        }
        $serial = (float) $value;
        if (!is_finite($serial) || $serial < 0 || $serial > 2958465 || (!$date1904 && floor($serial) === 60.0)) {
            return '';
        }
        // O Excel inclui o inexistente 29/02/1900. Não o aceita como data real.
        if (!$date1904 && $serial >= 61) {
            --$serial;
        }
        $base = new \DateTimeImmutable($date1904 ? '1904-01-01' : '1899-12-31', new \DateTimeZone('UTC'));
        return $base->modify('+' . (int) round($serial * 86400) . ' seconds')->format('Y-m-d H:i:s');
    }
}
