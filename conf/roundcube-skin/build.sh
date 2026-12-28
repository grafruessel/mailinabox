#!/bin/bash
# Build the Departures skin from Elastic's own sources.
# Run it after changing src/ or raising the Roundcube version in setup:
#   ./build.sh /path/to/roundcubemail
# Needs Node.js. The results (departures/styles and the layout template) are
# committed, because the box itself has no Node.js.
set -euo pipefail
cd "$(dirname "$0")"
elastic=$(realpath "${1:?Usage: build.sh /path/to/roundcubemail}")/skins/elastic
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

cp -r "$elastic" "$tmp/elastic"
cp src/*.less "$tmp/elastic/styles/"

for name in styles print embed; do
	npx --yes --package=less@4.6.0 lessc "$tmp/elastic/styles/$name.less" "$tmp/$name.css"
	# Icons and images that the skin doesn't have come from Elastic.
	sed -E -i 's#\.\./(fonts/(fa-|roboto-)|images/)#../../elastic/\1#g' "$tmp/$name.css"
	npx --yes --package=clean-css-cli@5.6.3 cleancss -O1 \
		-o "departures/styles/$name.min.css" "$tmp/$name.css"
done

# Roundcube resolves the stylesheet next to the template that links it, so the
# skin needs its own copy of the layout template. It also loads our scripts and
# names the icon for the phone's home screen.
mkdir -p departures/templates/includes
sed 's#^</head>#\t<link rel="apple-touch-icon" href="/images/apple-touch-icon.png">\n\t<roundcube:if condition="(env:task == '"'mail'"' || env:task == '"'addressbook'"') \&\& !env:framed" />\n\t\t<script src="/timetable.js"></script>\n\t<roundcube:endif />\n\t<roundcube:if condition="!env:framed \&\& env:action != '"'print'"'" />\n\t\t<script src="/phone.js"></script>\n\t<roundcube:endif />\n\t<roundcube:if condition="env:action != '"'print'"'" />\n\t\t<script src="/darkmail.js"></script>\n\t<roundcube:endif />\n</head>#' \
	"$elastic/templates/includes/layout.html" > departures/templates/includes/layout.html
grep -q apple-touch-icon departures/templates/includes/layout.html
grep -q timetable.js departures/templates/includes/layout.html
grep -q phone.js departures/templates/includes/layout.html
grep -q darkmail.js departures/templates/includes/layout.html
