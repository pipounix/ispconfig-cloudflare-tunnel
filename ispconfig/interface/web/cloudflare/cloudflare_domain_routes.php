<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

//* Check permissions for module
$app->auth->check_module_permissions('cloudflare');

require_once dirname(__FILE__).'/lib/cloudflare.lib.php';

//* No id means: go to add domain
if(!isset($_GET['id']) || $_GET['id'] <= 0) {
	header('Location: cloudflare_domain_edit.php');
	exit;
}

$id = intval($_GET['id']);
$domain = cf_domain_get($id);
if(!$domain) $app->error('Domain not found.');

$app->uses('tpl');
$app->tpl->newTemplate("form.tpl.htm");
$app->tpl->setInclude('content_tpl', 'templates/cloudflare_domain_routes.htm');
$app->load_language_file('/web/cloudflare/lib/lang/'.$_SESSION['s']['language'].'_cloudflare_domain_routes.lng');
$lng_file = dirname(__FILE__).'/lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_cloudflare_domain_routes.lng';
if(file_exists($lng_file)) { include $lng_file; $app->tpl->setVar($wb); }

$api = cf_api_factory();
$config = cf_tunnel_config_load();
$tunnel_hostname = ($config['tunnel_id'] != '') ? $config['tunnel_id'].'.cfargotunnel.com' : '';

$name_servers_html = '';
if($domain['name_servers'] != '') {
	$ns_lines = explode("\n", $domain['name_servers']);
	foreach($ns_lines as $ns) {
		$name_servers_html .= '<code>'.htmlentities(trim($ns)).'</code><br />';
	}
}

//* Status badge
switch($domain['status']) {
case 'active':
	$status_badge = '<span class="label label-success">'.$app->lng('status_active_txt').'</span>';
	break;
case 'pending':
	$status_badge = '<span class="label label-warning">'.$app->lng('status_pending_txt').'</span>';
	break;
default:
	$status_badge = '<span class="label label-danger">'.htmlentities($domain['status']).'</span>';
	break;
}

//* Is there a website (vhost) for the main hostname in ISPConfig?
$vhost_exists_main = cf_ispconfig_vhost_exists($domain['main_hostname']);

$hostnames = cf_hostname_list($id);
$hostnames_loop = array();
if(is_array($hostnames)) {
	foreach($hostnames as $h) {
		$h['vhost_exists'] = (cf_ispconfig_vhost_exists($h['hostname'])) ? 'y' : 'n';
		$h['hostname_display'] = ($h['is_main'] == 'y') ? $h['hostname'].' <span class="label label-info">'.$app->lng('main_txt').'</span>' : $h['hostname'];
		if($h['dns_record_id'] != '') {
			$h['route_state'] = '<span class="label label-success">'.$app->lng('route_created_txt').'</span>';
		} else {
			$h['route_state'] = '<span class="label label-default">'.$app->lng('route_pending_txt').'</span>';
		}
		$h['domain_id'] = $id;
		$hostnames_loop[] = $h;
	}
}

$_error = '';
$_msg = '';
if(isset($_SESSION['cloudflare_error'])) {
	$_error = $app->functions->htmlentities($_SESSION['cloudflare_error']);
	unset($_SESSION['cloudflare_error']);
}
if(isset($_SESSION['cloudflare_msg'])) {
	$_msg = $app->functions->htmlentities($_SESSION['cloudflare_msg']);
	unset($_SESSION['cloudflare_msg']);
}
$app->tpl->setVar('error', $_error);
$app->tpl->setVar('msg', $_msg);

$app->tpl->setVar('id', $id);
$app->tpl->setVar('zone', $domain['zone']);
$app->tpl->setVar('status', $status_badge);
$app->tpl->setVar('name_servers', $name_servers_html);
$app->tpl->setVar('main_hostname', $domain['main_hostname']);
$app->tpl->setVar('tunnel_hostname', ($tunnel_hostname != '') ? $tunnel_hostname : $app->lng('tunnel_not_configured_txt'));
$app->tpl->setVar('service_target', $config['service_target']);

if($domain['main_active'] == 'y') {
	$app->tpl->setVar('main_active_txt', $app->lng('main_active_yes_txt'));
	$app->tpl->setVar('main_active_val', 'y');
} else {
	$app->tpl->setVar('main_active_txt', $app->lng('main_active_no_txt'));
	$app->tpl->setVar('main_active_val', 'n');
}

if($domain['status'] == 'active') {
	$app->tpl->setVar('zone_ready_msg', '<div class="alert alert-success clear">'.$app->lng('zone_ready_txt').'</div>');
} else {
	$app->tpl->setVar('zone_ready_msg', '<div class="alert alert-warning clear">'.$app->lng('zone_pending_txt').'</div>');
}

if($vhost_exists_main) {
	$app->tpl->setVar('vhost_msg', '<span class="label label-success">'.$app->lng('vhost_exists_txt').'</span>');
} else {
	$app->tpl->setVar('vhost_msg', '<span class="label label-warning">'.$app->lng('vhost_missing_txt').'</span>');
}

$app->tpl->setLoop('hostnames', $hostnames_loop);

$csrf_token = $app->auth->csrf_token_get('cloudflare_domain_routes');
$app->tpl->setVar('_csrf_id', $csrf_token['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf_token['csrf_key']);

$app->tpl_defaults();
$app->tpl->pparse();
?>
