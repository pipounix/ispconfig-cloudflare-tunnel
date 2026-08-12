<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

//* Config page is admin only
$app->auth->check_module_permissions('cloudflare');
if($_SESSION['s']['user']['typ'] != 'admin') {
	header('Location: cloudflare_domain_list.php');
	exit;
}

require_once dirname(__FILE__).'/lib/cloudflare.lib.php';

$app->uses('tpl');
$app->tpl->newTemplate("form.tpl.htm");
$app->tpl->setInclude('content_tpl', 'templates/cloudflare_config.htm');
$app->load_language_file('/web/cloudflare/lib/lang/'.$_SESSION['s']['language'].'_cloudflare_config.lng');
$lng_file = dirname(__FILE__).'/lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_cloudflare_config.lng';
if(file_exists($lng_file)) { include $lng_file; $app->tpl->setVar($wb); }

$error = array();
$msg = array();

$config = cf_tunnel_config_load();

if($_SERVER['REQUEST_METHOD'] == 'POST') {
	$app->auth->csrf_token_check('POST');
	$api_token = (isset($_POST['api_token'])) ? trim($_POST['api_token']) : '';
	$account_id = (isset($_POST['account_id'])) ? trim($_POST['account_id']) : '';
	$tunnel_id = (isset($_POST['tunnel_id'])) ? trim($_POST['tunnel_id']) : '';
	$tunnel_token = (isset($_POST['tunnel_token'])) ? trim($_POST['tunnel_token']) : '';
	$tunnel_name = 'ispconfig-tunnel';
	$service_target = 'http://localhost:80';

	//* Keep existing token if the field was left empty (token is masked)
	if($api_token == '') $api_token = $config['api_token'];
	if($tunnel_token == '') $tunnel_token = $config['tunnel_token'];

	$api = cf_api_factory();
	$api->api_token = $api_token;

	//* If a tunnel token was pasted, decode it to get account + tunnel id
	if($tunnel_token != '') {
		$credentials = $api->decode_tunnel_token($tunnel_token);
		if(!$credentials) {
			$error[] = $api->last_error;
		} else {
			if($account_id == '') $account_id = $credentials['AccountTag'];
			if($tunnel_id == '') $tunnel_id = $credentials['TunnelID'];
		}
	}

	if(count($error) == 0) {
		//* Validate token + find tunnel
		$test_ok = false;
		if($api_token != '') {
			$detected_account = $api->get_account_id();
			if(!$detected_account) {
				$error[] = $api->last_error;
			} else {
				if($account_id == '') $account_id = $detected_account;
				$test_ok = true;
			}
		}
		if(count($error) == 0) {
			cf_tunnel_config_save(array(
				'api_token' => $api_token,
				'account_id' => $account_id,
				'tunnel_name' => $tunnel_name,
				'tunnel_id' => $tunnel_id,
				'tunnel_token' => $tunnel_token,
				'service_target' => $service_target
			));
			if($test_ok) {
				$msg[] = $app->lng('config_saved_txt');
			} else {
				$msg[] = $app->lng('config_saved_notest_txt');
			}
			$config = cf_tunnel_config_load();

			//* Write the cloudflared systemd service if a tunnel token is available
			if($tunnel_token != '' || $config['tunnel_token'] != '') {
				$saved_token = ($tunnel_token != '') ? $tunnel_token : $config['tunnel_token'];
				$binary = '/usr/local/bin/cloudflared';
				if(!file_exists($binary)) $binary = '/usr/bin/cloudflared';
				if(file_exists($binary)) {
					$service = "[Unit]\n"
						. "Description=Cloudflare Tunnel\n"
						. "After=network-online.target\n"
						. "Wants=network-online.target\n"
						. "\n"
						. "[Service]\n"
						. "Type=simple\n"
						. "ExecStart=" . $binary . " tunnel run --token " . $saved_token . "\n"
						. "Restart=on-failure\n"
						. "RestartSec=5\n"
						. "NoNewPrivileges=yes\n"
						. "\n"
						. "[Install]\n"
						. "WantedBy=multi-user.target\n";
					@file_put_contents('/etc/systemd/system/cloudflared.service', $service);
					exec('systemctl daemon-reload > /dev/null 2>&1');
					exec('systemctl enable cloudflared > /dev/null 2>&1');
					exec('systemctl restart cloudflared > /dev/null 2>&1');
					$msg[] = $app->lng('service_restarted_txt');
				} else {
					$msg[] = $app->lng('service_binary_missing_txt');
				}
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
$app->tpl->setVar('api_token', $app->functions->htmlentities($config['api_token']));
$app->tpl->setVar('account_id', $app->functions->htmlentities($config['account_id']));
$app->tpl->setVar('tunnel_id', $app->functions->htmlentities($config['tunnel_id']));
$app->tpl->setVar('tunnel_token', $app->functions->htmlentities($config['tunnel_token']));

$csrf_token = $app->auth->csrf_token_get('cloudflare_config');
$app->tpl->setVar('_csrf_id', $csrf_token['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf_token['csrf_key']);

$app->tpl_defaults();
$app->tpl->pparse();
?>
