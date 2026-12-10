<?php
/** Testhulp: inhoud die past bij de bestandsnaam (zoals een echte backup begint). */
function rr_fake_content(string $name, int $bytes = 10): string {
    $n = strtolower($name);
    $pad = function (string $head) use ($bytes) { return $head . str_repeat('x', max(0, $bytes - strlen($head))); };
    if (preg_match('#\.(tar\.gz|tgz|gz)$#', $n)) return $pad("\x1f\x8b\x08\x00");
    if (preg_match('#\.(zip|sql\.zip)$#', $n))  return $pad("PK\x03\x04");
    if (preg_match('#\.tar\.bz2$#', $n))        return $pad('BZh9');
    if (preg_match('#\.tar$#', $n))             return $pad(str_repeat("\0", 257) . "ustar\0");
    if (preg_match('#\.wpress$#', $n))          return $pad(str_pad('package.json', 255, "\0") . str_pad('123', 14, "\0") . str_repeat("\0", 20));
    if (preg_match('#\.daf$#', $n))             return $pad('<A><V>1.0</V>');
    if (preg_match('#\.sql$#', $n))             return $pad("-- MySQL dump 10.13\n");
    return str_repeat('x', $bytes);
}
