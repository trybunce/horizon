<?php

require __DIR__.'/../vendor/autoload.php';

use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\RedisClusterHelper;

use function Orchestra\Testbench\container;

// Read the queue to push onto and the milliseconds to wait before pushing...
[, $queue, $delay] = $_SERVER['argv'];

// Configure the application...
$app = container()->createApplication();
$app->make('config')->set('queue.default', 'redis');

RedisClusterHelper::configure($app);

usleep((int) $delay * 1000);

$app->make('queue')->connection('redis')->push(new BasicJob, '', $queue);
