<?php

use Illuminate\Support\Collection;

if (!function_exists('cache_key'))
{
	/**
	 * Build a deterministic cache key from a prefix and an optional payload.
	 *
	 * When $payload is null, returns the prefix as-is. Otherwise, appends
	 * an MD5 hash of the normalized payload.
	 *
	 * @param string $prefix
	 * @param Collection|array|string|int|null $payload
	 * @return string
	 */
	function cache_key(string $prefix, Collection|array|string|int|null $payload = null): string
	{
		$normalizedPrefix = str($prefix)->trim()->toString();

		throw_if(
			$normalizedPrefix === '',
			InvalidArgumentException::class,
			'Cache key prefix cannot be empty.'
		);

		if ($payload === null)
		{
			return $normalizedPrefix;
		}

		$normalizedPayload = $payload;

		if ($payload instanceof Collection)
		{
			$normalizedPayload = $payload->toArray();
		}

		if (is_array($normalizedPayload))
		{
			$sortRecursively = function (array $value) use (&$sortRecursively): array
			{
				foreach ($value as $index => $item)
				{
					if (is_array($item))
					{
						$value[$index] = $sortRecursively($item);
					}
				}

				if (!array_is_list($value))
				{
					ksort($value);
				}

				return $value;
			};

			$normalizedPayload = $sortRecursively($normalizedPayload);
		}

		$encodedPayload = json_encode($normalizedPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$encodedPayload = $encodedPayload === false ? (string) $normalizedPayload : $encodedPayload;

		return "$normalizedPrefix:" . md5($encodedPayload);
	}
}
