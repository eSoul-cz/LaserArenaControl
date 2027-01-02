<?php

declare(strict_types=1);

const MW = 'man_vs_woman_suffixes.txt';

$contents = file_get_contents(MW);
assert(is_string($contents));
$mw = unserialize($contents, ['allowed_classes' => false]);

function mw(string $suffix, string $gender): void {
    global $mw;
    $mw[$suffix] = $gender;
    update(MW, $mw);
}

function man(string $suffix): void {
    mw($suffix, 'm');
}

function woman(string $suffix): void {
    mw($suffix, 'w');
}

/**
 * @param  string  $file
 * @param  array<string, mixed>  $data
 * @return void
 */
function update(string $file, array $data): void {
    file_put_contents($file, serialize($data));
}
