<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
use PWire\NativeBlocks\QuickForm\Blocklist as B;
$path = $argv[1] ?? null;
$raw = $path ? file_get_contents($path) : fixture();
if (!is_string($raw)) throw new RuntimeException('Unable to read input');
$info = B\inspect_download($raw);
if (isset($info['error'])) throw new RuntimeException('Invalid input: ' . $info['error']);
$base = memory_get_usage(false);
$start = hrtime(true);
$m = new B\Matcher($raw);
printf("Source: %s\nPHP: %s; PCRE JIT: %s\nRaw bytes: %d; lines: %d; effective rules: %d\nSHA-256: %s\nPreparation: %.2f ms; retained heap delta: %.2f MiB\n", $path ?: 'SYNTHETIC (not upstream)', PHP_VERSION, ini_get('pcre.jit'), $info['bytes'], $info['terms'], $m->count(), $info['sha256'], (hrtime(true)-$start)/1e6, (memory_get_usage(false)-$base)/1048576);
$max_ascii = str_repeat('Please help with a dripping pipe under our sink. ', 350);
$max_unicode = str_repeat('Bonjour, nous avons une fuite d’eau dans la cuisine. ', 340);
$max_unicode = substr($max_unicode, 0, 16384);
if (!preg_match('//u', $max_unicode)) throw new RuntimeException('Invalid maximum-size benchmark fixture.');
$cases = [
    'short ASCII' => ['email'=>'customer@example.invalid','message'=>'Please help with a dripping pipe under our sink.'],
    'long ASCII' => ['email'=>'customer@example.invalid','message'=>str_repeat('Please help with a dripping pipe under our sink. ', 110)],
    'short Unicode' => ['email'=>'customer@example.invalid','message'=>'Bonjour, nous avons une fuite d’eau dans la cuisine.'],
    'long Unicode' => ['email'=>'customer@example.invalid','message'=>str_repeat('Bonjour, nous avons une fuite d’eau dans la cuisine. ', 100)],
    '16 KiB ASCII' => ['email'=>'customer@example.invalid','message'=>substr($max_ascii, 0, 16384)],
    '16 KiB Unicode' => ['email'=>'customer@example.invalid','message'=>$max_unicode],
];
if ($path) {
    $cases['common business terms'] = ['message'=>'Our marketing department needs a phone number for the building manager.'];
    $cases['legitimate link'] = ['message'=>'Here is a photo of the leaking pipe: https://bit.ly/example'];
    $cases['ordinary email domain'] = ['email'=>'customer@gmail.com', 'message'=>'The drain is overflowing.'];
}
if (!$path) $cases['late match'] = ['email'=>'customer@example.invalid','message'=>'zz000105d1rule'];
foreach ($cases as $label=>$fields) {
    $start=hrtime(true); $hit=$m->match($fields); $cold=(hrtime(true)-$start)/1e6;
    $times=[];
    for ($i=0;$i<10;$i++) { $start=hrtime(true); $m->match($fields); $times[]=(hrtime(true)-$start)/1e6; }
    sort($times);
    printf("%-15s %s; first %.2f ms; median %.2f ms; max %.2f ms\n", $label, $hit ? 'match ' . json_encode($hit['term'], JSON_UNESCAPED_UNICODE) : 'no match', $cold, ($times[4]+$times[5])/2, max($times));
}
printf("Peak allocated memory: %.2f MiB; peak heap: %.2f MiB\n",memory_get_peak_usage(true)/1048576,memory_get_peak_usage(false)/1048576);
