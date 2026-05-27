<?php

namespace Rdcstarr\SuperpowerQuery;

use Closure;
use DateInterval;
use DateTimeInterface;
use Illuminate\Cache\TaggedCache;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator as PaginatorContract;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Conditionable;
use Laravel\Scout\Builder;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\CommunicationException;
use Meilisearch\Exceptions\TimeOutException;
use RuntimeException;

/**
 * Internal query engine behind the `SuperPowerModel` gateway.
 *
 * Returned by `Model::cache(scope:, key:)` (no callback) — never instantiated by
 * application code. Accumulates Meilisearch filter expressions and a sort list as the
 * caller chains `where*()` / `orderBy*()`, then on a terminal (`paginate`,
 * `simplePaginate`, `get`, `first`) wraps `Model::search($term, $callback)` so the
 * engine receives the filters as `$options['filter']` and the sort as `$options['sort']`,
 * and remembers the result under the model's tagged cache.
 *
 * The cache key is derived automatically from the prefix plus the accumulated facets,
 * sorts, term and current page (`resolveKey()`), so callers pass only the human-readable
 * prefix (`'tickets:index:list'`). Eager loads (`with()`) and a security re-scope
 * (`secure()`) merge into a single Scout `->query()` closure that runs at hydration only
 * — it does NOT affect the engine total, so `->paginate()->total()` still reflects the facets.
 *
 * Blank values auto-skip via `blank()` semantics: a bool `false` IS applied
 * (`blank(false) === false`); null / '' / [] are dropped.
 *
 * ### DB fallback when Meilisearch is unavailable
 *
 * Every `where*()` records both a Meilisearch filter string AND a parallel Eloquent
 * closure in `$dbConstraints`. If the engine call throws a transport-level exception
 * (`CommunicationException`, `TimeOutException`, or `ApiException` with status >= 500),
 * a global Redis breaker (`superpower:meilisearch:down`, TTL 60s) trips and subsequent
 * cache misses skip Meilisearch entirely, building the result from `dbBuilder()` —
 * Eloquent on the same model, with the same facets, sorts, eager loads and security
 * re-scope. Full-text on the fallback path is opt-in per model via a `fallbackSearch`
 * scope; without one, the term is dropped and only the facets narrow the result.
 *
 * `whereRaw()` blocks fallback (no DB equivalent) — the next fallback call will throw
 * `RuntimeException` so the operator notices instead of silently returning stale data.
 *
 * Disable globally via `config('superpower.fallback.enabled', true)`.
 *
 * @see \App\Traits\SuperPowerModel::cache()
 * @see resources/views/pages/CLAUDE.md "Meilisearch facets from $filters"
 */
class SuperPowerQuery
{
	use Conditionable;

	/** @var string Cache key for the global Meilisearch circuit breaker. */
	protected const BREAKER_KEY = 'superpower:meilisearch:down';

	/** @var int Circuit breaker window, in seconds. */
	protected const BREAKER_TTL = 60;

	/** @var string Full-text search term. */
	protected string $term = '';

	/** @var array<int, string> Meilisearch filter expressions (e.g. `status = 'open'`). */
	protected array $filters = [];

	/** @var array<int, \Closure> Eloquent equivalents of the same filters, applied on DB fallback. */
	protected array $dbConstraints = [];

	/** @var bool Whether the chain used `whereRaw` (DB fallback is not possible). */
	protected bool $rawBlocksFallback = false;

	/** @var array<int, string> Meilisearch sort directives (e.g. `created_at:desc`). */
	protected array $sorts = [];

	/** @var array<int, mixed> Relations to eager-load via the Scout `->query()` closure. */
	protected array $with = [];

	/** @var array<int, \Closure> Extra Eloquent constraints via the Scout `->query()` closure. */
	protected array $scopes = [];

	/** @var int|null Hard limit on the number of results (caps Meilisearch's default of 20). */
	protected ?int $limit = null;

	/**
	 * Create a cache-backed Scout query engine for a model.
	 *
	 * @param class-string<\Illuminate\Database\Eloquent\Model> $model
	 * @param \Illuminate\Cache\TaggedCache $repository
	 * @param string $keyPrefix
	 * @param \DateTimeInterface|\DateInterval|int|null $ttl
	 */
	public function __construct(
		protected string $model,
		protected TaggedCache $repository,
		protected string $keyPrefix,
		protected DateTimeInterface|DateInterval|int|null $ttl = null,
	)
	{
		//
	}

	/**
	 * Set the full-text query string.
	 *
	 * @param string|null $term
	 * @return $this
	 */
	public function query(?string $term): static
	{
		$this->term = (string) $term;

		return $this;
	}

	/**
	 * Add an equality facet (`column = value`); skipped when the value is blank.
	 *
	 * @param string $column
	 * @param mixed $value
	 * @return $this
	 */
	public function where(string $column, mixed $value): static
	{
		if (blank($value))
		{
			return $this;
		}

		$this->filters[]       = $column . ' = ' . $this->format($value);
		$this->dbConstraints[] = fn(EloquentBuilder $query) => $query->where($column, $value);

		return $this;
	}

	/**
	 * Add an equality facet from a UI value mapped to its engine value; skipped when the value is not a key in the map.
	 *
	 * @param string $column
	 * @param mixed $value
	 * @param array $map
	 * @return $this
	 */
	public function whereMapped(string $column, mixed $value, array $map): static
	{
		if (!collect($map)->has($value))
		{
			return $this;
		}

		$mapped = $map[$value];

		$this->filters[]       = $column . ' = ' . $this->format($mapped);
		$this->dbConstraints[] = fn(EloquentBuilder $query) => $query->where($column, $mapped);

		return $this;
	}

	/**
	 * Add an `IN` facet from a UI value mapped to a list of engine values; falls back to wrapping
	 * the scalar input when the value isn't a map key, and skips when the input is blank or the
	 * mapped list is empty.
	 *
	 * @param string $column
	 * @param mixed $value
	 * @param array $map
	 * @return $this
	 */
	public function whereInMapped(string $column, mixed $value, array $map): static
	{
		if (blank($value))
		{
			return $this;
		}

		$values = collect($map)->has($value) ? $map[$value] : [$value];

		return $this->whereIn($column, $values);
	}

	/**
	 * Add an equality facet whose value is resolved through a closure; skipped when the input is blank.
	 *
	 * @param string $column
	 * @param mixed $value
	 * @param \Closure $resolver
	 * @return $this
	 */
	public function whereResolved(string $column, mixed $value, Closure $resolver): static
	{
		if (blank($value))
		{
			return $this;
		}

		$resolved = $resolver($value);

		$this->filters[]       = $column . ' = ' . $this->format($resolved);
		$this->dbConstraints[] = fn(EloquentBuilder $query) => $query->where($column, $resolved);

		return $this;
	}

	/**
	 * Add a multi-value facet (`column IN [...]`); skipped when the values are blank.
	 *
	 * @param string $column
	 * @param mixed $values
	 * @return $this
	 */
	public function whereIn(string $column, mixed $values): static
	{
		if (blank($values))
		{
			return $this;
		}

		$flat = collect($values)->all();

		$this->filters[]       = $column . ' IN [' . collect($flat)->map(fn($item) => $this->format($item))->implode(', ') . ']';
		$this->dbConstraints[] = fn(EloquentBuilder $query) => $query->whereIn($column, $flat);

		return $this;
	}

	/**
	 * Add a date-range facet from a `['start' => , 'end' => ]` value; skipped when the start is blank.
	 *
	 * @param string $column
	 * @param mixed $range
	 * @return $this
	 */
	public function whereBetween(string $column, mixed $range): static
	{
		$start = data_get($range, 'start');

		if (blank($start))
		{
			return $this;
		}

		$startCarbon = Carbon::parse($start)->startOfDay();

		$this->filters[]       = $column . ' >= ' . $startCarbon->getTimestamp();
		$this->dbConstraints[] = fn(EloquentBuilder $query) => $query->where($column, '>=', $startCarbon);

		$end = data_get($range, 'end');

		if (filled($end))
		{
			$endCarbon = Carbon::parse($end)->endOfDay();

			$this->filters[]       = $column . ' <= ' . $endCarbon->getTimestamp();
			$this->dbConstraints[] = fn(EloquentBuilder $query) => $query->where($column, '<=', $endCarbon);
		}

		return $this;
	}

	/**
	 * Add a raw Meilisearch filter expression (escape hatch); skipped when blank.
	 *
	 * Note: a chain that uses this method cannot fall back to DB — if Meilisearch is
	 * unavailable, the next read throws `RuntimeException`. Use only for filters that
	 * truly have no Eloquent equivalent.
	 *
	 * @param string|null $expression
	 * @return $this
	 */
	public function whereRaw(?string $expression): static
	{
		if (blank($expression))
		{
			return $this;
		}

		$this->filters[]         = $expression;
		$this->rawBlocksFallback = true;

		return $this;
	}

	/**
	 * Apply the callback only when the condition is truthy.
	 *
	 * @param mixed $condition
	 * @param \Closure $callback
	 * @return $this
	 */
	public function when(mixed $condition, Closure $callback): static
	{
		if ($condition)
		{
			$callback($this);
		}

		return $this;
	}

	/**
	 * Apply the callback only when the condition is falsy.
	 *
	 * @param mixed $condition
	 * @param \Closure $callback
	 * @return $this
	 */
	public function unless(mixed $condition, Closure $callback): static
	{
		if (!$condition)
		{
			$callback($this);
		}

		return $this;
	}

	/**
	 * Add an ascending or descending sort directive.
	 *
	 * @param string $column
	 * @param string $direction
	 * @return $this
	 */
	public function orderBy(string $column, string $direction = 'asc'): static
	{
		$this->sorts[] = $column . ':' . (Str::lower($direction) === 'desc' ? 'desc' : 'asc');

		return $this;
	}

	/**
	 * Add a descending sort directive.
	 *
	 * @param string $column
	 * @return $this
	 */
	public function orderByDesc(string $column): static
	{
		return $this->orderBy($column, 'desc');
	}

	/**
	 * Sort by a column descending (newest first).
	 *
	 * @param string $column
	 * @return $this
	 */
	public function latest(string $column = 'created_at'): static
	{
		return $this->orderBy($column, 'desc');
	}

	/**
	 * Sort by a column ascending (oldest first).
	 *
	 * @param string $column
	 * @return $this
	 */
	public function oldest(string $column = 'created_at'): static
	{
		return $this->orderBy($column, 'asc');
	}

	/**
	 * Eager-load relations during hydration (does not affect the engine total).
	 *
	 * @param mixed ...$relations
	 * @return $this
	 */
	public function with(...$relations): static
	{
		$this->with = collect($this->with)->merge($relations)->all();

		return $this;
	}

	/**
	 * Cap the result set (overrides Meilisearch's default 20). Apply on option lists where the dropdown must show every record.
	 *
	 * @param int $limit
	 * @return $this
	 */
	public function take(int $limit): static
	{
		$this->limit = $limit;

		return $this;
	}

	/**
	 * Add an Eloquent constraint closure during hydration (security re-scope / defense-in-depth).
	 *
	 * @param \Closure $callback
	 * @return $this
	 */
	public function secure(Closure $callback): static
	{
		$this->scopes[] = $callback;

		return $this;
	}

	/**
	 * Execute the search and return a length-aware paginator.
	 *
	 * @param int $perPage
	 * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
	 */
	public function paginate(int $perPage = 30): LengthAwarePaginator
	{
		return $this->remember(
			fn() => $this->builder()->paginate($perPage),
			fn() => $this->dbBuilder()->paginate($perPage),
		);
	}

	/**
	 * Execute the search and return a simple (prev/next) paginator.
	 *
	 * @param int $perPage
	 * @return \Illuminate\Contracts\Pagination\Paginator
	 */
	public function simplePaginate(int $perPage = 30): PaginatorContract
	{
		return $this->remember(
			fn() => $this->builder()->simplePaginate($perPage),
			fn() => $this->dbBuilder()->simplePaginate($perPage),
		);
	}

	/**
	 * Execute the search and return all matching models.
	 *
	 * @return \Illuminate\Database\Eloquent\Collection
	 */
	public function get(): EloquentCollection
	{
		return $this->remember(
			fn() => $this->builder()->get(),
			fn() => $this->dbBuilder()->get(),
		);
	}

	/**
	 * Execute the search and return the first matching model.
	 *
	 * @return \Illuminate\Database\Eloquent\Model|null
	 */
	public function first(): ?Model
	{
		return $this->remember(
			fn() => $this->builder()->first(),
			fn() => $this->dbBuilder()->first(),
		);
	}

	/**
	 * Remember the terminal result under the auto-derived cache key, with DB fallback if Meilisearch is unavailable.
	 *
	 * @param \Closure $msCallback
	 * @param \Closure $dbCallback
	 * @return mixed
	 */
	protected function remember(Closure $msCallback, Closure $dbCallback): mixed
	{
		if ($this->breakerOpen())
		{
			return $this->repository->remember(
				$this->resolveKey(),
				now()->addSeconds(self::BREAKER_TTL),
				$this->guardedDbCallback($dbCallback),
			);
		}

		try
		{
			return $this->repository->remember($this->resolveKey(), $this->ttl ?? now()->addHour(), $msCallback);
		}
		catch (CommunicationException | TimeOutException $e)
		{
			report($e);
			$this->tripBreaker();

			return $this->repository->remember(
				$this->resolveKey(),
				now()->addSeconds(self::BREAKER_TTL),
				$this->guardedDbCallback($dbCallback),
			);
		}
		catch (ApiException $e)
		{
			if ($e->httpStatus < 500)
			{
				throw $e;
			}

			report($e);
			$this->tripBreaker();

			return $this->repository->remember(
				$this->resolveKey(),
				now()->addSeconds(self::BREAKER_TTL),
				$this->guardedDbCallback($dbCallback),
			);
		}
	}

	/**
	 * Wrap a DB fallback closure to throw if the chain used a Meilisearch-only escape hatch.
	 *
	 * @param \Closure $dbCallback
	 * @return \Closure
	 */
	protected function guardedDbCallback(Closure $dbCallback): Closure
	{
		return function () use ($dbCallback)
		{
			if ($this->rawBlocksFallback)
			{
				throw new RuntimeException('SuperPowerQuery cannot fall back to DB: chain used whereRaw().');
			}

			return $dbCallback();
		};
	}

	/**
	 * Determine whether the Meilisearch circuit breaker is currently open.
	 *
	 * @return bool
	 */
	protected function breakerOpen(): bool
	{
		if (!config('superpower.fallback.enabled', true))
		{
			return false;
		}

		return (bool) Cache::get(self::BREAKER_KEY);
	}

	/**
	 * Trip the Meilisearch circuit breaker for the configured window.
	 *
	 * @return void
	 */
	protected function tripBreaker(): void
	{
		Cache::put(self::BREAKER_KEY, true, now()->addSeconds(self::BREAKER_TTL));
	}

	/**
	 * Build the deterministic cache key from the prefix and the accumulated query shape.
	 *
	 * @return string
	 */
	protected function resolveKey(): string
	{
		return cache_key($this->keyPrefix, [
			'filters' => $this->filters,
			'sorts'   => $this->sorts,
			'term'    => $this->term,
			'page'    => Paginator::resolveCurrentPage(),
		]);
	}

	/**
	 * Build the underlying Scout builder with the engine callback and `->query()` closure applied.
	 *
	 * @return \Laravel\Scout\Builder
	 */
	protected function builder(): Builder
	{
		$filters = $this->filters;
		$sorts   = $this->sorts;

		$search = ($this->model)::search($this->term, function ($engine, string $query, array $options) use ($filters, $sorts)
		{
			$options['filter'] = $filters;

			if (filled($sorts))
			{
				$options['sort'] = $sorts;
			}

			return $engine->search($query, $options);
		});

		if (filled($this->limit))
		{
			$search->take($this->limit);
		}

		if (filled($this->with) || filled($this->scopes))
		{
			$search->query(fn(EloquentBuilder $query) => $this->constrain($query));
		}

		return $search;
	}

	/**
	 * Build an Eloquent query for the DB fallback path with the same facets, sorts, eager loads and security re-scope.
	 *
	 * @return \Illuminate\Contracts\Database\Eloquent\Builder
	 */
	protected function dbBuilder(): EloquentBuilder
	{
		$query = ($this->model)::query();

		if (filled($this->with))
		{
			$query->with($this->with);
		}

		collect($this->dbConstraints)->each(fn(Closure $constraint) => $constraint($query));

		collect($this->sorts)->each(function (string $entry) use ($query)
		{
			[$column, $direction] = explode(':', $entry, 2);
			$query->orderBy($column, $direction);
		});

		if (filled($this->term))
		{
			if (method_exists($this->model, 'fallbackSearch'))
			{
				$query->fallbackSearch($this->term);
			}
			else
			{
				logger()->info('SuperPowerQuery DB-fallback skipped term (no fallbackSearch scope)', [
					'model' => $this->model,
					'term'  => $this->term,
				]);
			}
		}

		collect($this->scopes)->each(fn(Closure $scope) => $scope($query));

		if (filled($this->limit))
		{
			$query->limit($this->limit);
		}

		return $query;
	}

	/**
	 * Apply the accumulated eager loads and constraint closures to the hydration query.
	 *
	 * @param \Illuminate\Contracts\Database\Eloquent\Builder $query
	 * @return void
	 */
	protected function constrain(EloquentBuilder $query): void
	{
		if (filled($this->with))
		{
			$query->with($this->with);
		}

		collect($this->scopes)->each(fn(Closure $scope) => $scope($query));
	}

	/**
	 * Format a scalar value for a Meilisearch filter expression.
	 *
	 * @param mixed $value
	 * @return string
	 */
	protected function format(mixed $value): string
	{
		if (is_bool($value))
		{
			return $value ? 'true' : 'false';
		}

		if (is_numeric($value))
		{
			return (string) $value;
		}

		return "'" . Str::replace("'", "\\'", $value) . "'";
	}
}
