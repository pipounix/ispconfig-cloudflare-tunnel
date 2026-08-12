<?php
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('cloudflare');
$app->auth->csrf_token_check('GET');

require_once dirname(__FILE__).'/lib/cloudflare.lib.php';

$app->load_language_file('/web/cloudflare/lib/lang/'.$_SESSION['s']['language'].'_cloudflare_domain_routes.lng');

$id = (isset($_GET['id'])) ? intval($_GET['id']) : 0;
$domain = cf_domain_get($id);

if($domain) {
	$api = cf_api_factory();
	if($api->is_configured() && $api->tunnel_id != '') {
		$hostnames = cf_hostname_list($id);
		if(is_array($hostnames)) {
			foreach($hostnames as $h) {
				$api->remove_hostname($h['hostname'], $domain['zone_id'], $h['dns_record_id']);
			}
		}
	}
	cf_hostname_delete_by_domain($id);
	cf_domain_delete($id);
}

header('Location: cloudflare_domain_list.php');
exit;
?>
