"""Build a reproducible source archive from the reviewed manifest."""
from pathlib import Path
import hashlib, re, zipfile, tempfile
ROOT = Path(__file__).resolve().parents[1]
DIRS = 'agent bin control deploy docs examples modules tests'.split()
BASE = {'install.sh','LICENSE','ACCEPTANCE-0.9.36.md','README.md', '.gitignore', 'release-files.txt'}
VERSION = '0.9.37'
NAME = 'VmShell-CloudNAT-' + VERSION + '-src.zip'

def inventory(root):
    names = BASE.copy()
    for directory in DIRS:
        base = root / directory
        if base.is_symlink() or not base.is_dir():
            raise ValueError(directory)
        for p in base.rglob('*'):
            if p.is_symlink():
                raise ValueError(str(p))
            if p.is_dir() or p.name == '.DS_Store' or ('__pycache__' in p.parts and p.suffix == '.pyc'):
                continue
            names.add(p.relative_to(root).as_posix())
    return sorted(names)

def sources(root):
    names = inventory(root)
    manifest = root / 'release-files.txt'
    if manifest.is_symlink() or manifest.read_text().splitlines() != names:
        raise ValueError('Review added or missing files in release-files.txt')
    files = {}
    for name in names:
        p = root / name
        if p.is_symlink() or not p.is_file() or (name not in BASE and p.suffix not in
                '.go .mod .py .php .json .sh .service .timer .conf .html .example .md'.split()):
            raise ValueError(name)
        data = p.read_bytes()
        if re.search(r'-----BEGIN [^-]*PRIVATE KEY-----|/[U]sers/[^/|]+/|\x00',data.decode('utf8')):
            raise ValueError(name)
        files[name] = data
    if VERSION not in files['README.md'].decode().splitlines()[0] or (
            "'version'=>'"+VERSION+"'").encode() not in files['modules/addons/vmshell_nat/vmshell_nat.php']:
        raise ValueError('Version mismatch')
    if ('const agentVersion = "'+VERSION+'"').encode() not in files['agent/sync.go']:
        raise ValueError('Go agent version mismatch')
    return files

def build(root):
    files = sources(root)
    archive(root, NAME, files)

def archive(root, name_out, files):
    files = dict(sorted(files.items()))
    digest = lambda b: hashlib.sha256(b).hexdigest()
    files['SHA256SUMS'] = ''.join(f'{digest(data)}  {name}\n' for name,data in files.items()).encode()
    with tempfile.TemporaryDirectory(dir=root) as tmp:
        path = Path(tmp)/name_out
        with zipfile.ZipFile(path,'w') as z:
            for name,data in files.items():
                info = zipfile.ZipInfo(name)
                info.create_system = 3
                info.external_attr = (0o100755 if name.endswith('.sh') or name.startswith('usr/local/sbin/') else 0o100644) << 16
                z.writestr(info,data,compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)
        with zipfile.ZipFile(path) as z:
            if any(z.read(k)!=v for k,v in files.items()):
                raise ValueError('Archive verification failed')
        line = digest(path.read_bytes())+'  '+name_out+'\n'
        side = Path(str(path)+'.sha256')
        side.write_text(line)
        path.replace(root/name_out)
        side.replace(root/side.name)
        print(line,end='')

if __name__ == '__main__':
    build(ROOT)
