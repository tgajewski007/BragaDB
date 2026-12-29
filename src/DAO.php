<?php

/**
 * Created on 23-03-2013 07:50:47
 * author Tomasz Gajewski
 * package frontoffice
 * error prefix
 */
namespace braga\db;
interface DAO
{
	// -------------------------------------------------------------------------
	/**
	 *
	 * @param string $idDAO
	 * @return DAO
	 */
	static function get($idDAO = null);
	// -------------------------------------------------------------------------
	/**
	 * @param $idDAO
	 * @return DAO
	 */
	static function getForUpdate($idDAO = null);
	// -------------------------------------------------------------------------
	static function getByDataSource(DataSource $db, bool $forUpdate = false);
	// -------------------------------------------------------------------------
	public function getKey();
	// -------------------------------------------------------------------------
}
?>
