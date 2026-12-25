"""Compare supplied original/generated PDFs without committing financial source documents.
Usage: python3 tests/Support/labor-reward-pdf-compare.py original.pdf generated.pdf
Requires existing Poppler + Pillow. Prints only geometry/counts, never statement text.
"""
import pathlib, subprocess, sys, tempfile
from PIL import Image, ImageChops
original, generated = sys.argv[1:3]
text=lambda path: subprocess.check_output(['pdftotext','-layout',path,'-'])
assert text(original)==text(generated), 'PDF text differs'
with tempfile.TemporaryDirectory() as temp:
    for path,prefix in [(original,'old'),(generated,'new')]:
        subprocess.run(['pdftoppm','-scale-to','1400','-png',path,str(pathlib.Path(temp)/prefix)],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    before=sorted(pathlib.Path(temp).glob('old-*.png'));after=sorted(pathlib.Path(temp).glob('new-*.png'))
    assert before and len(before)==len(after),'Page count differs'
    for a,b in zip(before,after):
        a,b=Image.open(a).convert('RGB'),Image.open(b).convert('RGB')
        assert a.size==b.size and ImageChops.difference(a,b).getbbox() is None,'Page raster differs'
    print('PASS: identical extracted text and all',len(before),'page rasters at 1400px')
