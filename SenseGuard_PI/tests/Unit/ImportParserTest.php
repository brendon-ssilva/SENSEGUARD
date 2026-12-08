<?php
declare(strict_types=1);

namespace SenseGuard\Tests\Unit;

use SenseGuard\Http\Request;
use SenseGuard\Service\CsvReadingParser;
use SenseGuard\Service\XlsxReadingParser;
use SenseGuard\Tests\TestCase;
use ZipArchive;

final class ImportParserTest extends TestCase
{
    private function csv(string $data, int $limit = 5000): array
    {
        $path = tempnam(sys_get_temp_dir(), 'sgcsv');
        try {
            file_put_contents($path, $data);
            return CsvReadingParser::parse($path, $limit, strtotime('2026-12-01 00:00:00'));
        } finally {
            unlink($path);
        }
    }

    public function testCsvBomSemicolonAndQuotes(): void
    {
        $rows = $this->csv("\xEF\xBB\xBFsensorId;value;readAt\r\n3;\"12,3456\";\"2026-11-01 10:00:00\"\r\n");
        $this->assertSame(['sensorId'=>3,'value'=>12.3456,'readAt'=>'2026-11-01 10:00:00'], $rows[0]['data']);
        $this->assertSame(2, $rows[0]['line']);
    }

    public function testCsvRowErrorsAndPrecision(): void
    {
        $rows = $this->csv("sensorId,value,readAt\n3,1.23456,2026-11-01 10:00:00\n3,0,2026-02-30 10:00:00\n,3,2026-11-01 10:00:00\n3,=1+2,2026-11-01 10:00:00\n3,2,2026-12-02 10:00:00\n3,2,2026-11-01 10:00:00\n");
        $this->assertSame(['value','readAt','sensorId','value','readAt'], array_map(static fn($r) => $r['error']['campo'], array_slice($rows, 0, 5)));
        $this->assertNull($rows[5]['error']);
    }

    public function testCsvHeaderEmptyAndLimits(): void
    {
        foreach (['', "sensorId,value,readAt\n", "sensorId,value,id_corporacao\n", "sensorId,value,value\n", "\xFF\x00"] as $data) {
            $this->assertApiError(fn()=> $this->csv($data), 422);
        }
        $this->assertApiError(fn()=> $this->csv("sensorId,value,readAt\n3,1,2026-11-01 10:00:00\n3,2,2026-11-01 10:01:00\n",1),413);
        $this->assertApiError(fn()=> $this->csv("sensorId,value,readAt\n" . str_repeat('x',4097)),422);
    }

    public function testMultipartRejectsWrongTypeAndOversize(): void
    {
        $this->assertApiError(fn()=> (new Request('POST',[],['CONTENT_TYPE'=>'application/json']))->uploadedFile('arquivo',1024),415);
        $this->assertApiError(fn()=> (new Request('POST',[],['CONTENT_TYPE'=>'multipart/form-data','CONTENT_LENGTH'=>'999999']))->uploadedFile('arquivo',1024),413);
        $this->assertApiError(fn()=> (new Request('POST',[],['CONTENT_TYPE'=>'multipart/form-data']))->uploadedFile('arquivo',1024),400);
        $this->assertApiError(fn()=> (new Request('POST',[],['CONTENT_TYPE'=>'multipart/form-data'],null,['arquivo'=>['error'=>UPLOAD_ERR_INI_SIZE]]))->uploadedFile('arquivo',1024),413);
    }

    private function xlsx(string $row, string $extra = '', bool $external = false): array
    {
        $path = tempnam(sys_get_temp_dir(), 'sgxlsx');
        $z = new ZipArchive();
        try {
            $this->assertSame(true,$z->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE));
            $z->addFromString('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
            $z->addFromString('xl/workbook.xml','<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="leituras" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $z->addFromString('xl/_rels/workbook.xml.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'.($external?'<Relationship Id="rId2" Type="link" Target="https://example.invalid" TargetMode="External"/>':'').'</Relationships>');
            $z->addFromString('xl/worksheets/sheet1.xml',$extra.'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>sensorId</t></is></c><c r="B1" t="inlineStr"><is><t>value</t></is></c><c r="C1" t="inlineStr"><is><t>readAt</t></is></c></row>'.$row.'</sheetData></worksheet>');
            $z->close();
            return XlsxReadingParser::parse($path,5000,strtotime('2026-12-01 00:00:00'));
        } finally {
            unlink($path);
        }
    }

    public function testXlsxValuesAndForbiddenContent(): void
    {
        if (!XlsxReadingParser::available()) {
            $this->assertApiError(fn()=>XlsxReadingParser::parse('none'),415);
            return;
        }
        $row = '<row r="2"><c r="A2"><v>3</v></c><c r="B2"><v>12.5</v></c><c r="C2" t="inlineStr"><is><t>2026-11-01 10:00:00</t></is></c></row>';
        $this->assertSame(12.5,$this->xlsx($row)[0]['data']['value']);
        $this->assertApiError(fn()=> $this->xlsx(str_replace('<v>12.5</v>','<f>1+2</f><v>3</v>',$row)),422);
        $this->assertApiError(fn()=> $this->xlsx($row,'<!DOCTYPE worksheet [<!ENTITY x SYSTEM "file:///etc/passwd">]>'),422);
        $this->assertApiError(fn()=> $this->xlsx($row,'',true),422);
    }

    public function testXlsxCorrupt(): void
    {
        if (!XlsxReadingParser::available()) {
            $this->assertApiError(fn()=>XlsxReadingParser::parse('none'),415);
            return;
        }
        $path=tempnam(sys_get_temp_dir(),'sgbad');
        try {
            file_put_contents($path,'not a zip');
            $this->assertApiError(fn()=>XlsxReadingParser::parse($path),422);
        } finally {
            unlink($path);
        }
    }
}
