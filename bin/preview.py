"""Render offline sample cards with an isolated, disposable database."""
import os, tempfile, subprocess, shutil
from pathlib import Path
root=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as d:
    shutil.copy(root/'examples/config.json',d)
    shutil.copy(root/'examples/deployment.json',d)
    page=subprocess.check_output(['php','bin/cloudnat.php','preview'],cwd=root,env=dict(os.environ,CLOUDNAT_HOME=d,CLOUDNAT_DEMO='1'))
    assert b'10000' in page and b'13000' in page and '等待同步'.encode() in page
    (root/'docs').mkdir(exist_ok=True)
    (root/'docs/preview.html').write_bytes(page)
