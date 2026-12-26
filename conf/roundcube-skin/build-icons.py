#!/usr/bin/env python3
# Build the icon fonts of the Departures skin from Phosphor Icons.
# Only needed after changing the list below:
#   npm pack @phosphor-icons/web@2.1.2 && tar xf phosphor-icons-web-2.1.2.tgz
#   ./build-icons.py package /path/to/roundcubemail
# Needs Python with fonttools and brotli. The results are committed.
#
# Elastic asks for its icons by Font Awesome's character codes. These fonts have
# Phosphor's drawings at the same codes, so Elastic's and the plugins'
# stylesheets work as they are. An icon missing here still comes from Elastic.
import json
import re
import sys
from pathlib import Path

from fontTools.misc.transform import Transform
from fontTools.pens.transformPen import TransformPen
from fontTools.pens.ttGlyphPen import TTGlyphPen
from fontTools.fontBuilder import FontBuilder
from fontTools.ttLib import TTFont

# Font Awesome name: Phosphor name. A * draws the solid style filled.
ICONS = """
address-book: address-book
address-card: identification-card
align-justify: text-align-justify
angle-double-down: caret-double-down
angle-double-left: caret-double-left
angle-double-right: caret-double-right
angle-double-up: caret-double-up
angle-down: caret-down
angle-left: caret-left
angle-right: caret-right
angle-up: caret-up
archive: archive
arrow-left: arrow-left
arrow-right: arrow-right
asterisk: asterisk
bars: list
bell: bell
calendar: calendar-blank
calendar-alt: calendar-dots
caret-down: caret-down*
check: check
check-circle: check-circle
check-square: check-square*
chevron-left: caret-left
chevron-right: caret-right
circle: circle*
circle-notch: circle-notch
clock: clock
cog: gear-six
comment: chat-teardrop-text
comments: chats
compress-arrows-alt: arrows-in
copy: copy
desktop: monitor
download: download-simple
edit: note-pencil
ellipsis-h: dots-three-outline*
ellipsis-v: dots-three-outline-vertical*
envelope: envelope-simple
envelope-open: envelope-simple-open
eraser: eraser
exclamation-circle: warning-circle
exclamation-triangle: warning
external-link-square-alt: arrow-square-out
eye: eye
file: file
file-alt: file-text
file-archive: file-zip
file-audio: file-audio
file-code: file-code
file-excel: file-xls
file-image: file-image
file-pdf: file-pdf
file-powerpoint: file-ppt
file-video: file-video
file-word: file-doc
filter: funnel
fire-alt: fire-simple
flag: flag*
folder: folder-simple
folder-open: folder-open
globe: globe
hdd: hard-drives
home: house
id-card: identification-badge
id-card-alt: identification-card
image: image
inbox: tray
info-circle: info
key: key
life-ring: lifebuoy
lightbulb: lightbulb
link: link
lock: lock-simple
moon: moon
mouse-pointer: cursor
paper-plane: paper-plane-tilt
paperclip: paperclip
pen: pen
pencil-alt: pencil-simple
plus: plus
plus-square: plus-square
power-off: sign-out
print: printer
qrcode: qr-code
question: question
question-circle: question
redo: arrow-clockwise
redo-alt: arrow-clockwise
reply: arrow-bend-up-left
reply-all: arrow-bend-double-up-left
rss-square: rss
save: floppy-disk
search: magnifying-glass
search-minus: magnifying-glass-minus
search-plus: magnifying-glass-plus
server: database
share: arrow-bend-up-right
share-alt: share-network
share-square: share
shield-alt: shield-check
sign-in-alt: sign-in
signature: signature
sliders-h: sliders-horizontal
spell-check: text-aa
sticky-note: note
sun: sun
sync: arrows-clockwise
tag: tag
tasks: list-checks
times: x
trash-alt: trash
undo: arrow-counter-clockwise
unlock: lock-simple-open
upload: upload-simple
user: user
user-cog: user-gear
user-edit: user-gear
user-friends: users
user-lock: user-focus
user-minus: user-minus
user-plus: user-plus
user-times: user-minus
users: users
window-close: x-square
"""

phosphor, roundcube = Path(sys.argv[1]), Path(sys.argv[2])
here = Path(__file__).resolve().parent
elastic = roundcube / "skins/elastic"

fa_codes = {
	name: int(code, 16)
	for name, code in re.findall(
		r'@fa-var-([a-z0-9-]+):\s*"\\([0-9a-f]+)"', (elastic / "styles/fontawesome.less").read_text()
	)
}
ph_codes = {}
for icon in json.loads((phosphor / "src/regular/selection.json").read_text())["icons"]:
	for name in icon["properties"]["name"].split(","):
		ph_codes[name.strip()] = icon["properties"]["code"]

sources = {w: TTFont(phosphor / f"src/{w}/Phosphor{s}.ttf") for w, s in (("bold", "-Bold"), ("fill", "-Fill"))}
metrics = TTFont(elastic / "fonts/fa-solid-900.woff2")
EM = 1024
# Phosphor leaves more room around its drawings than Font Awesome.
SCALE = 1.14


def build(name, style):
	"""name: ending of the file name. style: function from the "drawn filled" mark to the Phosphor weight."""
	order, cmap, glyphs, widths = [".notdef"], {}, {".notdef": TTGlyphPen(None).glyph()}, {".notdef": (EM, 0)}
	for line in ICONS.split("\n"):
		if not line:
			continue
		fa, ph = line.split(": ")
		font = sources[style(ph.endswith("*"))]
		glyph_set = font.getGlyphSet()
		source = font.getBestCmap()[ph_codes[ph.rstrip("*")]]
		k = EM / font["head"].unitsPerEm * SCALE
		# Phosphor's square goes from descent to ascent; Font Awesome centres at 3/8 em.
		middle = (font["hhea"].ascent + font["hhea"].descent) / 2
		pen = TTGlyphPen(None)
		glyph_set[source].draw(
			TransformPen(pen, Transform(k, 0, 0, k, EM / 2 - glyph_set[source].width / 2 * k, EM * 0.375 - middle * k))
		)
		order.append(fa)
		cmap[fa_codes[fa]] = fa
		glyphs[fa] = pen.glyph()
		widths[fa] = (EM, 0)
	fb = FontBuilder(EM, isTTF=True)
	fb.setupGlyphOrder(order)
	fb.setupCharacterMap(cmap)
	fb.setupGlyf(glyphs)
	fb.setupHorizontalMetrics({n: (EM, fb.font["glyf"][n].xMin if hasattr(fb.font["glyf"][n], "xMin") else 0) for n in order})
	u = EM / metrics["head"].unitsPerEm
	asc, desc = round(metrics["hhea"].ascent * u), round(metrics["hhea"].descent * u)
	fb.setupHorizontalHeader(ascent=asc, descent=desc)
	fb.setupNameTable({"familyName": "Departures Icons", "styleName": name, "copyright": "Phosphor Icons, MIT License"})
	fb.setupOS2(sTypoAscender=asc, sTypoDescender=desc, usWinAscent=asc, usWinDescent=-desc)
	fb.setupPost()
	fb.font.flavor = "woff2"
	fb.save(here / f"departures/fonts/icons-{name}.woff2")
	return cmap


build("regular", lambda star: "bold")
build("solid", lambda star: "fill" if star else "bold")
cmap = build("filled", lambda star: "fill")
codes = ", ".join(f"U+{c:X}" for c in sorted(cmap))
(here / "src/_icons.less").write_text(f"// Written by build-icons.py\n@nb-icon-codes: ~\"{codes}\";\n")
