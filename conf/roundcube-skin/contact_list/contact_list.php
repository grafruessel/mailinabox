<?php

/**
 * For the list of contacts in the Departures skin: company, phone number and photo of
 * each contact, which Roundcube doesn't send along with the list.
 *
 * It also hides Roundcube's own "Personal Addresses" while they are empty, if there is
 * another address book to write to, and puts the address books that users added
 * themselves before the one that is set up for everyone. New contacts go to the first
 * one, unless the user picked a default address book in the settings.
 */
class contact_list extends rcube_plugin
{
    public $task = 'mail|addressbook|settings';

    private const PERSONAL = rcube_addressbook::TYPE_CONTACT;
    private const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private $personal_empty;

    public function init()
    {
        $this->add_hook('startup', [$this, 'check_default']);
        $this->add_hook('addressbooks_list', [$this, 'arrange_books']);
        $this->register_action('plugin.contact_details', [$this, 'send_details']);
        $this->register_action('plugin.contact_photo', [$this, 'send_photo']);
    }

    // A hidden address book must not get new contacts
    public function check_default($args)
    {
        $rcmail = rcmail::get_instance();

        if ($rcmail->get_user_id()
            && $rcmail->config->get('default_addressbook') === (string) self::PERSONAL
            && !isset($rcmail->get_address_sources(true)[self::PERSONAL])
        ) {
            $rcmail->config->set('default_addressbook', null);
        }

        return $args;
    }

    // Runs after the plugin carddav has added its address books, see the order in setup/webmail.sh
    public function arrange_books($args)
    {
        $sources = $args['sources'];
        $presets = $this->preset_books($sources);
        $own = array_filter($sources, static function ($id) use ($presets) {
            return str_starts_with($id, 'carddav_') && !in_array($id, $presets, true);
        }, \ARRAY_FILTER_USE_KEY);
        $sources = $own + $sources;

        $others = array_filter($sources, static function ($source, $id) {
            return $id !== self::PERSONAL && empty($source['readonly']) && empty($source['hidden']);
        }, \ARRAY_FILTER_USE_BOTH);

        if (isset($sources[self::PERSONAL]) && $others && $this->is_personal_empty()) {
            unset($sources[self::PERSONAL]);
        }

        $args['sources'] = $sources;

        return $args;
    }

    // Address books that setup configured, such as Nextcloud
    private function preset_books($sources)
    {
        $books = preg_grep('/^carddav_/', array_keys($sources));

        if (count($books) < 2) {
            return [];
        }

        $db = rcmail::get_instance()->get_dbh();
        $result = $db->query('SELECT b.`id` FROM ' . $db->table_name('carddav_addressbooks', true) . ' b'
            . ' JOIN ' . $db->table_name('carddav_accounts', true) . ' a ON a.`id` = b.`account_id`'
            . ' WHERE a.`user_id` = ? AND a.`presetname` IS NOT NULL', rcmail::get_instance()->get_user_id());
        $presets = [];

        while ($row = $db->fetch_assoc($result)) {
            $presets[] = 'carddav_' . $row['id'];
        }

        return $presets;
    }

    private function is_personal_empty()
    {
        if ($this->personal_empty === null) {
            $db = rcmail::get_instance()->get_dbh();
            $result = $db->limitquery('SELECT `contact_id` FROM ' . $db->table_name('contacts', true)
                . ' WHERE `user_id` = ? AND `del` <> 1', 0, 1, rcmail::get_instance()->get_user_id());
            $this->personal_empty = !$db->is_error() && !$db->fetch_assoc($result);
        }

        return $this->personal_empty;
    }

    public function send_details()
    {
        $rcmail = rcmail::get_instance();
        $sources = $rcmail->get_address_sources();
        $books = array_intersect_key(rcmail_action_contacts_index::get_cids(null, rcube_utils::INPUT_POST), $sources);
        $searching = !strlen(rcube_utils::get_input_string('_source', rcube_utils::INPUT_POST));
        $details = [];
        $left = 500;

        foreach ($books as $source => $ids) {
            $book = $rcmail->get_address_book($source);

            foreach ($ids as $id) {
                if ($left-- <= 0 || !($record = $book->get_record($id, true))) {
                    continue;
                }

                $detail = [
                    'email' => $this->first($record, 'email'),
                    'phone' => $this->first($record, 'phone'),
                    'company' => implode(', ', array_filter([
                        $this->first($record, 'jobtitle'),
                        $this->first($record, 'organization'),
                    ], 'strlen')),
                ];

                if ($photo = $this->photo($record)) {
                    // The address changes with the photo, so that browsers can keep it
                    $detail['photo'] = $rcmail->url([
                        '_action' => 'plugin.contact_photo',
                        '_source' => $source,
                        '_cid' => $id,
                        '_version' => substr(sha1($photo), 0, 12),
                    ]);
                }

                $details[$searching ? "{$id}-{$source}" : $id] = $detail;
            }
        }

        $rcmail->output->command('plugin.contact_details', [
            'source' => rcube_utils::get_input_string('_source', rcube_utils::INPUT_POST),
            'contacts' => (object) $details,
        ]);
        $rcmail->output->send();
    }

    public function send_photo()
    {
        $rcmail = rcmail::get_instance();
        $books = rcmail_action_contacts_index::get_cids(null, rcube_utils::INPUT_GET);
        $source = key($books);
        $photo = null;

        if ($source !== null && isset($rcmail->get_address_sources()[$source])) {
            $record = $rcmail->get_address_book($source)->get_record(reset($books[$source]), true);
            $photo = $record ? $this->photo($record) : null;
        }

        if (!$photo) {
            $rcmail->output->sendExitError(404);
        }

        $rcmail->output->sendExit($photo, [
            'Cache-Control: private, max-age=2592000, immutable',
            'Expires: ' . gmdate('D, d M Y H:i:s', time() + 2592000) . ' GMT',
            'Pragma: ',
            'Content-Type: ' . rcube_mime::image_content_type($photo),
            'X-Content-Type-Options: nosniff',
        ]);
    }

    private function first($record, $field)
    {
        $values = rcube_addressbook::get_col_values($field, $record, true);

        return trim((string) reset($values));
    }

    // Only a photo that is stored in the contact, not the address of one on another server
    private function photo($record)
    {
        $photo = $record['photo'] ?? '';
        $photo = (string) (is_array($photo) ? reset($photo) : $photo);

        if ($photo !== '' && !preg_match('![^a-z0-9/=+-]!i', $photo)) {
            $photo = (string) base64_decode($photo, true);
        }

        return $photo !== '' && in_array(rcube_mime::image_content_type($photo), self::PHOTO_TYPES, true) ? $photo : null;
    }
}
