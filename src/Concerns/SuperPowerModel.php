<?php

namespace Rdcstarr\SuperpowerQuery\Concerns;

use Rdcstarr\SuperpowerQuery\SuperPowerQuery;
use Closure;
use DateInterval;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Contracts\TasksQuery;

/**
 * The data gateway for Eloquent models: tagged cache + Meilisearch, behind one entry point.
 *
 * `Model::cache(...)` is polymorphic by argument shape:
 * - no key (with or without scope) → the underlying TaggedCache repository, for ad-hoc
 *   operations (`->rememberForever(...)`, `->flush()`, `->forget(...)`).
 * - key WITHOUT callback → a SuperPowerQuery — the fluent cache-backed Meilisearch engine
 *   for lists/search (`->query()->where()->orderBy()->paginate(30)`); the terminal result
 *   is remembered under the model's tags with an auto-derived key.
 * - key AND callback → a cached Eloquent read (show / counter), the `remember()` shorthand.
 *
 * Flushing the base tag invalidates every entry that includes it, including scoped entries
 * built with `Model::cache(scope:)` — Laravel's tagged cache treats the tag list as a union.
 * So a single `static::cache()->flush()` covers all consumers for this model.
 *
 * Mass updates and quiet writes (`Model::query()->update(...)`, `DB::table('...')->...`,
 * `$model->updateQuietly(...)`) bypass Eloquent events and must call
 * `static::cache()->flush()` manually.
 */
trait SuperPowerModel
{
	/**
	 * Register auto-flush listeners on standard model events.
	 *
	 * @return void
	 */
	public static function bootSuperPowerModel(): void
	{
		$flush = static fn() => DB::afterCommit(fn() => static::cache()->flush());

		static::saved($flush);
		static::deleted($flush);

		if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true))
		{
			static::restored($flush);
			static::forceDeleted($flush);
		}
	}

	/**
	 * Block until Meilisearch has processed this model's pending index tasks.
	 *
	 * Meilisearch indexes asynchronously (a write returns a task that is applied a moment later),
	 * so a re-query right after a write would read the pre-reindex state and re-cache it stale.
	 * Call this in the read-after-write path only (e.g. after marking a record), never on ordinary
	 * reads — it adds a `getTasks` round-trip and would block on unrelated pending tasks.
	 *
	 * @return void
	 */
	public static function waitForSearchIndex(): void
	{
		if (config('scout.driver') !== 'meilisearch' || !method_exists(static::class, 'searchableAs'))
		{
			return;
		}

		rescue(function (): void
		{
			$index   = app(MeilisearchClient::class)->index((new static)->searchableAs());
			$pending = collect($index->getTasks((new TasksQuery)->setStatuses(['enqueued', 'processing']))->getResults())
				->pluck('uid')
				->all();

			if (filled($pending))
			{
				$index->waitForTasks($pending);
			}
		}, report: false);
	}

	/**
	 * Open the data gateway: a cache repository, a cached search, or a remembered value.
	 *
	 * - no $key → the TaggedCache repository (`->rememberForever()`, `->flush()`, `->forget()`).
	 * - $key WITHOUT $callback → a SuperPowerQuery (cache + Meilisearch list/search); chain
	 *   `->query()->where()...->paginate(30)`. $key is the human-readable prefix; the rest of
	 *   the cache key is auto-derived from the accumulated facets, sorts, term and page.
	 * - $key AND $callback → `cache($scope)->remember($key, $ttl ?? now()->addHour(), $callback)`.
	 *
	 * @param \Illuminate\Database\Eloquent\Model|null $scope
	 * @param string|null $key
	 * @param \Closure|null $callback
	 * @param \DateTimeInterface|\DateInterval|int|null $ttl
	 * @return \Illuminate\Cache\TaggedCache|\App\Support\SuperPowerQuery|mixed
	 */
	public static function cache(?Model $scope = null, ?string $key = null, ?Closure $callback = null, DateTimeInterface|DateInterval|int|null $ttl = null): mixed
	{
		$tags = [static::resolveCacheTag()];

		if ($scope)
		{
			$tags[] = Str::snake(class_basename($scope)) . ':' . $scope->getKey();
		}

		$repository = Cache::tags($tags);

		if (blank($key))
		{
			return $repository;
		}

		if (blank($callback))
		{
			return new SuperPowerQuery(static::class, $repository, $key, $ttl);
		}

		return $repository->remember($key, $ttl ?? now()->addHour(), $callback);
	}

	/**
	 * Resolve the base cache tag for this model.
	 *
	 * @return string
	 */
	protected static function resolveCacheTag(): string
	{
		return property_exists(static::class, 'cacheTag')
			? static::$cacheTag
			: Str::snake(Str::pluralStudly(class_basename(static::class)));
	}
}
