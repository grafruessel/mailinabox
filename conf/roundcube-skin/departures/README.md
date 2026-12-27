Roundcube skin "Departures"
===========================

A skin in the look of nikolai.blog: a dark departure board, split-flap tiles,
yellow highlights, Barlow and Barlow Condensed. It has a light and a dark mode.

It extends Roundcube's standard skin "Elastic" by Aleksander Machniak and the
Roundcube team. All templates except the login page and the page layout are
read from the installed Elastic, and so are all scripts except `timetable.js`,
`phone.js` and `darkmail.js`.

The main menu is a bar across the top, with the settings as an icon on the right. In the mail list and the contacts on wide
screens it also holds the search. Phones have the sections at the bottom, and an open
message has its main actions there (`phone.js` and `../src/_phone.less`). On the compose page the button for
formatted text is there too, because Elastic's bar above the text would cover its first
line. Every view has the site's icon at the top left, which opens the inbox. The arrow that opens a conversation is
at the right of its row, so that the tiles can start at the edge.

In dark mode, formatted messages with only black text on white are shown on the dark
background (`darkmail.js`), also in the editor. Messages with other colours stay on white.

Each row of the mail list has a tile with the sender's picture or first letter, yellow
while the message is unread, and the first words of the message. The words come from the plugin
`../message_preview`, which asks Dovecot for them. Without it the list works, but has no
such text. On screens from 1025 pixels wide the list is full width. Opening a message
moves it to the side; the back arrow or Escape brings it back. `timetable.js` and
`../src/_timetable.less` do this.

The pictures come from the plugin `../sender_pictures`: the photo from the user's address
books, else the logo that the sender's domain publishes for mail (BIMI) or its website's
icon. The server fetches logos and keeps them for 30 days, so the browser contacts no
sender. It looks only for the registered domain, only if the message passed DMARC here,
and not in the spam folder. A logo doesn't prove that a sender is honest: anyone can put
any logo on a domain of their own.

The contacts have the same list, with name, company, address and phone number. The plugin
`../contact_list` sends what Roundcube's own list lacks, including photos, but only photos that
are stored in the contact. It also hides Roundcube's "Personal Addresses" while they are empty
and there is another address book to write to, and lists the address books that users added
themselves first, so that new contacts go there.

The icons are Phosphor Icons, placed at the character codes that Elastic uses for
Font Awesome, so no other stylesheet has to change. `../build-icons.py` has the list
and builds `fonts/icons-*.woff2` and `../src/_icons.less` from it.

License
-------

Like Elastic, the skin is under the Creative Commons Attribution-ShareAlike
License, http://creativecommons.org/licenses/by-sa/3.0/. The Barlow fonts by
Jeremy Tribby are under the SIL Open Font License, see `fonts/OFL.txt`.
Phosphor Icons are under the MIT License, see `fonts/PHOSPHOR.txt`.
