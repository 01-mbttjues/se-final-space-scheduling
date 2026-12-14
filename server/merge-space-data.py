"""Merge the supplied space export into SQLite; dry run unless --apply is given."""
import argparse
import copy
from contextlib import closing
from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
import sqlite3

ROOT = Path(__file__).resolve().parents[1]
UNKNOWN = {'', '官網未提供', '尚未提供', '待確認', None}


def parse_source(path):
    text = path.read_text(encoding='utf-8-sig')
    records = []
    for block in re.split(r'={10,}', text)[1:]:
        raw = dict(line.split('：', 1) for line in block.strip().splitlines() if '：' in line)
        if not raw:
            continue
        name = raw['空間']
        location = raw['所在位置']
        url = raw['資料來源']
        floor_match = re.search(r'(B1|地下1|[1-5])樓', location)
        room = None
        if floor_match:
            floor = -1 if floor_match[1] in ('B1', '地下1') else int(floor_match[1])
            building = '教育學院' if location.startswith('教育學院') else '管理學院'
            code = re.match(r'管\s*(\d+(?:~\d+)?|B\d+)', name)
            edu = re.match(r'教(A\d+)', name)
            article = url.rstrip('/').split('/')[-1].split('-')[0]
            rid = code[1].replace('~', '-') if code else ('EDU-' + edu[1] if edu else 'IBS-' + article)
            kind = next((x for x in ['主任辦公室', '辦公室', '會議室', '研討室', '研究室', '咖啡', '教室'] if x in name), '其他')
            equipment = raw['設備與配備']
            manager = raw['管理單位']
            # The source export embeds equipment in location/manager for education rooms.
            if equipment == '官網未提供':
                for value in (location, manager):
                    if ' 投影機' in value:
                        equipment = value.split(' ', 1)[1]
                        if value == manager:
                            manager = value.split(' ', 1)[0]
                        break
            equipment = re.split(r'\s+(?:備註|預約方式)：', equipment)[0]
            description = '\n'.join(k + '：' + v for k, v in raw.items()
                                    if k in ('管理單位', '所在位置', '使用方式') and v not in UNKNOWN)
            for note in re.findall(r'(?:備註|預約方式)：.*', raw['設備與配備']):
                description += '\n' + note
            cap = re.fullmatch(r'(\d+)人', raw['可容納人數'])
            room = dict(id=rid, name=name, floor=floor, building=building, type=kind,
                        capacity=int(cap[1]) if cap else '尚未提供',
                        equipment=[] if equipment in UNKNOWN else equipment.split('、'),
                        description=description, managementUnit='' if manager in UNKNOWN else manager,
                        location=location, usage='' if raw['使用方式'] in UNKNOWN else raw['使用方式'],
                        sourceUrl=url, photos=[], panorama='', positionVerified=False)
            if '~' in name:
                room['recordKind'] = 'range'
            if not code and not edu:
                room['identityNote'] = '來源未提供房號，以文章編號識別，尚未綁定平面圖。'
        records.append((url, raw, room))
    declared = re.search(r'文章筆數：(\d+)', text)
    if not declared or len(records) != int(declared[1]):
        raise ValueError('Source record count mismatch')
    if len({r[0] for r in records}) != len(records):
        raise ValueError('Duplicate source URL')
    return records


def merge(existing, incoming, seed):
    result = copy.deepcopy(existing)
    conflicts = []
    for key, value in incoming.items():
        if key in ('id', 'photos', 'panorama', 'positionVerified'):
            continue
        old = existing.get(key)
        empty = old is None or old == '' or old == [] or (isinstance(old, str) and old in UNKNOWN)
        placeholder = key in ('name', 'type', 'capacity', 'description') and key in seed and old == seed[key]
        if empty or placeholder:
            result[key] = value
        elif old != value:
            conflicts.append(key)
    return result, conflicts


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true')
    parser.add_argument('--database', type=Path, default=Path(os.environ.get('NCNU_DB_FILE') or (Path(os.environ.get('NCNU_DATA_DIR') or ROOT / 'storage') / 'ncnu-compatible.sqlite')))
    parser.add_argument('--source', type=Path, default=ROOT / '全部空間資料.txt')
    args = parser.parse_args()
    records = parse_source(args.source)
    seeds = {r['id']: r for r in json.loads((ROOT / 'server/rooms.seed.json').read_text(encoding='utf-8'))}
    if not args.database.is_file():
        raise ValueError('Initialize the database through PHP first')
    db = sqlite3.connect(args.database, timeout=10)
    db.execute('PRAGMA foreign_keys=ON')
    compatible = bool(db.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='classrooms'").fetchone())
    stamp = datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S%fZ')
    backup = None
    if args.apply:
        folder = args.database.parent / 'backups'
        folder.mkdir(exist_ok=True)
        backup = folder / ('before-space-merge-' + stamp + '.sqlite')
        with closing(sqlite3.connect(backup)) as target:
            db.backup(target)
    report = dict(sourceArticles=len(records), added=[], updated=[], unchanged=[], articles=[], conflicts={}, backup=str(backup) if backup else None)
    try:
        db.execute('BEGIN IMMEDIATE')
        old = {rid: json.loads(data) for rid, data in db.execute('SELECT id,data FROM rooms')}
        if compatible:
            for rid, name, capacity in db.execute('SELECT code,name,capacity FROM classrooms'):
                room = old.get(rid, dict(id=rid, floor=None, type='待確認', equipment=[], photos=[], panorama=''))
                room.update(name=name, capacity=capacity)
                old[rid] = room
        report['before'] = len(old)
        if args.apply:
            db.execute('CREATE TABLE IF NOT EXISTS space_sources (url TEXT PRIMARY KEY, room_id TEXT, kind TEXT NOT NULL, data TEXT NOT NULL)')
        for url, raw, incoming in records:
            if incoming:
                rid = incoming['id']
                if rid in old:
                    room, conflicts = merge(old[rid], incoming, seeds.get(rid, {}))
                    if conflicts:
                        report['conflicts'][rid] = conflicts
                    report['updated' if room != old[rid] else 'unchanged'].append(rid)
                else:
                    room = incoming
                    report['added'].append(rid)
                old[rid] = room
                if args.apply:
                    db.execute('INSERT INTO rooms(id,data) VALUES (?,?) ON CONFLICT(id) DO UPDATE SET data=excluded.data',
                               (rid, json.dumps(room, ensure_ascii=False)))
                    if compatible and type(room.get('capacity')) is int and room['capacity'] > 0:
                        db.execute('INSERT INTO classrooms(code,name,capacity) VALUES (?,?,?) ON CONFLICT(code) DO UPDATE SET name=excluded.name,capacity=excluded.capacity WHERE name IS NOT excluded.name OR capacity IS NOT excluded.capacity',
                                   (rid, room['name'], room['capacity']))
            else:
                report['articles'].append(raw['空間'])
            if args.apply:
                db.execute('INSERT INTO space_sources VALUES (?,?,?,?) ON CONFLICT(url) DO UPDATE SET room_id=excluded.room_id,kind=excluded.kind,data=excluded.data',
                           (url, incoming['id'] if incoming else None, 'space' if incoming else 'article', json.dumps(raw, ensure_ascii=False)))
        report['after'] = len(old)
        if args.apply and (report['added'] or report['updated']):
            db.execute("UPDATE metadata SET value=value+1 WHERE key='rooms_version'")
            db.execute('INSERT INTO logs(category,data) VALUES (?,?)', ('rooms', json.dumps(dict(
                action='合併全部空間資料', roomId='全部空間', operator='system:cli',
                time=datetime.now(timezone.utc).isoformat(),
                result=f"新增 {len(report['added'])} 筆，更新 {len(report['updated'])} 筆；來源文章 {len(records)} 篇"), ensure_ascii=False)))
        if args.apply:
            db.commit()
            report_path = args.database.parent / ('space-merge-' + stamp + '.json')
            report_path.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding='utf-8')
            report['report'] = str(report_path)
        else:
            db.rollback()
    except Exception:
        db.rollback()
        raise
    finally:
        db.close()
    print(json.dumps(report, ensure_ascii=False, indent=2))


if __name__ == '__main__':
    main()
