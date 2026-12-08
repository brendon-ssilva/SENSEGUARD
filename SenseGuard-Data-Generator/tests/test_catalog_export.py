import csv
import tempfile
import unittest
from datetime import date
from pathlib import Path
from openpyxl import load_workbook
from app.assets import PROFILES, make_asset_plan
from app.catalog_export import catalog_rows, export_catalog, MACHINE_HEADER, SENSOR_HEADER


class CatalogExportTests(unittest.TestCase):
    def plan(self, existing=None):
        return make_asset_plan(1,existing,2,'Compressor',{k:1 if k=='temperatura' else 0 for k in PROFILES},date(2026,1,1))

    def test_minimal_and_link_by_serial(self):
        p=self.plan()
        h,m=catalog_rows(p,'machines','minimal')
        self.assertEqual(h,MACHINE_HEADER)
        self.assertEqual(m[0][2:],['']*8)
        h,s=catalog_rows(p,'sensors','minimal')
        self.assertEqual(h,SENSOR_HEADER)
        self.assertEqual(s[0][7],m[0][1])
        self.assertEqual(s[0][2:4],['',''])
        self.assertTrue(s[0][4] and s[0][5])
        self.assertEqual(catalog_rows(self.plan(7),'sensors')[1][0][6:8],['7',''])

    def test_formats_and_scenarios(self):
        p=self.plan()
        with tempfile.TemporaryDirectory() as d:
            a,b=Path(d)/'a.csv',Path(d)/'b.xlsx'
            self.assertEqual(export_catalog(p,'machines',a,'duplicate'),3)
            with a.open(encoding='utf-8-sig',newline='') as stream:
                rows=list(csv.reader(stream,delimiter=';'))
            self.assertEqual(rows[1],rows[-1])
            export_catalog(p,'sensors',b)
            book=load_workbook(b,read_only=True)
            try:
                self.assertEqual(tuple(next(book.active.values)),SENSOR_HEADER)
            finally:
                book.close()
            self.assertEqual(catalog_rows(p,'machines','invalid')[1][0][0],'')
            with self.assertRaises(FileExistsError):
                export_catalog(p,'machines',a)
