Roundcube skin "Departures"
===========================

A skin in the look of nikolai.blog: a dark departure board, split-flap tiles,
yellow highlights, Barlow and Barlow Condensed. It has a light and a dark mode.

It extends Roundcube's standard skin "Elastic" by Aleksander Machniak and the
Roundcube team. All templates except the login page and the page layout are
read from the installed Elastic, and so are all scripts except `timetable.js`.

Each row of the mail list has a tile with the sender's first letter, yellow while the
message is unread, and the first words of the message. The words come from the plugin
`../message_preview`, which asks Dovecot for them. Without it the list works, but has no
such text. On screens from 1025 pixels wide the list is full width. Opening a message
moves it to the side; the back arrow or Escape brings it back. `timetable.js` and
`../src/_timetable.less` do this.

The icons are Phosphor Icons, placed at the character codes that Elastic uses for
Font Awesome, so no other stylesheet has to change. `../build-icons.py` has the list
and builds `fonts/icons-*.woff2` and `../src/_icons.less` from it.

License
-------

Like Elastic, the skin is under the Creative Commons Attribution-ShareAlike
License, http://creativecommons.org/licenses/by-sa/3.0/. The Barlow fonts by
Jeremy Tribby are under the SIL Open Font License, see `fonts/OFL.txt`.
Phosphor Icons are under the MIT License, see `fonts/PHOSPHOR.txt`.
