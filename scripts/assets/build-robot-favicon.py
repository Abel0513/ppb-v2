#!/usr/bin/env python3
"""Deterministic format/size conversion of the existing robot; no drawing or new design."""
from pathlib import Path
import struct
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / 'public/assets/ppb/robot.webp'
PUBLIC = ROOT / 'public'


def png(size, target, white=False):
    command = ['magick', str(SOURCE), '-resize', f'{size}x{size}', '-background', 'white' if white else 'none']
    if white:
        command += ['-alpha', 'remove', '-alpha', 'off']
    command += ['-gravity', 'center', '-extent', f'{size}x{size}', '-strip', 'PNG32:' + str(target)]
    subprocess.run(command, check=True)


def main():
    with tempfile.TemporaryDirectory(prefix='ppb-favicon-') as directory:
        frames = []
        for size in (16, 32, 48):
            target = PUBLIC / f'favicon-{size}x{size}.png' if size != 48 else Path(directory) / '48.png'
            png(size, target)
            frames.append((size, target.read_bytes()))
        offset = 6 + 16 * len(frames)
        entries = []
        for size, data in frames:
            entries.append(struct.pack('<BBBBHHII', size, size, 0, 0, 1, 32, len(data), offset))
            offset += len(data)
        # Explicit PNG frames, rather than encoder-dependent BMP ICO frames.
        (PUBLIC / 'favicon.ico').write_bytes(struct.pack('<HHH', 0, 1, len(frames)) + b''.join(entries) + b''.join(data for _, data in frames))
    png(180, PUBLIC / 'apple-touch-icon.png', white=True)
    png(192, PUBLIC / 'icon-192.png')


if __name__ == '__main__':
    main()
