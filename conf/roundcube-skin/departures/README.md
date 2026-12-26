Roundcube skin "Departures"
===========================

A skin in the look of nikolai.blog: a dark departure board, split-flap tiles,
yellow highlights, Barlow and Barlow Condensed. It has a light and a dark mode.

It extends Roundcube's standard skin "Elastic" by Aleksander Machniak and the
Roundcube team. All templates except the login page and the page layout are
read from the installed Elastic, and so are all scripts except `timetable.js`.

On screens from 1025 pixels wide the mail list is a full-width timetable. Opening
a message moves the list to the side; the back arrow or Escape brings it back.
`timetable.js` and `../src/_timetable.less` do this. For the usual layout with the
message always beside the list, remove both, with the line that loads each, and
build again.

`styles/*.min.css` and `templates/includes/layout.html` are generated from
Elastic. Don't edit them: change `../src` and run `../build.sh`. Run it as well
when the Roundcube version changes.

The icons are Phosphor Icons, placed at the character codes that Elastic uses for
Font Awesome, so no other stylesheet has to change. `../build-icons.py` has the list
and builds `fonts/icons-*.woff2` and `../src/_icons.less` from it.

License
-------

Like Elastic, the skin is under the Creative Commons Attribution-ShareAlike
License, http://creativecommons.org/licenses/by-sa/3.0/. The Barlow fonts by
Jeremy Tribby are under the SIL Open Font License, see `fonts/OFL.txt`.
Phosphor Icons are under the MIT License, see `fonts/PHOSPHOR.txt`.
