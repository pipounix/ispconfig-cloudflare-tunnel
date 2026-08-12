<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

//* Check permissions for module
$app->auth->check_module_permissions('cloudflare');

require_once dirname(__FILE__).'/lib/cloudflare.lib.php';

//* If an id is given, go to the routes page
if(isset($_GET['id']) && $_GET['id'] > 0) {
	$id = intval($_GET['id']);
	$domain = cf_domain_get($id);
	if(!$domain) $app->error('Domain not found.');
	header('Location: cloudflare_domain_routes.php?id='.$id);
	exit;
}

$app->uses('tpl');
$app->tpl->newTemplate("form.tpl.htm");
$app->tpl->setInclude('content_tpl', 'templates/cloudflare_domain_edit.htm');
$app->load_language_file('/web/cloudflare/lib/lang/'.$_SESSION['s']['language'].'_cloudflare_domain_edit.lng');
$lng_file = dirname(__FILE__).'/lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_cloudflare_domain_edit.lng';
if(file_exists($lng_file)) { include $lng_file; $app->tpl->setVar($wb); }

$error = array();
$msg = array();
$zone_value = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['zone'])) {
	$app->auth->csrf_token_check('POST');
	$zone = strtolower(trim($_POST['zone']));
	$zone = rtrim($zone, '.');
	if($zone == '' || filter_var($zone, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
		$error[] = $app->lng('invalid_domain_txt');
		$zone_value = $app->functions->htmlentities($_POST['zone']);
	} else {
		//* Duplicate check
		$existing = $app->db->queryOneRecord('SELECT id FROM cloudflare_domain WHERE zone = ?', $zone);
		if($existing) {
			header('Location: cloudflare_domain_routes.php?id='.$existing['id']);
			exit;
		}

		$api = cf_api_factory();
		if(!$api->is_configured()) {
			$error[] = $app->lng('no_config_txt');
			$zone_value = $app->functions->htmlentities($_POST['zone']);
		} else {
			$cfzone = $api->find_zone($zone);
			if(!$cfzone) {
				//* The zone does not exist in the account yet, create it
				$cfzone = $api->create_zone($zone);
				if(!$cfzone) {
					$error[] = $app->functions->htmlentities($api->last_error);
					$zone_value = $app->functions->htmlentities($_POST['zone']);
				}
			}
			if($cfzone) {
				$name_servers = (isset($cfzone['name_servers']) && is_array($cfzone['name_servers'])) ? implode("\n", $cfzone['name_servers']) : '';
				$values = array(
					'zone' => $zone,
					'zone_id' => $cfzone['id'],
					'status' => (isset($cfzone['status'])) ? $cfzone['status'] : 'pending',
					'name_servers' => $name_servers,
					'main_hostname' => $zone,
					'main_active' => 'n',
					'active' => 'y'
				);
				$new_id = cf_domain_insert($values);
				header('Location: cloudflare_domain_routes.php?id='.$new_id);
				exit;
			}
		}
	}
}

$_error = '';
if(count($error) > 0) {
	$_error = implode('<br />', $error);
}
$_msg = '';
if(count($msg) > 0) {
	$_msg = implode('<br />', $msg);
}

$app->tpl->setVar('error', $_error);
$app->tpl->setVar('msg', $_msg);
$app->tpl->setVar('zone', $zone_value);

$csrf_token = $app->auth->csrf_token_get('cloudflare_domain_edit');
$app->tpl->setVar('_csrf_id', $csrf_token['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf_token['csrf_key']);

$app->tpl_defaults();
$app->tpl->pparse();
?>
