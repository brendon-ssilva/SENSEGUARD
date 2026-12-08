import csv
import tempfile
import unittest
from pathlib import Path
from openpyxl import load_workbook
from app.import_export import export_import_file, import_rows, HEADER
from test_readings import plan


class ImportExportTests(unittest.TestCase):
    def test_csv_contract_and_seed(self):
        with tempfile.TemporaryDirectory() as d:
            a, b = Path(d) / 'a.csv', Path(d) / 'b.csv'
            n = export_import_file(plan(), a)
            export_import_file(plan(), b)
            self.assertEqual(a.read_bytes(), b.read_bytes())
            with a.open(encoding='utf-8-sig', newline='') as f:
                data = list(csv.reader(f, delimiter=';'))
            self.assertEqual(tuple(data[0]), HEADER)
            self.assertEqual(len(data) - 1, n)
            self.assertEqual(data[1], import_rows(plan())[0])

    def test_xlsx_contract(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / 'dados.xlsx'
            n = export_import_file(plan(), p)
            wb = load_workbook(p, read_only=True)
            try:
                self.assertEqual(wb.sheetnames, ['leituras'])
                rows = list(wb.active.values)
                self.assertEqual(rows[0], HEADER)
                self.assertEqual(len(rows) - 1, n)
                self.assertEqual(list(rows[1]), import_rows(plan())[0])
            finally:
                wb.close()

    def test_scenarios(self):
        p = plan()
        self.assertEqual(import_rows(p, 'duplicate')[0], import_rows(p, 'duplicate')[-1])
        self.assertEqual(import_rows(p, 'missing')[0][0], '')
        self.assertEqual(import_rows(p, 'invalid')[0][1], 'invalido')
        self.assertEqual(import_rows(p, 'mixed')[1][2], '2026-02-30 12:00:00')
        with self.assertRaises(ValueError):
            import_rows(p, 'unknown')

    def test_no_overwrite(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / 'dados.csv'
            p.write_text('original')
            with self.assertRaises(FileExistsError):
                export_import_file(plan(), p)
            self.assertEqual(p.read_text(), 'original')
