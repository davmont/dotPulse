<?php
if (!defined('DP_BASE_DIR')){
	die('You should not access this file directly');
}
require_once (DP_BASE_DIR .'/modules/tasks/tasks.class.php');
class WBSItemActivityRelationship {
	
	function __construct (){
	}
	
	function store($id,$description,$work_package,$project_id) {
			$id = (int)$id; // used in SQL below
			$q = new DBQuery();
			$obj = new CTask();
			$q->addQuery('task_id');
			$q->addTable('tasks');
			$q->addWhere('task_id =' . (int)$id);
			$record = $q->loadResult();
			$obj->task_project = $project_id;
			$obj->task_name = $description;
			
			if (empty($record)){
				$obj->task_start_date = date("Y-m-d");
				$obj->task_end_date = date("Y-m-d");
				$obj->task_creator=1;
				$id=db_insertObject('tasks', $obj, 'task_id');
			}else{
				$obj->load($id);
				$q = new DBQuery();
				$q->addTable('tasks', 't');							
				$q->addUpdate('task_name', $description);	
				$q->addWhere('task_id = ' . (int)$id);		
				$q->exec();
			}
			$q = new DBQuery();
			$q->addTable('tasks', 't');							
			$q->addUpdate('task_parent', $obj->task_id);	
			$q->addWhere('task_id = ' . (int)$obj->task_id);		
			$q->exec();
			
			$q = new DBQuery();
			$q->addQuery('task_id, eap_item_id');
			$q->addTable('tasks_workpackages');
			$q->addWhere('task_id =' . (int)$obj->task_id);
			$record = $q->loadHash();
			$q->clear();
			// An activity new to the work package goes after its others.
			$next_order = null;
			if (empty($record) || (int)$record['eap_item_id'] !== (int)$work_package) {
				$q->addQuery('MAX(activity_order)');
				$q->addTable('tasks_workpackages');
				$q->addWhere('eap_item_id = ' . (int)$work_package);
				$last = $q->loadResult();
				$q->clear();
				$next_order = ($last === null || $last === false) ? 0 : (int)$last + 1;
			}
			$q->addTable('tasks_workpackages');
			
			if (empty($record)){
				$q->addInsert('eap_item_id', $work_package);
				$q->addInsert('task_id', $obj->task_id);
				$q->addInsert('activity_order', $next_order);
			}else{
				$q->addUpdate('eap_item_id', $work_package);
				if ($next_order !== null) {
					$q->addUpdate('activity_order', $next_order);
				}
				$q->addWhere('task_id = ' . (int)$obj->task_id);
			}
			$q->exec();
			$q->clear();
	}

	
	function delete($id){
		$id = (int)$id; // used in SQL below
		$q = new DBQuery();
		$q->setDelete('tasks');
		$q->addWhere('task_id=' . (int)$id);
		$q->exec();
	}
	
}
