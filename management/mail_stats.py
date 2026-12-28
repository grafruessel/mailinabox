#!/usr/local/lib/mailinabox/env/bin/python

# Counts the box's mail per day for the control panel's start page, from the mail log.
#
# Ubuntu deletes the mail log after about four weeks. So that months can be compared,
# daily_tasks.sh saves each day's totals (only numbers, no addresses) every night in
# STORAGE_ROOT/mail/statistics.json.
#
# Usage: management/mail_stats.py          prints the statistics as JSON
#        management/mail_stats.py --save   saves the totals of the days before today

import datetime
import glob
import gzip
import json
import os
import re
import sys
import time
from collections import Counter

LOG_FILES = "/var/log/mail.log*"

# What is counted for each day.
TOTALS = (
	"received",  # messages put into mailboxes, once per mailbox, spam included
	"spam",      # ... of these, the ones that went to the Spam folder
	"sent",      # messages that users sent
	"delivered", # recipients of these messages whose mail server accepted the message
	"failed",    # recipients for whom delivery failed for good
	"blocked",   # attempts to deliver mail that the box refused
	"incoming",  # messages accepted from other mail servers
	"encrypted", # ... of these, the ones that came over an encrypted connection
)

TOP = 8

LINE = re.compile(r"(\d{4}-\d\d-\d\dT\S+) \S+ (postfix/(?:submission/)?\w+|opendmarc)\[\d+\]: (.*)")
SPAM = re.compile(r"\w+ +\d+ [\d:]+ lmtp\([^)]*\)<\d+><([^>]+)>: .* stored mail into mailbox 'Spam'")
ACCEPTED = re.compile(r"(\w+): client=\S+\](?::\d+)?(?:.*, sasl_username=([^,\s]+))?")
REJECTED = re.compile(r"\w+: (?:milter-)?reject: (\S+) from \S+: (\d)(?:\d\d|\.\d) ?(.*)")
DISCONNECT = re.compile(r"disconnect from \S*\[([^\]]+)\](.*)")
DELIVERY = re.compile(r"(\w+): to=<([^>]*)>, (?:orig_to=<([^>]*)>, )?relay=.*?, status=(\w+) \((.*)\)$")
# With an ID like this in it, the sender's address is made up for one message, as in newsletters.
MACHINE_MADE = re.compile(r"[=+]|\d{5}|^(bounce|return|msprvs|prvs)|.{31}", re.IGNORECASE)

class Day:
	def __init__(self):
		self.totals = Counter()
		self.senders = Counter()
		self.recipients = Counter()
		self.reasons = Counter()
		self.mailboxes = {} # mailbox => Counter of "received" and "sent"
		self.failures = [] # what could not be delivered

	def count_mailbox(self, email, what):
		self.mailboxes.setdefault(email.lower(), Counter())[what] += 1

def read_log(pattern=LOG_FILES):
	# Oldest first: mail.log.4.gz, ..., mail.log.1, mail.log.
	def age(fn):
		m = re.search(r"\.log\.(\d+)(\.gz)?$", fn)
		return int(m[1]) if m else 0
	files = [fn for fn in glob.glob(pattern) if re.search(r"\.log(\.\d+(\.gz)?)?$", fn)]
	for fn in sorted(files, key=age, reverse=True):
		try:
			with (gzip.open if fn.endswith(".gz") else open)(fn, "rt", encoding="utf-8", errors="replace") as f:
				yield from f
		except FileNotFoundError:
			pass # rotated just now

def block_reason(message):
	message = message.lower()
	if "spamhaus" in message: return "Sender on the Spamhaus blocklist"
	if "relay access denied" in message: return "Tried to misuse the box as a relay"
	if "user unknown" in message or "undeliverable address" in message: return "Unknown recipient"
	if "sender address rejected" in message: return "Invalid or forged sender address"
	if "quota" in message or "mailbox is full" in message: return "Mailbox full"
	return "Other reasons"

def sender_name(address, from_domain):
	# The name to list a sender under. The log has the address that error messages go to,
	# which mailing services make up. In that case, use the domain of the visible sender,
	# which OpenDMARC logs.
	local, _, domain = address.lower().rpartition("@")
	from_domain = (from_domain or domain).lower()
	if domain != from_domain or MACHINE_MADE.search(local):
		return from_domain
	return address.lower()

def scan(lines):
	# Returns a dict that maps each date in the log to a Day.
	days = {}
	queue = {} # queue ID => what is known about the message
	spam = set() # Dovecot's session IDs of the deliveries to a Spam folder
	deliveries = [] # to mailboxes, looked at when all of the spam is known

	for line in lines:
		m = LINE.match(line)
		if not m:
			m = SPAM.match(line)
			if m: spam.add(m[1])
			continue
		date, service, log = m.groups()
		service = service.removeprefix("postfix/")
		if service not in {"smtpd", "submission/smtpd", "qmgr", "smtp", "lmtp", "cleanup", "opendmarc"}:
			continue

		try:
			when = datetime.datetime.fromisoformat(date).astimezone()
		except ValueError:
			continue
		if when.date() not in days: days[when.date()] = Day()
		day = days[when.date()]

		if service in {"smtpd", "submission/smtpd"}:
			m = ACCEPTED.match(log)
			if m:
				queue_id, user = m.groups()
				# Queue IDs are used again after a while, so forget the older message.
				queue[queue_id] = { "user": user, "outcome": {} }
				if user:
					day.totals["sent"] += 1
					day.count_mailbox(user, "sent")
				continue

		if service in {"smtpd", "cleanup"}:
			m = REJECTED.match(log)
			if m:
				# A temporary error (4xx) is mostly greylisting: real servers try again.
				if m[2] == "5":
					day.totals["blocked"] += 1
					day.reasons["Failed the sender's DMARC policy" if "milter-reject" in log else block_reason(m[3])] += 1
				continue

		if service == "smtpd":
			m = DISCONNECT.match(log)
			if m and m[1] not in {"127.0.0.1", "::1"}:
				# Postfix logs how often each command succeeded, or "succeeded/total" if some failed.
				commands = { name: int(count) for name, count in re.findall(r"(\w+)=(\d+)", m[2]) }
				accepted = commands.get("data", 0) + commands.get("bdat", 0)
				day.totals["incoming"] += accepted
				if commands.get("starttls"): day.totals["encrypted"] += accepted

		elif service == "opendmarc":
			m = re.match(r"(\w+): (\S+) (?:pass|fail|none|policy|temperror|permerror)\b", log)
			if m and m[1] in queue:
				queue[m[1]]["from_domain"] = m[2]

		elif service == "qmgr":
			m = re.match(r"(\w+): from=<([^>]*)>, (.*)", log)
			if m and "status=" not in m[3]:
				queue.setdefault(m[1], { "user": None, "outcome": {} })["sender"] = m[2]
			elif m and "expired" in m[3]:
				message = queue.get(m[1])
				if message and message["user"]:
					for recipient, (outcome, reason) in message["outcome"].items():
						if outcome == "deferred": count_failure(day, when, recipient, "Gave up after several days: " + reason)
			elif log.endswith(": removed"):
				queue.pop(log.split(":")[0], None)

		elif service in {"smtp", "lmtp"}:
			m = DELIVERY.match(log)
			if not m: continue
			queue_id, recipient, original, status, reason = m.groups()
			message = queue.get(queue_id, { "user": None, "outcome": {} })

			if service == "lmtp" and status == "sent":
				m = re.search(r"> (\S+) Saved$", reason)
				deliveries.append((day, recipient, m and m[1], message.get("sender"), message.get("from_domain")))

			if message["user"]:
				# An alias is one recipient, however many mailboxes it leads to.
				recipient = (original or recipient).lower()
				before = message["outcome"].get(recipient, (None, None))[0]
				message["outcome"][recipient] = (status, reason)
				if before is None: day.recipients[recipient] += 1
				if status == "sent" and before != "sent":
					day.totals["delivered"] += 1
				elif status == "bounced" and before != "bounced":
					count_failure(day, when, recipient, reason)

	for day, mailbox, session, sender, from_domain in deliveries:
		day.totals["received"] += 1
		day.count_mailbox(mailbox, "received")
		if session in spam:
			day.totals["spam"] += 1
		elif sender: # error messages have none
			day.senders[sender_name(sender, from_domain)] += 1

	return days

def count_failure(day, when, recipient, reason):
	day.totals["failed"] += 1
	day.failures.append({ "time": when.isoformat(timespec="minutes"), "recipient": recipient, "reason": reason[:300] })

def saved_totals_file(env):
	return os.path.join(env["STORAGE_ROOT"], "mail/statistics.json")

def load_saved_totals(env):
	try:
		with open(saved_totals_file(env), encoding="utf-8") as f:
			return { datetime.date.fromisoformat(date): Counter(totals) for date, totals in json.load(f).items() }
	except FileNotFoundError:
		return {}

def save_totals(env, days, today):
	# A saved day is never changed, because the log may have lost a part of it since.
	saved = load_saved_totals(env)
	for date, day in days.items():
		if date < today: saved.setdefault(date, day.totals)
	fn = saved_totals_file(env)
	with open(fn + ".new", "w", encoding="utf-8", opener=lambda path, flags: os.open(path, flags, 0o600)) as f:
		json.dump({ date.isoformat(): { k: totals[k] for k in TOTALS } for date, totals in sorted(saved.items()) }, f, indent=1)
	os.replace(fn + ".new", fn)

def add_up(counters):
	total = Counter()
	for c in counters: total.update(c)
	return total

def as_dict(totals):
	return { k: totals[k] for k in TOTALS }

def make_report(days, saved, today):
	# Periods end yesterday, so that they consist of whole days and can be compared.
	totals = { date: day.totals for date, day in days.items() }
	totals.update(saved)
	first = min(totals, default=today)
	one_day = datetime.timedelta(days=1)

	def dates(start, end):
		return [start + one_day * i for i in range((end - start).days + 1)]

	def sum_totals(start, end):
		return as_dict(add_up(totals[d] for d in dates(start, end) if d in totals))

	def days_period(length):
		start, end = today - one_day * length, today - one_day
		period = {
			"from": start.isoformat(), "to": end.isoformat(),
			"totals": sum_totals(start, end),
			"previous": sum_totals(start - one_day * length, start - one_day) if first <= start - one_day * length else None,
			"series": [{ "date": d.isoformat(), **as_dict(totals.get(d, Counter())), "known": d >= first } for d in dates(start, end)],
		}
		in_period = [days[d] for d in dates(start, end) if d in days]
		for name in ("senders", "recipients", "reasons"):
			period[name] = add_up(getattr(day, name) for day in in_period).most_common(TOP)
		mailboxes = {}
		for day in in_period:
			for email, counts in day.mailboxes.items():
				mailboxes.setdefault(email, Counter()).update(counts)
		period["mailboxes"] = { email: { "received": c["received"], "sent": c["sent"] } for email, c in mailboxes.items() }
		period["failures"] = [f for day in in_period for f in day.failures][:-TOP - 1:-1]
		return period

	def year_period():
		# This month and the eleven before it.
		months = [divmod(today.year * 12 + today.month - 1 - i, 12) for i in reversed(range(12))]
		starts = [datetime.date(year, month + 1, 1) for year, month in months]
		end = today - one_day
		series = []
		for start, following in zip(starts, [*starts[1:], today], strict=True):
			last = following - one_day
			series.append({ "date": start.isoformat(), **sum_totals(start, last), "known": last >= first and last >= start })
		return { "from": starts[0].isoformat(), "to": end.isoformat(), "totals": sum_totals(starts[0], end), "previous": None, "series": series }

	return {
		"first": first.isoformat(),
		"today": as_dict(days[today].totals if today in days else Counter()),
		"week": days_period(7),
		"month": days_period(28),
		"year": year_period(),
	}

report_cache = (0, None)

def get_report(env):
	# Reading the log takes a moment on a busy box, so keep the result for five minutes.
	global report_cache
	if time.monotonic() - report_cache[0] > 300 or report_cache[1] is None:
		report = make_report(scan(read_log()), load_saved_totals(env), datetime.datetime.now().astimezone().date())
		report_cache = (time.monotonic(), report)
	return report_cache[1]

if __name__ == "__main__":
	import utils
	env = utils.load_environment()
	if "--save" in sys.argv:
		save_totals(env, scan(read_log()), datetime.datetime.now().astimezone().date())
	else:
		print(json.dumps(get_report(env), indent=2))
