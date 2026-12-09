<?php

declare(strict_types=1);

$sdkRoot = dirname(__DIR__, 3) . '/milter-kit-php';
require $sdkRoot . '/src/transfer.php';

// Deterministic codec properties. These are byte tests, not charset conversion.
$samples = ['', 'x', '-', '--', str_repeat('-', 200), "--outer\r\n--inner--",
    "trailing space \r\ntab\t\r\n", "\x00\xff\xc3\xa9\xe9\r\n", "bare\nnewline\rCR", "=\r\n=3D"];
for ($length = 1; $length <= 160; ++$length) {
    $samples[] = str_repeat('x', $length) . "\r\n" . str_repeat('-', $length) . 'tail';
}
$bytes = '';
for ($byte = 0; $byte < 256; ++$byte) {
    $bytes .= chr($byte);
}
$samples[] = $bytes;
$count = 0;
foreach (['base64', 'quoted-printable'] as $encoding) {
    foreach ($samples as $sample) {
        $encoded = encodeDisplayHTML($sample, $encoding, '');
        if (decodeDisplayHTML($encoded, $encoding) !== $sample) {
            throw new RuntimeException("$encoding byte round-trip failed at sample $count");
        }
        foreach (explode("\r\n", $encoded) as $line) {
            if (strlen($line) > 76 || str_starts_with($line, '--')) {
                throw new RuntimeException('Encoded line too long or MIME delimiter exposed');
            }
        }
        ++$count;
    }
}
echo "PASS: $count transfer-codec byte round-trips and MIME-safe line checks\n";

$identityCount = 0;
foreach (['7bit', '8bit'] as $encoding) {
    $valid = ['', 'x', "line \t\r\nnext", '--not-an-enclosing-boundary', str_repeat('x', 998),
        "first\r\n" . str_repeat('x', 998) . "\r\nlast"];
    if ($encoding === '8bit') {
        $valid[] = "caf\xe9 \xc3\xa9 \x80\xff";
    }
    foreach ($valid as $sample) {
        if (decodeDisplayHTML($sample, $encoding) !== $sample || encodeDisplayHTML($sample, $encoding, '') !== $sample) {
            throw new RuntimeException('Identity codec changed original bytes');
        }
        ++$identityCount;
    }
    $invalid = ["nul\x00", "bare\rCR", "bare\nLF", str_repeat('x', 999),
        "first\r\n" . str_repeat('x', 999) . "\r\nlast"];
    if ($encoding === '7bit') {
        $invalid[] = "high\x80";
    }
    foreach ($invalid as $sample) {
        foreach ([static fn(string $body) => decodeDisplayHTML($body, $encoding),
            static fn(string $body) => encodeDisplayHTML($body, $encoding, '')] as $codec) {
            try {
                $codec($sample);
            } catch (RuntimeException) {
                ++$identityCount;
                continue;
            }
            throw new RuntimeException('Identity codec accepted invalid bytes');
        }
    }
}
echo "PASS: $identityCount identity-codec preservation/rejection checks\n";
