<?php
declare(strict_types=1);

namespace SenseGuard\Controller;

use SenseGuard\Http\ApiException;
use SenseGuard\Http\Request;
use SenseGuard\Http\Response;
use SenseGuard\Service\CsvReadingParser;
use SenseGuard\Service\ReadingImport;

final class ImportController extends ApiController
{
    private function service(): ReadingImport
    {
        return new ReadingImport($this->ctx->pdo, $this->ctx->user->corporationId, $this->ctx->user->id);
    }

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
        return Response::json(['formatos' => ['csv'], 'entidade' => 'readings', 'cabecalho' => CsvReadingParser::HEADER] + $this->limits());
    }

    public function show(Request $request): Response
    {
        $this->requireWrite();
        return Response::json($this->service()->find($request->requireId()));
    }

    public function store(Request $request, bool $validateOnly = false): Response
    {
        $this->requireWrite();
        $limits = $this->limits();
        $file = $request->uploadedFile('arquivo', $limits['max_bytes']);
        $path = $file['tmp_name'];
        if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'csv') {
            throw new ApiException(415, 'Formato não suportado. Envie CSV.', 'arquivo');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'], true)) {
            throw new ApiException(415, 'O conteúdo não corresponde a um CSV de texto.', 'arquivo');
        }
        $rows = CsvReadingParser::parse($path, $limits['max_registros']);
        $result = $this->service()->process($rows, $validateOnly);
        if (!$validateOnly) {
            $this->ctx->audit->record('imports', (int) $result['importacao_id'], 'create', [
                'status' => $result['status'], 'total' => $result['total_registros'], 'importados' => $result['registros_importados'],
                'rejeitados' => $result['registros_rejeitados'], 'duplicados' => $result['registros_duplicados'],
            ]);
        }
        return Response::json($result, $result['success'] ? ($validateOnly ? 200 : 201) : 422);
    }
}
