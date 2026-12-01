<?php /* TICKETSMITH $Id: comment.php 6149 2012-01-09 11:58:40Z ajdonnison $ */
if (!defined('DP_BASE_DIR')) {
  die('You should not access this file directly.');
}

if (!$canEdit) {
	$AppUI->redirect("m=public&a=access_denied");
}

$ticket = (int)dPgetParam($_GET, 'ticket', '');
$ticket_type = dPgetCleanParam($_GET, 'ticket_type', '');

// setup the title block
$titleBlock = new CTitleBlock('Post Comment', 'gconf-app-icon.png', $m, "$m.$a");
$titleBlock->addCrumb("?m=ticketsmith", "tickets list");
$titleBlock->addCrumb("?m=ticketsmith&amp;a=view&amp;ticket=$ticket", "view this ticket");
$titleBlock->show();

require(DP_BASE_DIR.'/modules/ticketsmith/config.inc.php');
require(DP_BASE_DIR.'/modules/ticketsmith/common.inc.php');

/* set title */
$title = "Post Comment";

/* prepare ticket parent */
$ticket_parent = (int)dPgetParam($_POST, 'ticket_parent', 0);
if (!$ticket_parent) {
    $ticket_parent = $ticket;
}

$author_name = dPgetCleanParam($_POST, 'author_name', '');
$author_email = dPgetCleanParam($_POST, 'author_email', '');
$comment = dPgetCleanParam($_POST, 'comment', '');
$dbprefix = dPgetConfig('dbprefix','');

if (@$comment) {

    /* prepare fields */
    $author_row = query2array("SELECT CONCAT_WS(' ',contact_first_name,contact_last_name) as name, contact_email as email FROM {$dbprefix}users u LEFT JOIN {$dbprefix}contacts ON u.user_contact = contact_id WHERE user_id = " . (int)$AppUI->user_id);
    $author_name = is_array($author_row) ? (string)($author_row[0] ?? '') : '';
    $author_email = is_array($author_row) ? (string)($author_row[1] ?? '') : '';
    $subject = query2result("SELECT subject FROM {$dbprefix}tickets WHERE ticket = " . (int)$ticket_parent);
    $timestamp = time();

    /* insert comment: every value is quoted, the poster's own name and address included */
    $q = new DBQuery;
    $q->addTable('tickets');
    $q->addInsert('author', $author_name . ' <' . $author_email . '>');
    $q->addInsert('subject', (string)$subject);
    $q->addInsert('body', $comment);
    $q->addInsert('timestamp', $timestamp);
    $q->addInsert('type', 'Staff Comment');
    $q->addInsert('parent', (int)$ticket_parent);
    $q->addInsert('assignment', 9999);
    if (!$q->exec()) {
        fatal_error('A database query error has occurred!');
    }
    $q->clear();

    /* update parent ticket's timestamp */
    do_query("UPDATE {$dbprefix}tickets SET activity = " . $timestamp . " WHERE ticket = " . (int)$ticket_parent);

    /* return to ticket view */
    echo("<meta http-equiv=\"Refresh\" CONTENT=\"0;URL=?m=ticketsmith&amp;a=view&amp;ticket=$ticket_parent\">");

    exit();

} else {

    /* start table */
	print('<table class="std" bgcolor="#eeeeee" width="100%">'."\n");
    print("<tr>\n");
	print("<th colspan=\"2\" align=\"center\" >\n");
    print("<div class=\"heading\">".$AppUI->_($title)."</div>\n");
    print("</th>\n");
    print("</tr>\n");

    /* start form */
    print('<form name="ticketform" action="?m=ticketsmith&amp;a=comment&amp;ticket='.$ticket.'" method="post">' . "\n");

    /* determine poster */
    print("<tr>\n");
    print("<td align=\"left\"><strong>".$AppUI->_('From')."</strong></td>");
    $author_row = query2array("SELECT CONCAT_WS(' ',contact_first_name,contact_last_name) as name, contact_email as email FROM {$dbprefix}users u LEFT JOIN {$dbprefix}contacts c ON u.user_contact = c.contact_id WHERE user_id = " . (int)$AppUI->user_id);
    $author_name = is_array($author_row) ? (string)($author_row[0] ?? '') : '';
    $author_email = is_array($author_row) ? (string)($author_row[1] ?? '') : '';
    print("<td align=\"left\">" . htmlspecialchars($author_name, ENT_QUOTES, 'UTF-8') . " &lt;" . htmlspecialchars($author_email, ENT_QUOTES, 'UTF-8') . "&gt;</td>\n");
    print("</tr>");

    /* output textarea */
    print("<tr>\n");
    print("<td align=\"left\"><br /></td>");
    print("<td align=\"left\">");
    print("<tt>\n");
    print("<textarea name=\"comment\" wrap=\"hard\" cols=\"72\" rows=\"20\">\n");
    print("</textarea>\n");
    print("</tt>\n");
    print("</td>\n");

    /* output submit button */
	print('<tr><td><br /></td><td><font size=\"-1\"><input type="submit" class=button value="'.$AppUI->_('Post Comment').'" /></font></td></tr>');

    /* footer links */
    print("<tr>\n");
    print("<td><br /></td>");
    print("<td>&nbsp;</td>");
    print("</tr>\n");

    /* end table */
    print("</table>\n");

    /* end form */
    print("</form>\n");
}

?>
