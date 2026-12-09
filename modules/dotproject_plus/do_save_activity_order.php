<?php
if (!defined('DP_BASE_DIR')) {
    die('You should not access this file directly.');
}

require_once (DP_BASE_DIR . '/modules/tasks/tasks.class.php');

//save
$project_id = $_POST["project_id"];
$task_id= $_POST["activity_id"];
$direction= $_POST["direction"];
$wbs_item_id= $_POST["wbs_item_id"];//fazer o envio pela tela do projeto
// Ids are used in SQL below: keep them integers, as checked.
$project_id = (int)$project_id;
$task_id = (int)$task_id;
$wbs_item_id = (int)$wbs_item_id;
$direction = max(-1, min(1, (int)$direction));
// The user must be able to edit this project, and the records named must belong to it.
dPrequireProjectEdit($project_id, array(array('tasks', 'task_id', 'task_project', $task_id), array('project_eap_items', 'id', 'project_id', $wbs_item_id)));


$q = new DBQuery();
$q->addQuery("task_id, activity_order");
$q->addTable("tasks_workpackages", "t");
$q->addWhere("eap_item_id=" . (int)$wbs_item_id);
$q->addOrder("activity_order, task_id");
$sql = $q->prepare();
$records = db_loadList($sql);


$indexMovedTask=-1;
$i=0;
//Get activity order (index)
foreach($records as $record){
    if($record[0]==$task_id){
        $indexMovedTask=$i;
    }
    $i++;
}
$newIndex=$indexMovedTask+$direction;
if($indexMovedTask>=0 && sizeof($records)>$newIndex && $newIndex>=0){//valid bounderies
        
    //switch activities
    $temp=$records[$indexMovedTask];
    $records[$indexMovedTask]=$records[$newIndex];
    $records[$newIndex]= $temp;
    //update order values
    $i=0;
    foreach($records as $record){
        $q = new DBQuery();
        $q->addTable("tasks_workpackages");							
        $q->addUpdate('activity_order', $i);	
        $q->addWhere('task_id = ' . (int)$record[0]);		
        $q->exec();
        $i++;
    }
}
    

$AppUI->redirect('m=projects&a=view&project_id='.$project_id);
?>