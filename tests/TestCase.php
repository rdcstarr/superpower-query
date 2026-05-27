<?php

namespace Rdcstarr\SuperpowerQuery\Tests;

use Laravel\Scout\ScoutServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Rdcstarr\SuperpowerQuery\SuperpowerQueryServiceProvider;

class TestCase extends BaseTestCase
{
	protected function getPackageProviders($app): array
	{
		return [
			ScoutServiceProvider::class,
			SuperpowerQueryServiceProvider::class,
		];
	}

	protected function defineEnvironment($app): void
	{
		$app['config']->set('scout.driver', 'database');
		$app['config']->set('cache.default', 'array');
	}
}
