/**
 * Departures skin: phones.
 *
 * Adds a bar for the main sections at the bottom, the main actions below an open
 * message, and a way out of the compose page. src/_phone.less shows them on phones only.
 * Also makes the site's icon a link to the inbox, and shows names in the menu only once,
 * on all screens.
 */
document.addEventListener('DOMContentLoaded', function () {
    var root = document.documentElement,
        layout = document.getElementById('layout'),
        menu = document.getElementById('taskmenu');

    if (!window.rcmail || !layout || !menu) {
        return;
    }

    var german = /^de/.test(root.lang || rcmail.env.locale || ''),
        more = german ? 'Mehr' : 'More',
        close = german ? 'Schließen' : 'Close';

    function button(name, label, action) {
        var link = document.createElement('a'),
            text = document.createElement('span');

        link.className = name;
        link.href = '#';
        link.setAttribute('role', 'button');
        text.className = 'inner';
        text.textContent = label;
        link.append(text);
        link.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!link.classList.contains('disabled')) {
                action(e);
            }
        });

        return link;
    }

    function label(selector, fallback) {
        var element = document.querySelector(selector);
        return (element && element.textContent.trim()) || fallback;
    }

    // Main sections. "More" opens Elastic's menu, which has the rest.
    var tabs = document.createElement('nav');
    tabs.id = 'phone-tabs';

    ['mail', 'contacts', 'settings'].forEach(function (name) {
        var original = menu.querySelector('a.' + name);

        if (original) {
            var tab = button(name, original.textContent.trim(), function () {
                original.click();
            });

            if (original.classList.contains('selected') || (name === 'mail' && rcmail.env.task === 'mail')) {
                tab.classList.add('selected');
                tab.setAttribute('aria-current', 'page');
            }
            tabs.append(tab);
        }
    });

    tabs.append(button('more', more, function () {
        $('a.task-menu-button').first().trigger('click');
    }));
    layout.append(tabs);

    // The skin shows the name of an icon below it. Elastic adds a title on hover, which
    // would show the name twice.
    menu.addEventListener('mouseover', function (e) {
        var link = e.target.closest('#taskmenu > a');

        if (link) {
            link.removeAttribute('title');
        }
    });

    // The icon of the site at the top left of every view opens the inbox. Roundcube's own
    // command asks first if a message that is being written has not been saved.
    var logo = document.getElementById('logo');

    function inbox_link(image) {
        var link = document.createElement('a');

        link.className = 'inbox-link';
        link.href = rcmail.get_task_url('mail') + '&_mbox=INBOX';
        link.title = german ? 'Posteingang' : 'Inbox';
        link.setAttribute('aria-label', link.title);
        link.append(image);
        link.addEventListener('click', function (e) {
            // With a modifier key the browser opens a new tab or window
            if (!e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey && rcmail.commands.mail) {
                e.preventDefault();
                rcmail.command('mail');
            }
        });

        return link;
    }

    if (logo) {
        document.querySelectorAll('#layout > div > .header').forEach(function (header) {
            var image = document.createElement('img'),
                link;

            image.src = logo.src;
            image.alt = '';
            link = inbox_link(image);
            link.classList.add('phone-logo');
            header.prepend(link);
        });

        var parent = logo.parentNode, next = logo.nextSibling;
        parent.insertBefore(inbox_link(logo), next);
        logo.alt = '';
    }

    // The name of the folder opens the list of folders
    var folders = document.querySelector('#layout-list > .header .back-sidebar-button.folders'),
        title = document.querySelector('#layout-list > .header .header-title');

    if (folders && title) {
        title.classList.add('opens-folders');
        title.addEventListener('click', function () {
            if (root.classList.contains('layout-phone')) {
                $(folders).trigger('click');
            }
        });
    }

    // Elastic can hide the bar with a form's Save button while the frame is still empty,
    // and then doesn't show it again for a new entry, such as a CardDAV account
    var frame = document.querySelector('#layout-content iframe');

    if (frame) {
        frame.addEventListener('load', function () {
            $('.content-frame-navigation').has('.buttons > *').removeClass('hidden');
        });
    }

    if (rcmail.env.task === 'mail' && rcmail.env.action === 'compose') {
        document.querySelector('#layout-content > .header .task-menu-button').before(
            button('button icon cancel close-compose', close, function () {
                rcmail.command('list');
            })
        );

        // Attachments and options are on a page of their own
        rcmail.addEventListener('init', function () {
            $('.content-frame-navigation .buttons').append(
                button('button attach', label('#messagetoolbar a.attach, #toolbar-menu a.attach', 'Attach'), function () {
                    UI.show_sidebar();
                })
            );

            // Elastic's button above the text, which opens the editor for formatted text
            var formatted = document.querySelector('#composebodycontainer .mce-i-html:not([disabled])');

            if (formatted) {
                $('.content-frame-navigation .buttons').append(
                    button('button format', german ? 'Formatieren' : 'Format', function () {
                        formatted.click();
                    })
                );
            }
        });
    }

    // Main actions of the open message
    if (rcmail.env.task === 'mail' && (!rcmail.env.action || rcmail.env.action === 'show')) {
        rcmail.addEventListener('init', function () {
            var bar = document.querySelector('.content-frame-navigation'),
                actions = document.createElement('span'),
                commands = { reply: 'reply', forward: 'forward', archive: 'plugin.archive', 'delete': 'delete' };

            if (!bar) {
                return;
            }

            function show_state() {
                $(actions).children('[data-command]').each(function () {
                    this.classList.toggle('disabled', !rcmail.commands[this.dataset.command]);
                });
            }

            actions.className = 'phone-actions';
            Object.keys(commands).forEach(function (name) {
                var original = document.querySelector('#toolbar-menu a.' + name + ':not(.dropdown)');

                if (original) {
                    var action = button('button ' + name, original.textContent.trim(), function (e) {
                        rcmail.command(commands[name], '', action, e);
                    });
                    action.dataset.command = commands[name];
                    actions.append(action);
                }
            });
            actions.append(button('button more', more, function () {
                $('#layout-content > .header a.toolbar-menu-button').trigger('click');
            }));
            bar.append(actions);
            bar.classList.add('has-phone-actions');

            show_state();
            rcmail.addEventListener('enable-command', function () {
                setTimeout(show_state);
            });
        });
    }

    // Page buttons only if there is more than one page
    function show_pages() {
        root.classList.toggle('one-page', !(rcmail.env.pagecount > 1));
    }

    rcmail.addEventListener('init', show_pages);
    rcmail.addEventListener('listupdate', show_pages);
});
