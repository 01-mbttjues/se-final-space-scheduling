"""Copy a legacy database to a NEW compatible database; never modify the source."""
import argparse
from contextlib import closing
import json
from pathlib import Path
import sqlite3

ROOT = Path(__file__).resolve().parents[1]


def migrate(source, target):
    source, target = Path(source).resolve(), Path(target).resolve()
    if source == target or target.exists():
        raise ValueError('Target must be a new file; in-place migration is forbidden')
    if not source.is_file():
        raise ValueError('Source database does not exist')
    # Snapshot through the SQLite backup API, including any committed WAL data.
    with closing(sqlite3.connect(source.as_uri() + '?mode=ro', uri=True)) as original, \
            closing(sqlite3.connect(':memory:')) as snapshot:
        original.backup(snapshot)
        columns = {r[1] for r in snapshot.execute('PRAGMA table_info(users)')}
        if columns != {'account', 'password', 'profile'}:
            raise ValueError('Expected the legacy users schema')
        rooms = [(rid, json.loads(data)) for rid, data in snapshot.execute('SELECT id,data FROM rooms')]
        users = snapshot.execute('SELECT account,password,profile FROM users').fetchall()
        pending = [rid for rid, r in rooms if type(r.get('capacity')) is not int or r['capacity'] <= 0]
        tables = {r[0] for r in snapshot.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        # Exclusive create protects against accidental replacement of an existing DB.
        with target.open('xb'):
            pass
        with closing(sqlite3.connect(target)) as dest:
            dest.execute('PRAGMA foreign_keys=ON')
            dest.executescript((ROOT / 'server/schema.sql').read_text(encoding='utf-8'))
            dest.executescript((ROOT / 'server/extensions.sql').read_text(encoding='utf-8'))
            with dest:
                for email, password_hash, data in users:
                    profile = json.loads(data)
                    role = 'admin' if profile.get('role') == 'admin' else ('teacher' if profile.get('identity') == 'staff' else 'borrower')
                    cursor = dest.execute("INSERT INTO users(name,email,password_hash,role,status) VALUES (?,?,?,?,'approved')",
                                          (profile.get('name') or email, email, password_hash, role))
                    dest.execute('INSERT INTO user_details VALUES (?,?)', (cursor.lastrowid, data))
                for rid, room in rooms:
                    dest.execute('INSERT INTO rooms VALUES (?,?)', (rid, json.dumps(room, ensure_ascii=False)))
                    if rid not in pending:
                        dest.execute('INSERT INTO classrooms(code,name,capacity) VALUES (?,?,?)', (rid, room['name'], room['capacity']))
                for table in ('metadata', 'floorplans', 'logs'):
                    if table in tables:
                        for row in snapshot.execute('SELECT * FROM ' + table):
                            dest.execute('INSERT INTO ' + table + ' VALUES (' + ','.join('?' for _ in row) + ')', row)
                if 'space_sources' in tables:
                    dest.execute('CREATE TABLE space_sources (url TEXT PRIMARY KEY, room_id TEXT, kind TEXT NOT NULL, data TEXT NOT NULL)')
                    dest.executemany('INSERT INTO space_sources VALUES (?,?,?,?)', snapshot.execute('SELECT * FROM space_sources'))
                dest.execute("INSERT OR IGNORE INTO metadata VALUES ('rooms_version',1)")
                dest.execute("UPDATE metadata SET value=value+1 WHERE key='rooms_version'")
                if dest.execute('PRAGMA foreign_key_check').fetchall():
                    raise ValueError('Foreign key verification failed')
            if dest.execute('PRAGMA integrity_check').fetchone()[0] != 'ok':
                raise ValueError('Integrity check failed')
    return dict(source=str(source), target=str(target), users=len(users), spaces=len(rooms),
                classrooms=len(rooms)-len(pending), capacityPending=pending,
                note='Existing users remain approved; new registrations default to pending. Source unchanged.')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', type=Path, default=ROOT / 'storage/ncnu.sqlite')
    parser.add_argument('--target', type=Path, default=ROOT / 'storage/ncnu-compatible.sqlite')
    args = parser.parse_args()
    report = migrate(args.source, args.target)
    args.target.with_suffix('.migration.json').write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding='utf-8')
    print(json.dumps(report, ensure_ascii=False, indent=2))
