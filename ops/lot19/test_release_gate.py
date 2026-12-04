import unittest
from release_gate import REQUIRED, validate

class GateTests(unittest.TestCase):
    def setUp(self):
        self.sha = "a" * 40
        self.document = {"revision": self.sha, "checks": {
            name: {"status": "pass", "evidence": "staging evidence"} for name in REQUIRED
        }}

    def test_complete(self):
        self.assertEqual(validate(self.document, self.sha), [])

    def test_missing_and_failed(self):
        del self.document["checks"]["backup_restore"]
        self.document["checks"]["dependency_audit"]["status"] = "fail"
        self.assertEqual(validate(self.document, self.sha), ["dependency_audit", "backup_restore"])

    def test_stale_evidence(self):
        with self.assertRaises(ValueError):
            validate(self.document, "b" * 40)
