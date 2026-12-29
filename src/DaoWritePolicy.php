<?php

namespace braga\db;

/** Optional strict checking for DAO updates without a locking read. */
final class DaoWritePolicy
{
	// -----------------------------------------------------------------------------------------------------------------
	private static bool $requireLock = false;
	// -----------------------------------------------------------------------------------------------------------------
	public static function setRequireLock(bool $required): void
	{
		self::$requireLock = $required;
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function requireLock(): bool
	{
		return self::$requireLock;
	}
	// -----------------------------------------------------------------------------------------------------------------
}
