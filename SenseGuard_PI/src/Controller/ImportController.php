<?php
declare(strict_types=1);

namespace SenseGuard\Controller;

use SenseGuard\Http\ApiException;
use SenseGuard\Http\Request;
use SenseGuard\Http\Response;
use SenseGuard\Service\CsvReadingParser;
use SenseGuard\Service\CatalogFields;
use SenseGuard\Service\CatalogImport;
use SenseGuard\Service\ReadingImport;
use SenseGuard\Service\XlsxReadingParser;

final class ImportController extends ApiController
{
    private function service(): ReadingImport
    {
        return new ReadingImport($this->ctx->pdo, $this->ctx->user->corporationId, $this->ctx->user->id);
    }

    /** @return array{max_bytes:int,max_registros:int} */
    private function limits(): array
    {
        return [
            'max_bytes' => max(1024, min(10485760, (int) $this->ctx->config->get('import.max_bytes', CsvReadingParser::MAX_BYTES))),
            'max_registros' => max(1, min(CsvReadingParser::MAX_ROWS, (int) $this->ctx->config->get('import.max_rows', CsvReadingParser::MAX_ROWS))),
        ];
    }

    public function formats(Request $request): Response
    {
        $this->requireWrite();
        $kind = $this->kind($request);
        return Response::json([
            'formatos' => XlsxReadingParser::available() ? ['csv', 'xlsx'] : ['csv'],
            'entidade' => $kind,
            'cabecalho' => $kind === 'readings' ? CsvReadingParser::HEADER : array_keys(CatalogFields::columns($kind)),
            'obrigatorios' => $kind === 'readings' ? CsvReadingParser::HEADER : CatalogFields::REQUIRED[$kind],
            'rotulos' => $kind === 'readings' ? [] : CatalogFields::columns($kind),
        ] + $this->limits());
    }

    private function kind(Request $request): string
    {
        $kind = $request->query('tipo') ?? 'readings';
        if (!in_array($kind, ['readings','machines','sensors'], true)) {
            throw new ApiException(400, 'Tipo de importação inválido.', 'tipo');
        }
        return $kind;
    }

    public function show(Request $request): Response
    {
        $this->requireWrite();
        return Response::json($this->service()->find($request->requireId()));
    }

    public function store(Request $request, bool $validateOnly = false): Response
    {
        $this->requireWrite();
        $kind = $this->kind($request);
        $limits = $this->limits();
        $file = $request->uploadedFile('arquivo', $limits['max_bytes']);
        $path = $file['tmp_name'];
        $format = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($format, ['csv', 'xlsx'], true)) {
            throw new ApiException(415, 'Formato não suportado. Envie CSV ou XLSX.', 'arquivo');
        }
        if (!class_exists(\finfo::class)) {
            throw new ApiException(500, 'Habilite a extensão PHP fileinfo.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $allowed = $format === 'csv'
            ? ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel']
            : ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
        if (!in_array($mime, $allowed, true)) {
            throw new ApiException(415, 'O conteúdo não corresponde ao formato informado.', 'arquivo');
        }
        $rows = $format === 'csv'
            ? CsvReadingParser::parse($path, $limits['max_registros'], null, $kind)
            : XlsxReadingParser::parse($path, $limits['max_registros'], null, $kind);
        $result = $kind === 'readings'
            ? $this->service()->process($rows, $validateOnly, $format)
            : (new CatalogImport($this->ctx->pdo, $this->ctx->user->corporationId, $this->ctx->user->id))
                ->process($kind, $rows, $validateOnly, $format);
        if (!$validateOnly) {
            $this->ctx->audit->record('imports', (int) $result['importacao_id'], 'create', [
                'entidade' => $kind, 'status' => $result['status'], 'total' => $result['total_registros'], 'importados' => $result['registros_importados'],
                'rejeitados' => $result['registros_rejeitados'], 'duplicados' => $result['registros_duplicados'],
            ]);
        }
        return Response::json($result, $result['success'] ? ($validateOnly ? 200 : 201) : 422);
    }
}
