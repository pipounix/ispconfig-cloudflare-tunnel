<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$list_def_file = "list/cloudflare_domain.list.php";

//* Check permissions for module
$app->auth->check_module_permissions('cloudflare');

$app->uses('listform_actions');
$app->listform_actions->SQLOrderBy = 'ORDER BY cloudflare_domain.zone';
if($_SESSION['s']['user']['typ'] != 'admin') {
	$sys_groupid = intval($_SESSION['s']['user']['default_group']);
	$sys_userid = intval($_SESSION['s']['user']['userid']);
	$app->listform_actions->SQLExtWhere = " AND (cloudflare_domain.sys_groupid = $sys_groupid OR cloudflare_domain.sys_userid = $sys_userid) ";
}
$app->listform_actions->onLoad();
?>
