<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
use PWire\NativeBlocks\QuickForm\Blocklist as B;
$m = new B\Matcher("\xEF\xBB\xBFSEO spam\r\na.b+c\n#literal\rÉCOLE\n東京\nKELVIN\n123\nseo SPAM\n", "local term\n", "seo SPAM\n");
check($m->count() === 7, 'dedupe, BOM, line endings and exclusion');
check($m->match(['message'=>'seo spam']) === null, 'excluded');
check($m->match(['email'=>'person@a.b+c.test'])['term'] === 'a.b+c', 'literal punctuation');
check($m->match(['email'=>'person@axbccc.test']) === null, 'not regex');
check($m->match(['message'=>'#LITERAL'])['term'] === '#literal', 'hash literal');
check($m->match(['message'=>'école'])['term'] === 'ÉCOLE', 'Unicode case');
check($m->match(['message'=>'東京'])['term'] === '東京', 'Unicode literal');
check($m->match(['message'=>'Kelvin'])['term'] === 'KELVIN', 'Unicode folding ASCII term');
check($m->match(['message'=>'123'])['term'] === '123', 'numeric term');
check($m->match(['message'=>'local TERM #literal'])['source'] === 'local', 'local precedence');
check($m->match(['message'=>'nothing', 'email'=>'']) === null, 'clean');
check($m->match(['message'=>[], 'email'=>null]) === null, 'nonstring');
check((new B\Matcher('Kelvin'))->match(['message'=>'kelvin'])['term'] === 'Kelvin', 'Unicode rule ASCII field');
check((new B\Matcher("ÉCOLE\nother", '', "école"))->match(['message'=>'école OTHER'])['term'] === 'other', 'Unicode exclusion does not hide other match');
check((new B\Matcher("abc\nxyz", '', 'abc'))->match(['message'=>'abc xyz'])['term'] === 'xyz', 'excluded first, second hit');
check((new B\Matcher(''))->match(['message'=>'nothing']) === null, 'empty');
$large = new B\Matcher(fixture(8000));
check($large->match(['message'=>'plain benign message']) === null, 'large clean');
check($large->match(['message'=>'ézz00000000rule']) !== null, 'large Unicode hit');
check($large->match(['message'=>'Café benign message']) === null, 'large Unicode clean');
check((new B\Matcher('needle'))->match(['message'=>str_repeat('abc ', 1400).'NEEDLE'])['term'] === 'needle', 'long field prefix hit');
check((new B\Matcher('s'))->match(['message'=>'ſ'])['term'] === 's', 'long s case equivalence');
check((new B\Matcher('a'))->match(['message'=>str_repeat('b', 200).'A'])['term'] === 'a', 'short rule bypasses prefix filter');
check((new B\Matcher("zulu\nalpha\n".fixture(8000)))->match(['message'=>'alpha zulu'])['term'] === 'zulu', 'ASCII prefilter preserves original rule order');
check((new B\Matcher('ÉCOLE'))->match(['message'=>"\xFFÉCOLE"])['term'] === 'ÉCOLE', 'malformed UTF-8 byte fallback');
$unicode = new B\Matcher('ÉCOLE');
$limit = ini_get('pcre.backtrack_limit');
ini_set('pcre.backtrack_limit', '0');
try {
    if (@preg_match(B\literal_pattern('ÉCOLE'), 'école') === false) {
        $failed = false;
        try {
            $unicode->match(['message'=>'école']);
        } catch (RuntimeException $error) {
            $failed = $error->getMessage() === 'blocklist_pcre_error';
        }
        check($failed, 'PCRE resource errors are surfaced');
    }
} finally {
    ini_set('pcre.backtrack_limit', $limit);
}
// Differential test: optimized matcher must agree with escaped per-rule PCRE for valid UTF-8.
$pool = ['abc','a.b','école','東京','KELVIN','ſpam','x','123','[x]','áé','ß'];
foreach (['nope','ABC','a.b','axb','École','東京','Kelvin','SPAM','ß','123','[X]',str_repeat('z', 500).'ABC',str_repeat('é', 150).'東京'] as $value) {
    foreach ($pool as $rule) {
        $expected = preg_match(B\literal_pattern($rule), $value) === 1;
        check(((new B\Matcher($rule))->match(['message'=>$value]) !== null) === $expected, 'reference agreement');
    }
}
check(empty($GLOBALS['reads']), 'pure matcher no DB');
$GLOBALS['options'][B\DATA_OPTION] = fixture(8000);
$GLOBALS['options'][B\STATE_OPTION] = ['sha256'=>hash('sha256', $GLOBALS['options'][B\DATA_OPTION])];
$GLOBALS['options'][B\ADDITIONS_OPTION] = 'local test';
$s = B\load_matcher();
check($s['upstream_available'] && $s['matcher']->count() === 8001, 'snapshot valid');
$n = count($GLOBALS['reads']);
check(B\load_matcher()['matcher'] === $s['matcher'] && count($GLOBALS['reads']) === $n, 'one load per site');
$GLOBALS['blog_id'] = 2;
$GLOBALS['options'][B\STATE_OPTION] = ['sha256'=>'wrong'];
$s = B\load_matcher();
check(!$s['upstream_available'] && $s['matcher']->count() === 1, 'invalid upstream fails open, local retained');
check(empty($GLOBALS['http_calls']), 'never HTTP');
echo 'Matcher: ' . $GLOBALS['assertions'] . " assertions passed\n";
