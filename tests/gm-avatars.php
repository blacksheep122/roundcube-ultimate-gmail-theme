<?php

// Standalone unit checks for the gm_avatars helpers. Run: php tests/gm-avatars.php

abstract class rcube_plugin
{
    abstract public function init();

    public function load_config($file)
    {
    }
}

require dirname(__DIR__) . '/plugins/gm_avatars/gm_avatars.php';

$failures = 0;

function check(string $name, $expected, $actual): void
{
    global $failures;

    if ($expected !== $actual) {
        $failures++;
        echo "FAIL {$name}: expected " . var_export($expected, true)
            . ', got ' . var_export($actual, true) . "\n";
        return;
    }

    echo "PASS {$name}\n";
}

// minimal valid PNG magic + padding
$png = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 64);
$ico = "\x00\x00\x01\x00" . str_repeat("\x00", 64);
$jpg = "\xff\xd8\xff\xe0" . str_repeat("\x00", 64);
$gif = 'GIF89a' . str_repeat("\x00", 64);
$webp = 'RIFF' . str_repeat("\x00", 4) . 'WEBP' . str_repeat("\x00", 64);

check('valid simple email', true, gm_avatars::valid_email('user@example.com'));
check('valid subdomain email', true, gm_avatars::valid_email('user@mail.example.co.uk'));
check('reject missing tld', false, gm_avatars::valid_email('user@localhost'));
check('reject no at sign', false, gm_avatars::valid_email('example.com'));
check('reject spaces', false, gm_avatars::valid_email('a b@example.com'));
check('reject empty', false, gm_avatars::valid_email(''));

check('extract domain', 'example.com', gm_avatars::extract_domain('user@example.com'));
check('extract subdomain', 'mail.example.co.uk', gm_avatars::extract_domain('user@mail.example.co.uk'));
check('extract domain of invalid address', null, gm_avatars::extract_domain('not-an-email'));

check('detect PNG', 'image/png', gm_avatars::image_type($png));
check('detect ICO', 'image/x-icon', gm_avatars::image_type($ico));
check('detect JPEG', 'image/jpeg', gm_avatars::image_type($jpg));
check('detect GIF', 'image/gif', gm_avatars::image_type($gif));
check('detect WEBP', 'image/webp', gm_avatars::image_type($webp));
check('reject SVG', null, gm_avatars::image_type('<svg xmlns="http://www.w3.org/2000/svg"></svg>'));
check('reject HTML error page', null, gm_avatars::image_type('<html><body>404</body></html>'));
check('reject empty body', null, gm_avatars::image_type(''));
check('reject oversized body', null, gm_avatars::image_type("\x89PNG\r\n\x1a\n" . str_repeat("\x00", 600000)));

// cache roundtrip: hit
$now = time();
$raw = gm_avatars::cache_serialize(['image/png', $png], $now);
$entry = gm_avatars::cache_unserialize($raw, $now);
check('cache hit roundtrip type', 'image/png', is_array($entry) && isset($entry[0]) ? $entry[0] : null);
check('cache hit roundtrip body', $png, is_array($entry) && isset($entry[1]) ? $entry[1] : null);

// cache roundtrip: negative
$raw = gm_avatars::cache_serialize(null, $now);
$entry = gm_avatars::cache_unserialize($raw, $now);
check('negative cache roundtrip is empty array', [], $entry);

// expiry: positive entry expired
$raw = gm_avatars::cache_serialize(['image/png', $png], $now - 1209600 - 10);
check('expired hit returns null', null, gm_avatars::cache_unserialize($raw, $now));

// expiry: positive entry still fresh after 1 day
$raw = gm_avatars::cache_serialize(['image/png', $png], $now);
check('fresh hit survives a day', 'image/png', gm_avatars::cache_unserialize($raw, $now + 86400)[0] ?? null);

// expiry: negative entry expires after 1 day
$raw = gm_avatars::cache_serialize(null, $now - 86400 - 10);
check('expired negative returns null', null, gm_avatars::cache_unserialize($raw, $now));

// garbage input
check('garbage cache content returns null', null, gm_avatars::cache_unserialize('no-newline-here', $now));
check('broken meta returns null', null, gm_avatars::cache_unserialize("{broken\nbody", $now));

// photo data normalization (contact photos may be arrays, raw binary or base64)
check('photo raw binary passthrough', $png, gm_avatars::decode_photo_data($png));
check('photo base64 decoded', $png, gm_avatars::decode_photo_data(base64_encode($png)));
check('photo array with data key', $png, gm_avatars::decode_photo_data(['data' => $png]));
check('photo plain array first element', $png, gm_avatars::decode_photo_data([$png]));
check('photo base64 inside array', $png, gm_avatars::decode_photo_data([base64_encode($png)]));
check('photo null rejected', null, gm_avatars::decode_photo_data(null));
check('photo empty string rejected', null, gm_avatars::decode_photo_data(''));
check('photo non-string rejected', null, gm_avatars::decode_photo_data(42));

if ($failures) {
    exit(1);
}
