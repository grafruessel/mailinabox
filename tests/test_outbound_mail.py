#!/usr/bin/env python3
# Tests the outbound mail check in management/status_checks.py against small local servers.
# Needs the management daemon's Python packages: python3 tests/test_outbound_mail.py

import os
import socket
import sys
import threading
import unittest
from types import SimpleNamespace
from unittest import mock

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "../management"))
import status_checks
from status_checks import BufferedOutput, OUTBOUND_MAIL_PROVIDERS, check_outbound_mail, probe_mail_provider, probe_mail_server

ENV = {"PRIMARY_HOSTNAME": "box.example.org"}
DOMAINS = [domain for _, domain in OUTBOUND_MAIL_PROVIDERS]

class ProbeTest(unittest.TestCase):
	def serve(self, greeting):
		# Accepts one connection, sends the greeting and records what the client says.
		server = socket.create_server(("127.0.0.1", 0))
		self.addCleanup(server.close)
		self.received = b""
		def run():
			conn, _ = server.accept()
			with conn:
				if not greeting: return
				conn.sendall(greeting)
				self.received = conn.recv(1000)
				conn.sendall(b"221 bye\r\n")
		thread = threading.Thread(target=run)
		thread.start()
		result = probe_mail_server("127.0.0.1", ENV, 1, port=server.getsockname()[1])
		thread.join()
		return result

	def test_accepts(self):
		self.assertEqual(self.serve(b"220 mx.test ESMTP\r\n"), ("ok", None))
		self.assertEqual(self.received.lower(), b"quit\r\n")

	def test_refuses(self):
		self.assertEqual(self.serve(b"554-mx.test not available\r\n554 IP blocked, id 123\r\n"), ("refused", 554))

	def test_does_not_answer(self):
		with socket.create_server(("127.0.0.1", 0)) as server:
			self.assertEqual(probe_mail_server("127.0.0.1", ENV, 1, port=server.getsockname()[1]), ("no-greeting", None))

	def test_closes_without_greeting(self):
		self.assertEqual(self.serve(b""), ("no-greeting", None))

	def test_unreachable(self):
		with socket.create_server(("127.0.0.1", 0)) as server: port = server.getsockname()[1]
		self.assertEqual(probe_mail_server("127.0.0.1", ENV, 1, port=port), ("unreachable", None))

	def test_second_server_is_tried(self):
		mxs = [SimpleNamespace(preference=p, exchange=f"mx{p}.test.") for p in (30, 10, 20)]
		answers = {"mx10.test": ("unreachable", None), "mx20.test": ("ok", None)}
		with mock.patch.object(status_checks, "query_dns", return_value=mxs), \
			mock.patch.object(status_checks, "probe_mail_server", side_effect=lambda host, env, timeout: answers[host]):
			self.assertEqual(probe_mail_provider("x.test", ENV, 1), ("ok", None))
			answers["mx20.test"] = ("refused", 554)
			self.assertEqual(probe_mail_provider("x.test", ENV, 1), ("refused", 554))

	def test_no_dns(self):
		with mock.patch.object(status_checks, "query_dns", return_value="[timeout]"):
			self.assertEqual(probe_mail_provider("x.test", ENV, 1), ("no-dns", None))

class ReportTest(unittest.TestCase):
	def report(self, rounds, nightly=True):
		# Each round gives the providers that don't answer with "ok".
		calls = []
		def probe(domain, _env, _timeout):
			calls.append(domain)
			return rounds[calls.count(domain) - 1].get(domain, ("ok", None))
		output = BufferedOutput()
		with mock.patch.object(status_checks, "probe_mail_provider", side_effect=probe), \
			mock.patch.object(status_checks.time, "sleep") as sleep:
			check_outbound_mail(nightly, ENV, output)
		self.calls, self.slept = calls, sleep.called
		return [line[0] for line in output.buf], " ".join(line[1][0] for line in output.buf)

	def test_all_fine(self):
		kinds, _ = self.report([{}])
		self.assertEqual(kinds, ["print_ok"] * 6)
		self.assertFalse(self.slept)

	def test_short_outage_is_ignored_at_night(self):
		outage = {"gmx.net": ("unreachable", None)}
		self.assertEqual(self.report([outage, {}])[0], ["print_ok"] * 6)
		self.assertEqual(len(self.calls), 6)
		self.assertIn("print_warning", self.report([outage], nightly=False)[0])
		self.assertFalse(self.slept)

	def test_one_provider_refuses(self):
		kinds, text = self.report([{"t-online.de": ("refused", 554)}] * 2)
		self.assertEqual(kinds.count("print_error"), 1)
		self.assertIn("T-Online's mail server refuses connections from this box (code 554)", text)
		self.assertIn("is not blocked", text)

	def test_blocked_only_if_all_unreachable(self):
		down = {d: ("unreachable", None) for d in DOMAINS}
		kinds, text = self.report([down] * 2)
		self.assertEqual(kinds, ["print_error"])
		self.assertIn("seems to be blocked", text)
		down["web.de"] = ("ok", None)
		self.assertNotIn("seems to be blocked", self.report([down] * 2)[1])

	def test_dns_failure_is_not_a_block(self):
		kinds, text = self.report([{d: ("no-dns", None) for d in DOMAINS}] * 2)
		self.assertEqual(kinds, ["print_warning"] * 5)
		self.assertNotIn("blocked", text)

if __name__ == "__main__":
	unittest.main()
