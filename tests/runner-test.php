<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
same([8, 4], [PHP_MAJOR_VERSION, PHP_MINOR_VERSION], 'Supported suite PHP version');
expect(extension_loaded('curl'), 'cURL extension must load for transport option tests');
if (getenv('PAYMENTER_TEST_NATIVE_EXTENSIONS')) {
    foreach (['gd', 'intl', 'mbstring', 'bcmath', 'curl', 'sqlite3', 'zip'] as $extension) {
        expect(extension_loaded($extension), 'Native extension must load: '.$extension);
    }
}
same('0', ini_get('allow_url_fopen'), 'URL streams disabled');
same('1', ini_get('zend.exception_ignore_args'), 'Exception arguments hidden');
foreach (['curl_exec', 'curl_multi_exec', 'fsockopen', 'stream_socket_client', 'exec', 'proc_open'] as $function) {
    expect(!function_exists($function), 'Network/process function must be disabled');
}
// A failed comparison names enum cases (JSON writes both as 0) and survives a serializer that throws.
enum RunnerAssertionCase { case Applied; case Failed; }
$failure = static function (callable $check): string {
    try { $check(); } catch (RuntimeException $e) { return $e->getMessage(); }
    throw new RuntimeException('The comparison should have failed');
};
$text = $failure(fn() => same([RunnerAssertionCase::Applied], [RunnerAssertionCase::Failed], 'Cases'));
expect(str_contains($text, 'RunnerAssertionCase::Applied') && str_contains($text, 'RunnerAssertionCase::Failed'), 'Failure names both enum cases');
$broken = new class implements JsonSerializable { public function jsonSerialize(): mixed { throw new LogicException('bad cast'); } };
expect(str_starts_with($failure(fn() => same(null, $broken, 'Broken')), "Broken\nexpected: null"), 'A throwing serializer keeps the failed assertion');
echo "Runner: PHP 8.4 and offline guards passed.\n";
