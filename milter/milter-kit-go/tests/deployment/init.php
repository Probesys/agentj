<?php
declare(strict_types=1);
foreach (['/source','/run/milter-kit-go'] as $path) {
    if (!chown($path,10001) || !chmod($path,0700)) { throw new RuntimeException('Cannot initialize owned runtime directory'); }
}
if (!chown('/keys/dkim.pem',10001) || !chmod('/keys/dkim.pem',0400)) { throw new RuntimeException('Cannot protect fixture key'); }
