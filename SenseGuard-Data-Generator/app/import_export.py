"""Exportação sem gravação no banco, usando o plano de leituras existente."""
import csv
from pathlib import Path

from app.readings import MAX_BATCH, validate_plan

HEADER = ('sensorId', 'value', 'readAt')
SCENARIOS = ('valid', 'duplicate', 'missing', 'invalid', 'mixed')


def import_rows(plan, scenario='valid'):
    validate_plan(plan)
    if scenario not in SCENARIOS:
        raise ValueError('Cenário desconhecido.')
    rows = [[str(r.sensor), format(r.value, 'f'), r.at.strftime('%Y-%m-%d %H:%M:%S')]
            for r in plan.rows]
    if scenario == 'duplicate':
        if len(rows) < MAX_BATCH:
            rows.append(rows[0].copy())
        else:
            rows[-1] = rows[0].copy()
    elif scenario == 'missing':
        rows[0][0] = ''
    elif scenario == 'invalid':
        rows[0][1] = 'invalido'
    elif scenario == 'mixed':
        if len(rows) < 3:
            raise ValueError('Cenário misto requer ao menos três registros.')
        rows[1][2] = '2026-02-30 12:00:00'
        rows[2][1] = 'invalido'
    return rows


def export_import_file(plan, destination, scenario='valid'):
    """Escreve CSV UTF-8 ou XLSX; não sobrescreve arquivos nem inclui dados pessoais."""
    path = Path(destination)
    fmt = path.suffix.lower()
    if fmt not in ('.csv', '.xlsx'):
        raise ValueError('Escolha uma extensão CSV ou XLSX.')
    rows = import_rows(plan, scenario)
    workbook = None
    if fmt == '.xlsx':
        from openpyxl import Workbook
        workbook = Workbook()
        sheet = workbook.active
        sheet.title = 'leituras'
        sheet.append(list(HEADER))
        for row in rows:
            # Strings evitam conversões automáticas e arredondamento do Excel.
            # Todos os valores vêm de um plano validado ou de erros sintéticos fixos.
            sheet.append(row)
            for cell in sheet[sheet.max_row]:
                cell.data_type = 's'
    # Modo exclusivo: preserva arquivo já existente e remove somente a saída incompleta.
    if fmt == '.csv':
        stream = path.open('x', encoding='utf-8-sig', newline='')
    else:
        stream = path.open('xb')
    try:
        with stream:
            if fmt == '.csv':
                writer = csv.writer(stream, delimiter=';', lineterminator='\r\n')
                writer.writerow(HEADER)
                writer.writerows(rows)
            else:
                workbook.save(stream)
    except BaseException:
        path.unlink(missing_ok=True)
        raise
    finally:
        if workbook is not None:
            workbook.close()
    return len(rows)
