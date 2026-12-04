import socket, sys, time

OUT = '/tmp/report-mail.eml'

def main():
    srv = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    srv.bind(('127.0.0.1', 1025))
    srv.listen(1)
    print('SMTP_SINK_READY', flush=True)
    conn, _ = srv.accept()
    conn.settimeout(30)
    f = conn.makefile('rb')
    conn.sendall(b'220 localhost ESMTP sink\r\n')
    data_mode = False
    data = b''
    while True:
        line = f.readline()
        if not line:
            break
        if data_mode:
            if line == b'.\r\n':
                data_mode = False
                open(OUT, 'wb').write(data)
                conn.sendall(b'250 2.0.0 stored\r\n')
                print('MAIL_STORED %d bytes' % len(data), flush=True)
                continue
            data += line[1:] if line.startswith(b'..') else line
            continue
        cmd = line.decode('utf-8', 'replace').strip()
        upper = cmd.upper()
        if upper.startswith('EHLO'):
            conn.sendall(b'250-localhost\r\n250-8BITMIME\r\n250 SIZE 10485760\r\n')
        elif upper.startswith('HELO'):
            conn.sendall(b'250 localhost\r\n')
        elif upper.startswith('MAIL FROM'):
            conn.sendall(b'250 2.1.0 ok\r\n')
        elif upper.startswith('RCPT TO'):
            conn.sendall(b'250 2.1.5 ok\r\n')
        elif upper == 'DATA':
            data_mode = True
            conn.sendall(b'354 end with .\r\n')
        elif upper == 'QUIT':
            conn.sendall(b'221 bye\r\n')
            break
        elif upper == 'RSET':
            conn.sendall(b'250 ok\r\n')
        else:
            conn.sendall(b'250 ok\r\n')
    conn.close()
    srv.close()

main()
