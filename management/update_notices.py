#!/usr/local/lib/mailinabox/env/bin/python

# Lists new versions of the programs that Ubuntu doesn't update, because setup installs
# them from their own projects: Roundcube, its CardDAV plugin and Nextcloud.
#
# Prints nothing if there is nothing new to say, so that daily_tasks.sh only sends an
# email when needed: on the day a new version is first seen, and again every Monday
# until an update within the installed series (such as 1.7) is installed. A later series
# is announced once.
#
# It asks api.github.com for the published releases. Nothing about this box is sent.
#
# Usage: management/update_notices.py [--all]
#   --all  shows every available update now and doesn't change what is remembered.

import datetime
import json
import os
import re
import sys
import urllib.request

STATE_FILE = "/var/lib/mailinabox/update_notices.json"
LIB = "/usr/local/lib"

# name, GitHub repository, file with the installed version, pattern of the version in it,
# number of leading parts that make up a series
PROGRAMS = [
	("Roundcube", "roundcube/roundcubemail", LIB + "/roundcubemail/program/include/iniset.php",
		r"RCMAIL_VERSION',\s*'(\d+(?:\.\d+)+)'", 2),
	("Roundcube CardDAV plugin", "mstilkerich/rcmcarddav", LIB + "/roundcubemail/plugins/carddav/carddav.php",
		r"PLUGIN_VERSION\s*=\s*'v?(\d+(?:\.\d+)+)'", 1),
	("Nextcloud", "nextcloud/server", LIB + "/owncloud/version.php",
		r"OC_VersionString\s*=\s*'(\d+(?:\.\d+)+)'", 1),
]

# Report failed checks only after this many days, because a single failure is harmless.
MAX_FAILED_DAYS = 7

def parse(version):
	return tuple(int(part) for part in version.split("."))

def installed_version(path, pattern):
	with open(path, encoding="utf-8", errors="replace") as f:
		m = re.search(pattern, f.read())
	if not m: raise ValueError(f"no version found in {path}")
	return m[1]

def released_versions(repository):
	request = urllib.request.Request(
		f"https://api.github.com/repos/{repository}/releases?per_page=100",
		headers={ "Accept": "application/vnd.github+json", "User-Agent": "update-check" })
	with urllib.request.urlopen(request, timeout=30) as response:
		releases = json.load(response)
	versions = []
	for release in releases:
		# Skip betas and release candidates, also those that aren't marked as such.
		m = re.fullmatch(r"v?(\d+(?:\.\d+)+)", release["tag_name"])
		if m and not release["prerelease"] and not release["draft"]:
			versions.append(m[1])
	if not versions: raise ValueError(f"no releases found for {repository}")
	return versions

def find_updates(installed, released, series_parts):
	# Returns the newest version in the installed series and the newest one in a later
	# series, or None where there is nothing newer than the installed version.
	current = parse(installed)
	series = current[:series_parts]
	newer = sorted((v for v in released if parse(v) > current), key=parse)
	same = [v for v in newer if parse(v)[:series_parts] == series]
	later = [v for v in newer if parse(v)[:series_parts] > series]
	return (same[-1] if same else None, later[-1] if later else None)

def check(programs, state, today, show_all=False):
	# Returns the report and updates state, which maps each program to what was reported.
	updates = []
	problems = []
	due = show_all

	for name, repository, path, pattern, series_parts in programs:
		known = state.setdefault(name, {})
		try:
			installed = installed_version(path, pattern)
			same, later = find_updates(installed, released_versions(repository), series_parts)
		except Exception as e: # one broken check must not hide the others
			since = datetime.date.fromisoformat(known.setdefault("failing_since", today.isoformat()))
			days = (today - since).days
			if show_all or (days >= MAX_FAILED_DAYS and days % MAX_FAILED_DAYS == 0):
				problems.append(f"{name}: {e}")
				due = True
			continue
		known.pop("failing_since", None)

		if same and (same != known.get("same") or today.weekday() == 0): due = True
		# Later versions of a series that was already announced aren't news.
		announced = known.get("later")
		if later and (not announced or parse(later)[:series_parts] > parse(announced)[:series_parts]): due = True
		known["same"], known["later"] = same, later

		if same or later:
			lines = [f"{name}: {installed} is installed"]
			if same: lines.append(f"  Update: {same}")
			if later: lines.append(f"  New series: {later} (not urgent while the installed series gets updates)")
			lines.append(f"  Changes: https://github.com/{repository}/releases")
			updates.append("\n".join(lines))

	if not due: return ""
	out = []
	if updates:
		out.append("""New versions are available for programs that don't update automatically. These updates
often fix security problems. To install them, the version has to be raised in the
Mail-in-a-Box fork first. Then update the fork on this box and run setup again.""")
		out += updates
	if problems:
		out.append("The check for new versions doesn't work for:\n" + "\n".join("  " + p for p in problems))
	return "\n\n".join(out)

def load_state():
	try:
		with open(STATE_FILE, encoding="utf-8") as f:
			state = json.load(f)
		return state if isinstance(state, dict) else {}
	except (FileNotFoundError, ValueError):
		return {}

def save_state(state):
	with open(STATE_FILE + ".new", "w", encoding="utf-8") as f:
		json.dump(state, f, indent=1)
	os.replace(STATE_FILE + ".new", STATE_FILE)

if __name__ == "__main__":
	show_all = "--all" in sys.argv[1:]
	state = load_state()
	report = check(PROGRAMS, state, datetime.date.today(), show_all)
	if report: print(report)
	if not show_all: save_state(state)
