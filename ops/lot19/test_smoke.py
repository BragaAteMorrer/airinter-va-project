import unittest
from unittest.mock import patch, MagicMock
from urllib.error import HTTPError
from smoke import probe

class SmokeTests(unittest.TestCase):
    def test_insecure_origin_rejected(self):
        for origin in ("http://example.test", "https://user:pass@example.test", "https://example.test/path"):
            with self.subTest(origin=origin):
                with self.assertRaises(ValueError):
                    probe(origin, "/api/v1/me", {401})

    @patch("smoke.urllib.request.build_opener")
    def test_unauthorized_expected(self, build):
        error = HTTPError("https://example.test/api/v1/me", 401, "Unauthorized", {}, None)
        build.return_value.open.side_effect = error
        self.assertTrue(probe("https://example.test", "/api/v1/me", {401})["ok"])

    @patch("smoke.urllib.request.build_opener")
    def test_public_success_rejected(self, build):
        response = MagicMock()
        response.__enter__.return_value.status = 200
        build.return_value.open.return_value = response
        self.assertFalse(probe("https://example.test", "/api/v1/me", {401})["ok"])

    @patch("smoke.urllib.request.build_opener")
    def test_service_unavailable_rejected(self, build):
        build.return_value.open.side_effect = HTTPError("https://example.test", 503, "Unavailable", {}, None)
        self.assertFalse(probe("https://example.test", "/api/v1/me", {401})["ok"])
