/**
 * Departures skin: the mail list and the list of contacts.
 *
 * Adds a tile with the sender's picture or first letter and the first words of the message to each row, and two
 * buttons to the menu of a row. On wide screens the list takes the whole width
 * until a message is selected. Contacts have the same list, with a photo or letter,
 * company, address and phone number. The layout is in src/_timetable.less.
 */
document.addEventListener('DOMContentLoaded', function () {
    var root = document.documentElement,
        contacts = !!document.getElementById('contacts-table'),
        frame = document.getElementById(contacts ? 'contact-frame' : 'messagecontframe');

    if (!window.rcmail || !frame || !(contacts || document.getElementById('messagelist'))) {
        return;
    }

    var words = /^de/.test(root.lang || rcmail.env.locale || '')
        ? { unread: 'Neu', replied: 'Beantwortet', forwarded: 'Weitergeleitet', archive: 'Archivieren', markread: 'Als gelesen markieren', markunread: 'Als ungelesen markieren' }
        : { unread: 'New', replied: 'Replied', forwarded: 'Forwarded', archive: 'Archive', markread: 'Mark as read', markunread: 'Mark as unread' };

    ['unread', 'replied', 'forwarded'].forEach(function (name) {
        root.style.setProperty('--status-' + name, '"' + words[name] + '"');
    });

    root.classList.add('timetable');

    function span(name, text) {
        var element = document.createElement('span');
        element.className = name;
        element.textContent = text;
        return element;
    }

    // Pictures of senders from the plugin sender_pictures, three at a time, because
    // the server may have to look for one. Without a picture the letter stays.
    var pictures = {}, waiting = [], loading = 0;

    function show_picture(tile, url) {
        var image = document.createElement('img');
        image.alt = '';
        image.src = url;
        tile.replaceChildren(image);
        tile.classList.add('picture');
    }

    function load_pictures() {
        while (loading < 3 && waiting.length) {
            load_picture(waiting.shift());
        }
    }

    function load_picture(url) {
        var image = new Image();

        function done(found) {
            var tiles = pictures[url].tiles;
            pictures[url] = { found: found };
            if (found) {
                tiles.forEach(function (tile) {
                    show_picture(tile, url);
                });
            }
            loading--;
            load_pictures();
        }

        loading++;
        image.onload = function () {
            done(true);
        };
        image.onerror = function () {
            done(false);
        };
        image.src = url;
    }

    function add_picture(tile, url) {
        var picture = pictures[url];

        if (!picture) {
            pictures[url] = { tiles: [tile] };
            waiting.push(url);
            load_pictures();
        } else if (picture.tiles) {
            picture.tiles.push(tile);
        } else if (picture.found) {
            show_picture(tile, url);
        }
    }

    function add_tile(cell, name) {
        var letter = name.match(/[\p{L}\p{N}]/u),
            tile = span('tile', letter ? letter[0].toUpperCase() : '?');

        tile.setAttribute('aria-hidden', 'true');
        cell.prepend(tile);
        return tile;
    }

    // Row contents. Text from messages is only ever set as text, never as HTML.
    rcmail.addEventListener('insertrow', function (e) {
        if (contacts) {
            fill_contact(e.cid);
            return;
        }

        var cell = e.row.obj && e.row.obj.querySelector('td.subject'),
            sender = cell && cell.querySelector('.fromto');

        if (!sender || cell.querySelector('.tile')) {
            return;
        }

        var tile = add_tile(cell, sender.textContent),
            message = rcmail.env.messages[e.uid],
            flags = (message && message.flags) || {};

        if (flags.picture) {
            add_picture(tile, flags.picture);
        }
        cell.append(span('preview', flags.preview || ''));
    });

    // Contacts: Roundcube sends name and address. The plugin contact_list has the rest,
    // which is asked for once for all new rows.
    var new_contacts = [], contacts_timer;

    function contact_cell(cid) {
        var row = rcmail.contact_list.rows[cid];
        return row && row.obj.querySelector('td.name');
    }

    function fill_contact(cid) {
        var cell = contact_cell(cid),
            data = rcmail.contact_list.data[cid] || {};

        if (!cell || cell.querySelector('.tile')) {
            return;
        }

        var name = span('name', cell.textContent);
        cell.replaceChildren(name, span('company', ''), span('email', ''), span('phone', ''));
        add_tile(cell, name.textContent);
        show_contact(cell, { email: data.email });

        if (data._type !== 'group') {
            new_contacts.push(cid);
            clearTimeout(contacts_timer);
            contacts_timer = setTimeout(ask_for_contacts, 20);
        }
    }

    function show_contact(cell, details) {
        var name = cell.querySelector('.name').textContent;

        ['company', 'email', 'phone'].forEach(function (field) {
            var text = details[field] || '';
            // Without a name the contact is listed by its company or address
            cell.querySelector('.' + field).textContent = text === name ? '' : text;
        });

        if (details.photo) {
            add_picture(cell.querySelector('.tile'), details.photo);
        }
    }

    function ask_for_contacts() {
        rcmail.http_post('plugin.contact_details', { _source: rcmail.env.source || '', _cid: new_contacts.join(',') });
        new_contacts = [];
    }

    if (contacts) {
        rcmail.addEventListener('plugin.contact_details', function (response) {
            if (response.source !== (rcmail.env.source || '')) {
                return;
            }
            Object.keys(response.contacts).forEach(function (cid) {
                var cell = contact_cell(cid);
                if (cell && cell.querySelector('.tile')) {
                    show_contact(cell, response.contacts[cid]);
                }
            });
        });

        // Saving a contact writes its name over the contents of the row
        var update_contact_row = rcmail.update_contact_row;
        rcmail.update_contact_row = function (cid, cols, newcid, source, data) {
            update_contact_row.apply(rcmail, arguments);
            [newcid || cid, (newcid || cid) + '-' + source].forEach(fill_contact);
        };
    }

    function message_open() {
        return root.classList.contains('message-open');
    }

    // From the full list, an archived or deleted message must not open the next one
    function stay_in_list(action) {
        var next = rcmail.env.display_next;
        rcmail.env.display_next = next && message_open();
        action();
        rcmail.env.display_next = next;
    }

    rcmail.addEventListener('skin-message-list-hover-menu-init', function (e) {
        var row;

        function button(name, title, action) {
            var link = $('<a class="button">').addClass(name).attr('title', title).on('click', function () {
                action(row.uid);
                e.menu.css({ top: '-1000px' });
            });
            return link;
        }

        function mark(flag) {
            return function (uid) {
                rcmail.mark_message(flag, uid);
            };
        }

        e.menu.find('.txt').after(
            button('archive', words.archive, function (uid) {
                stay_in_list(function () {
                    rcmail.with_selected_messages('move', rcmail.selection_post_data({ _uid: [uid] }), null, 'plugin.move2archive');
                });
            }),
            button('read', words.markread, mark('read')),
            button('unread', words.markunread, mark('unread'))
        );

        e.menu.find('.delete').off('click').on('click', function (event) {
            stay_in_list(function () {
                rcmail.delete_messages(event, row.uid);
            });
            e.menu.css({ top: '-1000px' });
        });

        rcmail.addEventListener('skin-message-list-hover-menu', function (e) {
            var archive = rcmail.env.archive_folder,
                folder = rcmail.env.mailbox || '';

            row = e.record;
            e.menu.find('.archive').toggleClass('d-none',
                !archive || folder == archive || folder.startsWith(archive + rcmail.env.delimiter));
        });
    });

    function frame_used() {
        try {
            return !frame.contentWindow.location.href.endsWith(rcmail.env.blankpage);
        } catch (e) {
            return true;
        }
    }

    function update() {
        var list = rcmail.message_list || rcmail.contact_list;
        root.classList.toggle('message-open', frame_used() || !!(list && list.get_selection().length));
    }

    function close() {
        var list = rcmail.message_list || rcmail.contact_list;
        rcmail.show_contentframe(false);
        if (list) {
            list.clear_selection();
        }
        root.classList.remove('message-open');
    }

    frame.addEventListener('load', update);

    rcmail.addEventListener('init', function () {
        var list = rcmail.message_list || rcmail.contact_list;
        if (list) {
            list.addEventListener('select', update);
        }

        // Roundcube leaves a contact open after it was deleted
        if (contacts) {
            rcmail.addEventListener('listupdate', function () {
                var selected = list.get_selection().some(function (cid) {
                    return list.rows[cid];
                });
                if (!selected) {
                    close();
                }
            });
        }

        $('#layout-content > .header .back-list-button').on('click', close);

        $(document).on('keydown', function (e) {
            if (e.key === 'Escape' && !$(e.target).is('input, textarea, select') && !$('.ui-dialog:visible, .popover:visible').length) {
                close();
            }
        });
    });
});
