<?php /* $Id: config-dist.php 6048 2010-10-06 10:01:39Z ajdonnison $ */

if (!defined('DP_BASE_DIR')) {
  die('You should not access this file directly.');
}
/*
Copyright (c) 2003-2005 The dotProject Development Team <core-developers@dotproject.net>

    This file is part of dotProject.

    dotProject is free software; you can redistribute it and/or modify
    it under the terms of the GNU General Public License as published by
    the Free Software Foundation; either version 2 of the License, or
    (at your option) any later version.

    dotProject is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU General Public License for more details.

    You should have received a copy of the GNU General Public License
    along with dotProject; if not, write to the Free Software
    Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA

The full text of the GPL is in the COPYING file.
*/

/*
  * * * INSTALLATION INSTRUCTIONS * * *

  Point your browser to install/index.php and follow the prompts.
  It is no longer necessary to manually create this file unless
  the web server cannot write to the includes directory.

*/

// DATABASE ACCESS INFORMATION [DEFAULT example]
// Modify these values to suit your local settings

$dPconfig['dbtype'] = 'mysqli';     // MySQL or MariaDB: the only database supported
$dPconfig['dbhost'] = 'localhost';
$dPconfig['dbname'] = 'dotproject';  // Change to match your DotProject Database Name
$dPconfig['dbprefix'] = 'dotp_';		// Change to match your DotProject Database Table-Name Prefix
$dPconfig['dbuser'] = 'dp_user';  // Change to match your MySQL Username
$dPconfig['dbpass'] = 'dp_pass';  // Change to match your MySQL Password
// Character set of the connection. The installer writes utf8mb4 when the database uses it.
// Leave it out on a site installed without it: its text may have been stored through the
// server's default (often latin1) connection, and would show garbled under utf8mb4.
$dPconfig['dbcharset'] = 'utf8mb4';

// set this value to true to use persistent database connections
$dPconfig['dbpersist'] = false;

// Content-Security-Policy: set to true to only report violations instead of
// blocking them, while a page that breaks under the policy is fixed (docs/csp.md).
// $dPconfig['csp_report_only'] = true;

// Help shows the documentation that comes with dotPulse; each page also links to the same
// page on the documentation website. Point those links at another copy (your own build of
// website/):
// $dPconfig['help_url'] = 'https://docs.example.com/dotpulse/';

/***************** Configuration for DEVELOPERS use only! ******/
// Root directory is now automatically set to avoid
// getting it wrong. It is also deprecated as $baseDir
// is now set in top-level files index.php and fileviewer.php.
// All code should start to use $baseDir instead of root_dir.
$dPconfig['root_dir'] = DP_BASE_DIR;
$dPconfig['base_url'] = DP_BASE_URL;
?>