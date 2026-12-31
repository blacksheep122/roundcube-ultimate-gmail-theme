<?php

// Standalone unit checks for the BODYSTRUCTURE inspector. Run: php tests/attachment-indicator.php

abstract class rcube_plugin
{
    abstract public function init();
}

require dirname(__DIR__) . '/plugins/attachment_indicator/attachment_indicator.php';

function leaf_part(string $type, string $subtype, $params = null, $disposition = null): array
{
    $part = [$type, $subtype, $params, null, null, 'base64', 1000];

    if ($type === 'text') {
        $part[] = 10; // line count
    }

    $part[] = null; // md5
    $part[] = $disposition;

    return $part;
}

function multipart_part(string $subtype, array ...$parts): array
{
    return array_merge($parts, [$subtype, null]);
}

$failures = 0;

function check_part(string $name, array $structure, bool $expected): void
{
    global $failures;

    $actual = attachment_indicator::bodystructure_has_attachment($structure);

    if ($actual !== $expected) {
        $failures++;
        echo "FAIL {$name}: expected " . var_export($expected, true)
            . ', got ' . var_export($actual, true) . "\n";
        return;
    }

    echo "PASS {$name}\n";
}

$plain = leaf_part('text', 'plain', ['charset', 'UTF-8']);
$html = leaf_part('text', 'html', ['charset', 'UTF-8']);

check_part(
    'multipart/mixed containing only plain and HTML bodies',
    multipart_part('mixed', multipart_part('alternative', $plain, multipart_part('related', $html))),
    false
);

check_part(
    'application part in multipart/mixed without Content-Disposition',
    multipart_part(
        'mixed',
        multipart_part('alternative', $plain, $html),
        leaf_part('application', 'pdf')
    ),
    true
);

check_part(
    'named image in multipart/related',
    multipart_part(
        'mixed',
        multipart_part(
            'alternative',
            $plain,
            multipart_part('related', $html, leaf_part('image', 'jpeg', ['name', 'photo.jpg']))
        )
    ),
    true
);

check_part(
    'bare cryptographic signature is not a file attachment',
    multipart_part('signed', $plain, leaf_part('application', 'pgp-signature')),
    false
);

check_part(
    'explicit text attachment',
    multipart_part(
        'mixed',
        $plain,
        leaf_part('text', 'plain', ['charset', 'UTF-8'], ['attachment', ['filename', 'log.txt']])
    ),
    true
);

check_part(
    'calendar part without attachment disposition',
    multipart_part('mixed', multipart_part('alternative', $plain, $html), leaf_part('text', 'calendar', ['method', 'REQUEST'])),
    true
);

check_part(
    'RFC2231 filename parameter',
    multipart_part(
        'mixed',
        $plain,
        leaf_part('application', 'pdf', null, ['attachment', ['filename*0*', 'utf-8\'\'file.pdf']])
    ),
    true
);

if ($failures) {
    exit(1);
}
