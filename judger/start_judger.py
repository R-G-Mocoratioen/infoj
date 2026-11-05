"""Start the trusted judger with the website's current private database settings."""
import json
import os
from pathlib import Path
import sys


def main():
    root = Path(__file__).resolve().parent
    database = json.loads((root / '.database.json').read_text(encoding='utf-8'))
    host = database['host']
    if host == 'localhost':
        # Web/Judger share the database container's network, not its socket path.
        host = '127.0.0.1'
    settings = {
        'HOST': host, 'USER': database['username'], 'PASSWORD': database['password'],
        'NAME': database['database'], 'PORT': database.get('port', 3306),
    }
    # run_program clears inherited environment variables before invoking a custom
    # judge. Its trusted MySQL helper can read these same private settings.
    private = root / '.database.conf'
    descriptor = os.open(private, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(descriptor, 'wb') as stream:
        stream.write(b''.join(str(value).encode() + b'\0' for value in settings.values()))
    private.chmod(0o600)
    for key, value in settings.items():
        os.environ['INFOJ_DB_' + key] = str(value)
    os.chdir(root)
    os.execv(sys.executable, [sys.executable, '-u', str(root / 'judge_client')])


if __name__ == '__main__':
    main()
