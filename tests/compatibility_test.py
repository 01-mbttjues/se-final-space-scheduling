"""Verify immutable core schema, lossless migration and legacy-file preservation."""
from contextlib import closing
import hashlib
import importlib.util
import json
from pathlib import Path
import sqlite3
import tempfile

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('migration', ROOT / 'server/migrate-compatible.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)

with tempfile.TemporaryDirectory() as temporary:
    source = Path(temporary) / 'old.sqlite'
    target = Path(temporary) / 'new.sqlite'
    rooms = json.loads((ROOT / 'server/rooms.seed.json').read_text(encoding='utf-8'))
    rooms[0].update(capacity=40, photos=['images/example.jpg'])
    profile = dict(name='Existing administrator', role='admin', identity='staff')
    with closing(sqlite3.connect(source)) as old, old:
        old.executescript('CREATE TABLE users(account TEXT PRIMARY KEY,password TEXT,profile TEXT);'
                         'CREATE TABLE rooms(id TEXT PRIMARY KEY,data TEXT);'
                         'CREATE TABLE metadata(key TEXT PRIMARY KEY,value INTEGER);'
                         'CREATE TABLE floorplans(floor INTEGER PRIMARY KEY,data TEXT);'
                         'CREATE TABLE logs(id INTEGER PRIMARY KEY,category TEXT,data TEXT);'
                         "INSERT INTO metadata VALUES ('rooms_version',5);")
        old.execute('INSERT INTO users VALUES (?,?,?)', ('admin@mail.ncnu.edu.tw', 'original-password-hash', json.dumps(profile)))
        old.executemany('INSERT INTO rooms VALUES (?,?)', [(r['id'], json.dumps(r)) for r in rooms])
        old.execute('INSERT INTO floorplans VALUES (?,?)', (1, '{"floor":1,"image":"custom"}'))
    digest = hashlib.sha256(source.read_bytes()).hexdigest()
    report = module.migrate(source, target)
    assert report['spaces'] == len(rooms) and report['classrooms'] == 1
    assert hashlib.sha256(source.read_bytes()).hexdigest() == digest
    with closing(sqlite3.connect(':memory:')) as reference, closing(sqlite3.connect(target)) as db:
        reference.executescript((ROOT / 'server/schema.sql').read_text(encoding='utf-8'))
        for table in ('users', 'classrooms', 'courses'):
            assert db.execute('PRAGMA table_info(' + table + ')').fetchall() == reference.execute('PRAGMA table_info(' + table + ')').fetchall()
            assert db.execute("SELECT sql FROM sqlite_master WHERE name=?", (table,)).fetchone() == reference.execute("SELECT sql FROM sqlite_master WHERE name=?", (table,)).fetchone()
        for index in ('courses_classroom_time', 'courses_teacher_time'):
            assert db.execute('PRAGMA index_info(' + index + ')').fetchall() == reference.execute('PRAGMA index_info(' + index + ')').fetchall()
        assert db.execute('SELECT password_hash,role,status FROM users').fetchone() == ('original-password-hash','admin','approved')
        assert [json.loads(r[0]) for r in db.execute('SELECT data FROM rooms ORDER BY rowid')] == rooms
        assert db.execute('SELECT data FROM floorplans').fetchone()[0] == '{"floor":1,"image":"custom"}'
        db.execute('PRAGMA foreign_keys=ON')
        rejected = [
            ("INSERT INTO classrooms(code,name,capacity) VALUES ('ZERO','Zero',0)", ()),
            ("INSERT INTO users(name,email,password_hash,role) VALUES ('Duplicate','ADMIN@MAIL.NCNU.EDU.TW','x','admin')", ()),
            ("INSERT INTO users(name,email,password_hash,role) VALUES ('Bad role','bad@example.com','x','user')", ()),
            ("INSERT INTO courses(user_id,classroom_id,title,booking_date,start_time,end_time) VALUES (999,1,'Bad FK','2026-12-15','09:00','10:00')", ()),
            ("INSERT INTO courses(user_id,classroom_id,title,booking_date,start_time,end_time) VALUES (1,1,'Bad time','2026-12-15','10:00','09:00')", ()),
        ]
        for sql, params in rejected:
            try:
                db.execute(sql, params)
            except sqlite3.IntegrityError:
                pass
            else:
                raise AssertionError(sql)
        assert not db.execute('PRAGMA foreign_key_check').fetchall()
    try:
        module.migrate(source, target)
    except ValueError:
        pass
    else:
        raise AssertionError('Existing target must never be overwritten')
print('PASS: exact core schema/indexes, CHECK/UNIQUE/FK constraints, lossless migration, source hash unchanged, no overwrite')
