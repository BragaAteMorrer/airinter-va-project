import unittest
from unittest.mock import patch
from benchmark import percentile, measure

class BenchmarkTests(unittest.TestCase):
    def test_percentile(self):
        self.assertEqual(percentile([100, 1, 2, 3], 95), 100)
        self.assertEqual(percentile([100, 1, 2, 3], 50), 2)

    @patch("benchmark.time.sleep")
    @patch("benchmark.probe", return_value={"ok": False})
    def test_failure_circuit_breaker(self, probe, sleep):
        result = measure("https://example.test", "/api/v1/me", 10, 1000)
        self.assertFalse(result["ok"])
        self.assertEqual(result["samples"], 3)
        self.assertEqual(result["failures"], 3)
