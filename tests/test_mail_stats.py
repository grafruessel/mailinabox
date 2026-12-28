#!/usr/bin/env python3
# Tests management/mail_stats.py with log lines from Ubuntu 26.04 (Postfix 3.10, Dovecot 2.4,
# OpenDMARC). Needs no mail server: python3 tests/test_mail_stats.py

import datetime
import os
import sys
import tempfile
import unittest
from collections import Counter

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "../management"))
import mail_stats

def at(day, lines):
	# The first word of a line is the program. Dovecot writes to the log itself, in another format.
	for line in lines.strip().splitlines():
		if line.strip().startswith("lmtp("): yield f"Dec {day} 12:00:00 {line.strip()}\n"
		else: yield f"2026-12-{day}T12:00:00.000000+00:00 box {line.strip()}\n"

def received(queue_id, sender, from_domain, folder="INBOX", tls="starttls=1 "):
	return f"""
		postfix/smtpd[1]: {queue_id}: client=mx.test[203.0.113.5]
		opendmarc[2]: {queue_id}: SPF(mailfrom): other.test pass
		opendmarc[2]: {queue_id}: {from_domain} pass
		postfix/qmgr[3]: {queue_id}: from=<{sender}>, size=436, nrcpt=1 (queue active)
		postfix/smtpd[1]: disconnect from mx.test[203.0.113.5] ehlo=2 {tls}mail=1 rcpt=1 data=1 quit=1 commands=7
		lmtp(me@example.org)<7><s{queue_id}>: Info: sieve: msgid=<1@x>: fileinto action: stored mail into mailbox '{folder}'
		postfix/lmtp[4]: {queue_id}: to=<me@example.org>, relay=127.0.0.1[127.0.0.1]:10025, delay=0.1, delays=0/0/0/0.1, dsn=2.0.0, status=sent (250 2.0.0 <me@example.org> s{queue_id} Saved)
		postfix/qmgr[3]: {queue_id}: removed
	"""

class MailStatsTest(unittest.TestCase):
	def scan(self, lines, day=20):
		return mail_stats.scan(at(day, lines))[datetime.date(2026, 12, day)]

	def test_received(self):
		day = self.scan(received("A1", "alice@friends.test", "friends.test") + received("A2", "bounces+123@mailer.test", "shop.test")
			+ received("A3", "x@spam.test", "spam.test", folder="Spam", tls=""))
		self.assertEqual(day.totals, Counter(received=3, spam=1, incoming=3, encrypted=2))
		self.assertEqual(day.senders, { "alice@friends.test": 1, "shop.test": 1 })
		self.assertEqual(day.mailboxes, { "me@example.org": { "received": 3 } })

	def test_sent(self):
		smtp = "relay=mx.test[198.51.100.1]:25, delay=1, delays=0/0/0/1"
		day = self.scan(f"""
			postfix/submission/smtpd[1]: B1: client=localhost[127.0.0.1], sasl_method=PLAIN, sasl_username=me@example.org
			postfix/qmgr[3]: B1: from=<me@example.org>, size=440, nrcpt=3 (queue active)
			postfix/smtp[5]: B1: to=<a@ok.test>, {smtp}, dsn=2.0.0, status=sent (250 2.0.0 Ok)
			postfix/smtp[5]: B1: to=<b@ok.test>, {smtp}, dsn=4.3.0, status=deferred (try later)
			postfix/smtp[5]: B1: to=<c@ok.test>, {smtp}, dsn=5.1.1, status=bounced (User unknown)
			postfix/smtp[5]: B1: to=<b@ok.test>, {smtp}, dsn=2.0.0, status=sent (250 2.0.0 Ok)
			postfix/qmgr[3]: B1: removed
			postfix/submission/smtpd[1]: B2: client=localhost[127.0.0.1], sasl_method=PLAIN, sasl_username=me@example.org
			postfix/smtp[5]: B2: to=<d@slow.test>, relay=none, delay=0.02, delays=0/0/0/0, dsn=4.4.1, status=deferred (Connection refused)
			postfix/qmgr[3]: B2: from=<me@example.org>, status=expired, returned to sender
		""")
		self.assertEqual(day.totals, Counter(sent=2, delivered=2, failed=2))
		self.assertEqual(day.recipients, { "a@ok.test": 1, "b@ok.test": 1, "c@ok.test": 1, "d@slow.test": 1 })
		self.assertEqual([f["recipient"] for f in day.failures], ["c@ok.test", "d@slow.test"])

	def test_blocked(self):
		day = self.scan("""
			postfix/smtpd[1]: NOQUEUE: reject: RCPT from x[1.2.3.4]: 554 5.7.1 Service unavailable; Client host [1.2.3.4] blocked using zen.spamhaus.org; from=<a@b> to=<c@d>
			postfix/smtpd[1]: NOQUEUE: reject: RCPT from x[1.2.3.4]: 550 5.1.1 <n@example.org>: Recipient address rejected: User unknown in virtual mailbox table; from=<a@b>
			postfix/smtpd[1]: NOQUEUE: reject: RCPT from x[1.2.3.4]: 450 4.2.0 <me@example.org>: Recipient address rejected: Greylisted; from=<a@b>
			postfix/cleanup[1]: C1: milter-reject: END-OF-MESSAGE from x[1.2.3.4]: 5.7.1 rejected by DMARC policy for b; from=<a@b>
		""")
		self.assertEqual(day.totals, Counter(blocked=3))
		self.assertEqual(sorted(day.reasons), ["Failed the sender's DMARC policy", "Sender on the Spamhaus blocklist", "Unknown recipient"])

	def test_saved_totals(self):
		today = datetime.date(2026, 12, 21)
		days = mail_stats.scan([*at(20, received("A1", "a@b.test", "b.test")), *at(21, received("A2", "a@b.test", "b.test"))])
		with tempfile.TemporaryDirectory() as root:
			os.mkdir(root + "/mail")
			env = { "STORAGE_ROOT": root }
			mail_stats.save_totals(env, days, today)
			# The log has lost that day, but the saved numbers stay.
			mail_stats.save_totals(env, { datetime.date(2026, 12, 20): mail_stats.Day() }, today)
			saved = mail_stats.load_saved_totals(env)
		self.assertEqual(list(saved), [datetime.date(2026, 12, 20)])
		report = mail_stats.make_report({}, saved, today)
		self.assertEqual(report["week"]["totals"]["received"], 1)
		self.assertIsNone(report["week"]["previous"])
		self.assertEqual([m["received"] for m in report["year"]["series"]][-1], 1)

	def test_periods(self):
		saved = { datetime.date(2027, 1, 1) - datetime.timedelta(days=i): Counter(received=1) for i in range(1, 400) }
		report = mail_stats.make_report({}, saved, datetime.date(2027, 1, 1))
		self.assertEqual(report["week"]["previous"]["received"], 7)
		self.assertEqual((report["month"]["from"], report["month"]["to"]), ("2026-12-04", "2026-12-31"))
		# The current month has just begun, so that it has no days yet.
		self.assertEqual((report["year"]["from"], report["year"]["series"][-1]["known"]), ("2026-02-01", False))
		self.assertEqual(report["year"]["totals"]["received"], 334)

if __name__ == "__main__":
	unittest.main()
