<?php

it('autoloads cache_key() helper', function ()
{
	expect(function_exists('cache_key'))->toBeTrue();
});

it('autoloads SuperPowerQuery class', function ()
{
	expect(class_exists(\Rdcstarr\SuperpowerQuery\SuperPowerQuery::class))->toBeTrue();
});

it('autoloads SuperPowerModel trait', function ()
{
	expect(trait_exists(\Rdcstarr\SuperpowerQuery\Concerns\SuperPowerModel::class))->toBeTrue();
});

it('cache_key returns a deterministic hash for the same input', function ()
{
	$a = cache_key('tickets:index:list', ['search' => 'foo', 'page' => 1]);
	$b = cache_key('tickets:index:list', ['search' => 'foo', 'page' => 1]);

	expect($a)->toBe($b);
});

it('cache_key returns different hashes for different inputs', function ()
{
	$a = cache_key('tickets:index:list', ['page' => 1]);
	$b = cache_key('tickets:index:list', ['page' => 2]);

	expect($a)->not->toBe($b);
});
