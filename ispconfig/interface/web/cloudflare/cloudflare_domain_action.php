<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

//* Check permissions for module
$app->auth->check_module_permissions('cloudflare');
$app->auth->csrf_token_check('POST');

require_once dirname(__FILE__).'/lib/cloudflare.lib.php';

$app->load_language_file('/web/cloudflare/lib/lang/'.$_SESSION['s']['language'].'_cloudflare_domain_routes.lng');

function cf_redirect_routes($id, $msg = '', $error = '') {
	if($msg != '') $_SESSION['cloudflare_msg'] = $msg;
	if($error != '') $_SESSION['cloudflare_error'] = $error;
	header('Location: cloudflare_domain_routes.php?id=' . $id);
	exit;
}

function cf_redirect_list($msg = '', $error = '') {
	if($msg != '') $_SESSION['cloudflare_msg'] = $msg;
	if($error != '') $_SESSION['cloudflare_error'] = $error;
	header('Location: cloudflare_domain_list.php');
	exit;
}

$action = (isset($_GET['action'])) ? $_GET['action'] : '';
$id = (isset($_POST['id'])) ? intval($_POST['id']) : (isset($_GET['id']) ? intval($_GET['id']) : 0);
$domain = cf_domain_get($id);
if(!$domain) cf_redirect_list('', $app->lng('domain_not_found_txt'));

$api = cf_api_factory();
if(!$api->is_configured() || $api->tunnel_id == '') {
	cf_redirect_routes($id, '', $app->lng('tunnel_not_configured_txt'));
}

switch($action) {

//* Refresh zone status/NS and re-ensure DNS + ingress for all hostnames
case 'verify':
	$errors = array();

	//* Refresh zone info
	$zone = $api->get_zone($domain['zone_id']);
	if($zone) {
		$name_servers = (isset($zone['name_servers']) && is_array($zone['name_servers'])) ? implode("\n", $zone['name_servers']) : $domain['name_servers'];
		cf_domain_update($id, array(
			'status' => (isset($zone['status'])) ? $zone['status'] : $domain['status'],
			'name_servers' => $name_servers
		));
		$domain = cf_domain_get($id);
	} else {
		$errors[] = $api->last_error;
	}

	//* Re-ensure DNS + ingress for every hostname
	$hostnames = cf_hostname_list($id);
	if(is_array($hostnames)) {
		foreach($hostnames as $h) {
			if($h['dns_record_id'] != '') continue;
			$record_id = $api->ensure_hostname($h['hostname'], $domain['zone_id'], $h['dns_record_id']);
			if($record_id) {
				cf_hostname_update($h['id'], array('dns_record_id' => $record_id, 'active' => 'y'));
			} else {
				$errors[] = $api->last_error;
			}
		}
	}

	//* Re-ensure the main hostname as well
	if($domain['main_active'] == 'y' && $domain['main_dns_record_id'] == '') {
		$record_id = $api->ensure_hostname($domain['main_hostname'], $domain['zone_id'], $domain['main_dns_record_id']);
		if($record_id) {
			cf_domain_update($id, array('main_dns_record_id' => $record_id));
		} else {
			$errors[] = $api->last_error;
		}
	}

	if(count($errors) == 0) {
		cf_redirect_routes($id, $app->lng('verify_ok_txt'));
	} else {
		cf_redirect_routes($id, '', implode('<br />', array_unique($errors)));
	}
	break;

//* Activate the main hostname (zone apex): DNS CNAME + ingress
case 'activate_main':
	$record_id = $api->ensure_hostname($domain['main_hostname'], $domain['zone_id'], $domain['main_dns_record_id']);
	if(!$record_id) {
		cf_redirect_routes($id, '', $api->last_error);
	}
	cf_domain_update($id, array(
		'main_dns_record_id' => $record_id,
		'main_active' => 'y',
		'status' => 'active'
	));
	cf_redirect_routes($id, $app->lng('main_activated_txt'));
	break;

//* Add a subdomain
case 'add_sub':
	$subdomain = strtolower(trim((isset($_POST['subdomain'])) ? $_POST['subdomain'] : ''));
	if($subdomain == '') {
		cf_redirect_routes($id, '', $app->lng('subdomain_empty_txt'));
	}
	//* Accept full hostname or just a label; no double wildcards
	$subdomain = rtrim($subdomain, '.');
	if(substr($subdomain, -strlen($domain['zone'])) == $domain['zone']) {
		$hostname = $subdomain;
	} else {
		$hostname = $subdomain . '.' . $domain['zone'];
	}
	if(!preg_match('/^(\*\.)?[a-z0-9*]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9*]([a-z0-9-]*[a-z0-9])?)*$/i', $subdomain)) {
		cf_redirect_routes($id, '', $app->lng('invalid_subdomain_txt'));
	}
	if($hostname == $domain['main_hostname']) {
		cf_redirect_routes($id, '', $app->lng('subdomain_dup_txt'));
	}
	$existing = cf_hostname_find_by_hostname($id, $hostname);
	if($existing) {
		cf_redirect_routes($id, '', $app->lng('subdomain_dup_txt'));
	}

	$record_id = $api->ensure_hostname($hostname, $domain['zone_id']);
	if(!$record_id) {
		cf_redirect_routes($id, '', $api->last_error);
	}
	cf_hostname_insert(array(
		'domain_id' => $id,
		'hostname' => $hostname,
		'is_main' => 'n',
		'dns_record_id' => $record_id,
		'active' => 'y'
	));
	cf_redirect_routes($id, $app->lng('subdomain_added_txt'));
	break;

//* Remove a hostname (DNS + ingress + db)
case 'remove_hostname':
	$hostname_id = (isset($_GET['hostname_id'])) ? intval($_GET['hostname_id']) : 0;
	$hostname_row = cf_hostname_get($hostname_id);
	if($hostname_row && $hostname_row['domain_id'] == $id) {
		if($hostname_row['is_main'] == 'y') {
			cf_redirect_routes($id, '', $app->lng('cannot_remove_main_txt'));
		}
		$api->remove_hostname($hostname_row['hostname'], $domain['zone_id'], $hostname_row['dns_record_id']);
		cf_hostname_delete($hostname_id);
		cf_redirect_routes($id, $app->lng('hostname_removed_txt'));
	}
	cf_redirect_routes($id, '', $app->lng('domain_not_found_txt'));
	break;

//* Delete the whole domain entry (zone, dns, ingress)
case 'delete_domain':
	$hostnames = cf_hostname_list($id);
	if(is_array($hostnames)) {
		foreach($hostnames as $h) {
			$api->remove_hostname($h['hostname'], $domain['zone_id'], $h['dns_record_id']);
		}
	}
	cf_hostname_delete_by_domain($id);
	cf_domain_delete($id);
	cf_redirect_list($app->lng('domain_deleted_txt'));
	break;

default:
	cf_redirect_routes($id, '', 'Unknown action.');
	break;
}
?>
