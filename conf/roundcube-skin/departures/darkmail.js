/**
 * Departures skin: formatted messages in dark mode.
 *
 * Elastic shows them on white, because most of them set colours for that. A message
 * that has only black text on white gets the dark background, in the message view
 * and in the editor. All others stay as they are. Nothing of this gets into sent mail.
 * The colours of the message view are in src/_styles.less.
 */
document.addEventListener('DOMContentLoaded', function () {
    var root = document.documentElement;

    if (!window.rcmail) {
        return;
    }

    function parse(color) {
        var c = (color.match(/[\d.]+/g) || [0, 0, 0, 0]).map(Number);
        return { r: c[0], g: c[1], b: c[2], a: c.length > 3 ? c[3] : 1 };
    }

    // Brightness from 0 to 1, as in the contrast formula of WCAG
    function brightness(c) {
        return [c.r, c.g, c.b].reduce(function (sum, v, i) {
            v /= 255;
            return sum + [.2126, .7152, .0722][i] * (v <= .03928 ? v / 12.92 : Math.pow((v + .055) / 1.055, 2.4));
        }, 0);
    }

    function has_text(element) {
        return [].some.call(element.childNodes, function (node) {
            return node.nodeType === 3 && node.data.trim();
        });
    }

    /**
     * Expects the dark background to be on already. Returns the elements with black
     * text or a white background of their own, or null if there are other colours
     * that need a white page.
     */
    function own_colors(body) {
        var view = body.ownerDocument.defaultView,
            found = { text: [], background: [] },
            elements = body.querySelectorAll('*');

        for (var i = 0; i < elements.length; i++) {
            var element = elements[i];

            if (/^(style|img|br|script|title)$/i.test(element.tagName)) {
                continue;
            }

            var style = view.getComputedStyle(element),
                background = parse(style.backgroundColor);

            if (style.backgroundImage !== 'none') {
                return null;
            }
            if (background.a > 0) {
                if (Math.min(background.r, background.g, background.b) < 245) {
                    return null;
                }
                found.background.push(element);
            }
            if (has_text(element) && !element.closest('a')) {
                var color = parse(style.color);

                if (brightness(color) < .14) { // contrast to the dark background below 3:1
                    if (Math.max(color.r, color.g, color.b) - Math.min(color.r, color.g, color.b) > 40) {
                        return null;
                    }
                    found.text.push(element);
                }
            }
        }

        return found;
    }

    /*** Message view ***/

    function show_messages() {
        if (!root.classList.contains('dark-mode')) {
            return;
        }

        document.querySelectorAll('.message-htmlpart:not(.dark-checked)').forEach(function (part) {
            part.classList.add('dark-checked', 'dark-mail');

            var found = own_colors(part);

            if (!found) {
                part.classList.remove('dark-mail');
                return;
            }
            found.text.forEach(function (element) {
                element.classList.add('dark-mail-text');
            });
            found.background.forEach(function (element) {
                element.classList.add('dark-mail-background');
            });
        });
    }

    show_messages();

    /*** Editor. It must not change the message, so black text of its own keeps it white. ***/

    var editors = [];

    function show_editor(editor) {
        var body = editor.getBody(),
            page = body && body.ownerDocument.documentElement;

        if (!page) {
            return;
        }

        page.classList.toggle('dark-mail', root.classList.contains('dark-mode'));

        if (page.classList.contains('dark-mail')) {
            var found = own_colors(body);

            if (!found || found.text.length || found.background.length) {
                page.classList.remove('dark-mail');
            }
        }
    }

    rcmail.addEventListener('editor-init', function (e) {
        var setup = e.config.setup_callback;

        e.config.content_style = (e.config.content_style || '')
            + ' html.dark-mail, html.dark-mail body { background-color: #1e1e1d; color: #f3f3f0; color-scheme: dark; }'
            + ' html.dark-mail a { color: #fec600; }'
            + ' html.dark-mail blockquote { color: #b4b4ae; border-color: #fec600; }';

        e.config.setup_callback = function (editor) {
            if (setup) {
                setup(editor);
            }
            editors.push(editor);
            editor.on('init SetContent', function () {
                show_editor(editor);
            });
            editor.on('remove', function () {
                editors.splice(editors.indexOf(editor), 1);
            });
        };
    });

    // The user or the system changes between light and dark
    new MutationObserver(function () {
        show_messages();
        editors.forEach(show_editor);
    }).observe(root, { attributes: true, attributeFilter: ['class'] });
});
