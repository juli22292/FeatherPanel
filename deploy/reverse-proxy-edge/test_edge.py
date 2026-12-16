#!/usr/bin/env python3
"""Unit tests for the DNS verification of the public proxy connector."""
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from edge import Edge  # noqa: E402

SERVER = "12345678-1234-1234-1234-123456789abc"
DOMAIN = "dash.example.test"
PUBLIC_V4 = "203.0.113.10"
PUBLIC_V6 = "2001:db8::10"
FOREIGN_V6 = "2001:db8:ffff::"


class VerifyTest(unittest.TestCase):
    def setUp(self):
        self.scratch = tempfile.TemporaryDirectory()
        self.records = {}
        root = Path(self.scratch.name)
        self.edge = Edge({"networks": ["10.0.0.0/24"], "ports": [[25565, 25599]]}, state=root,
                         conf_dir=root, certs=root, resolver=lambda name, kind: self.records.get((name, kind), []))
        self.records[("_serverpanel-proxy." + DOMAIN, "TXT")] = [f'"{self.edge.proof(SERVER, DOMAIN)}"']

    def tearDown(self):
        self.scratch.cleanup()

    def verify(self, public_ips):
        return self.edge.verify({"server": SERVER, "domain": DOMAIN, "public_ips": public_ips})

    def test_matching_records_verify(self):
        self.records[(DOMAIN, "A")] = [PUBLIC_V4]
        result = self.verify([PUBLIC_V4])
        self.assertTrue(result["verified"])
        self.assertEqual(result["resolved_ips"], [PUBLIC_V4])
        self.assertEqual(result["unexpected_ips"], [])

    def test_foreign_aaaa_record_is_reported(self):
        self.records[(DOMAIN, "A")] = [PUBLIC_V4]
        self.records[(DOMAIN, "AAAA")] = [FOREIGN_V6]
        result = self.verify([PUBLIC_V4])
        self.assertFalse(result["verified"])
        self.assertFalse(result["address_verified"])
        self.assertTrue(result["ownership_verified"])
        self.assertEqual(result["resolved_ips"], [PUBLIC_V4, FOREIGN_V6])
        self.assertEqual(result["unexpected_ips"], [FOREIGN_V6])

    def test_configured_ipv6_record_verifies(self):
        self.records[(DOMAIN, "A")] = [PUBLIC_V4]
        self.records[(DOMAIN, "AAAA")] = [PUBLIC_V6]
        self.assertTrue(self.verify([PUBLIC_V4, PUBLIC_V6])["verified"])

    def test_missing_address_has_no_unexpected_ips(self):
        result = self.verify([PUBLIC_V4])
        self.assertFalse(result["address_verified"])
        self.assertEqual(result["resolved_ips"], [])
        self.assertEqual(result["unexpected_ips"], [])

    def test_cname_target_is_followed(self):
        self.records[(DOMAIN, "A")] = ["edge.example.test.", PUBLIC_V4]
        self.assertTrue(self.verify([PUBLIC_V4])["verified"])


if __name__ == "__main__":
    unittest.main()
