/**
 * Departures skin: the mail list.
 *
 * Adds a tile with the sender's picture or first letter and the first words of the message to each row, and two
 * buttons to the menu of a row. On wide screens the list takes the whole width
 * until a message is selected. The layout is in src/_timetable.less.
 */
document.addEventListener('DOMContentLoaded', function () {
    var root = document.documentElement,
        frame = document.getElementById('messagecontframe');

    if (!window.rcmail || !frame || !document.getElementById('messagelist')) {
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

    // Row contents. Text from messages is only ever set as text, never as HTML.
    rcmail.addEventListener('insertrow', function (e) {
        var cell = e.row.obj && e.row.obj.querySelector('td.subject'),
            sender = cell && cell.querySelector('.fromto');

        if (!sender || cell.querySelector('.tile')) {
            return;
        }

        var letter = sender.textContent.match(/[\p{L}\p{N}]/u),
            tile = span('tile', letter ? letter[0].toUpperCase() : '?'),
            message = rcmail.env.messages[e.uid],
            flags = (message && message.flags) || {};

        tile.setAttribute('aria-hidden', 'true');
        cell.prepend(tile);
        if (flags.picture) {
            add_picture(tile, flags.picture);
        }
        cell.append(span('preview', flags.preview || ''));
    });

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
        var list = rcmail.message_list;
        root.classList.toggle('message-open', frame_used() || !!(list && list.get_selection().length));
    }

    function close() {
        rcmail.show_contentframe(false);
        if (rcmail.message_list) {
            rcmail.message_list.clear_selection();
        }
        root.classList.remove('message-open');
    }

    frame.addEventListener('load', update);

    rcmail.addEventListener('init', function () {
        if (rcmail.message_list) {
            rcmail.message_list.addEventListener('select', update);
        }

        $('#layout-content > .header .back-list-button').on('click', close);

        $(document).on('keydown', function (e) {
            if (e.key === 'Escape' && !$(e.target).is('input, textarea, select') && !$('.ui-dialog:visible, .popover:visible').length) {
                close();
            }
        });
    });
});
