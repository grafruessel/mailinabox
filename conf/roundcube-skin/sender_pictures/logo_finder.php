<?php

/**
 * Finds the logo of a domain and keeps it in a folder: the logo that the domain
 * publishes for mail (BIMI), else the icon of its website.
 *
 * Senders choose their domain, so everything here is untrusted: requests go only to
 * public addresses, over HTTPS, with limits on size, time and number.
 */
class logo_finder
{
    // Domains whose addresses belong to people, not to the company
    private const MAIL_PROVIDERS = [
        'aol.com', 'arcor.de', 'fastmail.com', 'freenet.de', 'gmail.com', 'gmx.at', 'gmx.ch', 'gmx.com', 'gmx.de',
        'gmx.net', 'googlemail.com', 'hey.com', 'hotmail.com', 'hotmail.de', 'icloud.com', 'live.com', 'live.de',
        'mac.com', 'mail.com', 'mail.de', 'mail.ru', 'mailbox.org', 'me.com', 'msn.com', 'outlook.com', 'outlook.de',
        'pm.me', 'posteo.de', 'proton.me', 'protonmail.com', 't-online.de', 'web.de', 'yahoo.com', 'yahoo.de',
        'yandex.ru', 'zoho.com',
    ];

    private const KEEP_FOUND = 30 * 86400;
    private const KEEP_MISSING = 7 * 86400;
    private const MAX_IMAGE = 200 * 1024;
    private const MAX_PAGE = 512 * 1024;
    private const MAX_REQUESTS = 8;
    private const MAX_SECONDS = 8;

    protected $suffix_list = '/usr/share/publicsuffix/public_suffix_list.dat';

    private $folder;
    private $deadline;
    private $requests;

    public function __construct($folder)
    {
        $this->folder = $folder;
    }

    /**
     * @return ?string The image
     */
    public function find($domain)
    {
        $domain = $this->registered_domain($domain);

        if (!$domain || in_array($domain, self::MAIL_PROVIDERS, true) || !is_dir($this->folder)) {
            return null;
        }

        $file = $this->folder . '/' . hash('sha256', $domain);

        if (is_file($file)) {
            $image = (string) file_get_contents($file);
            if (time() - filemtime($file) < ($image === '' ? self::KEEP_MISSING : self::KEEP_FOUND)) {
                return $image === '' ? null : $image;
            }
        }

        // Written first, so that other requests don't look for the same logo meanwhile
        touch($file);

        $this->deadline = microtime(true) + self::MAX_SECONDS;
        $this->requests = 0;
        $image = $this->mail_logo($domain) ?? $this->website_icon($domain);

        $temp = $file . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($temp, (string) $image) !== false) {
            rename($temp, $file);
        }

        if (random_int(1, 50) === 1) {
            $this->clean_up();
        }

        return $image;
    }

    /**
     * The type of an image, by its content, if browsers can show it.
     */
    public static function image_type($data)
    {
        if (preg_match('/^(\xEF\xBB\xBF)?\s*(<\?xml|<!--|<!DOCTYPE svg|<svg)/i', $data)) {
            return preg_match('/<svg[\s>]/i', $data) ? 'image/svg+xml' : null;
        }

        $type = @getimagesizefromstring($data)['mime'] ?? null;

        if ($type === 'image/vnd.microsoft.icon') {
            $type = 'image/x-icon';
        }

        return in_array($type, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/x-icon'], true) ? $type : null;
    }

    /**
     * The part of the domain that its owner registered: example.co.uk for
     * news.example.co.uk. Without this, a sender could give each recipient an own
     * subdomain and see from the request who has read the message.
     */
    public function registered_domain($domain)
    {
        $domain = strtolower(rtrim($domain, '.'));

        if (preg_match('/[^\x00-\x7F]/', $domain)) {
            $domain = (string) idn_to_ascii($domain);
        }

        if (!preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/', $domain) || strlen($domain) > 253) {
            return null;
        }

        $list = @file_get_contents($this->suffix_list);

        if (!$list) {
            return null;
        }

        $has = static function ($rule) use ($list) {
            return strpos($list, "\n{$rule}\n") !== false;
        };

        $labels = explode('.', $domain);

        // From the longest suffix to the shortest; the first match wins
        for ($i = 0; $i < count($labels); $i++) {
            $suffix = implode('.', array_slice($labels, $i));
            $parent = implode('.', array_slice($labels, $i + 1));

            if ($has('!' . $suffix)) {
                return $suffix;
            }

            if ($has($suffix) || ($parent !== '' && $has('*.' . $parent)) || $parent === '') {
                return $i > 0 ? implode('.', array_slice($labels, $i - 1)) : null;
            }
        }

        return null;
    }

    private function mail_logo($domain)
    {
        foreach ($this->text_records("default._bimi.{$domain}") as $record) {
            if (preg_match('/^v=BIMI1\s*;/i', $record) && preg_match('/;\s*l=\s*(https:[^;\s]+)/i', $record, $match)) {
                return $this->image($match[1]);
            }
        }

        return null;
    }

    private function website_icon($domain)
    {
        foreach (["https://{$domain}/", "https://www.{$domain}/"] as $url) {
            if ($page = $this->get($url, self::MAX_PAGE, true)) {
                break;
            }
        }

        if (empty($page)) {
            return null;
        }

        [$html, $url] = $page;
        $icons = array_slice($this->icons_in_page($html, $url), 0, 3);
        $icons[] = self::absolute_url('/apple-touch-icon.png', $url);
        $icons[] = self::absolute_url('/favicon.ico', $url);

        foreach (array_unique(array_filter($icons)) as $icon) {
            if ($image = $this->image($icon)) {
                return $image;
            }
        }

        return null;
    }

    // Best first: made for home screens, then scalable, then by size
    private function icons_in_page($html, $url)
    {
        $icons = [];

        preg_match_all('/<link\s[^>]*>/i', $html, $links);

        foreach (array_slice($links[0], 0, 100) as $link) {
            $attributes = [];
            preg_match_all('/([a-z]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $link, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $attributes[strtolower($match[1])] = html_entity_decode(end($match), ENT_QUOTES | ENT_HTML5);
            }

            $rel = preg_split('/\s+/', strtolower($attributes['rel'] ?? ''));
            $href = self::absolute_url($attributes['href'] ?? '', $url);
            $size = (int) ($attributes['sizes'] ?? 0);

            if (!$href) {
                continue;
            }

            if (array_intersect(['apple-touch-icon', 'apple-touch-icon-precomposed'], $rel)) {
                $icons[$href] = 2000 + min($size, 512);
            } elseif (in_array('icon', $rel, true)) {
                $svg = ($attributes['type'] ?? '') === 'image/svg+xml' || preg_match('/\.svg($|\?)/i', $href);
                $icons[$href] = $svg ? 1000 : min($size, 512);
            }
        }

        arsort($icons);

        return array_keys($icons);
    }

    private static function absolute_url($path, $base)
    {
        $path = trim($path);

        if ($path === '' || preg_match('/^(?!https:)[a-z][a-z0-9+.-]*:/i', $path)) {
            return null;
        }

        if (preg_match('/^https:/i', $path)) {
            return $path;
        }

        $host = 'https://' . parse_url($base, PHP_URL_HOST);

        if (strpos($path, '//') === 0) {
            return 'https:' . $path;
        }

        if ($path[0] === '/') {
            return $host . $path;
        }

        return $host . preg_replace('![^/]*$!', '', parse_url($base, PHP_URL_PATH) ?: '/') . $path;
    }

    private function image($url)
    {
        [$data] = $this->get($url, self::MAX_IMAGE) ?? [null];

        return $data && self::image_type($data) ? $data : null;
    }

    /**
     * @return ?array The content and the address it came from in the end
     */
    private function get($url, $max_size, $cut = false)
    {
        for ($redirects = 0; $redirects < 4; $redirects++) {
            $parts = parse_url($url);
            $host = strtolower($parts['host'] ?? '');
            $time = $this->deadline - microtime(true);

            if (strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['port'] ?? 443) !== 443
                || isset($parts['user']) || !preg_match('/^[a-z0-9.-]+\.[a-z][a-z0-9-]*$/', $host)
                || $time < 0.2 || ++$this->requests > self::MAX_REQUESTS
            ) {
                return null;
            }

            $addresses = array_values(array_filter($this->addresses($host), [self::class, 'is_public']));

            if (!$addresses) {
                return null;
            }

            [$status, $body, $location] = $this->request($url, $host, $addresses[0], $max_size, $cut, $time);

            if ($status >= 300 && $status < 400 && $location) {
                $url = self::absolute_url($location, $url);
                if (!$url) {
                    return null;
                }
                continue;
            }

            return $status === 200 && $body !== null && $body !== '' ? [$body, $url] : null;
        }

        return null;
    }

    public static function is_public($address)
    {
        // An IPv6 address can hold an IPv4 one (mapped, NAT64, 6to4)
        if (strpos($address, ':') !== false && preg_match('/^(::|64:ff9b:|2002:)/i', inet_ntop(inet_pton($address)))) {
            return false;
        }

        return (bool) filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);
    }

    protected function addresses($host)
    {
        return array_merge(
            array_column(@dns_get_record($host . '.', DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host . '.', DNS_AAAA) ?: [], 'ipv6')
        );
    }

    protected function text_records($name)
    {
        return array_column(@dns_get_record($name . '.', DNS_TXT) ?: [], 'txt');
    }

    /**
     * One request, to exactly the address that was checked.
     *
     * @return array Status, content (null if too large) and the Location header
     */
    protected function request($url, $host, $address, $max_size, $cut, $time)
    {
        $body = '';
        $location = null;
        $too_large = false;
        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_RESOLVE => ["{$host}:443:" . (strpos($address, ':') !== false ? "[{$address}]" : $address)],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) min(3000, $time * 1000),
            CURLOPT_TIMEOUT_MS => (int) min(5000, $time * 1000),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; mail logo lookup)',
            CURLOPT_HEADERFUNCTION => static function ($curl, $line) use (&$location) {
                if (preg_match('/^location:\s*(\S+)/i', $line, $match)) {
                    $location = $match[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, $data) use (&$body, &$too_large, $max_size) {
                $body .= $data;
                $too_large = strlen($body) > $max_size;
                return $too_large ? 0 : strlen($data);
            },
        ]);

        $done = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        if ($too_large) {
            $body = $cut ? substr($body, 0, $max_size) : null;
        } elseif (!$done) {
            $body = null;
        }

        return [$status, $body, $location];
    }

    private function clean_up()
    {
        foreach (glob($this->folder . '/*') as $file) {
            if (time() - filemtime($file) > 2 * self::KEEP_FOUND) {
                @unlink($file);
            }
        }
    }
}
