from __future__ import print_function
import sys, socket, select, time
mode,host=sys.argv[1:3]
def sock(proto):
    s=socket.socket(socket.AF_INET6 if ":" in host else socket.AF_INET, socket.SOCK_STREAM if proto=='tcp' else socket.SOCK_DGRAM)
    s.settimeout(1.5)
    return s
if mode=='outlet-hold':
    c=sock('tcp')
    c.connect((host,8080))
    c.sendall(b'hold')
    if c.recv(64)!=b'alive':sys.exit('initial connection failed')
    print('ready')
    sys.stdout.flush()
    for phase in ['reopened','switch-failover','switch-restore']:
        if sys.stdin.readline().strip()!=phase:sys.exit(1)
        c.sendall(b'check')
        if c.recv(64)!=b'alive':sys.exit('outlet connection lost')
        print('PASS outlet session '+phase)
        sys.stdout.flush()
elif mode=='hold':
    a,b=sock('tcp'),sock('tcp')
    for i,c in enumerate((a,b)):
        c.connect((host,3001+i))
    for phase in ['active','suspended','restored']:
        if sys.stdin.readline().strip()!=phase: sys.exit(1)
        for c in (b,a):
            c.sendall(b'hold')
            try: data=c.recv(64)
            except socket.timeout: data=None
            if c==a and phase!='active':
                if data is not None: sys.exit('revoked connection survived')
            elif data!=b'alive':sys.exit('active connection lost')
        print('PASS TCP session '+phase)
        sys.stdout.flush()
elif mode=='serve':
    sockets={}
    for port in sys.argv[3:]:
        for proto in ('tcp','udp'):
            s=sock(proto)
            s.bind((host,int(port)))
            if proto=='tcp': s.listen(10)
            sockets[s]=proto
    print('ready')
    sys.stdout.flush()
    end=time.time()+90
    while time.time()<end:
        for s in select.select(list(sockets),[],[],1)[0]:
            if sockets[s]=='held':
                if not s.recv(64):
                    del sockets[s]
                    s.close()
                else: s.sendall(b'alive')
                continue
            if sockets[s]=='tcp':
                c,peer=s.accept()
                if c.recv(64)==b'hold':
                    sockets[c]='held'
                    c.sendall(b'alive')
                    continue
            else:
                _,peer=s.recvfrom(64)
            msg=('%s:%d/%s'%(host,s.getsockname()[1],peer[0])).encode()
            if sockets[s]=='tcp':
                c.sendall(msg)
                c.close()
            else: s.sendto(msg,peer)
else:
    proto,port,expected=sys.argv[3:6]
    s=sock(proto)
    try:
        s.connect((host,int(port)))
        s.sendall(b'probe')
        result=s.recv(256).decode()
    except socket.error as err:
        if expected!='blocked' or not isinstance(err,socket.timeout) and err.errno!=111: raise
        result='blocked'
    if result!=expected:sys.exit('expected '+expected+' got '+result)
    print('PASS',host,proto,port,result)
