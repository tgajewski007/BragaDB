<?php

/**
 * create 29-05-2012 07:48:24
 * @author Tomasz Gajewski
 * @package common
 * error prefix BR:100
 */
namespace braga\db\mysql;
use braga\db\ConnectionConfigurationSetter;
use braga\db\DaoCache;
use braga\db\DataSource;
use braga\db\DataSourceMetaData;
use braga\db\exception\ConnectionBrokenException;
use braga\db\exception\GeneralSqlException;
use braga\tools\benchmark\Benchmark;
use braga\tools\exception\BragaException;
use PDO;
use PDOStatement;

class DB implements DataSource
{
	use ConnectionConfigurationSetter;
	// -----------------------------------------------------------------------------------------------------------------
	public const INIT_COMMAND = "SET NAMES utf8 COLLATE 'utf8_polish_ci'";
	// -----------------------------------------------------------------------------------------------------------------
	protected static ?PDO $connectionObject = null;
	protected ?PDOStatement $statement = null;
	protected array $params = [];
	protected ?array $row = null;
	protected ?int $rowAffected = null;
	protected ?string $lastQuery = null;
	protected ?string $orginalQuery = null;
	protected ?int $limit = null;
	protected ?int $offset = null;
	protected ?DataSourceMetaData $metaData = null;
	protected static bool $bufferedQueries = true;
	protected static bool $requireTransactionForUpdate = false;
	protected static ?int $lockWaitTimeout = null;
	protected bool $resultConsumed = false;
	protected bool $resultBuffered = true;
	// -----------------------------------------------------------------------------------------------------------------
	public function rewind()
	{
		Benchmark::add(__METHOD__);
		if(!$this->resultConsumed)
		{
			return true;
		}
		try
		{
			$this->rowAffected = null;
			$this->executeStatement();
			$this->setRowAffected();
			return true;
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	private function executeStatement(): void
	{
		if(self::$requireTransactionForUpdate && preg_match('~\bFOR\s+UPDATE(?:\s+(?:NOWAIT|SKIP\s+LOCKED))?\s*;?\s*\z~i', $this->lastQuery) && !self::$connectionObject->inTransaction())
		{
			throw new BragaException('BR:10009 FOR UPDATE wymaga aktywnej transakcji.', 10009);
		}
		foreach($this->params as $name => $param)
		{
			$this->statement->bindValue($name, $param['value'], $param['type']);
		}
		if(!$this->statement->execute())
		{
			throw new GeneralSqlException($this, 'BR:10010 Błąd wykonania zapytania SQL', 10010);
		}
		$this->resultConsumed = false;
		$this->row = null;
	}
	// -----------------------------------------------------------------------------------------------------------------
	public function query($sql)
	{
		$context = [];
		$context["sql"] = $sql;
		$context["param"] = $this->params;
		Benchmark::add(__METHOD__, $context);
		// Keep the previous statement alive during prepare/execute. Otherwise a
		// second query on this same object could silently close its open stream.
		$previous = [ $this->statement, $this->row, $this->rowAffected, $this->lastQuery,
			$this->orginalQuery, $this->metaData, $this->resultConsumed, $this->resultBuffered ];
		$this->lastQuery = $sql;
		$this->rowAffected = null;
		$this->metaData = null;
		try
		{
			self::connect();
			$this->prepare();
			$this->resultBuffered = self::$bufferedQueries;
			$this->executeStatement();
			$this->setRowAffected();
			Benchmark::add(__METHOD__ . "_END");
		}
		catch(\PDOException $e)
		{
			[ $this->statement, $this->row, $this->rowAffected, $this->lastQuery,
				$this->orginalQuery, $this->metaData, $this->resultConsumed, $this->resultBuffered ] = $previous;
			throw self::translateException($e);
		}
		catch(\Throwable $e)
		{
			[ $this->statement, $this->row, $this->rowAffected, $this->lastQuery,
				$this->orginalQuery, $this->metaData, $this->resultConsumed, $this->resultBuffered ] = $previous;
			throw $e;
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	protected static function translateException(\PDOException $e): \Throwable
	{
		$driverCode = (int)($e->errorInfo[1] ?? 0);
		if(in_array($driverCode, [ 2006, 2013, 2055 ], true))
		{
			return new ConnectionBrokenException('BR:10013 Utracono połączenie z bazą danych; wynik operacji może być nieznany.', 10013, $e);
		}
		switch($driverCode)
		{
			case 1205:
				return new BragaException("BR:10001 Dane są zablokowane do edycji, spróbuj ponownie za chwilę", 10001);
			case 1213:
				return new BragaException("BR:10002 Dane są zablokowane do edycji, spróbuj ponownie za chwilę", 10002, $e);
			default :
				return $e;
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	protected function getRecordFound()
	{
		Benchmark::add(__METHOD__);
		$sql = "SELECT FOUND_ROWS()";
		$rs = self::$connectionObject->query($sql);
		$retval = (int)$rs->fetchColumn();
		return $retval;
	}
	// -----------------------------------------------------------------------------------------------------------------
	protected function setMetaData()
	{
		$this->metaData = new MySQLMetaData($this->statement);
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @return void
	 * @throws GeneralSqlException
	 */
	protected function prepare()
	{
		Benchmark::add(__METHOD__);
		$this->orginalQuery = $this->lastQuery;
		if(!is_null($this->limit))
		{
			$limit = " LIMIT " . $this->offset . ", " . $this->limit;
			// MySQL places LIMIT before the locking clause and before a trailing semicolon.
			if(preg_match('~\s+FOR\s+UPDATE(?:\s+(?:NOWAIT|SKIP\s+LOCKED))?\s*;?\s*\z~i', $this->lastQuery, $match, PREG_OFFSET_CAPTURE))
			{
				$at = $match[0][1];
				$this->lastQuery = substr($this->lastQuery, 0, $at) . $limit . substr($this->lastQuery, $at);
			}
			else
			{
				$this->lastQuery = rtrim(rtrim($this->lastQuery), ';') . $limit;
			}
		}
		$this->statement = self::$connectionObject->prepare($this->lastQuery, array( PDO::ATTR_CURSOR => PDO::CURSOR_FWDONLY ));
		if($this->statement === false)
		{
			throw new GeneralSqlException($this, "BR:10003 Błąd przygotowania zapytania SQL", 10003);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	public function setLimit($offset, $limit = null)
	{
		$this->offset = intval($offset);
		$this->limit = is_null($limit) ? $limit : intval($limit);
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @return boolean
	 */
	public function nextRecord()
	{
		$this->resultConsumed = true;
		try
		{
			$tmp = $this->statement->fetch();
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
		if($tmp === false)
		{
			$this->row = null;
			return false;
		}
		else
		{
			$this->row = $tmp;
			return true;
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @param $index
	 * @return mixed|null
	 */
	public function f($index)
	{
		if(isset($this->row[$index]))
		{
			return $this->row[$index];
		}
		else
		{
			return null;
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @param $name
	 * @param $value
	 * @param int $type
	 * @return void
	 */
	public function setParam($name, $value, int $type = PDO::PARAM_STR)
	{
		$this->params[":" . $name] = [ "value" => $value, "type" => $type ];
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @return void
	 * @throws BragaException
	 */
	public static function commit()
	{
		Benchmark::add(__METHOD__);
		self::connect();
		try
		{
			if(self::$connectionObject->inTransaction())
			{
				if(!self::$connectionObject->commit())
				{
					throw new BragaException("BR:10004 Błąd zatwierdzenia transakcji", 10004);
				}
				DaoCache::clear();
			}
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @return void
	 * @throws BragaException
	 */
	public static function rollback()
	{
		Benchmark::add(__METHOD__);
		self::connect();
		try
		{
			if(self::$connectionObject->inTransaction())
			{
				if(!self::$connectionObject->rollBack())
				{
					throw new BragaException("BR:10006 Błąd wycofania transakcji", 10006);
				}
				DaoCache::clear();
			}
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function startTransaction()
	{
		self::connect();
		try
		{
			if(!self::$connectionObject->inTransaction() && !self::$connectionObject->beginTransaction())
			{
				throw new BragaException("BR:10008 Rozpoczęcie transakcji nie powiodło się", 10008);
			}
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	private function setRowAffected()
	{
		if(strtoupper(substr(trim($this->lastQuery), 0, 1)) == "S")
		{
			$this->rowAffected = $this->resultBuffered ? $this->getRecordFound() : -1;
		}
		else
		{
			$this->rowAffected = $this->statement->rowCount();
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	public function getRowAffected()
	{
		return $this->rowAffected;
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @return DataSourceMetaData
	 */
	public function getMetaData()
	{
		if(is_null($this->metaData))
		{
			$this->setMetaData();
		}
		return $this->metaData;
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @return int
	 */
	public function getLastInsertID()
	{
		try
		{
			return self::$connectionObject->lastInsertId();
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @return void
	 * @throws \Exception
	 */
	protected static function connect()
	{
		Benchmark::add(__METHOD__);
		if(empty(self::$connectionObject))
		{
			$config = self::getConnectionConfigration();
			$connection = new PDO($config->getConnectionString(), $config->getUserName(), $config->getPassword(), [
				PDO::MYSQL_ATTR_INIT_COMMAND       => $config->getInitCommand() ?? self::INIT_COMMAND,
				PDO::MYSQL_ATTR_FOUND_ROWS         => true,
				PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => self::$bufferedQueries,
				PDO::ATTR_ERRMODE                  => PDO::ERRMODE_EXCEPTION,
			]);
			if(self::$lockWaitTimeout !== null)
			{
				self::applyLockWaitTimeout($connection, self::$lockWaitTimeout);
			}
			self::$connectionObject = $connection;
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	public function count(): int
	{
		return $this->getRowAffected();
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function getParameName($length = 8)
	{
		return "P" . strtoupper(getRandomStringLetterOnly($length));
	}
	// -----------------------------------------------------------------------------------------------------------------
	public function getRow()
	{
		return $this->row;
	}
	// -----------------------------------------------------------------------------------------------------------------
	public static function isTransactionStarted(): bool
	{
		try
		{
			return self::$connectionObject !== null && self::$connectionObject->inTransaction();
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	/** Changes the shared PDO connection; choose the mode between queries. */
	public static function setBufferedQueries(bool $buffered): void
	{
		try
		{
			if(self::$connectionObject !== null && !self::$connectionObject->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered))
			{
				throw new BragaException('BR:10011 Nie udało się zmienić trybu buforowania PDO.', 10011);
			}
			self::$bufferedQueries = $buffered;
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	/** Enables a pragmatic check of common FOR UPDATE SQL, not a SQL parser. */
	public static function setRequireTransactionForUpdate(bool $required): void
	{
		self::$requireTransactionForUpdate = $required;
	}
	// -----------------------------------------------------------------------------------------------------------------
	/** Sets an explicit timeout on the shared session, or on its next creation. */
	public static function setLockWaitTimeout(int $seconds): void
	{
		if($seconds < 1)
		{
			throw new BragaException('BR:10012 Timeout blokady musi być dodatnią liczbą sekund.', 10012);
		}
		try
		{
			if(self::$connectionObject !== null)
			{
				self::applyLockWaitTimeout(self::$connectionObject, $seconds);
			}
			self::$lockWaitTimeout = $seconds;
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	private static function applyLockWaitTimeout(PDO $connection, int $seconds): void
	{
		$statement = $connection->prepare('SET SESSION innodb_lock_wait_timeout = :seconds');
		$statement->bindValue(':seconds', $seconds, PDO::PARAM_INT);
		$statement->execute();
	}
	// -----------------------------------------------------------------------------------------------------------------
	/** Explicitly releases a partially read result; the next rewind reexecutes SQL. */
	public function closeResult(): void
	{
		try
		{
			if($this->statement !== null)
			{
				$this->statement->closeCursor();
				$this->resultConsumed = true;
				$this->row = null;
			}
		}
		catch(\PDOException $e)
		{
			throw self::translateException($e);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
}
