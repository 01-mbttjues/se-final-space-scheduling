"""Exercise merging, backups, preservation and repeat imports in an isolated DB."""
from contextlib import closing
import importlib.util
import json
from pathlib import Path
import sqlite3
import subprocess
import sys
import tempfile

root = Path(__file__).resolve().parents[1]
script = root / 'server/merge-space-data.py'
spec = importlib.util.spec_from_file_location('merge_spaces', script)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
records = module.parse_source(root / '全部空間資料.txt')
assert len(records) == 47
assert sum(room is not None for _, _, room in records) == 45
seed = json.loads((root / 'server/rooms.seed.json').read_text(encoding='utf-8'))
with tempfile.TemporaryDirectory() as folder:
    path = Path(folder) / 'ncnu.sqlite'
    with closing(sqlite3.connect(path)) as db, db:
        db.executescript('CREATE TABLE rooms(id TEXT PRIMARY KEY,data TEXT);'
                         'CREATE TABLE metadata(key TEXT PRIMARY KEY,value INTEGER);'
                         'CREATE TABLE logs(id INTEGER PRIMARY KEY,category TEXT,data TEXT);'
                         "INSERT INTO metadata VALUES ('rooms_version',1);")
        for room in seed:
            if room['id'] == '203':
                room.update(name='Custom room', capacity=99, photos=['images/custom.jpg'])
            db.execute('INSERT INTO rooms VALUES (?,?)', (room['id'], json.dumps(room)))
    def run(apply=False):
        args = [sys.executable, '-X', 'utf8', str(script), '--database', str(path)]
        if apply:
            args.append('--apply')
        result = subprocess.run(args, capture_output=True, text=True, encoding='utf-8', check=True)
        return json.loads(result.stdout)
    dry = run()
    assert dry['after'] == 101 and len(dry['updated']) == 31
    with closing(sqlite3.connect(path)) as db, db:
        assert db.execute('SELECT COUNT(*) FROM rooms').fetchone()[0] == 87
    first = run(True)
    with closing(sqlite3.connect(first['backup'])) as backup:
        assert backup.execute('SELECT COUNT(*) FROM rooms').fetchone()[0] == 87
    with closing(sqlite3.connect(path)) as db, db:
        rows = {rid: json.loads(data) for rid, data in db.execute('SELECT id,data FROM rooms')}
        assert rows['203']['name'] == 'Custom room' and rows['203']['capacity'] == 99
        assert rows['203']['photos'] == ['images/custom.jpg'] and rows['203']['equipment']
        for room in seed:
            for key in ('position', 'hotspotId', 'photos', 'panorama'):
                assert rows[room['id']].get(key) == room.get(key)
        assert rows['B11']['floor'] == -1 and 'position' not in rows['B11']
        assert rows['EDU-A301']['building'] == '教育學院'
        assert 'IBS-350' in rows and 'IBS-351' in rows
        assert rows['5003-5119']['recordKind'] == 'range'
        assert db.execute('SELECT COUNT(*) FROM space_sources').fetchone()[0] == 47
        assert db.execute('PRAGMA integrity_check').fetchone()[0] == 'ok'
    second = run(True)
    assert not second['added'] and not second['updated']
    with closing(sqlite3.connect(path)) as db, db:
        assert db.execute("SELECT value FROM metadata WHERE key='rooms_version'").fetchone()[0] == 2
        db.executescript((root / 'server/schema.sql').read_text(encoding='utf-8'))
        db.executescript((root / 'server/extensions.sql').read_text(encoding='utf-8'))
    run(True)
    with closing(sqlite3.connect(path)) as db, db:
        assert db.execute('SELECT COUNT(*) FROM classrooms').fetchone()[0] == 42
        classroom_id = db.execute("SELECT id FROM classrooms WHERE code='203'").fetchone()[0]
        db.execute("INSERT INTO users(name,email,password_hash,role,status) VALUES ('Test','test@example.com','hash','teacher','approved')")
        db.execute("INSERT INTO courses(user_id,classroom_id,title,booking_date,start_time,end_time) VALUES (1,?,'Keep','2026-12-15','09:00','10:00')", (classroom_id,))
        version = db.execute("SELECT value FROM metadata WHERE key='rooms_version'").fetchone()[0]
    run(True)
    with closing(sqlite3.connect(path)) as db:
        assert db.execute('SELECT classroom_id FROM courses').fetchone()[0] == classroom_id
        assert db.execute("SELECT value FROM metadata WHERE key='rooms_version'").fetchone()[0] == version
print('PASS: 47 source records, 101 rooms, backup, custom values/media/positions preserved, idempotent merge')
