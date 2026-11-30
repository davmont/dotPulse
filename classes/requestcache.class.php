<?php
/*
 * Answers that are asked many times while one page is built (permission rules, record
 * owners, module state). Every statement that goes through db_exec() or DBQuery::exec()
 * is passed to note(), so a change made during the request is seen by the next question.
 */
if (!(defined('DP_BASE_DIR'))) {
	die('You should not access this file directly.');
}

class dPrequestCache
{
	/** Permission rules, forgotten only when the permission table changes. */
	const RULES = 'rules';
	/** Anything read from other tables, forgotten at every change. */
	const DATA = 'data';

	private static $values = array(self::RULES => array(), self::DATA => array());

	/** The stored answer for $key, or the result of $load(), which is then stored. */
	public static function remember($space, $key, $load)
	{
		if (array_key_exists($key, self::$values[$space])) {
			return self::$values[$space][$key];
		}
		$value = $load();
		self::$values[$space][$key] = $value;
		return $value;
	}

	/** Called with each statement sent to the database. */
	public static function note($sql)
	{
		if (preg_match('/^[\s(]*(SELECT|SHOW|EXPLAIN|DESCRIBE)\b/i', (string)$sql)) {
			return;
		}
		self::$values[self::DATA] = array();
		if (stripos((string)$sql, 'dotpermissions') !== false) {
			self::$values[self::RULES] = array();
		}
	}

	public static function clear()
	{
		self::$values = array(self::RULES => array(), self::DATA => array());
	}
}
