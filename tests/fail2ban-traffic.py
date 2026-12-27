"""Only run inside a disposable network namespace on Linux."""
import ctypes
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import time

sys.path.insert(0, 'bin')
import fail2ban_sync as sync

def ip(*args):
    subprocess.run(['ip', *args], check=True)

def dial(port):
    return socket.create_connection(('203.0.113.10',port),timeout=0.4)

def verify(port,allowed):
    try:
        with dial(port):
            assert allowed, 'unexpected connection on %d' % port
    except socket.timeout:
        assert not allowed, 'blocked port %d' % port

def peer(channel):
    if ctypes.CDLL(None).unshare(0x40000000):
        raise RuntimeError('failed to isolate client')
    channel.send(b'R')
    assert channel.recv(1)==b'C'
    ip('addr','add','203.0.113.9/24','dev','client')
    ip('link','set','client','up')
    with dial(3001) as conn:
        channel.send(b'R')
        assert channel.recv(1)==b'B'
        conn.sendall(b'alive')
        assert conn.recv(5)==b'alive'
        verify(3001,False)
        verify(3002,True)
        verify(10000,True)
        verify(22,True)
        channel.send(b'R')
        for stage in (b'U',b'P',b'T',b'E'):
            assert channel.recv(1)==stage
            verify(3001,stage!=b'T')
            channel.send(b'R')

if __name__=='__main__':
    if os.readlink('/proc/self/ns/net')==os.readlink('/proc/1/ns/net') or socket.if_nameindex()!=[(1,'lo')]:
        raise RuntimeError('expected isolated namespace')
    node=json.loads(Path('examples/node.json').read_text())
    node.update(wan='gateway',reserved=[3002])
    cfg=json.loads(Path('examples/fail2ban.json').read_text())
    local,remote=socket.socketpair()
    local.settimeout(10)
    remote.settimeout(10)
    pid=os.fork()
    if not pid:
        local.close()
        peer(remote)
        sys.exit(0)
    remote.close()
    assert local.recv(1)==b'R'
    ip('link','add','gateway','type','veth','peer','name','client')
    ip('link','set','client','netns',str(pid))
    ip('addr','add','203.0.113.10/24','dev','gateway')
    ip('link','set','gateway','up')
    servers={}
    for port in [3001,3002,10000,22]:
        servers[port]=socket.create_server(('203.0.113.10',port))
    local.send(b'C')
    assert local.recv(1)==b'R'
    conn,_=servers[3001].accept()
    conn.settimeout(3)
    rules=sync.render(node,cfg,'203.0.113.9')
    def apply(data,stage):
        sync.run([sync.NFT,'-f','-'],data)
        local.send(stage)
        if stage==b'B':
            assert conn.recv(5)==b'alive'
            conn.sendall(b'alive')
        assert local.recv(1)==b'R'
    apply(rules,b'B')
    apply(sync.render(node,cfg,''),b'U')
    apply(sync.render(node,dict(cfg,protect=['203.0.113.9/32']),'203.0.113.9 203.0.113.11'),b'P')
    # Accelerate only the kernel timeout for this test, keeping production validation intact.
    apply(rules.replace('timeout 180s','timeout 2s'),b'T')
    time.sleep(2.5)
    local.send(b'E')
    assert local.recv(1)==b'R'
    assert os.waitpid(pid,0)[1]==0
    print('PASS · real TCP ban, established session, reserved port, business port, management SSH, unban, exemption and expiry')
