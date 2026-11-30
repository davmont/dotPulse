<?php

if (!class_exists('TestCase')) {
	require_once __DIR__ . '/phpunit.php';
}
if (!defined('DP_BASE_DIR')) {
	define('DP_BASE_DIR', realpath(__DIR__ . '/..'));
}
require_once DP_BASE_DIR . '/classes/requestcache.class.php';

class RequestCacheTest extends TestCase
{
	private $loads;

	function setUp()
	{
		dPrequestCache::clear();
		$this->loads = 0;
	}

	private function ask($space, $answer = null)
	{
		return dPrequestCache::remember($space, 'k', function () use ($answer) {
			$this->loads++;
			return $answer;
		});
	}

	function testAnswerIsLoadedOnceEvenWhenNull()
	{
		$this->assert($this->ask(dPrequestCache::DATA) === null);
		$this->assert($this->ask(dPrequestCache::DATA, 'other') === null);
		$this->assertEquals(1, $this->loads);
	}

	function testReadingKeepsAnswers()
	{
		$this->ask(dPrequestCache::DATA, 1);
		dPrequestCache::note('SELECT * FROM t');
		dPrequestCache::note("  (select 1) UNION (select 2)");
		dPrequestCache::note('SHOW TABLES');
		$this->ask(dPrequestCache::DATA, 1);
		$this->assertEquals(1, $this->loads);
	}

	function testChangeForgetsDataButNotRules()
	{
		$this->ask(dPrequestCache::DATA, 1);
		$this->ask(dPrequestCache::RULES, 1);
		dPrequestCache::note("UPDATE dp_tasks SET task_owner = 2");
		$this->assertEquals(2, $this->ask(dPrequestCache::DATA, 2));
		$this->assertEquals(1, $this->ask(dPrequestCache::RULES, 2));
	}

	function testPermissionChangeForgetsRules()
	{
		foreach (array('DELETE FROM dp_dotpermissions', 'INSERT into dp_dotpermissions (acl_id) SELECT 1') as $i => $sql) {
			dPrequestCache::clear();
			$this->ask(dPrequestCache::RULES, 'old');
			dPrequestCache::note($sql);
			$this->assertEquals('new', $this->ask(dPrequestCache::RULES, 'new'));
		}
	}
}
