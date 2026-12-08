"""Exporta o plano de ativos existente sem escrever no banco."""
import csv
from pathlib import Path
from app.assets import PROFILES, validate_plan
from app.text_catalog import MODEL_MANUFACTURERS

MACHINE_HEADER = ('name','serialNumber','model','manufacturer','location','department','status','installDate','lastMaintenance','nextMaintenance')
SENSOR_HEADER = ('name','type','unit','location','minThreshold','maxThreshold','machineId','machineSerial')
SCENARIOS = ('complete','minimal','duplicate','invalid')


def catalog_rows(plan, kind, scenario='complete'):
    validate_plan(plan)
    if scenario not in SCENARIOS:
        raise ValueError('Cenário inválido.')
    if kind == 'machines':
        header = MACHINE_HEADER
        rows = [[m.name,m.serial,m.model,MODEL_MANUFACTURERS.get(m.model,'Fabricante fictício'),
                 m.location,'Manutenção','operando',m.installed.isoformat(),m.maintenance.isoformat(),
                 m.next_maintenance.isoformat()] for m in plan.machines]
        if scenario == 'minimal':
            rows = [r[:2]+['']*8 for r in rows]
    elif kind == 'sensors':
        header = SENSOR_HEADER
        rows = []
        for s in plan.sensors:
            _,unit,lo,hi = PROFILES[s.kind]
            rows.append([s.name,s.kind,unit,'Ponto de medição sintético',str(lo),str(hi),
                         str(plan.existing) if plan.existing is not None else '',
                         '' if plan.existing is not None else plan.machines[s.target].serial])
        if scenario == 'minimal':
            for row in rows:
                row[2:4] = ['','']
    else:
        raise ValueError('Tipo de cadastro inválido.')
    if not rows:
        raise ValueError('O plano não contém registros desse tipo.')
    if scenario == 'duplicate':
        rows.append(rows[0].copy())
    if scenario == 'invalid':
        rows[0][0] = ''
    return header, rows


def export_catalog(plan, kind, destination, scenario='complete'):
    header, rows = catalog_rows(plan, kind, scenario)
    path = Path(destination)
    fmt = path.suffix.lower()
    if fmt not in ('.csv','.xlsx'):
        raise ValueError('Escolha CSV ou XLSX.')
    book = None
    if fmt == '.xlsx':
        from openpyxl import Workbook
        book = Workbook()
        sheet = book.active
        sheet.title = kind
        for row in (header, *rows):
            sheet.append(list(row))
            for cell in sheet[sheet.max_row]:
                cell.data_type = 's'
    stream = path.open('x',encoding='utf-8-sig',newline='') if fmt == '.csv' else path.open('xb')
    try:
        with stream:
            if fmt == '.csv':
                writer = csv.writer(stream,delimiter=';')
                writer.writerow(header)
                writer.writerows(rows)
            else:
                book.save(stream)
    except BaseException:
        path.unlink(missing_ok=True)
        raise
    finally:
        if book is not None:
            book.close()
    return len(rows)
