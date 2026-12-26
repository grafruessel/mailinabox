<?php

/**
 * Sends the first words of each message along with the mail list.
 *
 * Dovecot makes the text itself and keeps it (IMAP PREVIEW, RFC 8970), so no
 * message has to be downloaded. The Departures skin shows it in the list.
 */
class message_preview extends rcube_plugin
{
    public $task = 'mail';

    public function init()
    {
        $this->add_hook('messages_list', [$this, 'add_previews']);
    }

    public function add_previews($args)
    {
        $storage = rcmail::get_instance()->get_storage();

        if (empty($args['messages']) || !$storage->get_capability('PREVIEW')) {
            return $args;
        }

        $folders = [];
        foreach ($args['messages'] as $message) {
            if (!empty($message->uid)) {
                $folders[$message->folder][(int) $message->uid] = $message;
            }
        }

        // One request for each folder; a search can list more than one
        foreach ($folders as $folder => $messages) {
            if (!$storage->conn->select($folder)) {
                continue;
            }

            [$code, $response] = $storage->conn->execute('UID FETCH', [implode(',', array_keys($messages)), '(PREVIEW)']);

            if ($code != rcube_imap_generic::ERROR_OK) {
                continue;
            }

            while (preg_match('/^\* \d+ FETCH /m', $response, $match, PREG_OFFSET_CAPTURE)) {
                $response = substr($response, $match[0][1] + strlen($match[0][0]));
                $items = rcube_imap_generic::tokenizeResponse($response, 1);
                $data = [];
                for ($i = 0; is_array($items) && $i + 1 < count($items); $i += 2) {
                    $data[$items[$i]] = $items[$i + 1];
                }

                $uid = (int) ($data['UID'] ?? 0);
                $text = $data['PREVIEW'] ?? '';

                if (isset($messages[$uid]) && is_string($text) && $text !== '') {
                    $messages[$uid]->list_flags['extra_flags']['preview'] = rcube_charset::clean($text);
                }
            }
        }

        return $args;
    }
}
