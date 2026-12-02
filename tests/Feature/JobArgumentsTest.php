<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobArguments;
use Laravel\Horizon\Tests\Feature\Fixtures\FakeModel;
use Laravel\Horizon\Tests\IntegrationTest;

class JobArgumentsTest extends IntegrationTest
{
    public function test_properties_of_every_visibility_are_captured_without_queue_properties()
    {
        $job = (new Jobs\JobWithArguments('INV-1', 10, 'secret'))
            ->onConnection('redis')
            ->onQueue('emails')
            ->delay(5)
            ->through([]);

        $this->assertSame([
            'invoice' => 'INV-1',
            'amount' => 10,
            'password' => '[hidden]',
        ], JobArguments::for($job));
    }

    public function test_ignored_properties_are_not_captured()
    {
        config(['horizon.job_arguments.ignored' => ['amount']]);

        $this->assertSame([
            'invoice' => 'INV-1',
            'password' => '[hidden]',
        ], JobArguments::for(new Jobs\JobWithArguments('INV-1', 10, 'secret')));
    }

    public function test_hidden_arguments_are_masked_at_any_depth_ignoring_case_and_separators()
    {
        $arguments = JobArguments::for((object) [
            'Password' => 'p',
            'user' => [
                'name' => 'Ada',
                'apiKey' => 'k',
                'profile' => (object) [
                    'ACCESS_TOKEN' => 't',
                    'creditCardNumber' => '4242',
                    'city' => 'London',
                ],
            ],
            'Authorization' => ['scheme' => 'Bearer', 'value' => 'x'],
            'note' => 'visible',
        ]);

        $this->assertSame([
            'Password' => '[hidden]',
            'user' => [
                'name' => 'Ada',
                'apiKey' => '[hidden]',
                'profile' => [
                    'ACCESS_TOKEN' => '[hidden]',
                    'creditCardNumber' => '[hidden]',
                    'city' => 'London',
                ],
            ],
            'Authorization' => '[hidden]',
            'note' => 'visible',
        ], $arguments);
    }

    public function test_hidden_names_are_matched_without_case_or_separators()
    {
        $arguments = new JobArguments;

        $this->assertTrue($arguments->isHidden('password'));
        $this->assertTrue($arguments->isHidden('new_PASSWORD_confirmation'));
        $this->assertTrue($arguments->isHidden('x-api-key'));
        $this->assertTrue($arguments->isHidden('Credit-Card'));
        $this->assertTrue($arguments->isHidden("pass\xffword"));
        $this->assertFalse($arguments->isHidden('invoice'));
        $this->assertFalse($arguments->isHidden('monkey'));
        $this->assertFalse($arguments->isHidden('keyword'));
        $this->assertFalse($arguments->isHidden(0));
    }

    public function test_default_hidden_list_covers_common_credential_names()
    {
        $arguments = new JobArguments;

        foreach ([
            'passphrase', 'dbPwd', 'awsCredentials', 'bearerValue', 'cookieJar',
            'sessionId', 'basicAuth', 'accessKeyId', 'webhookSigningKey',
        ] as $name) {
            $this->assertTrue($arguments->isHidden($name), $name);
        }
    }

    public function test_nested_objects_never_expose_private_or_protected_properties()
    {
        $id = Queue::push(new Jobs\JobWithArguments(new Jobs\FakeApiClient, 10, 'secret'));

        $stored = app(JobRepository::class)->getJobs([$id])->first()->arguments;

        $this->assertStringNotContainsString('abc', $stored);
        $this->assertStringNotContainsString('api.example.com', $stored);
        $this->assertSame(['class' => Jobs\FakeApiClient::class], json_decode($stored, true)['invoice']);
    }

    public function test_public_properties_of_nested_objects_are_captured_and_masked()
    {
        $this->assertSame([
            'customer' => [
                'name' => 'Ada',
                'sessionId' => '[hidden]',
                'client' => ['class' => Jobs\FakeApiClient::class],
            ],
        ], JobArguments::for((object) ['customer' => new Jobs\FakeCustomerData]));
    }

    public function test_custom_hidden_list_replaces_the_default_list()
    {
        config(['horizon.job_arguments.hidden' => ['SSN', '', '_']]);

        $this->assertSame([
            'password' => 'p',
            'customer_ssn' => '[hidden]',
            'name' => 'Ada',
        ], JobArguments::for((object) ['password' => 'p', 'customer_ssn' => '123', 'name' => 'Ada']));
    }

    public function test_nested_values_are_limited_by_depth()
    {
        config(['horizon.job_arguments.max_depth' => 2]);

        $this->assertSame([
            'list' => ['a' => '[array]', 'b' => 1],
            'object' => ['child' => '[stdClass]'],
            'scalar' => 1,
        ], JobArguments::for((object) [
            'list' => ['a' => ['c' => 1], 'b' => 1],
            'object' => (object) ['child' => (object) ['value' => 1]],
            'scalar' => 1,
        ]));
    }

    public function test_depth_has_a_hard_cap_when_not_limited()
    {
        config(['horizon.job_arguments.max_depth' => 0, 'horizon.job_arguments.max_length' => 0]);

        $value = 'leaf';

        for ($i = 0; $i < 25; $i++) {
            $value = ['next' => $value];
        }

        $arguments = JobArguments::for((object) ['nested' => $value]);

        $this->assertSame('[array]', data_get($arguments, 'nested'.str_repeat('.next', 19)));
    }

    public function test_recursive_objects_are_not_followed()
    {
        config(['horizon.job_arguments.max_depth' => 0]);

        $parent = (object) ['name' => 'parent'];
        $parent->child = (object) ['parent' => $parent];

        $this->assertSame([
            'node' => ['name' => 'parent', 'child' => ['parent' => '[recursion]']],
        ], JobArguments::for((object) ['node' => $parent]));
    }

    public function test_arrays_are_limited_by_item_count()
    {
        config(['horizon.job_arguments.max_items' => 3]);

        $this->assertSame([
            'ids' => [1, 2, 3, '...' => 2],
            'small' => [1, 2, 3],
        ], JobArguments::for((object) ['ids' => [1, 2, 3, 4, 5], 'small' => [1, 2, 3]]));

        config(['horizon.job_arguments.max_items' => 0]);

        $this->assertCount(30, JobArguments::for((object) ['ids' => range(1, 30)])['ids']);
    }

    public function test_strings_are_limited_by_length()
    {
        $arguments = JobArguments::for((object) ['body' => str_repeat('é', 300), 'short' => 'abc']);

        $this->assertSame(str_repeat('é', 200).'...', $arguments['body']);
        $this->assertSame('abc', $arguments['short']);

        config(['horizon.job_arguments.max_string' => 0]);

        $this->assertSame(str_repeat('a', 300), JobArguments::for((object) ['body' => str_repeat('a', 300)])['body']);
    }

    public function test_trailing_arguments_are_dropped_when_the_encoded_set_is_too_long()
    {
        config(['horizon.job_arguments.max_length' => 100]);

        $arguments = JobArguments::for((object) [
            'first' => str_repeat('a', 40),
            'second' => str_repeat('b', 40),
            'third' => 'c',
        ]);

        $this->assertSame(['first' => str_repeat('a', 40), '__truncated' => true], $arguments);
        $this->assertLessThanOrEqual(100, strlen(json_encode($arguments)));

        config(['horizon.job_arguments.max_length' => 0]);

        $this->assertCount(3, JobArguments::for((object) [
            'first' => str_repeat('a', 40),
            'second' => str_repeat('b', 40),
            'third' => 'c',
        ]));
    }

    public function test_models_are_reduced_to_their_class_and_key()
    {
        $first = new FakeModel;
        $first->id = 1;
        $first->password = 'secret';

        $second = new FakeModel;
        $second->id = 2;

        $this->assertSame([
            'model' => ['class' => FakeModel::class, 'key' => 1],
            'models' => [
                ['class' => FakeModel::class, 'key' => 1],
                ['class' => FakeModel::class, 'key' => 2],
            ],
        ], JobArguments::for((object) [
            'model' => $first,
            'models' => new EloquentCollection([$first, $second]),
        ]));
    }

    public function test_mailables_are_unwrapped()
    {
        $job = new SendQueuedMailable(new Jobs\MailableWithArguments('INV-1', 'abc'));

        $this->assertSame([
            'invoice' => 'INV-1',
            'apiToken' => '[hidden]',
        ], JobArguments::for($job));
    }

    public function test_notifications_are_unwrapped_with_their_notifiables()
    {
        $user = new FakeModel;
        $user->id = 7;

        $job = new SendQueuedNotifications($user, new Jobs\NotificationWithArguments('INV-1'), ['mail']);

        $this->assertSame([
            'invoice' => 'INV-1',
            'notifiables' => [['class' => FakeModel::class, 'key' => 7]],
        ], JobArguments::for($job));
    }

    public function test_arguments_are_not_captured_for_encrypted_jobs()
    {
        $this->assertNull(JobArguments::for(new Jobs\EncryptedJobWithArguments('INV-1')));
    }

    public function test_arguments_are_not_captured_when_disabled()
    {
        config(['horizon.job_arguments.enabled' => false]);

        $this->assertNull(JobArguments::for(new Jobs\JobWithArguments('INV-1', 10, 'secret')));

        $id = Queue::push(new Jobs\JobWithArguments('INV-1', 10, 'secret'));

        $this->assertNull(app(JobRepository::class)->getJobs([$id])->first()->arguments);
    }

    public function test_arguments_are_stored_with_the_job_but_not_in_the_payload()
    {
        $id = Queue::push(new Jobs\JobWithArguments('INV-1', 10, 'secret'));
        $delayedId = Queue::later(60, new Jobs\JobWithArguments('INV-2', 20, 'secret'));

        $jobs = app(JobRepository::class)->getJobs([$id, $delayedId]);

        $this->assertSame(
            ['invoice' => 'INV-1', 'amount' => 10, 'password' => '[hidden]'],
            json_decode($jobs[0]->arguments, true)
        );
        $this->assertSame(
            ['invoice' => 'INV-2', 'amount' => 20, 'password' => '[hidden]'],
            json_decode($jobs[1]->arguments, true)
        );
        $this->assertArrayNotHasKey('arguments', json_decode($jobs[0]->payload, true));
    }

    public function test_raw_pushes_do_not_reuse_the_arguments_of_the_previous_job()
    {
        Queue::push(new Jobs\JobWithArguments('INV-1', 10, 'secret'));

        $id = Queue::pushRaw(json_encode(['id' => 'raw-1', 'uuid' => 'raw-1', 'displayName' => 'Raw']));

        $this->assertNull(app(JobRepository::class)->getJobs([$id])->first()->arguments);
    }
}
