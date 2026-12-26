/**
 * Departures skin: the mail list as a timetable.
 *
 * On wide screens the list takes the whole width until a message is selected.
 * This script only sets classes on <html>; the layout is in src/_timetable.less.
 */
document.addEventListener('DOMContentLoaded', function () {
    var root = document.documentElement,
        frame = document.getElementById('messagecontframe');

    if (!window.rcmail || !frame || !document.getElementById('messagelist')) {
        return;
    }

    var words = /^de/.test(root.lang || rcmail.env.locale || '')
        ? { unread: 'Neu', replied: 'Beantwortet', forwarded: 'Weitergeleitet' }
        : { unread: 'New', replied: 'Replied', forwarded: 'Forwarded' };

    Object.keys(words).forEach(function (name) {
        root.style.setProperty('--status-' + name, '"' + words[name] + '"');
    });

    root.classList.add('timetable');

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
