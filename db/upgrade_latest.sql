#
# $Id: upgrade_latest.sql 6177 2012-08-14 07:51:05Z ajdonnison $
#
# DO NOT USE THIS SCRIPT DIRECTLY - USE THE INSTALLER INSTEAD.
#
# All entries must be date stamped in the correct format.
#

# 20261009
# Widen user_password for password_hash() output and add password reset token columns
ALTER TABLE `%dbprefix%users` MODIFY `user_password` VARCHAR(255) NOT NULL DEFAULT '';
ALTER TABLE `%dbprefix%users` ADD `user_reset_token` VARCHAR(255) NULL DEFAULT NULL, ADD `user_reset_expiry` DATETIME NULL DEFAULT NULL;

# Move the phpGACL id sequences past the existing ids. Fresh installs seeded the gacl tables
# without them, so module installs and new users failed with duplicate keys.
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_acl_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_acl_seq`;
INSERT INTO `%dbprefix%gacl_acl_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_acl`;
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_aco_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_aco_seq`;
INSERT INTO `%dbprefix%gacl_aco_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_aco`;
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_aro_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_aro_seq`;
INSERT INTO `%dbprefix%gacl_aro_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_aro`;
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_axo_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_axo_seq`;
INSERT INTO `%dbprefix%gacl_axo_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_axo`;
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_aco_sections_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_aco_sections_seq`;
INSERT INTO `%dbprefix%gacl_aco_sections_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_aco_sections`;
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_aro_sections_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_aro_sections_seq`;
INSERT INTO `%dbprefix%gacl_aro_sections_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_aro_sections`;
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_axo_sections_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_axo_sections_seq`;
INSERT INTO `%dbprefix%gacl_axo_sections_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_axo_sections`;
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_aro_groups_id_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_aro_groups_id_seq`;
INSERT INTO `%dbprefix%gacl_aro_groups_id_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_aro_groups`;
CREATE TABLE IF NOT EXISTS `%dbprefix%gacl_axo_groups_id_seq` (`id` int(11) NOT NULL);
DELETE FROM `%dbprefix%gacl_axo_groups_id_seq`;
INSERT INTO `%dbprefix%gacl_axo_groups_id_seq` (`id`) SELECT COALESCE(MAX(`id`), 0) FROM `%dbprefix%gacl_axo_groups`;

# 20261030
# The project is now called dotPulse: rename the page title and mail subject prefix if they were never changed
UPDATE `%dbprefix%config` SET `config_value` = 'dotPulse' WHERE `config_name` = 'page_title' AND `config_value` = 'dotProject';
UPDATE `%dbprefix%config` SET `config_value` = '[dotPulse]' WHERE `config_name` = 'email_prefix' AND `config_value` = '[dotProject]';

# 20261031
# Mail: a sender address for all mail, and a preference for task assignment emails (on by default)
INSERT INTO `%dbprefix%config` (`config_name`, `config_value`, `config_group`, `config_type`)
  SELECT 'mail_from', '', 'mail', 'text' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM `%dbprefix%config` WHERE `config_name` = 'mail_from');
INSERT INTO `%dbprefix%user_preferences` (`pref_user`, `pref_name`, `pref_value`)
  SELECT 0, 'TASKASSIGNMAIL', '1' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM `%dbprefix%user_preferences` WHERE `pref_user` = 0 AND `pref_name` = 'TASKASSIGNMAIL');

# 20261101
# REST API: personal access tokens (only the SHA-256 of each token is stored), off until an administrator turns the API on
CREATE TABLE IF NOT EXISTS `%dbprefix%api_tokens` (
  `token_id` int(11) NOT NULL AUTO_INCREMENT,
  `token_user` int(11) NOT NULL,
  `token_name` varchar(100) NOT NULL DEFAULT '',
  `token_hash` char(64) NOT NULL,
  `token_prefix` varchar(12) NOT NULL DEFAULT '',
  `token_scope` varchar(10) NOT NULL DEFAULT 'read',
  `token_created` datetime NOT NULL,
  `token_expires` datetime DEFAULT NULL,
  `token_last_used` datetime DEFAULT NULL,
  PRIMARY KEY (`token_id`),
  UNIQUE KEY `idx_token_hash` (`token_hash`),
  KEY `idx_token_user` (`token_user`)
);
INSERT INTO `%dbprefix%config` (`config_name`, `config_value`, `config_group`, `config_type`)
  SELECT 'api_enabled', 'false', 'api', 'checkbox' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM `%dbprefix%config` WHERE `config_name` = 'api_enabled');

# 20261102
# Personal dashboard: a core module, first in the menu, in the "All" and "Non-Admin" module groups (so every
# role with rights on those groups gets it), and the landing page where the stock calendar day view still is
INSERT INTO `%dbprefix%modules` (`mod_name`, `mod_directory`, `mod_version`, `mod_setup_class`, `mod_type`, `mod_active`, `mod_ui_name`, `mod_ui_icon`, `mod_ui_order`, `mod_ui_active`, `mod_description`)
  SELECT 'Dashboard', 'dashboard', '1.0.0', '', 'core', 1, 'Dashboard', 'dashboard.png', 0, 1, 'Personal dashboard' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM `%dbprefix%modules` WHERE `mod_directory` = 'dashboard');
INSERT INTO `%dbprefix%gacl_axo` (`id`, `section_value`, `value`, `order_value`, `name`, `hidden`)
  SELECT COALESCE(MAX(`id`), 0) + 1, 'app', 'dashboard', 0, 'Dashboard', 0 FROM `%dbprefix%gacl_axo`
  HAVING NOT EXISTS (SELECT 1 FROM `%dbprefix%gacl_axo` WHERE `section_value` = 'app' AND `value` = 'dashboard');
UPDATE `%dbprefix%gacl_axo_seq` SET `id` = (SELECT MAX(`id`) FROM `%dbprefix%gacl_axo`);
INSERT INTO `%dbprefix%gacl_groups_axo_map` (`group_id`, `axo_id`)
  SELECT g.`id`, a.`id` FROM `%dbprefix%gacl_axo_groups` g, `%dbprefix%gacl_axo` a
  WHERE g.`value` IN ('all', 'non_admin') AND a.`section_value` = 'app' AND a.`value` = 'dashboard'
  AND NOT EXISTS (SELECT 1 FROM `%dbprefix%gacl_groups_axo_map` m WHERE m.`group_id` = g.`id` AND m.`axo_id` = a.`id`);
DELETE FROM `%dbprefix%dotpermissions` WHERE `section` = 'app' AND `axo` = 'dashboard';
INSERT INTO `%dbprefix%dotpermissions` (acl_id,user_id,section,axo,permission,allow,priority,enabled)
  SELECT acl.id,aro.value,axo.section_value,axo.value,aco_m.value,acl.allow,2,acl.enabled
  FROM `%dbprefix%gacl_acl` acl
  LEFT JOIN `%dbprefix%gacl_aco_map`        aco_m   ON acl.id=aco_m.acl_id
  LEFT JOIN `%dbprefix%gacl_aro_map`        aro_m   ON acl.id=aro_m.acl_id
  LEFT JOIN `%dbprefix%gacl_aro`            aro     ON aro_m.value=aro.value
  LEFT JOIN `%dbprefix%gacl_axo_groups_map` axo_gm  ON axo_gm.acl_id=acl.id
  LEFT JOIN `%dbprefix%gacl_axo_groups`     axo_g   ON axo_gm.group_id=axo_g.id
  LEFT JOIN `%dbprefix%gacl_groups_axo_map` g_axo_m ON axo_g.id=g_axo_m.group_id
  LEFT JOIN `%dbprefix%gacl_axo`            axo     ON g_axo_m.axo_id=axo.id
  WHERE aro.value IS NOT NULL AND axo_g.value IS NOT NULL AND axo.section_value = 'app' AND axo.value = 'dashboard';
INSERT INTO `%dbprefix%dotpermissions` (acl_id,user_id,section,axo,permission,allow,priority,enabled)
  SELECT acl.id,aro.value,axo.section_value,axo.value,aco_m.value,acl.allow,4,acl.enabled
  FROM `%dbprefix%gacl_acl` acl
  LEFT JOIN `%dbprefix%gacl_aco_map`        aco_m   ON acl.id=aco_m.acl_id
  LEFT JOIN `%dbprefix%gacl_aro_map`        aro_m   ON acl.id=aro_m.acl_id
  LEFT JOIN `%dbprefix%gacl_aro_groups_map` aro_gm  ON acl.id=aro_gm.acl_id
  LEFT JOIN `%dbprefix%gacl_aro_groups`     aro_g   ON aro_gm.group_id=aro_g.id
  LEFT JOIN `%dbprefix%gacl_axo_groups_map` axo_gm  ON axo_gm.acl_id=acl.id
  LEFT JOIN `%dbprefix%gacl_axo_groups`     axo_g   ON axo_gm.group_id=axo_g.id
  LEFT JOIN `%dbprefix%gacl_groups_aro_map` g_aro_m ON aro_g.id=g_aro_m.group_id
  LEFT JOIN `%dbprefix%gacl_aro`            aro     ON g_aro_m.aro_id=aro.id
  LEFT JOIN `%dbprefix%gacl_groups_axo_map` g_axo_m ON axo_g.id=g_axo_m.group_id
  LEFT JOIN `%dbprefix%gacl_axo`            axo     ON g_axo_m.axo_id=axo.id
  WHERE axo_g.value IS NOT NULL AND aro.value IS NOT NULL AND axo.section_value = 'app' AND axo.value = 'dashboard';
UPDATE `%dbprefix%config` SET `config_value` = 'dashboard' WHERE `config_name` = 'default_view_m' AND `config_value` = 'calendar'
  AND EXISTS (SELECT 1 FROM (SELECT `config_value` FROM `%dbprefix%config` WHERE `config_name` = 'default_view_a') a WHERE a.`config_value` = 'day_view');
UPDATE `%dbprefix%config` SET `config_value` = 'index' WHERE `config_name` = 'default_view_a' AND `config_value` = 'day_view'
  AND EXISTS (SELECT 1 FROM (SELECT `config_value` FROM `%dbprefix%config` WHERE `config_name` = 'default_view_m') m WHERE m.`config_value` = 'dashboard');
UPDATE `%dbprefix%config` SET `config_value` = '0' WHERE `config_name` = 'default_view_tab'
  AND EXISTS (SELECT 1 FROM (SELECT `config_value` FROM `%dbprefix%config` WHERE `config_name` = 'default_view_m') m WHERE m.`config_value` = 'dashboard');

# 20261103
# Two-step login (TOTP): secret and last time step used per user, and single-use recovery codes (SHA-256)
CREATE TABLE IF NOT EXISTS `%dbprefix%user_twofactor` (
  user_id int(11) NOT NULL,
  tf_secret varchar(64) NOT NULL,
  tf_last_counter bigint NOT NULL default 0,
  tf_enabled_on datetime NOT NULL,
  PRIMARY KEY (user_id)
);
CREATE TABLE IF NOT EXISTS `%dbprefix%user_twofactor_recovery` (
  rc_id int(11) NOT NULL auto_increment,
  user_id int(11) NOT NULL,
  rc_hash char(64) NOT NULL,
  rc_used_on datetime default NULL,
  PRIMARY KEY (rc_id),
  KEY idx_rc_user (user_id)
);

# 20261104
# Security audit log: logins, two-step login, passwords, API tokens and changes made by administrators, kept 365 days
CREATE TABLE IF NOT EXISTS `%dbprefix%audit_log` (
  audit_id int(11) NOT NULL auto_increment,
  audit_date datetime NOT NULL,
  audit_user int(11) NOT NULL default 0,
  audit_username varchar(255) NOT NULL default '',
  audit_ip varchar(45) NOT NULL default '',
  audit_event varchar(40) NOT NULL default '',
  audit_object varchar(40) NOT NULL default '',
  audit_object_id int(11) NOT NULL default 0,
  audit_details varchar(1000) NOT NULL default '',
  PRIMARY KEY (audit_id),
  KEY idx_audit_date (audit_date),
  KEY idx_audit_event (audit_event),
  KEY idx_audit_user (audit_username)
);
INSERT INTO `%dbprefix%config` (`config_name`, `config_value`, `config_group`, `config_type`)
  SELECT 'audit_log_days', '365', 'audit', 'text' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM `%dbprefix%config` WHERE `config_name` = 'audit_log_days');

# 20261105
# The dotPulse theme is the default (where the shipped defaults were kept); PostNuke login removed (PostNuke ended in 2008)
UPDATE `%dbprefix%config` SET `config_value` = 'dotpulse' WHERE `config_name` = 'host_style' AND `config_value` = 'default';
UPDATE `%dbprefix%user_preferences` SET `pref_value` = 'dotpulse' WHERE `pref_user` = 0 AND `pref_name` = 'UISTYLE' AND `pref_value` = 'dp-grey-theme';
UPDATE `%dbprefix%config` SET `config_value` = 'sql' WHERE `config_name` = 'auth_method' AND `config_value` = 'pn';
DELETE FROM `%dbprefix%config_list` WHERE `config_list_name` = 'pn' AND `config_id` IN (SELECT `config_id` FROM (SELECT `config_id` FROM `%dbprefix%config` WHERE `config_name` = 'auth_method') a);
DELETE FROM `%dbprefix%config` WHERE `config_name` = 'postnuke_allow_login';

# 20261122
# Task log reference icons: the entries were separated by spaces, so the list was one entry and no icon showed
UPDATE `%dbprefix%sysvals` SET `sysval_value` = '0|\n1|./images/obj/email.gif\n2|./modules/helpdesk/images/helpdesk.png\n3|./images/obj/phone.gif\n4|./images/icons/stock_print-16.png' WHERE `sysval_title` = 'TaskLogReferenceImage' AND `sysval_value` = '0| 1|./images/obj/email.gif 2|./modules/helpdesk/images/helpdesk.png 3|./images/obj/phone.gif 4|./images/icons/stock_print-16.png';

# 20261125
# Appearance preference (light, dark, automatic): the dotPulse dark theme becomes dotPulse with the
# Dark appearance. Sites upgraded keep Light by default, new installations follow the computer.
INSERT INTO `%dbprefix%user_preferences` (`pref_user`, `pref_name`, `pref_value`)
  SELECT '0', 'UIAPPEARANCE', 'dark' FROM DUAL
  WHERE EXISTS (SELECT 1 FROM `%dbprefix%config` WHERE `config_name` = 'host_style' AND `config_value` = 'dotpulse-dark')
  AND NOT EXISTS (SELECT 1 FROM `%dbprefix%user_preferences` WHERE `pref_user` = '0' AND `pref_name` = 'UIAPPEARANCE');
UPDATE `%dbprefix%config` SET `config_value` = 'dotpulse' WHERE `config_name` = 'host_style' AND `config_value` = 'dotpulse-dark';
DELETE FROM `%dbprefix%user_preferences` WHERE `pref_name` = 'UIAPPEARANCE' AND `pref_user` IN (SELECT `pref_user` FROM (SELECT `pref_user` FROM `%dbprefix%user_preferences` WHERE `pref_name` = 'UISTYLE' AND `pref_value` = 'dotpulse-dark') d);
INSERT INTO `%dbprefix%user_preferences` (`pref_user`, `pref_name`, `pref_value`)
  SELECT `pref_user`, 'UIAPPEARANCE', 'dark' FROM (SELECT `pref_user` FROM `%dbprefix%user_preferences` WHERE `pref_name` = 'UISTYLE' AND `pref_value` = 'dotpulse-dark') d;
UPDATE `%dbprefix%user_preferences` SET `pref_value` = 'dotpulse' WHERE `pref_name` = 'UISTYLE' AND `pref_value` = 'dotpulse-dark';
INSERT INTO `%dbprefix%user_preferences` (`pref_user`, `pref_name`, `pref_value`)
  SELECT '0', 'UIAPPEARANCE', 'light' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM `%dbprefix%user_preferences` WHERE `pref_user` = '0' AND `pref_name` = 'UIAPPEARANCE');

# 20261128
# Chat notifications: a project's Slack and Discord incoming webhooks
CREATE TABLE IF NOT EXISTS `%dbprefix%project_webhooks` (
  hook_id int(11) NOT NULL auto_increment,
  hook_project int(11) NOT NULL,
  hook_name varchar(100) NOT NULL default '',
  hook_service varchar(10) NOT NULL,
  hook_url varchar(500) NOT NULL,
  hook_events varchar(255) NOT NULL default '',
  hook_user int(11) NOT NULL,
  hook_created datetime NOT NULL,
  hook_last_date datetime default NULL,
  hook_last_status varchar(255) NOT NULL default '',
  PRIMARY KEY (hook_id),
  KEY idx_hook_project (hook_project)
);

# 20261130
# The site address e-mailed links start with (the installer fills it in), and file names
# without line breaks or other control characters (a name with one was served inline)
INSERT INTO `%dbprefix%config` (`config_name`, `config_value`, `config_group`, `config_type`)
  SELECT 'site_url', '', '', 'text' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM `%dbprefix%config` WHERE `config_name` = 'site_url');
UPDATE `%dbprefix%files` SET `file_name` = REPLACE(REPLACE(REPLACE(REPLACE(`file_name`, CHAR(13), ''), CHAR(10), ''), CHAR(9), ''), CHAR(0), '');
UPDATE `%dbprefix%files` SET `file_name` = 'file' WHERE `file_name` = '';

# 20261201
# Indexes for columns that permission checks, lists and the dashboard search by
ALTER TABLE `%dbprefix%project_contacts` ADD INDEX idx_pc_project (project_id, contact_id);
ALTER TABLE `%dbprefix%project_contacts` ADD INDEX idx_pc_contact (contact_id);
ALTER TABLE `%dbprefix%project_departments` ADD INDEX idx_pd_project (project_id, department_id);
ALTER TABLE `%dbprefix%project_departments` ADD INDEX idx_pd_department (department_id);
ALTER TABLE `%dbprefix%task_log` ADD INDEX idx_log_creator (task_log_creator, task_log_date);
ALTER TABLE `%dbprefix%custom_fields_values` ADD INDEX idx_cfv_object (value_field_id, value_object_id);
ALTER TABLE `%dbprefix%task_dependencies` ADD INDEX idx_dependencies_req (dependencies_req_task_id);
ALTER TABLE `%dbprefix%departments` ADD INDEX idx_dept_parent (dept_parent);
ALTER TABLE `%dbprefix%departments` ADD INDEX idx_dept_company (dept_company);
ALTER TABLE `%dbprefix%users` ADD INDEX idx_user_contact (user_contact);
# The permission table is rebuilt in a transaction
ALTER TABLE `%dbprefix%dotpermissions` ENGINE=InnoDB;

# 20261221
# Agents working in parallel (REST API): which agent is working on a task, one per task
CREATE TABLE IF NOT EXISTS `%dbprefix%task_claims` (
  task_id int(11) NOT NULL,
  claim_agent varchar(100) NOT NULL default '',
  claim_user int(11) NOT NULL,
  claim_token varchar(100) NOT NULL default '',
  claim_date datetime NOT NULL,
  PRIMARY KEY (task_id)
);
