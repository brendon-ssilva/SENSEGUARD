<?php

declare(strict_types=1);

namespace SenseGuard\Tests\Unit;

use SenseGuard\Domain\CatalogCompleteness;
use SenseGuard\Service\CatalogFields;
use SenseGuard\Service\CsvReadingParser;
use SenseGuard\Tests\TestCase;

final class CatalogImportTest extends TestCase
{
    public function testMachineMinimum(): void
    {
        $row = CatalogFields::normalize('machines', ['name'], ['Motor A']);
        $this->assertSame('inativo', $row['status']);
        $this->assertNull($row['num_serial']);
        $this->assertSame(8, count(CatalogCompleteness::missing('machines', $row)));
    }

    public function testSensorSafetyAndFields(): void
    {
        $header = ['name','type','minThreshold','maxThreshold'];
        $row = CatalogFields::normalize('sensors', $header, ['TMP-1','Temperatura','0','100']);
        $this->assertSame('offline',$row['status']);
        $this->assertNull($row['ultima_leitura']);
        $this->assertSame(3,count(CatalogCompleteness::missing('sensors',$row)));
        $this->assertApiError(fn()=>CatalogFields::normalize('sensors',$header,['TMP-1','temperatura','','100']),422,'minThreshold');
        $this->assertApiError(fn()=>CatalogFields::normalize('sensors',$header,['TMP-1','temperatura','100','0']),422,'minThreshold');
        $this->assertApiError(fn()=>CatalogFields::normalize('sensors',$header,['TMP-1','inventado','0','100']),422,'type');
    }

    public function testHeadersAndDates(): void
    {
        $this->assertSame(['serialNumber','name'],CatalogFields::header('machines',['Número de série','Nome']));
        $this->assertApiError(fn()=>CatalogFields::header('machines',['name','Nome']),422);
        $this->assertApiError(fn()=>CatalogFields::header('machines',['name','id_corporacao']),422);
        $this->assertApiError(fn()=>CatalogFields::normalize('machines',['name','installDate','lastMaintenance'],['A','2026-01-01','2025-01-01']),422,'lastMaintenance');
        $this->assertApiError(fn()=>CatalogFields::normalize('machines',['name'],['=1+1']),422,'name');
    }

    public function testCsvOptionalColumns(): void
    {
        $path=tempnam(sys_get_temp_dir(),'sgcat');
        try {
            file_put_contents($path,"Nome;Fabricante\nMotor A;\nMotor B;Empresa\n");
            $rows=CsvReadingParser::parse($path,100,null,'machines');
            $this->assertSame(2,count($rows));
            $this->assertNull($rows[0]['data']['fabricante']);
            $this->assertSame('Empresa',$rows[1]['data']['fabricante']);
        } finally {
            unlink($path);
        }
    }
}
