"""Verify that primary and space-search logins share credentials and sessions."""
import argparse
from contextlib import closing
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
import urllib.parse
import urllib.request

parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--primary', required=True, help='Path to the primary project')
args = parser.parse_args()
space_root = Path(__file__).resolve().parents[1]
primary_root = Path(args.primary).resolve()
password = 'Shared-login-test-9842'
account = 's12345678@mail1.ncnu.edu.tw'
name = 'Shared Student'


def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


def wait_for_server(process, url):
    for _ in range(100):
        if process.poll() is not None:
            raise RuntimeError(f'PHP server exited with status {process.returncode}')
        try:
            with urllib.request.urlopen(url, timeout=.2):
                return
        except (OSError, urllib.error.URLError):
            time.sleep(.05)
    raise RuntimeError(f'PHP server did not start at {url}')


def request(client, url, data=None, headers=None):
    request = urllib.request.Request(url, data=data, headers=headers or {})
    try:
        response = client.open(request, timeout=5)
    except urllib.error.HTTPError as error:
        response = error
    body = response.read().decode()
    if response.status >= 400:
        raise AssertionError((url, response.status, body))
    return body


def boot_data(html):
    match = re.search(r'window\.NCNUBoot=(.*?);</script>', html)
    if not match:
        raise AssertionError('The space-search page did not expose its session state.')
    return json.loads(match.group(1))


def csrf_from(html):
    match = re.search(r'name="csrf" value="([^"]+)"', html)
    if not match:
        raise AssertionError('The primary page did not expose its CSRF token.')
    return match.group(1)


with tempfile.TemporaryDirectory(prefix='ncnu-shared-auth-') as temporary:
    temporary = Path(temporary)
    auth_db = temporary / 'shared-auth.sqlite'
    connection = sqlite3.connect(auth_db)
    try:
        connection.execute(
            """CREATE TABLE users (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE COLLATE NOCASE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL CHECK (role IN ('teacher', 'admin', 'borrower')),
                status TEXT NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending', 'approved', 'rejected'))
            )"""
        )
        connection.commit()
    finally:
        connection.close()

    space_env = {
        **os.environ,
        'NCNU_DATA_DIR': str(temporary / 'space-data'),
        'NCNU_DB_FILE': str(temporary / 'space-data' / 'spaces.sqlite'),
        'NCNU_AUTH_DB': str(auth_db),
    }
    primary_env = {**os.environ, 'APP_DB_FILE': str(auth_db)}
    space_port = free_port()
    primary_port = free_port()
    php_extension_dir = str(Path(args.php).resolve().parent / 'ext')
    space_process = subprocess.Popen(
        [args.php, '-S', f'127.0.0.1:{space_port}', 'router.php'],
        cwd=space_root,
        env=space_env,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    primary_process = subprocess.Popen(
        [args.php, '-d', f'extension_dir={php_extension_dir}', '-S',
         f'127.0.0.1:{primary_port}', '-t', str(primary_root / 'public')],
        cwd=primary_root,
        env=primary_env,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    try:
        space_url = f'http://127.0.0.1:{space_port}'
        primary_url = f'http://127.0.0.1:{primary_port}'
        wait_for_server(space_process, space_url)
        wait_for_server(primary_process, primary_url)

        client = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )
        space_html = request(client, space_url + '/')
        space_boot = boot_data(space_html)
        registration = request(
            client,
            space_url + '/api?action=register',
            json.dumps({
                'account': account,
                'password': password,
                'data': {
                    'name': name,
                    'identifier': '12345678',
                    'email': account,
                    'consent': True,
                },
            }).encode(),
            {
                'Content-Type': 'application/json',
                'X-CSRF-Token': space_boot['csrf'],
            },
        )
        assert json.loads(registration)['status'] == 'pending'
        with closing(sqlite3.connect(auth_db)) as connection:
            assert connection.execute('SELECT status FROM users WHERE email=?', (account,)).fetchone()[0] == 'pending'
            connection.execute('UPDATE users SET status=? WHERE email=?', ('approved', account))
            connection.commit()
        with closing(sqlite3.connect(space_env['NCNU_DB_FILE'])) as connection:
            assert connection.execute('SELECT COUNT(*) FROM users WHERE email=?', (account,)).fetchone()[0] == 0

        login = request(
            client,
            space_url + '/api?action=login',
            json.dumps({'account': account, 'password': password}).encode(),
            {
                'Content-Type': 'application/json',
                'X-CSRF-Token': space_boot['csrf'],
            },
        )
        assert json.loads(login)['status'] == 'success'
        assert name in request(client, primary_url + '/')

        primary_html = request(client, primary_url + '/')
        request(
            client,
            primary_url + '/?page=logout',
            urllib.parse.urlencode({'csrf': csrf_from(primary_html)}).encode(),
            {'Content-Type': 'application/x-www-form-urlencoded'},
        )
        assert boot_data(request(client, space_url + '/'))['user'] is None

        login_html = request(client, primary_url + '/?page=login')
        request(
            client,
            primary_url + '/?page=login',
            urllib.parse.urlencode({
                'csrf': csrf_from(login_html),
                'email': account,
                'password': password,
            }).encode(),
            {'Content-Type': 'application/x-www-form-urlencoded'},
        )
        assert boot_data(request(client, space_url + '/'))['user']['name'] == name
        print('PASS: shared registration, credentials, login session, and logout across both projects')
    finally:
        space_process.terminate()
        primary_process.terminate()
        space_process.wait(timeout=10)
        primary_process.wait(timeout=10)
