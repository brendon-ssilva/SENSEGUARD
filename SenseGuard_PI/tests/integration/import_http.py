"""E2E somente para banco descartável senseguard_import_ci (não usar produção)."""
import csv
import http.cookiejar
import json
import os
import re
import secrets
import sys
import tempfile
import urllib.error
import urllib.request
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path
from random import Random

import bcrypt
import mysql.connector

ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / 'SenseGuard-Data-Generator'))
from app.readings import SensorInfo, make_reading_plan
from app.import_export import export_import_file
from app.assets import make_asset_plan, PROFILES
from app.catalog_export import export_catalog
from datetime import date

BASE = os.environ.get('SG_IMPORT_TEST_URL', 'http://127.0.0.1:8765')
if not re.fullmatch(r'http://127\.0\.0\.1:\d{1,5}', BASE):
    raise RuntimeError('Utilize somente servidor HTTP de teste local.')
DB = 'senseguard_import_ci'


def request(opener, path, data=None, headers=None):
    req = urllib.request.Request(BASE + '/' + path, data=data, headers=headers or {})
    try:
        with opener.open(req, timeout=20) as res:
            return res.status, res.read()
    except urllib.error.HTTPError as exc:
        return exc.code, exc.read()


def browser():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def token(opener, page):
    status, html = request(opener, page)
    assert status == 200, status
    return re.search(rb'name="csrf-token" content="([a-f0-9]+)"', html).group(1).decode()


def login(email, password):
    opener = browser()
    status, data = request(opener, 'login.php', json.dumps({'email':email,'password':password}).encode(),
        {'Content-Type':'application/json','X-CSRF-Token':token(opener,'index.php')})
    assert status == 200 and json.loads(data)['success'], (status, data)
    return opener, token(opener, 'dashboard.php')


def upload(opener, csrf, path, endpoint='imports'):
    boundary = secrets.token_hex(16)
    data = (f'--{boundary}\r\nContent-Disposition: form-data; name="arquivo"; filename="{path.name}"\r\n'
            'Content-Type: application/octet-stream\r\n\r\n').encode() + path.read_bytes() + f'\r\n--{boundary}--\r\n'.encode()
    code, raw = request(opener, 'api.php?entity='+endpoint, data,
        {'Content-Type':'multipart/form-data; boundary='+boundary,'X-CSRF-Token':csrf})
    return code, json.loads(raw)


def main():
    conn = mysql.connector.connect(host='127.0.0.1', port=int(os.environ.get('SG_IMPORT_TEST_PORT','3306')),
        database=DB, user=os.environ.get('SG_IMPORT_TEST_USER','root'), password=os.environ['SG_IMPORT_TEST_PASSWORD'])
    cur = conn.cursor()
    try:
        cur.execute('SELECT DATABASE()')
        assert cur.fetchone()[0] == DB
        pw = secrets.token_urlsafe(24)
        hashed = bcrypt.hashpw(pw.encode(), bcrypt.gensalt()).decode().replace('$2b$', '$2y$', 1)
        tag = secrets.token_hex(5)
        corp_ids, sensors, emails = [], [], {}
        for i in range(2):
            cur.execute('INSERT INTO corporacao (nome,cnpj,email) VALUES (%s,%s,%s)',
                ('Teste importação '+tag, str(secrets.randbelow(10**14)).zfill(14), f'corp{i}-{tag}@example.invalid'))
            cid = cur.lastrowid
            corp_ids.append(cid)
            for role in ('admin','tecnico'):
                email = f'{role}{i}-{tag}@example.invalid'
                cur.execute('INSERT INTO usuario (nome,email,senha,role,status,id_corporacao) VALUES (%s,%s,%s,%s,%s,%s)',
                    ('Teste importação',email,hashed,role,'ativo',cid))
                emails[i,role] = email
            cur.execute('INSERT INTO sensor (nome,tipo,unidade,min_limite,max_limite,id_corporacao) VALUES (%s,%s,%s,%s,%s,%s)',
                ('Sensor teste','temperatura','C',0,100,cid))
            sensors.append(cur.lastrowid)
        conn.commit()
        admin, csrf = login(emails[0,'admin'],pw)
        tech, tech_csrf = login(emails[0,'tecnico'],pw)
        other, other_csrf = login(emails[1,'admin'],pw)
        def count():
            conn.rollback()
            cur.execute('SELECT COUNT(*) FROM dados WHERE id_corporacao=%s',(corp_ids[0],))
            return cur.fetchone()[0]
        sensor = SensorInfo(sensors[0],'Sensor teste','temperatura','C',Decimal('0'),Decimal('100'),None)
        end = datetime(2024,1,2,12)
        def make(at, count=3):
            return make_reading_plan(corp_ids[0],[sensor],count,1,33,at,Random(123))
        with tempfile.TemporaryDirectory() as directory:
            d=Path(directory)
            a,b,bad,dup,empty,wrong,corrupt = (d/n for n in ('valid.csv','valid.xlsx','bad.csv','dup.csv','empty.csv','wrong.txt','corrupt.xlsx'))
            export_import_file(make(end),a)
            export_import_file(make(end+timedelta(days=1)),b)
            export_import_file(make(end+timedelta(days=2)),bad,'mixed')
            export_import_file(make(end+timedelta(days=3)),dup,'duplicate')
            empty.write_text('sensorId,value,readAt\n')
            wrong.write_text('abc')
            corrupt.write_bytes(b'PK\x03\x04invalid zip')
            assert request(browser(),'api.php?entity=imports-formats')[0]==401
            assert upload(tech,tech_csrf,a)[0]==403
            assert upload(admin,'bad-token',a)[0]==403
            assert upload(admin,csrf,wrong)[0]==415
            assert upload(admin,csrf,empty)[0]==422
            assert upload(admin,csrf,corrupt)[0] in (415,422)
            assert upload(admin,csrf,a,'imports-validate')[0]==200 and count()==0
            code,r=upload(admin,csrf,a)
            assert code==201 and r['registros_importados']==3 and count()==3, (code,r)
            import_id=r['importacao_id']
            assert request(admin,'api.php?entity=imports&id='+import_id)[0]==200
            assert request(other,'api.php?entity=imports&id='+import_id)[0]==404
            code,r=upload(admin,csrf,a)
            assert code==422 and r['registros_duplicados']==3 and count()==3
            code,r=upload(admin,csrf,b)
            assert code==201 and r['registros_importados']==3 and count()==6,(code,r)
            code,r=upload(admin,csrf,bad)
            assert code==422 and r['registros_importados']==0 and r['registros_rejeitados']==2 and count()==6,(code,r)
            code,r=upload(admin,csrf,dup)
            assert code==422 and r['registros_duplicados']==1 and count()==6,(code,r)
            foreign=d/'foreign.csv'
            with foreign.open('w',newline='') as f:
                w=csv.writer(f); w.writerow(['sensorId','value','readAt']);w.writerow([sensors[1],12,'2024-01-01 00:00:00'])
            assert upload(admin,csrf,foreign)[0]==422 and count()==6
            huge=d/'huge.csv'
            huge.write_text('sensorId,value,readAt\n'+'1,1,2024-01-01 00:00:00\n'*5001)
            assert upload(admin,csrf,huge)[0]==413 and count()==6
            cur.execute('SELECT COUNT(*) FROM dados WHERE id_corporacao=%s AND origem=%s AND id_importacao IS NOT NULL AND id_usuario IS NOT NULL',(corp_ids[0],'importacao'))
            assert cur.fetchone()[0]==6
            cur.execute('SELECT ultima_leitura FROM sensor WHERE id_sensor=%s',(sensors[0],))
            assert cur.fetchone()[0]==end+timedelta(days=1)
            older=d/'older.csv'
            export_import_file(make(end-timedelta(days=1)),older)
            assert upload(admin,csrf,older)[0]==201 and count()==9
            cur.execute('SELECT ultima_leitura FROM sensor WHERE id_sensor=%s',(sensors[0],))
            assert cur.fetchone()[0]==end+timedelta(days=1)
            too_big=d/'too-big.csv'
            too_big.write_bytes(b'x'*(2097152+100000))
            assert upload(admin,csrf,too_big)[0]==413 and count()==9
            # Falha SQL depois de uma leitura válida: deve desfazer lote e dados.
            sql_fail=d/'sql-fail.csv'
            at=end+timedelta(days=5)
            export_import_file(make(at),sql_fail)
            cur.execute('SELECT COUNT(*) FROM importacao WHERE id_corporacao=%s',(corp_ids[0],))
            before=cur.fetchone()[0]
            conn.commit()
            cur.execute("CREATE TRIGGER sg_import_test_failure BEFORE INSERT ON dados FOR EACH ROW "
                        "BEGIN IF NEW.id_sensor = " + str(sensors[0]) +
                        " AND NEW.data_hora = '" + at.strftime('%Y-%m-%d %H:%M:%S') +
                        "' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated failure'; END IF; END")
            try:
                assert upload(admin,csrf,sql_fail)[0]==500 and count()==9
                cur.execute('SELECT COUNT(*) FROM importacao WHERE id_corporacao=%s',(corp_ids[0],))
                assert cur.fetchone()[0]==before
            finally:
                cur.execute('DROP TRIGGER sg_import_test_failure')
                conn.commit()
            # Cadastros: exporta ambos os tipos do mesmo plano e vincula por série.
            p = make_asset_plan(corp_ids[0],None,2,'Compressor',{k:1 if k=='temperatura' else 0 for k in PROFILES},date(2026,1,1))
            machines=d/'machines.csv'
            assets=d/'sensors.xlsx'
            export_catalog(p,'machines',machines,'minimal')
            export_catalog(p,'sensors',assets,'minimal')
            def upload_kind(path, kind, validate=False, op=admin, csrf_token=csrf):
                return upload(op,csrf_token,path,('imports-validate' if validate else 'imports')+'&tipo='+kind)
            assert upload_kind(machines,'machines',op=tech,csrf_token=tech_csrf)[0]==403
            code,r=upload_kind(machines,'machines',True)
            assert code==200 and r['registros_com_pendencias']==2 and r['registros_importados']==0,(code,r)
            code,r=upload_kind(machines,'machines')
            assert code==201 and r['status']=='concluido_com_pendencias' and r['registros_importados']==2,(code,r)
            mid=r['cadastros'][0]['id']
            assert upload_kind(machines,'machines')[0]==422
            code,r=upload_kind(assets,'sensors')
            assert code==201 and r['registros_com_pendencias']==2 and r['registros_importados']==2,(code,r)
            sid=r['cadastros'][0]['id']
            assert upload_kind(assets,'sensors')[0]==422
            def detail(kind, ident, op=admin):
                code,raw=request(op,'api.php?entity='+kind+'&id='+ident)
                return code,json.loads(raw)
            code,m=detail('machines',mid)
            assert code==200 and 'Fabricante' in m['missingFields'] and m['status']=='inativo',(code,m)
            code,s=detail('sensors',sid)
            assert code==200 and s['machineId']==mid and s['status']=='offline' and s['lastReadingAt']=='' and 'Unidade de medida' in s['missingFields'],(code,s)
            assert detail('machines',mid,other)[0]==404
            assert upload_kind(assets,'sensors',op=other,csrf_token=other_csrf)[0]==422
            assert count()==9
            payload={k:m[k] for k in ('name','serialNumber','model','manufacturer','location','department','status','installDate','lastMaintenance','nextMaintenance','sensorIds')}
            payload.update(model='M1',manufacturer='Fabricante teste',location='Galpão A',department='Produção',installDate='2024-01-01',lastMaintenance='2024-02-01',nextMaintenance='2025-02-01')
            req=urllib.request.Request(BASE+'/api.php?entity=machines&id='+mid,data=json.dumps(payload).encode(),method='PUT',headers={'Content-Type':'application/json','X-CSRF-Token':csrf})
            with admin.open(req) as res:
                assert json.loads(res.read())['missingFields']==[]
            assert detail('machines',mid)[1]['missingFields']==[]
            invalid=d/'invalid-machines.csv'
            invalid.write_text('name;serialNumber\nNova;NEW-XYZ\n;BAD-XYZ\n',encoding='utf-8')
            code,r=upload_kind(invalid,'machines')
            assert code==422 and r['registros_importados']==0 and r['registros_rejeitados']==1,(code,r)
            names=d/'names.csv'
            names.write_text('Nome\nMotor sem série\nMOTOR SEM SÉRIE\n',encoding='utf-8')
            code,r=upload_kind(names,'machines')
            assert code==422 and r['registros_duplicados']==1,(code,r)
            names.write_text('Nome\nBomba reserva\n',encoding='utf-8')
            code,r=upload_kind(names,'machines')
            assert code==201 and r['registros_com_pendencias']==1,(code,r)
            # Verifica também os formatos inversos, com uma nova prévia.
            p2=make_asset_plan(corp_ids[0],None,1,'Motor elétrico',{k:1 if k=='corrente' else 0 for k in PROFILES},date(2026,1,1))
            x=d/'machines.xlsx'; y=d/'sensors.csv'
            export_catalog(p2,'machines',x); export_catalog(p2,'sensors',y)
            code,r=upload_kind(x,'machines')
            assert code==201 and r['registros_com_pendencias']==0,(code,r)
            code,r=upload_kind(y,'sensors')
            assert code==201 and r['registros_com_pendencias']==0,(code,r)
            print('E2E cadastros: CSV, XLSX, mínimos, vínculos, autorização, duplicidade, regularização e atomicidade aprovados.')
        print('E2E: gerador, CSV, XLSX, sessão, CSRF, RBAC, isolamento, duplicidade, validação, rollback lógico e histórico aprovados.')
    finally:
        cur.close()
        conn.close()


if __name__ == '__main__':
    main()
