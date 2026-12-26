<?php

require_once __DIR__ . '/logo_finder.php';

/**
 * Gives the skin a picture of each sender: the photo from the user's address books,
 * else the logo of the sender's domain (see logo_finder.php).
 *
 * The browser only ever talks to this server. A logo is only shown, and only looked
 * for, if our own server found that the message really comes from the domain (DMARC),
 * and never in the spam folder. It says nothing about whether the sender is honest.
 */
class sender_pictures extends rcube_plugin
{
    public $task = 'mail';

    private $message;

    public function init()
    {
        $this->add_hook('storage_init', [$this, 'fetch_results']);
        $this->add_hook('messages_list', [$this, 'add_pictures']);
        $this->add_hook('message_load', [$this, 'remember_message']);
        $this->add_hook('template_object_contactphoto', [$this, 'replace_photo']);
        $this->register_action('plugin.sender_picture', [$this, 'send_picture']);
    }

    public function fetch_results($args)
    {
        $args['fetch_headers'] = trim(($args['fetch_headers'] ?? '') . ' AUTHENTICATION-RESULTS');

        return $args;
    }

    public function add_pictures($args)
    {
        foreach ($args['messages'] ?? [] as $message) {
            if ($url = $this->picture_url($message)) {
                $message->list_flags['extra_flags']['picture'] = $url;
            }
        }

        return $args;
    }

    public function remember_message($args)
    {
        // The first one is the message itself, others can be attached to it
        $this->message ??= $args['object']->headers;
    }

    // The photo beside an open message
    public function replace_photo($args)
    {
        if ($this->message && ($url = $this->picture_url($this->message, true))) {
            $args['content'] = preg_replace_callback('/ src="[^"]*"/', static function () use ($url) {
                return ' src="' . rcube::Q($url) . '"';
            }, $args['content'], 1);
        }

        return $args;
    }

    private function picture_url($message, $sender_only = false)
    {
        $rcmail = rcmail::get_instance();
        $folder = (string) ($message->folder ?? '');
        $sent = !$sender_only && in_array($folder, [$rcmail->config->get('sent_mbox'), $rcmail->config->get('drafts_mbox')], true);
        $addresses = rcube_mime::decode_address_list($sent ? $message->to : $message->from, 1, true, $message->charset);
        $email = strtolower($addresses[1]['mailto'] ?? '');

        if (!strpos($email, '@')) {
            return null;
        }

        $domain = substr($email, strrpos($email, '@') + 1);

        if ($sent || $folder === $rcmail->config->get('junk_mbox') || !$this->is_authentic($message, $domain)) {
            $domain = '';
        }

        return $rcmail->url([
            '_action' => 'plugin.sender_picture',
            '_email' => $email,
            '_domain' => $domain,
            '_key' => $this->key($email, $domain),
        ]);
    }

    /**
     * Whether OpenDMARC on this server let the message pass for this domain. Our own
     * header is the first one, as each server adds its headers above the others.
     */
    private function is_authentic($message, $domain)
    {
        $server = rcmail::get_instance()->config->get('sender_pictures_server');

        foreach ((array) ($message->others['authentication-results'] ?? []) as $header) {
            if ($server && preg_match('/^\s*' . preg_quote($server, '/') . '\s*;\s*dmarc=(\w+)(.*)$/is', $header, $match)) {
                return strtolower($match[1]) === 'pass'
                    && preg_match('/\sheader\.from=([^\s;]+)/i', $match[2], $from)
                    && strtolower($from[1]) === $domain;
            }
        }

        return false;
    }

    // Only addresses that this plugin put on a page can be asked for
    private function key($email, $domain)
    {
        $rcmail = rcmail::get_instance();

        return hash_hmac('sha256', json_encode(['sender_picture', $rcmail->get_user_id(), $email, $domain]), $rcmail->config->get('des_key'));
    }

    public function send_picture()
    {
        $rcmail = rcmail::get_instance();
        $email = rcube_utils::get_input_string('_email', rcube_utils::INPUT_GET);
        $domain = rcube_utils::get_input_string('_domain', rcube_utils::INPUT_GET);
        $key = rcube_utils::get_input_string('_key', rcube_utils::INPUT_GET);

        if (!hash_equals($this->key($email, $domain), $key)) {
            $rcmail->output->sendExitError(403);
        }

        $picture = $this->contact_photo($email);

        if (!$picture && $domain !== '' && ($folder = $rcmail->config->get('sender_pictures_cache'))) {
            $picture = (new logo_finder($folder))->find($domain);
        }

        $type = $picture ? logo_finder::image_type($picture) : null;
        $headers = [
            'Cache-Control: private, max-age=86400',
            'Expires: ' . gmdate('D, d M Y H:i:s', time() + 86400) . ' GMT',
            'Pragma: ',
        ];

        if (!$type) {
            http_response_code(204);
            $rcmail->output->sendExit('', $headers);
        }

        // SVG can hold scripts. An <img> doesn't run them, and this stops them elsewhere.
        $rcmail->output->sendExit($picture, array_merge($headers, [
            "Content-Type: {$type}",
            'X-Content-Type-Options: nosniff',
            "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]));
    }

    private function contact_photo($email)
    {
        $rcmail = rcmail::get_instance();

        foreach ($rcmail->get_address_sources() as $source) {
            $result = $rcmail->get_address_book($source['id'])->search(['email'], $email, 1, true, true, 'photo');

            foreach ($result ?: [] as $record) {
                $photo = $record['photo'] ?? null;
                $photo = is_array($photo) ? reset($photo) : $photo;

                if ($photo && !preg_match('![^a-z0-9/=+-]!i', $photo)) {
                    $photo = base64_decode($photo, true);
                }

                // Not an address of a photo, which would be on another server
                if ($photo && logo_finder::image_type($photo)) {
                    return $photo;
                }
            }
        }

        return null;
    }
}
