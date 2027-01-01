"""Loopback-only test server. No relay, DNS or external delivery."""
import base64, email, email.policy, os, pathlib, secrets, socket, ssl, subprocess, sys
from email.utils import parseaddr
from pathlib import Path

server = socket.socket()
server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
server.bind(('127.0.0.1', 587))
server.listen()
server.settimeout(12)
os.setgroups([])
os.setgid(int(os.environ['SUDO_GID']))
os.setuid(int(os.environ['SUDO_UID']))
cert, key, php = sys.argv[1:]
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(cert, key)
address = 'easyappointments-lab@rdv-test.owavi.com'
secret = secrets.token_urlsafe(24)
identity = Path('/etc/easyappointments-lab/smtp')
source = Path(cert).parent / 'identity'
def install(peer, password):
    source.write_text(f'{address}\n{peer}\n{password}\n')
    subprocess.run(['sudo','install','-m','0640','-o','root','-g',str(os.getgid()),source,identity], check=True)

def exchange(mode):
    conn,_ = server.accept()
    conn.settimeout(6)
    def send(msg): conn.sendall(msg.encode()+b'\r\n')
    def read():
        data = b''
        while not data.endswith(b'\n'):
            byte = conn.recv(1)
            if not byte: return ''
            data += byte
            assert len(data) < 12000
        return data.decode().rstrip('\r\n')
    send('220 smtp.lab.test')
    assert read().startswith('EHLO ')
    send('250-smtp.lab.test\r\n250 STARTTLS')
    assert read() == 'STARTTLS'
    send('220 Ready')
    try:
        conn = context.wrap_socket(conn, server_side=True)
        line = read()
    except (ssl.SSLError, ConnectionResetError):
        assert mode == 'wrong-host'
        return
    if mode=='wrong-host':
        assert not line
        return
    assert line.startswith('EHLO ')
    send('250-smtp.lab.test\r\n250 AUTH LOGIN')
    assert read() == 'AUTH LOGIN'
    send('334 VXNlcm5hbWU6')
    assert base64.b64decode(read()) == b'easyappointments-lab'
    send('334 UGFzc3dvcmQ6')
    valid = secrets.compare_digest(base64.b64decode(read()), secret.encode())
    if mode=='bad-auth':
        assert not valid
        send('535 Authentication failed')
    else:
        assert valid
        send('235 OK')
        assert read() == f'MAIL FROM:<{address}>'
        send('250 OK')
        assert read() == 'RCPT TO:<recipient@example.org>'
        if mode=='refused':
            send('553 5.7.1 Sender address rejected')
        else:
            send('250 OK')
            assert read() == 'DATA'
            send('354 Start')
            stream=conn.makefile('rb')
            lines=[]
            for raw in stream:
                if raw==b'.\r\n': break
                lines.append(raw)
            msg = email.message_from_bytes(b''.join(lines),policy=email.policy.default)
            visible={'custom':'agenda@owavi.com','technical':address}.get(mode,'rdv@owavi.com')
            assert len(msg.get_all('From'))==1
            assert parseaddr(str(msg['From']))==('Gestionnaire de RDV',visible)
            assert not msg.get_all('Sender') and not msg.get_all('Bcc')
            print('ENVELOPE_AND_FROM_OK',mode,address,visible)
            assert parseaddr(str(msg['Reply-To']))[1]=='rdv@owavi.com'
            assert secret.encode() not in b''.join(lines)
            send('250 queued locally')
    line=read()
    if line=='RSET':
        send('250 reset')
        line=read()
    assert line in ('QUIT','')
    if line: send('221 Bye')
    conn.close()

for mode in ['missing','wrong-host','bad-auth','refused','legacy','ok','custom','technical','ok']:
    if mode!='missing':
        if mode=='ok': secret = secrets.token_urlsafe(24)
        install('wrong.lab.test' if mode=='wrong-host' else 'smtp.lab.test',
                secrets.token_urlsafe(24) if mode=='bad-auth' else secret)
    proc=subprocess.Popen([php,'-d','openssl.cafile='+cert,str(Path(__file__).with_suffix('.php')),mode],
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    if mode!='missing':
        try: exchange(mode)
        except Exception:
            if proc.poll() is not None: print(proc.stdout.read().decode().replace(secret,'[redacted]')[:600])
            raise
    out=proc.communicate(timeout=10)[0]
    assert secret.encode() not in out
    expected={'missing':b'REFUSED_MISSING'}.get(mode,b'ACCEPTED_SMTP' if mode in ('legacy','ok','custom','technical') else b'REFUSED_SMTP')
    assert proc.returncode==0 and expected in out, out[:600]
    print('SMTP_IDENTITY_OK',mode)
