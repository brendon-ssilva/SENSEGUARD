import unittest
from datetime import date
from app.assets import MACHINE_TYPES, PROFILES, make_asset_plan, apply_assets
from app.generator import make_plan
from app.orders import TYPES, PRIORITIES, STATUSES, make_order_plan
from app.text_catalog import ASSET_TEXT, MODEL_MANUFACTURERS, ORDER_TASKS, EQUIPMENT_TASKS, SENSOR_LABELS, slug, equipment_type
from test_assets import AssetFake
from test_generator import CFG


class NaturalTextTests(unittest.TestCase):
    def test_accounts_maximum_and_safe_email(self):
        p=make_plan(None,20,{'admin':1,'supervisor':1,'tecnico':3})
        self.assertEqual(len(p.companies),20)
        self.assertEqual(len({c.name for c in p.companies}),20)
        self.assertEqual(len({u.name for u in p.users}),100)
        self.assertEqual(len({u.email for u in p.users}),100)
        for record in (*p.companies,*p.users):
            self.assertNotIn('SG Teste',record.name)
            self.assertLessEqual(len(record.name),100)
            self.assertLessEqual(len(record.email),100)
            self.assertTrue(record.email.endswith('@example.test'))
            self.assertTrue(record.email.isascii())
        for u in p.users:
            self.assertTrue(u.email.startswith(slug(u.name)+'.'))
            self.assertEqual(len(u.name.split()),2)

    def test_all_asset_types_and_limits(self):
        self.assertEqual(set(ASSET_TEXT),set(MACHINE_TYPES))
        self.assertEqual(set(SENSOR_LABELS),set(PROFILES))
        for kind in MACHINE_TYPES:
            with self.subTest(kind=kind):
                p=make_asset_plan(3,None,2,kind,dict.fromkeys(PROFILES,10),date(2026,12,2))
                self.assertEqual(len(p.sensors),120)
                self.assertEqual(len({s.name for s in p.sensors}),120)
                self.assertEqual(len({m.serial for m in p.machines}),2)
                for m in p.machines:
                    self.assertTrue(m.name.startswith(kind+' '))
                    self.assertLessEqual(len(m.name),100)
                    self.assertLessEqual(len(m.serial),50)
                    self.assertIn(m.model,MODEL_MANUFACTURERS)
                    self.assertIn(m.location,ASSET_TEXT[kind][2])
                for s in p.sensors:
                    self.assertTrue(s.name.startswith(SENSOR_LABELS[s.kind]+' '))
                    self.assertLessEqual(len(s.name),50)

    def test_manufacturer_and_sensor_relationships(self):
        p=make_asset_plan(3,None,2,'Compressor',dict.fromkeys(PROFILES,1))
        f=AssetFake()
        apply_assets(CFG,p,lambda **kw:f)
        for m,(_,params) in zip(p.machines,f.inserts):
            self.assertEqual(params[3],MODEL_MANUFACTURERS[m.model])
        self.assertEqual([params[-2:] for _,params in f.inserts[2:]],[(101,3)]*6+[(102,3)]*6)

    def test_existing_machine_preserved(self):
        p=make_asset_plan(3,7,1,'Compressor',dict.fromkeys(PROFILES,10))
        self.assertEqual(p.machines,())
        self.assertEqual(len({s.name for s in p.sensors}),60)
        self.assertTrue(all(s.target==7 for s in p.sensors))

    def test_order_titles_maximum_and_fixed_type(self):
        for kind in TYPES:
            with self.subTest(kind=kind):
                p=make_order_plan(3,[1,2,3,4,5],2,4,20,kind,'alta','aberta')
                self.assertEqual(len(p.orders),100)
                self.assertEqual(len({o.title for o in p.orders}),100)
                self.assertEqual(len({o.description for o in p.orders}),16)
                self.assertTrue(all((o.kind,o.priority,o.status)==(kind,'alta','aberta') for o in p.orders))
                valid={d for _,d in ORDER_TASKS[kind]}
                for o in p.orders:
                    self.assertIn(o.description,valid)
                    self.assertLessEqual(len(o.title),150)
                    self.assertNotIn('SG Teste',o.title)
                    self.assertNotIn('Lote',o.description)

    def test_mixed_distribution_preserved(self):
        p=make_order_plan(3,[6,7],2,4,4,machine_names={6:'Compressor CP-1234',7:'Motor elétrico ME-5678'})
        for i,o in enumerate(p.orders):
            self.assertEqual((o.kind,o.priority,o.status,o.hours,o.days),
                             (TYPES[i%3],PRIORITIES[i%4],STATUSES[i%4],(2,4,6,8)[i%4],
                              0 if STATUSES[i%4]=='concluida' else 1+i%7))
            equipment='Compressor' if o.machine==6 else 'Motor elétrico'
            self.assertIn(o.description,{d for _,d in EQUIPMENT_TASKS[equipment][o.kind]})

    def test_contextual_and_unknown_machine(self):
        self.assertIsNone(equipment_type('Equipamento especial'))
        self.assertEqual(equipment_type('SG Teste Motor elétrico abc-1'),'Motor elétrico')
        for equipment in MACHINE_TYPES:
            for kind in TYPES:
                with self.subTest(equipment=equipment,kind=kind):
                    p=make_order_plan(3,[1],2,4,2,kind,machine_names={1:equipment+' 01'})
                    self.assertEqual({o.description for o in p.orders},{d for _,d in EQUIPMENT_TASKS[equipment][kind]})
        p=make_order_plan(3,[1],2,4,2,'preventiva',machine_names={1:'Equipamento especial'})
        self.assertTrue(all(o.description in {d for _,d in ORDER_TASKS['preventiva']} for o in p.orders))

    def test_contextual_maximum(self):
        p=make_order_plan(3,[1,2,3,4,5],2,4,20,'corretiva',machine_names={i:'Compressor' for i in range(1,6)})
        self.assertEqual(len({o.title for o in p.orders}),100)
        self.assertTrue(all(len(o.title)<=150 for o in p.orders))
