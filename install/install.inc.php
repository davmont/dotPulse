<?php
// $Id: install.inc.php 6185 2012-11-15 04:30:47Z ajdonnison $

if (!defined('DP_BASE_DIR')) {
	die('You should not access this file directly.');
}

// Provide fake interface classes and installation functions
// so that most db shortcuts will work without, for example, an AppUI instance.

// Defines required by setMsg, these are different to those used by the real CAppUI.

define('UI_MSG_OK', '');
define('UI_MSG_ALERT', 'Warning: ');
define('UI_MSG_WARNING', 'Warning: ');
define('UI_MSG_ERROR', 'ERROR: ');
#
# function to output a message
# currently just outputs it expecting there to be a pre block.
# but could be changed to format it better - and only needs to be done here.
# The flush is called so that the user gets progress as it occurs. It depends
# upon the webserver/browser combination though.
#
function dPmsg($msg)
{
 echo $msg . "\n";
 flush();
}

#
# function to return a default value if a variable is not set
#

function InstallDefVal($var, $def) {
 return isset($var) ? $var : $def;
}

/**
* Utility function to return a value from a named array or a specified default
*/
function dPInstallGetParam(&$arr, $name, $def=null) {
 return isset($arr[$name]) ? $arr[$name] : $def;
}

/**
* Utility function to get last updated dates/versions for the
* system.  The default is to 
*/
function InstallGetVersion($mode, $db) {
 global $dbprefix;
 $result = array(
  'last_db_update' => '',
  'last_code_update' => '',
  'code_version' => '1.0.2',
  'db_version' => '1'
);
 $res = $db->Execute('SELECT * FROM '.$dbprefix.'dpversion LIMIT 1');
 if ($res && $res->RecordCount() > 0) {
   $row = $res->FetchRow();
   $result['last_db_update'] = str_replace('-', '', $row['last_db_update']);
   $result['last_code_update'] = str_replace('-', '', $row['last_code_update']);
   $result['code_version'] = $row['code_version'] ? $row['code_version'] : '1.0.2';
   $result['db_version'] = $row['db_version'] ? $row['db_version'] : '1';
 }
 return $result;

}

/*
* Splits an upgrade file into its dated parts, each starting with a "# YYYYMMDD" line.
* Returns a list of array(stamp, SQL); the stamp of what comes before the first date is ''.
* With $last_update, only the parts dated after it (all of an undated file).
*/
function InstallSqlParts($sql, $last_update = null) {
 $pieces = preg_split('/^#[ \t]*(\d{8})\b/m', trim($sql), -1, PREG_SPLIT_DELIM_CAPTURE);
 $parts = array(array('', $pieces[0]));
 for ($i = 1; $i < count($pieces); $i += 2) {
  // The rest of the date line is part of the comment.
  $parts[] = array($pieces[$i], '#' . $pieces[$i + 1]);
 }
 if (!$last_update || $last_update == '00000000' || count($parts) == 1) {
  return $parts;
 }
 $new = array();
 foreach ($parts as $part) {
  if ($part[0] !== '' && (int)$last_update < (int)$part[0]) {
   $new[] = $part;
  }
 }
 return $new;
}

/*
* Splits SQL code into its statements
* @param $sql string SQL-Code
*/
function InstallSplitSql($sql) {
 $ret = array();

 // Every whole-line comment, also consecutive ones (the old pattern consumed the line break
 // and left every second comment line in, where a ';' or a quote broke the statement split).
 $sql = preg_replace('/^#[^\n]*$/m', '', $sql);
 $sql = trim($sql);

 $in_string = false;
 $escaped = false;
 $start = 0;
 $len = strlen($sql);

 // Byte by byte: the quotes, ';' and '\' looked for are never part of a UTF-8 sequence.
 for ($i = 0; $i < $len; $i++) {
  $ch = $sql[$i];
  if ($in_string) {
   if ($escaped) {
    $escaped = false;
   } elseif ($ch === '\\') {
    $escaped = true;
   } elseif ($ch === $in_string) {
    $in_string = false;
   }
  } else {
   if ($ch === ';') {
    $stmt = trim(substr($sql, $start, $i - $start));
    if ($stmt !== '') {
     $ret[] = $stmt;
    }
    $start = $i + 1;
   } elseif ($ch === '"' || $ch === "'") {
    $in_string = $ch;
   }
  }
 }

 $tail = trim(substr($sql, $start));
 if ($tail !== '') {
  $ret[] = $tail;
 }
 return $ret;
}

/*
* True when a statement failed only because its change is there already, as when an upgrade
* part that failed half way is run again: the table, column or key to add exists, the one
* to drop is gone, or the row to insert is there.
*/
function InstallAlreadyApplied($statement, $error) {
 // table exists, duplicate column, duplicate key name, can't drop (not there)
 if (in_array((int)$error, array(1050, 1060, 1061, 1091))) {
  return true;
 }
 // duplicate entry: only for an INSERT; elsewhere it means the data doesn't fit a new key
 return (int)$error == 1062 && preg_match('/^\s*INSERT\b/i', $statement);
}

/*
* Runs an SQL file: all of it, or with $last_update the parts dated after it. An upgrade
* stops after the first part with an error, so that no later change is made on top of a
* missing one, and $lastDBUpdate (global) is the date of the last part that was applied
* completely: the next run starts again from the one that failed.
*/
function InstallLoadSql($sqlfile, $last_update = null)
{
 global $dbErr, $dbMsg, $db, $dbprefix, $lastDBUpdate;

 // Don't complain about missing files.
 if (! file_exists($sqlfile))
	return;
 $upgrade = ($last_update !== null);
 if ($upgrade) {
  dPmsg("Checking for previous updates");
  $lastDBUpdate = $last_update;
  $parts = InstallSqlParts((string)file_get_contents($sqlfile), $last_update);
 } else {
  $parts = array(array('', (string)file_get_contents($sqlfile)));
 }

 $errors = 0;
 $piece_count = 0;
 foreach ($parts as $part) {
  list($stamp, $sql) = $part;
  $failed = false;
  foreach (InstallSplitSql($sql) as $piece) {
   $piece = trim($piece);
   if (empty($piece) || $piece == "#") {
    continue;
   }
   $piece_count++;
   $piece = str_replace('%dbprefix%', $dbprefix, $piece);
   if (!$db->Execute($piece) && !($upgrade && InstallAlreadyApplied($piece, $db->ErrorNo()))) {
    $errors++;
    $failed = true;
    $dbErr = true;
    $dbMsg .= $db->ErrorMsg().'<br />';
   }
  }
  if ($upgrade && $failed) {
   dPmsg("Stopped at the changes of " . ($stamp ?: basename($sqlfile))
     . ": correct the cause and run the upgrade again, which continues from there");
   break;
  }
  if ($stamp !== '') {
   $lastDBUpdate = $stamp;
  }
 }
 dPmsg("There were $errors errors in $piece_count SQL statements");
}

/**
 * True when the database of a new install uses utf8mb4, after changing its default to it
 * if needed (new tables only; an empty database made in a hosting panel is often latin1).
 */
function dPinstallUseUtf8mb4($db, $dbname) {
 $quoted = '`' . str_replace('`', '', $dbname) . '`';
 $charset = (string)$db->GetOne('SELECT @@character_set_database');
 if ($charset !== 'utf8mb4') {
  dPmsg('The database uses ' . htmlspecialchars($charset, ENT_QUOTES, 'UTF-8') . ': changing its default to utf8mb4');
  $db->Execute('ALTER DATABASE ' . $quoted . ' CHARACTER SET utf8mb4');
  $db->Execute('USE ' . $quoted);
  $charset = (string)$db->GetOne('SELECT @@character_set_database');
 }
 if ($charset !== 'utf8mb4') {
  dPmsg('The database stays ' . htmlspecialchars($charset, ENT_QUOTES, 'UTF-8') . ' (the user may not change it). Ask your host to change it to utf8mb4 and install again, so that text in every language is stored as written.');
  return false;
 }
 return true;
}

/**
 * A setting of the installed includes/config.php, '' when there is none.
 */
function dPinstallerConfigValue($key) {
 $file = DP_BASE_DIR . '/includes/config.php';
 if (!is_file($file)) {
  return '';
 }
 $dPconfig = array();
 include $file;
 return isset($dPconfig[$key]) ? (string)$dPconfig[$key] : '';
}

/**
 * The case of dPupgrade() to start at: the first one dated $last_updated or later, ''
 * when there is none. Keep the dates in step with the cases below.
 */
function dPupgradeStep($last_updated) {
	$steps = array('00000000', '20050314', '20050316', '20070521', '20071014', '20071104', '20071114',
		'20071204', '20071218', '20080728', '20090427', '20101014', '20101117', '20110106', '20120814',
		'20260531', '20260615', '20261206');
	foreach ($steps as $step) {
		if (strcmp($step, (string)$last_updated) >= 0) {
			return $step;
		}
	}
	return '';
}

class InstallerUI {

	var $user_id = 0;

	function setMsg($msg, $msgno = '', $append=false)
	{
		return dPmsg($msgno . $msg);
	}
}

?>
