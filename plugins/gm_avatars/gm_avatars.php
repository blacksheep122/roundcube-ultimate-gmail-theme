<?php

/**
 * Sender avatars: serves a real image for an email address through one endpoint,
 * cascading contact photo -> domain favicon (proxied and cached) -> gravatar -> 404.
 *
 * The skin's avatar-images.js lazy-probes plugin.gm_avatars.photo for every letter
 * avatar and replaces the letter when the endpoint answers 200. Favicons are fetched
 * server-side from a fixed icon service (no SSRF surface beyond one host) and stored
 * in the Roundcube temp dir with a TTL; misses are cached too, but shorter.
 *
 * @license GNU GPLv3+
 */
class gm_avatars extends rcube_plugin
{
    /** @var string */
    public $task = 'mail|addressbook';

    /** Positive cache lifetime: 14 days. */
    private const TTL_HIT = 1209600;

    /** Negative cache lifetime: 1 day. */
    private const TTL_MISS = 86400;

    /** Never keep an image larger than this. */
    private const MAX_BYTES = 524288;

    /** @var array<string, mixed>|null */
    private $conf;

    /**
     * Plugin initialization.
     */
    #[\Override]
    public function init()
    {
        $this->register_action('plugin.gm_avatars.photo', [$this, 'photo']);
        $this->add_hook('startup', [$this, 'startup']);
        $this->add_hook('contact_photo', [$this, 'contact_photo_hook']);
    }

    /**
     * Feed the cascade into Roundcube's own contact-photo endpoint, so the
     * message preview header (and everywhere else core renders contactphoto)
     * shows the same image as the list without any frontend probing.
     *
     * @param array $args Hook arguments: record, email, data
     *
     * @return array
     */
    public function contact_photo_hook($args)
    {
        if (!empty($args['data'])) {
            return $args; // a real contact photo always wins
        }

        $email = strtolower(trim((string) ($args['email'] ?? '')));

        if (!self::valid_email($email)) {
            return $args;
        }

        // the address book was already searched by core; favicon and gravatar are left
        $image = $this->domain_favicon($email) ?? $this->gravatar($email);

        if ($image !== null) {
            $args['data'] = $image[1];
        }

        return $args;
    }

    /**
     * Publish the photo endpoint URL to the skin's avatar-images.js.
     *
     * @param array $args Hook arguments
     *
     * @return array
     */
    public function startup($args)
    {
        $rcmail = rcmail::get_instance();

        if ($rcmail->output && $rcmail->output->type === 'html' && !$rcmail->output->ajax_call) {
            $rcmail->output->set_env('gm_avatars', [
                'url' => $rcmail->url(['_action' => 'plugin.gm_avatars.photo']),
            ]);
        }

        return $args;
    }

    /**
     * Merge plugin defaults with config/config.inc.php overrides.
     */
    private function conf(): array
    {
        if ($this->conf === null) {
            $rcmail = rcmail::get_instance();
            $this->load_config('config.inc.php.dist');
            $this->load_config('config.inc.php');

            $this->conf = [
                'icon_service' => (string) $rcmail->config->get('gm_avatars_icon_service', 'https://icons.duckduckgo.com/ip3/%s.ico'),
                'gravatar' => (bool) $rcmail->config->get('gm_avatars_gravatar', true),
                'freemail_domains' => (array) $rcmail->config->get('gm_avatars_freemail_domains', [
                    'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com',
                    'yahoo.com', 'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com',
                    'wp.pl', 'onet.pl', 'interia.pl', 'o2.pl', 'op.pl', 'poczta.fm', 'gazeta.pl',
                    'vp.pl', 'tlen.pl', 'biznes.onet.pl', 'int.pl', 'gmx.com', 'gmx.net',
                    'zoho.com', 'yandex.com', 'mail.com', 'fastmail.com',
                ]),
            ];
        }

        return $this->conf;
    }

    /**
     * GET ?_task=mail&_action=plugin.gm_avatars.photo&_email=<address>
     *
     * Answers 200 with an image body or 404 when nothing was found. Never redirects,
     * so the frontend probe can rely on onload/onerror alone.
     */
    public function photo(): void
    {
        $email = rcube_utils::get_input_string('_email', rcube_utils::INPUT_GET);
        $email = strtolower(trim($email));

        $image = null;

        if (self::valid_email($email)) {
            $image = $this->contact_photo($email)
                ?? $this->domain_favicon($email)
                ?? $this->gravatar($email);
        }

        if ($image === null) {
            http_response_code(404);
            header('Cache-Control: private, max-age=3600');
            exit;
        }

        [$type, $body] = $image;

        header('Content-Type: ' . $type);
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: private, max-age=86400');
        // defensive: even raster images are served nosniff; nothing here is ever HTML/SVG
        header('X-Content-Type-Options: nosniff');
        echo $body;
        exit;
    }

    /**
     * Whether the string is a plain email address worth looking up.
     */
    public static function valid_email(string $email): bool
    {
        return (bool) preg_match('/^[a-z0-9._%+\'-]+@([a-z0-9.-]+\.[a-z]{2,})$/', $email);
    }

    /**
     * Extract and validate the sender domain.
     *
     * @return string|null Lowercase domain or null when invalid
     */
    public static function extract_domain(string $email): ?string
    {
        if (!self::valid_email($email)) {
            return null;
        }

        return substr($email, strrpos($email, '@') + 1);
    }

    /**
     * Sniff raster image types from magic bytes. SVG is deliberately not accepted:
     * serving attacker-influenced SVG as an image type is fine, but keeping the
     * surface raster-only removes any doubt about script execution.
     *
     * @return string|null Content-Type or null when not a supported image
     */
    public static function image_type(string $body): ?string
    {
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return null;
        }

        if (str_starts_with($body, "\x00\x00\x01\x00")) {
            return 'image/x-icon';
        }

        if (str_starts_with($body, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }

        if (str_starts_with($body, 'GIF87a') || str_starts_with($body, 'GIF89a')) {
            return 'image/gif';
        }

        if (str_starts_with($body, "\xff\xd8\xff")) {
            return 'image/jpeg';
        }

        if (str_starts_with($body, 'RIFF') && substr($body, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /**
     * Normalize a contact record's photo field to raw binary, mirroring core:
     * backends may return it as a plain string, an array with the binary in the
     * first element, or base64-encoded text (rcube vcard imports store it encoded).
     *
     * @param mixed $photo Value of the record's photo field
     *
     * @return string|null Raw image binary or null
     */
    public static function decode_photo_data($photo): ?string
    {
        if (is_array($photo)) {
            $photo = $photo['data'] ?? reset($photo);
        }

        if (!is_string($photo) || $photo === '') {
            return null;
        }

        // core's heuristic: pure base64 alphabet means encoded data
        if (!preg_match('![^a-z0-9/=+-]!i', $photo)) {
            $decoded = base64_decode($photo, true);

            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $photo;
    }

    /**
     * Photo of the contact from any configured address book.
     *
     * @return array{0:string,1:string}|null [content-type, binary]
     */
    private function contact_photo(string $email): ?array
    {
        $rcmail = rcmail::get_instance();

        foreach ((array) $rcmail->get_address_sources() as $source) {
            try {
                $abook = $rcmail->get_address_book($source['id']);

                if (!$abook) {
                    continue;
                }

                $result = $abook->search(['email'], $email, 1, true, true, 'photo');

                if (!$result || $result->count === 0) {
                    continue;
                }

                foreach ($result as $record) {
                    $photo = self::decode_photo_data($record['photo'] ?? null);

                    if ($photo !== null && ($type = self::image_type($photo)) !== null) {
                        return [$type, $photo];
                    }
                }
            } catch (Throwable $e) {
                // a broken address book backend must not kill avatar lookups
                continue;
            }
        }

        return null;
    }

    /**
     * Favicon of the sender domain, from cache or the configured icon service.
     * Freemail providers are skipped on purpose: a Gmail logo next to every
     * gmail.com sender carries no information.
     *
     * @return array{0:string,1:string}|null [content-type, binary]
     */
    private function domain_favicon(string $email): ?array
    {
        $conf = $this->conf();
        $domain = self::extract_domain($email);

        if ($domain === null || in_array($domain, $conf['freemail_domains'], true)) {
            return null;
        }

        $cached = $this->cache_read($domain);

        if ($cached !== null) {
            return $cached === [] ? null : $cached;
        }

        $image = null;
        $url = sprintf($conf['icon_service'], $domain);
        $body = self::fetch($url);

        if ($body !== null && ($type = self::image_type($body)) !== null) {
            $image = [$type, $body];
        }

        $this->cache_write($domain, $image);

        return $image;
    }

    /**
     * Gravatar for the exact address; 404s when the sender never set one.
     *
     * @return array{0:string,1:string}|null [content-type, binary]
     */
    private function gravatar(string $email): ?array
    {
        if (!$this->conf()['gravatar']) {
            return null;
        }

        $key = 'gravatar:' . $email;
        $cached = $this->cache_read($key);

        if ($cached !== null) {
            return $cached === [] ? null : $cached;
        }

        $image = null;
        $url = 'https://www.gravatar.com/avatar/' . md5($email) . '?s=96&d=404';
        $body = self::fetch($url);

        if ($body !== null && ($type = self::image_type($body)) !== null) {
            $image = [$type, $body];
        }

        $this->cache_write($key, $image);

        return $image;
    }

    /**
     * Serialize a cache entry: first line is JSON meta, the rest is the binary body.
     * Negative entries are meta-only (empty body).
     *
     * @param array{0:string,1:string}|null $image
     */
    public static function cache_serialize(?array $image, int $now): string
    {
        $meta = ['expires' => $now + ($image === null ? self::TTL_MISS : self::TTL_HIT)];

        if ($image !== null) {
            $meta['type'] = $image[0];
        }

        return json_encode($meta) . "\n" . ($image[1] ?? '');
    }

    /**
     * Parse a cache entry.
     *
     * @return array{0:string,1:string}|array{}|null Null when missing/expired,
     *         empty array for a cached miss, [type, body] for a hit
     */
    public static function cache_unserialize(string $raw, int $now): ?array
    {
        $cut = strpos($raw, "\n");

        if ($cut === false) {
            return null;
        }

        $meta = json_decode(substr($raw, 0, $cut), true);

        if (!is_array($meta) || ($meta['expires'] ?? 0) < $now) {
            return null;
        }

        $body = substr($raw, $cut + 1);

        if ($body === '' || empty($meta['type'])) {
            return [];
        }

        return [(string) $meta['type'], $body];
    }

    /**
     * Read a fresh cache entry for the key.
     *
     * @return array{0:string,1:string}|array{}|null
     */
    private function cache_read(string $key): ?array
    {
        $file = $this->cache_file($key);

        if ($file === null || !is_file($file)) {
            return null;
        }

        $raw = @file_get_contents($file);

        return is_string($raw) ? self::cache_unserialize($raw, time()) : null;
    }

    /**
     * Store a hit or a miss for the key.
     *
     * @param array{0:string,1:string}|null $image
     */
    private function cache_write(string $key, ?array $image): void
    {
        $file = $this->cache_file($key);

        if ($file === null) {
            return;
        }

        $dir = dirname($file);

        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }

        @file_put_contents($file, self::cache_serialize($image, time()), LOCK_EX);
    }

    /**
     * Cache file path inside the Roundcube temp dir.
     */
    private function cache_file(string $key): ?string
    {
        $temp = rcmail::get_instance()->config->get('temp_dir');

        if (!$temp) {
            return null;
        }

        return rtrim($temp, '/') . '/gm_avatars/' . hash('sha256', $key);
    }

    /**
     * Fetch a URL with tight limits. Only ever called with hosts from the plugin
     * config (the icon service and gravatar), never with sender-controlled hosts,
     * so the SSRF surface is the domain path segment only.
     */
    private static function fetch(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $body = '';
        $overflow = false;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body, &$overflow) {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    $overflow = true;
                    return 0; // abort
                }

                $body .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 2,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_USERAGENT => 'Roundcube gm_avatars/1.0',
            CURLOPT_ENCODING => '',
        ]);

        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($overflow || $code !== 200 || $body === '') {
            return null;
        }

        return $body;
    }
}
