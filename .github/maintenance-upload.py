"""Uploads public/index.php to the old hosting and reads it back. Used by .github/workflows/maintenance.yml only."""
import ftplib
import hashlib
import io
import os

REMOTE = 'web/public/index.php'

host = os.environ['FTP_SERVER'].strip()
# After the DNS change the shop's own names lead to the new server
if host == 'ceskakruta.cz' or host.endswith('.ceskakruta.cz'):
    host = os.environ['OLD_SERVER']
port = int(os.environ.get('FTP_PORT', '21'))

with open('public/index.php', 'rb') as f:
    local = f.read()


def sha(data):
    return hashlib.sha256(data).hexdigest()[:16]


def read(ftp):
    data = io.BytesIO()
    ftp.retrbinary('RETR ' + REMOTE, data.write)
    return data.getvalue()


for attempt in (1, 2, 3):
    try:
        with ftplib.FTP(timeout=30) as ftp:
            ftp.connect(host, port)
            ftp.login(os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD'])
            print('on the server before:', sha(read(ftp)))
            ftp.storbinary('STOR ' + REMOTE, io.BytesIO(local))
            after = read(ftp)
        if after != local:
            raise OSError('the file on the server differs from the uploaded one')
        print('on the server now:   ', sha(after))
        break
    except (OSError, EOFError, ftplib.Error) as e:
        print(f'attempt {attempt} failed: {type(e).__name__}: {e}')
else:
    raise SystemExit(1)
