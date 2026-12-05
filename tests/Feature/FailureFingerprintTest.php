<?php

namespace Laravel\Horizon\Tests\Feature;

use Exception;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\Tests\IntegrationTest;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

class FailureFingerprintTest extends IntegrationTest
{
    public function test_the_fingerprint_hashes_the_job_exception_class_message_and_frame()
    {
        $fingerprint = new FailureFingerprint('App\Jobs\SendInvoice', RuntimeException::class, ' Card declined ', 'app/Jobs/SendInvoice.php:12');

        $this->assertSame(sha1('App\Jobs\SendInvoice|RuntimeException|Card declined|app/Jobs/SendInvoice.php:12'), $fingerprint->hash);
        $this->assertSame(' Card declined ', $fingerprint->message);
        $this->assertSame('Card declined', $fingerprint->normalized);
    }

    public function test_each_part_changes_the_fingerprint()
    {
        $hashes = collect([
            ['App\Jobs\SendInvoice', RuntimeException::class, 'Card declined', 'app/Jobs/SendInvoice.php:12'],
            ['App\Jobs\Refund', RuntimeException::class, 'Card declined', 'app/Jobs/SendInvoice.php:12'],
            ['App\Jobs\SendInvoice', Exception::class, 'Card declined', 'app/Jobs/SendInvoice.php:12'],
            ['App\Jobs\SendInvoice', RuntimeException::class, 'Card expired', 'app/Jobs/SendInvoice.php:12'],
            ['App\Jobs\SendInvoice', RuntimeException::class, 'Card declined', 'app/Jobs/SendInvoice.php:13'],
        ])->map(fn ($parts) => (new FailureFingerprint(...$parts))->hash);

        $this->assertCount(5, $hashes->unique());
    }

    #[DataProvider('messages')]
    public function test_variable_parts_of_messages_are_replaced($message, $expected)
    {
        $this->assertSame($expected, FailureFingerprint::normalize($message));
    }

    public static function messages()
    {
        return [
            'uuid' => ['Order 9b2f7c1e-3a4d-4e5f-8a9b-0c1d2e3f4a5b not found', 'Order {uuid} not found'],
            'upper case uuid' => ['Lock 9B2F7C1E-3A4D-4E5F-8A9B-0C1D2E3F4A5B held', 'Lock {uuid} held'],
            'hex string' => ['Commit 3f9a2b7c1d not found', 'Commit {hex} not found'],
            'hex string with 0x' => ['Bad pointer 0x7ffd', 'Bad pointer {hex}'],
            'short hex string' => ['Commit 3f9a2b7 not found', 'Commit 3f9a2b7 not found'],
            'word of hex letters' => ['Fallback to deadbeefcafe', 'Fallback to deadbeefcafe'],
            'url' => ['GET https://api.stripe.com/v1/charges/ch_3f9a2b7c1d?expand=1 was refused', 'GET {url} was refused'],
            'url in parentheses' => ['Timed out (redis://cache.internal:6379/0)', 'Timed out ({url})'],
            'url with credentials' => ['Refused mysql://forge:secret@db.internal/app', 'Refused {url}'],
            'email' => ['User ada.lovelace+test@example.co.uk is banned', 'User {email} is banned'],
            'ipv4' => ['Connection to 10.0.12.7 refused', 'Connection to {ip} refused'],
            'ipv4 with port' => ['Connection to 127.0.0.1:6379 refused', 'Connection to {ip} refused'],
            'ipv6' => ['Blocked 2001:db8::ff00:42:8329 and fe80::1', 'Blocked {ip} and {ip}'],
            'full ipv6' => ['Blocked 2001:0db8:85a3:0000:0000:8a2e:0370:7334', 'Blocked {ip}'],
            'loopback ipv6' => ['Listening on ::1', 'Listening on {ip}'],
            'static method is no ipv6' => ['Call to undefined method App\\Models\\Feed::add()', 'Call to undefined method App\\Models\\Feed::add()'],
            'time is no ipv6' => ['Expired at 10:30:00', 'Expired at {n}:{n}:{n}'],
            'double quoted string' => ['Unknown status "on hold" for invoice', 'Unknown status "{str}" for invoice'],
            'escaped quote in double quoted string' => ['Bad JSON "{\\"a\\": true}" given', 'Bad JSON "{str}" given'],
            'single quoted string' => ["Unknown column 'nickname' in 'field list'", "Unknown column '{str}' in '{str}'"],
            'apostrophes' => ["Can't find the user's invoice", "Can't find the user's invoice"],
            'unix path' => ['file_put_contents(/var/www/storage/app/report.csv): Failed to open stream', 'file_put_contents({path}): Failed to open stream'],
            'relative path' => ['Missing ./storage/framework/views directory', 'Missing {path} directory'],
            'home path' => ['Missing ~/.ssh/known_hosts file', 'Missing {path} file'],
            'path holding an id' => ['Missing /srv/releases/3f9a2b7c1d/.env', 'Missing {path}'],
            'windows path' => ['Unable to write C:\\inetpub\\wwwroot\\storage\\app.log here', 'Unable to write {path} here'],
            'class name is no path' => ['Target [App\\Contracts\\Billing] is not instantiable', 'Target [App\\Contracts\\Billing] is not instantiable'],
            'fraction is no path' => ['Disk is 3/4 full and/or slow', 'Disk is {n}/{n} full and/or slow'],
            'number' => ['Order 1234 not found', 'Order {n} not found'],
            'decimal number' => ['Timed out after 30.5 seconds', 'Timed out after {n} seconds'],
            'error codes' => ['SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry', 'SQLSTATE[{n}]: Integrity constraint violation: {n} Duplicate entry'],
            'number after an underscore or dash' => ['Lock order_42 and order-43 failed', 'Lock order_{n} and order-{n} failed'],
            'numbers inside words' => ['Charset utf8mb4 needs sha1, v2 and HY000', 'Charset utf8mb4 needs sha1, v2 and HY000'],
            'everything at once' => [
                "Job 7 for ada@example.com failed: GET https://api.acme.test/u/7 said 'busy' from 10.0.0.1 at /srv/app/x.php line 12",
                "Job {n} for {email} failed: GET {url} said '{str}' from {ip} at {path} line {n}",
            ],
        ];
    }

    public function test_configured_normalizers_run_after_the_built_in_ones_and_invalid_ones_are_skipped()
    {
        config(['horizon.failure_groups.normalizers' => [
            '/order #\w+/i' => 'order #{id}',
            '/[unclosed/' => '{broken}',
            '/\{n\} items/' => '{count}',
        ]]);

        $this->assertSame('order #{id} has {count}', FailureFingerprint::normalize('Order #AB12x has 3 items'));
    }

    public function test_the_fingerprint_of_an_exception_uses_its_class_message_and_first_frame_outside_vendor()
    {
        $exception = $this->exceptionThrownAt([
            ['file' => base_path('vendor/guzzlehttp/guzzle/src/Client.php'), 'line' => 20],
            ['file' => base_path('vendor/laravel/framework/src/Illuminate/Http/Client/PendingRequest.php'), 'line' => 30],
            ['function' => 'call_user_func'],
            ['file' => base_path('app/Services/Billing.php'), 'line' => 41],
            ['file' => base_path('app/Jobs/SendInvoice.php'), 'line' => 12],
        ], 'Card declined');

        $fingerprint = FailureFingerprint::for('App\Jobs\SendInvoice', $exception);

        $this->assertSame(RuntimeException::class, $fingerprint->exception);
        $this->assertSame('Card declined', $fingerprint->message);
        $this->assertSame('app/Services/Billing.php:41', $fingerprint->frame);
        $this->assertSame(sha1('App\Jobs\SendInvoice|RuntimeException|Card declined|app/Services/Billing.php:41'), $fingerprint->hash);
    }

    public function test_the_frame_is_where_the_exception_was_thrown_when_that_is_outside_vendor()
    {
        $exception = $this->exceptionThrownAt([
            ['file' => base_path('app/Jobs/SendInvoice.php'), 'line' => 12],
            ['file' => base_path('vendor/laravel/framework/src/Illuminate/Queue/Worker.php'), 'line' => 30],
        ]);

        $this->assertSame('app/Jobs/SendInvoice.php:12', FailureFingerprint::frame($exception));
    }

    public function test_frames_outside_the_application_keep_their_path_and_vendor_frames_anywhere_are_skipped()
    {
        $exception = $this->exceptionThrownAt([
            ['file' => '/opt/packages/vendor/acme/sdk/src/Client.php', 'line' => 5],
            ['file' => 'C:\\www\\vendor\\acme\\sdk\\src\\Client.php', 'line' => 6],
            ['file' => '/opt/packages/acme/src/Client.php', 'line' => 7],
        ]);

        $this->assertSame('/opt/packages/acme/src/Client.php:7', FailureFingerprint::frame($exception));
    }

    public function test_the_frame_is_empty_when_every_frame_is_in_vendor()
    {
        $exception = $this->exceptionThrownAt([
            ['file' => base_path('vendor/laravel/framework/src/Illuminate/Queue/Worker.php'), 'line' => 30],
        ]);

        $this->assertSame('', FailureFingerprint::frame($exception));
    }

    /**
     * Make an exception thrown at the first of the given frames, called from the others.
     *
     * @param  array  $frames
     * @param  string  $message
     * @return \RuntimeException
     */
    protected function exceptionThrownAt(array $frames, $message = 'Failed')
    {
        $exception = new RuntimeException($message);

        $throwSite = array_shift($frames);

        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, $throwSite['file']);
        (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, $throwSite['line']);
        (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, $frames);

        return $exception;
    }
}
