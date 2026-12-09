<?php
declare(strict_types=1);

// Ephemeral qualification keys: never use this generator as production key storage.
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($key === false || !openssl_pkey_export($key, $pem)) {
    throw new RuntimeException('Cannot generate fixture DKIM key');
}
$public = openssl_pkey_get_details($key)['key'];
$encoded = str_replace(["-----BEGIN PUBLIC KEY-----", "-----END PUBLIC KEY-----", "\r", "\n"], '', $public);
if (file_put_contents('/keys/dkim.pem', $pem) === false || !chmod('/keys/dkim.pem', 0400)
    || file_put_contents('/keys/public.txt', 'v=DKIM1; k=rsa; p=' . $encoded) === false) {
    throw new RuntimeException('Cannot save qualification keys');
}
$csr = openssl_csr_new(['commonName' => 'qualification.example.test'], $key, ['digest_alg' => 'sha256']);
$cert = $csr === false ? false : openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
if ($cert === false || file_put_contents('/keys/unsigned.eml', "Content-Type: text/html; charset=utf-8\r\n"
    . "Content-Transfer-Encoding: 7bit\r\n\r\n<a href=\"https://original.example.test/path\">Signed</a>\r\n") === false
    || !openssl_pkcs7_sign('/keys/unsigned.eml', '/keys/signed.eml', $cert, $key, [], PKCS7_DETACHED | PKCS7_BINARY)) {
    throw new RuntimeException('Cannot create cryptographically valid S/MIME fixture');
}
