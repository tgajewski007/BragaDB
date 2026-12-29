<?php

/**
 * Created on 24-03-2013 14:32:31
 * author Tomasz Gajewski
 * package frontoffice
 * error prefix
 */
namespace braga\db;
class Collection implements \Iterator, \Countable
{
	// -------------------------------------------------------------------------
	/**
	 *
	 * @var DataSource
	 */
	protected $database = null;
	/**
	 *
	 * @var DAO
	 */
	protected $prototype = null;
	/**
	 *
	 * @var DAO
	 */
	protected $currentObj = null;
	protected $inited = false;
	protected bool $forUpdate;
	// -------------------------------------------------------------------------
	/**
	 * Passing the mode explicitly is recommended. Inferring it from a public
	 * isForUpdate() on the prototype is provided for migrating older callers.
	 */
	public function __construct(DataSource $db, DAO $prototype, ?bool $forUpdate = null)
	{
		$this->database = $db;
		$this->prototype = $prototype;
		$this->forUpdate = $forUpdate ?? (method_exists($prototype, 'isForUpdate')
			&& (new \ReflectionMethod($prototype, 'isForUpdate'))->isPublic()
			? (bool) $prototype->isForUpdate() : false);
	}
	// -------------------------------------------------------------------------
	protected function materialize()
	{
		$this->currentObj = $this->prototype->getByDataSource($this->database, $this->forUpdate);
	}
	// -------------------------------------------------------------------------
	public function next(): void
	{
		$this->inited = true;
		if($this->database->nextRecord())
		{
			$this->materialize();
		}
		else
		{
			$this->currentObj = null;
		}
	}
	// -------------------------------------------------------------------------
	public function current(): mixed
	{
		if(!$this->inited)
		{
			$this->next();
		}
		return $this->currentObj;
	}
	// -------------------------------------------------------------------------
	public function key(): mixed
	{
		return $this->currentObj->getKey();
	}
	// -------------------------------------------------------------------------
	public function valid(): bool
	{
		return !is_null($this->currentObj);
	}
	// -------------------------------------------------------------------------
	public function rewind(): void
	{
		$this->inited = false;
		$this->database->rewind();
		$this->next();
	}
	// -------------------------------------------------------------------------
	public function count(): int
	{
		return $this->database->count();
	}
	// -------------------------------------------------------------------------
	public function toArray()
	{
		$retval = array();
		foreach($this as $obj)
		{
			$retval[$obj->getKey()] = $obj;
		}
		return $retval;
	}
	// -------------------------------------------------------------------------
}
?>
