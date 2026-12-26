#!/usr/local/lib/mailinabox/env/bin/python

# Lists the mail servers and mail apps that could not set up an encrypted connection
# to this box yesterday because they only support SHA-1 or SHA-224 signatures, which
# conf/postfix_smtpd_openssl.cnf turns off. Prints nothing if there were none, so that
# daily_tasks.sh only sends an email when there is something to report.
#
# Usage: management/tls_failures.py [YYYY-MM-DD]

import datetime
import re
import sys

LOG_FILES = ("/var/log/mail.log.1", "/var/log/mail.log")
MAX_HOSTS = 50

LINE = re.compile(r"(\S+) \S+ postfix/(submission/smtpd|smtpd|qmgr)\[(\d+)\]: (.*)")
CLIENT = r"(\S+)\[([^\]\s]+)\]"

def read_log(files=LOG_FILES):
	for fn in files:
		try:
			with open(fn, encoding="utf-8", errors="replace") as f:
				yield from f
		except FileNotFoundError:
			pass

def find_failures(lines, day):
	# Returns a dict that maps (service, IP address) to what is known about that client.
	hosts = {}
	tls_error = {} # smtpd process ID => the client whose TLS handshake just failed
	session = {} # smtpd process ID => the senders seen in the current connection
	queue_ids = {} # queue ID => the client that sent the message

	for line in lines:
		m = LINE.match(line)
		if not m: continue
		date, service, pid, log = m.groups()

		if service == "qmgr":
			# The sender of a message that was accepted from one of the clients.
			m = re.match(r"(\w+): from=<([^>]*)>", log)
			if m and m[1] in queue_ids:
				queue_ids.pop(m[1])["senders"].add(m[2])
			continue

		if log.startswith("connect from "):
			session[pid] = set()
			tls_error.pop(pid, None)
			continue

		m = re.match("SSL_accept error from " + CLIENT, log)
		if m:
			tls_error[pid] = m.groups()
			continue

		if "no shared signature algorithms" in log and pid in tls_error:
			name, ip = tls_error.pop(pid)
			try:
				when = datetime.datetime.fromisoformat(date).astimezone()
			except ValueError:
				continue
			if when.date() != day: continue
			host = hosts.setdefault((service, ip), { "name": name, "count": 0, "first": when,
				"senders": set(), "encrypted": 0, "unencrypted": 0, "refused": False })
			host["count"] += 1
			host["last"] = when
			continue

		# Everything else is only of interest for clients that failed before.

		m = re.match(r"(\w+): client=" + CLIENT, log)
		if m and (service, m[3]) in hosts:
			queue_ids[m[1]] = hosts[service, m[3]]
			continue

		m = re.match(r"NOQUEUE: reject: \w+ from " + CLIENT + r".* from=<([^>]*)>", log)
		if m and (service, m[2]) in hosts:
			session.setdefault(pid, set()).add(m[3])
			continue

		m = re.match("disconnect from " + CLIENT + "(.*)", log)
		if m:
			senders = session.pop(pid, set())
			host = hosts.get((service, m[2]))
			if not host: continue
			# Postfix logs how often each command succeeded, or "succeeded/total" if some failed.
			commands = dict(re.findall(r"(\w+)=(\d+)", m[3]))
			accepted = int(commands.get("data", 0)) + int(commands.get("bdat", 0))
			if int(commands.get("starttls", 0)):
				host["encrypted"] += accepted
			else:
				host["unencrypted"] += accepted
			host["senders"] |= senders
			if senders and not accepted: host["refused"] = True

	return hosts

def format_report(hosts, day):
	if not hosts: return ""

	out = [f"""On {day}, these mail servers or mail apps could not set up an encrypted connection
to your box, because they only offered outdated signatures (SHA-1 or SHA-224).
Your box refuses these on purpose.

A server that can't encrypt may send its mail unencrypted, try again later, or give up.
Its operator needs to update it. Security tests such as internet.nl and internet
scanners cause the same error. If no sender is listed, that is the likely reason.
"""]

	for (service, ip), host in list(hosts.items())[:MAX_HOSTS]:
		out.append(f"{host['name']} [{ip}]")
		times = f"{host['first']:%H:%M}"
		if host["count"] > 1: times += f" to {host['last']:%H:%M}"
		out.append(f"  Failed connections: {host['count']} ({times})")
		if service != "smtpd":
			out.append("  This was a mail app or device on the ports for sending mail (465 or 587).")
		elif host["unencrypted"]:
			out.append(f"  Afterwards it delivered mail without encryption: {host['unencrypted']}")
		elif host["encrypted"]:
			out.append(f"  Afterwards it delivered mail with encryption: {host['encrypted']}")
		elif host["refused"]:
			out.append("  Afterwards it tried to send mail, but none was accepted so far.")
		else:
			out.append("  No mail from it has arrived since. The sender is not known, because the")
			out.append("  connection failed before the server named one.")
		if host["senders"]:
			out.append("  Senders: " + ", ".join(sorted(s or "(bounce message)" for s in host["senders"])[:10]))
		out.append("")

	if len(hosts) > MAX_HOSTS:
		out.append(f"And {len(hosts) - MAX_HOSTS} more.")

	return "\n".join(out)

if __name__ == "__main__":
	if len(sys.argv) > 1:
		day = datetime.date.fromisoformat(sys.argv[1])
	else:
		day = datetime.date.today() - datetime.timedelta(days=1)
	report = format_report(find_failures(read_log(), day), day)
	if report: print(report)
