<?php

namespace braga\db;

/** Process-local cache of regenerated DAO instances, indexed by entity and PK. */
final class DaoCache
{
	private static array $entries = [];
	private static int $count = 0;
	private static ?int $globalLimit = 10000;
	private static ?int $entityLimit = 100;
	// -----------------------------------------------------------------------------------------------------------------
	public static function get(string $entity, int|string $id): ?object
	{
		return self::$entries[$entity][$id] ?? null;
	}
	// -----------------------------------------------------------------------------------------------------------------
	/** Returns false if a new entry cannot fit within the current limits. */
	public static function put(string $entity, int|string $id, object $value): bool
	{
		if(isset(self::$entries[$entity][$id]))
		{
			self::$entries[$entity][$id] = $value;
			return true;
		}
		if((self::$globalLimit !== null && self::$count >= self::$globalLimit) || (self::$entityLimit !== null && count(self::$entries[$entity] ?? []) >= self::$entityLimit))
		{
			return false;
		}
		self::$entries[$entity][$id] = $value;
		++self::$count;
		return true;
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function remove(string $entity, int|string $id): void
	{
		if(!isset(self::$entries[$entity][$id]))
		{
			return;
		}
		unset(self::$entries[$entity][$id]);
		--self::$count;
		if(self::$entries[$entity] === [])
		{
			unset(self::$entries[$entity]);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function clear(): void
	{
		self::$entries = [];
		self::$count = 0;
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function setGlobalLimit(?int $limit): void
	{
		self::validateLimit($limit);
		self::$globalLimit = $limit;
		if($limit === 0)
		{
			self::clear();
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	/** Sets the same limit independently for each entity. */
	public static function setEntityLimit(?int $limit): void
	{
		self::validateLimit($limit);
		self::$entityLimit = $limit;
		if($limit === 0)
		{
			self::clear();
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	private static function validateLimit(?int $limit): void
	{
		if($limit !== null && $limit < 0)
		{
			throw new \braga\tools\exception\BragaException('BR:10201 DAO cache limit must be non-negative or null', 10201);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
}
