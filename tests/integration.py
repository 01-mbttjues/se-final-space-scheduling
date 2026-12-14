"""Run against an isolated PHP process and temporary SQLite database."""
import argparse
import base64
import http.cookiejar
import json
import os
from pathlib import Path
import re
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
args = parser.parse_args()
root = Path(__file__).resolve().parents[1]
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
base = f'http://127.0.0.1:{port}'


class Client:
    def __init__(self):
        self.http = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.csrf = ''

    def request(self, path, data=None, expected=200, csrf=None):
        req = urllib.request.Request(base + path, data=None if data is None else json.dumps(data).encode(),
                                     headers={'Content-Type': 'application/json', 'X-CSRF-Token': self.csrf if csrf is None else csrf})
        try:
            response = self.http.open(req)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read().decode()
        assert response.status == expected, (path, response.status, body)
        if path.startswith('/api'):
            try:
                return json.loads(body)
            except json.JSONDecodeError as error:
                raise AssertionError(body) from error
        return body

    def boot(self):
        html = self.request('/')
        value = json.loads(re.search(r'window.NCNUBoot=(.*?);</script>', html).group(1))
        self.csrf = value['csrf']
        return value

    def api(self, action, data=None, **kwargs):
        return self.request('/api?action=' + action, data, **kwargs)


with tempfile.TemporaryDirectory(prefix='ncnu-test-') as temporary:
    db_file = str(Path(temporary) / 'ncnu-compatible.sqlite')
    env = {**os.environ, 'NCNU_DATA_DIR': temporary, 'NCNU_DB_FILE': db_file, 'NCNU_AUTH_DB': db_file, 'NCNU_ADMIN_PASSWORD': 'Integration-only-9842'}
    initialized = subprocess.run([args.php, '-r', "require 'server/database.php'; db();"], cwd=root, env=env, capture_output=True, text=True)
    assert initialized.returncode == 0, (initialized.stdout, initialized.stderr)
    result = subprocess.run([args.php, 'server/create-admin.php', 'admin@mail.ncnu.edu.tw'], cwd=root, env=env, capture_output=True, text=True, encoding='utf-8', errors='replace')
    assert 'Administrator created.' in result.stdout, (result.stdout, result.stderr)
    # An explicit seed import restores missing records without overwriting edits.
    connection = sqlite3.connect(env['NCNU_DB_FILE'])
    original = connection.execute('SELECT id, data FROM rooms ORDER BY id LIMIT 2').fetchall()
    edited = json.loads(original[0][1])
    edited['name'] = 'Preserved administrator edit'
    connection.execute('UPDATE rooms SET data=? WHERE id=?', (json.dumps(edited), original[0][0]))
    connection.execute('DELETE FROM rooms WHERE id=?', (original[1][0],))
    connection.commit()
    connection.close()
    imported = subprocess.run([args.php, 'server/import-spaces.php'], cwd=root, env=env, capture_output=True, text=True, encoding='utf-8')
    assert imported.returncode == 0 and 'added: 1;' in imported.stdout, (imported.stdout, imported.stderr)
    repeated = subprocess.run([args.php, 'server/import-spaces.php'], cwd=root, env=env, capture_output=True, text=True, encoding='utf-8')
    assert repeated.returncode == 0 and 'added: 0;' in repeated.stdout, (repeated.stdout, repeated.stderr)
    connection = sqlite3.connect(env['NCNU_DB_FILE'])
    assert json.loads(connection.execute('SELECT data FROM rooms WHERE id=?', (original[0][0],)).fetchone()[0])['name'] == edited['name']
    connection.close()
    with open(Path(temporary) / 'server.log', 'w+') as log:
        def start():
            process = subprocess.Popen([args.php, '-d', 'sys_temp_dir=' + temporary, '-d', 'upload_tmp_dir=' + temporary, '-d', 'display_errors=0', '-S', f'127.0.0.1:{port}', 'router.php'], cwd=root, env=env, stdout=log, stderr=log)
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=.1):
                        return process
                except OSError:
                    time.sleep(.05)
            process.terminate()
            raise RuntimeError('PHP server failed to start')

        process = start()
        try:
            guest = Client()
            initial = guest.boot()['state']
            assert len(initial['rooms']) > 0
            guest.request('/storage/ncnu.sqlite', expected=404)
            guest.request('/server/api.php', expected=404)
            guest.request('/js/api.js')
            guest.api('save-rooms', {}, expected=403)
            guest.api('floorplan-logs', expected=403)
            guest.api('register', {}, expected=403, csrf='bad')
            profile = {'name': 'Test Student', 'identifier': '12345678', 'email': 's12345678@mail1.ncnu.edu.tw', 'consent': True, 'role': 'admin'}
            registration = {'account': profile['email'], 'password': 'Student-only-9842', 'data': profile}
            registered = guest.api('register', registration)
            assert registered['role'] == 'borrower' and registered['status'] == 'pending'
            guest.api('register', registration, expected=409)
            assert guest.api('login', {'account': profile['email'], 'password': 'wrong'})['status'] == 'invalid'
            assert guest.api('login', registration)['status'] == 'pending'
            approval = subprocess.run([args.php, 'server/set-user-status.php', profile['email'], 'approved'], cwd=root, env=env, capture_output=True)
            assert approval.returncode == 0, approval.stderr
            assert guest.api('login', registration)['status'] == 'success'
            guest.api('save-floorplans', {'items': []}, expected=403)
            rejected = subprocess.run([args.php, 'server/set-user-status.php', profile['email'], 'rejected'], cwd=root, env=env, capture_output=True)
            assert rejected.returncode == 0
            assert guest.boot()['user'] is None
            assert guest.api('login', registration)['status'] == 'rejected'
            teacher = {'account': 'teacher@mail.ncnu.edu.tw', 'password': 'Teacher-only-9842',
                       'data': {'name': 'Teacher', 'identifier': 'T001', 'email': 'teacher@mail.ncnu.edu.tw', 'consent': True, 'role': 'admin', 'status': 'approved'}}
            teacher_profile = guest.api('register', teacher)
            assert teacher_profile['role'] == 'teacher' and teacher_profile['status'] == 'pending'
            admin = Client()
            admin.boot()
            assert admin.api('login', {'account': 'admin@mail.ncnu.edu.tw', 'password': env['NCNU_ADMIN_PASSWORD']})['status'] == 'success'
            admin.request('/admin/index.html')
            before = admin.api('state')
            room = {'id': 'TEST-83', 'name': 'Integration room', 'floor': 1, 'type': 'Test', 'capacity': 30, 'equipment': ['Projector'], 'photos': [], 'panorama': '', 'positionVerified': False, 'position': {'x': 50, 'y': 50}}
            payload = {'rooms': [*before['rooms'], room], 'version': before['version'], 'action': 'Create room', 'roomId': room['id']}
            saved = admin.api('save-rooms', payload)
            assert saved['version'] > before['version']
            assert saved['logs'][0]['operator'] == 'admin@mail.ncnu.edu.tw'
            admin.api('save-rooms', payload, expected=409)
            bad = {**payload, 'version': saved['version'], 'rooms': [{**room, 'floor': 8}]}
            admin.api('save-rooms', bad, expected=422)
            assert len(admin.api('state')['rooms']) == len(saved['rooms'])
            admin.api('save-rooms', {**bad, 'rooms': [{**room, 'capacity': 0}]}, expected=422)
            room['name'] = 'Updated room'
            room['panorama'] = 'https://example.com/panorama.jpg'
            room['positionOverride'] = {'mode':'custom','floor':1,'version':'original','points':[{'x':10,'y':10},{'x':20,'y':10},{'x':20,'y':20}]}
            saved = admin.api('save-rooms', {'rooms': [*before['rooms'], room], 'version': saved['version']})
            image = 'data:image/svg+xml;base64,' + base64.b64encode(b'<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"/>').decode()
            plans = admin.api('save-floorplans', {'items': [{'floor': 1, 'action': 'save', 'image': image, 'filename': 'test.svg'}]})
            assert plans[0]['image'] == image
            assert guest.api('floorplans')[0]['image'] == image
            assert len(admin.api('floorplan-logs')) == 1
            admin.api('save-floorplans', {'items': [{'floor': 1, 'action': 'delete'}]})
            assert guest.api('floorplans')[0]['deleted']
            admin.api('save-floorplans', {'items': [{'floor': 1, 'action': 'restore'}]})
            assert guest.api('floorplans') == []
            process.terminate()
            process.wait(timeout=10)
            process = start()
            fresh = Client()
            persisted = fresh.boot()['state']
            assert next(r for r in persisted['rooms'] if r['id'] == room['id'])['name'] == 'Updated room'
            assert persisted['logs'] == []
            # Existing bookings survive edits; deleting a booked classroom is rejected.
            connection = sqlite3.connect(env['NCNU_DB_FILE'])
            classroom_id = connection.execute('SELECT id FROM classrooms WHERE code=?', (room['id'],)).fetchone()[0]
            user_id = connection.execute("SELECT id FROM users WHERE role='admin'").fetchone()[0]
            connection.execute('INSERT INTO courses(user_id,classroom_id,title,booking_date,start_time,end_time) VALUES (?,?,?,?,?,?)',
                               (user_id, classroom_id, 'Existing course', '2026-12-15', '09:00', '10:00'))
            connection.commit()
            saved = admin.api('save-rooms', {'rooms': persisted['rooms'], 'version': saved['version']})
            assert connection.execute('SELECT classroom_id FROM courses').fetchone()[0] == classroom_id
            admin.api('save-rooms', {'rooms': before['rooms'], 'version': saved['version']}, expected=409)
            assert connection.execute('SELECT COUNT(*) FROM courses').fetchone()[0] == 1
            connection.execute('DELETE FROM courses')
            connection.execute('UPDATE classrooms SET capacity=31 WHERE id=?', (classroom_id,))
            connection.commit()
            admin.api('save-rooms', {'rooms': persisted['rooms'], 'version': saved['version']}, expected=409)
            saved = admin.api('state')
            assert next(r for r in saved['rooms'] if r['id'] == room['id'])['capacity'] == 31
            connection.close()
            saved = admin.api('save-rooms', {'rooms': before['rooms'], 'version': saved['version']})
            assert len(saved['rooms']) == len(before['rooms'])
            admin.csrf = admin.api('logout', {})['csrf']
            admin.api('save-rooms', {}, expected=403)
            with sqlite3.connect(env['NCNU_DB_FILE']) as connection:
                hashes = connection.execute('SELECT password_hash FROM users').fetchall()
                assert all(value[0].startswith('$2') for value in hashes)
            connection.close()
            print('PASS: initialization, auth, roles, CSRF, CRUD, conflicts, validation, audit, floorplans, persistence, logout')
        finally:
            process.terminate()
            process.wait(timeout=10)
