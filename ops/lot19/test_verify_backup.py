import hashlib
import json
import tempfile
import unittest
from pathlib import Path
from verify_backup import verify

class BackupTests(unittest.TestCase):
    def test_valid_and_corrupted_backup(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            archive = root / "backup.enc"
            archive.write_bytes(b"fixture")
            manifest = root / "manifest.json"
            manifest.write_text(json.dumps({"backup.enc": hashlib.sha256(b"fixture").hexdigest()}))
            self.assertTrue(verify(root, manifest)[0]["ok"])
            archive.write_bytes(b"corrupted")
            self.assertFalse(verify(root, manifest)[0]["ok"])
            archive.unlink()
            self.assertFalse(verify(root, manifest)[0]["ok"])

    def test_path_escape_and_empty_manifest_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            manifest = root / "manifest.json"
            for entries in ({}, {"../outside": "0"*64}):
                manifest.write_text(json.dumps(entries))
                with self.assertRaises(ValueError):
                    verify(root, manifest)
