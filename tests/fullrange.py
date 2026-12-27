"""Fixed fixtures only, inside the private netlab VM."""
import os
import socket
import sys

if os.readlink('/proc/self/ns/net') == os.readlink('/proc/1/ns/net'):
    sys.exit('isolated lab required')
mode,tenant=sys.argv[1:]
if tenant not in ('0','1') or mode not in ('tenant','public'):
    sys.exit(2)
inside='10.100.1.'+str(2+int(tenant))
first=10000+1000*int(tenant)
# Synchronize both peers over a local pipe before each transaction. No port
# discovery or external inputs: the listener binds the exact expected port.
for port in range(first,first+1000):
    for proto in (socket.SOCK_STREAM,socket.SOCK_DGRAM):
        dest=80 if port==10080 and proto==socket.SOCK_STREAM else port
        payload=('%s:%d/%d'%(inside,dest,port)).encode()
        with socket.socket(socket.AF_INET,proto) as s:
            s.settimeout(3)
            if mode=='tenant':
                s.bind((inside,dest))
                if proto==socket.SOCK_STREAM:
                    s.listen(1)
                print(port,flush=True)
                if proto==socket.SOCK_STREAM:
                    conn,peer=s.accept()
                    with conn:
                        conn.sendall(payload)
                        if conn.recv(1):sys.exit("unexpected reply")
                else:
                    data,peer=s.recvfrom(32)
                    if data!=b'lab':sys.exit('unexpected payload')
                    s.sendto(payload,peer)
                if peer[0]!='203.0.113.50':sys.exit('source mismatch')
            else:
                if sys.stdin.readline().strip()!=str(port):sys.exit('listener not ready')
                s.connect(('203.0.113.10',port))
                if proto==socket.SOCK_DGRAM:s.sendall(b'lab')
                if s.recv(len(payload),socket.MSG_WAITALL if proto==socket.SOCK_STREAM else 0)!=payload:
                    sys.exit('wrong destination on port %d'%port)
if mode=='public':
    print('PASS',inside,first,first+999,'1000 TCP + 1000 UDP')
